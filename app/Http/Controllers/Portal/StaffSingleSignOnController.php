<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\StaffSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\WorkOS\User as WorkOSUser;
use Laravel\WorkOS\WorkOS;
use WorkOS\Exception\WorkOSException;
use WorkOS\UserManagement;

/**
 * Staff sign-in through WorkOS. Every store is its own subdomain with its own
 * session, so the round trip to WorkOS starts and ends on the root domain —
 * one redirect URI per environment, shared with any other Treasured Memories
 * site on the same WorkOS environment — and the staff member is then handed
 * to their store with the same single-use link the location switcher uses.
 */
class StaffSingleSignOnController extends Controller
{
    private const SESSION_KEY = 'staff_sso';

    /**
     * Send the staff member to WorkOS, remembering which location they were
     * signing in to. WorkOS reuses an existing Treasured Memories session
     * without asking, so "Use a different account" adds max_age=0, which
     * makes WorkOS ask them to sign in again.
     */
    public function redirect(Request $request, UserManagement $userManagement, string $store): RedirectResponse
    {
        $location = Store::active()->where('slug', $store)->firstOrFail();

        WorkOS::configure();

        $state = Str::random(40);

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'store_id' => $location->id,
        ]);

        $authorizationUrl = $userManagement->getAuthorizationUrl(
            config('services.workos.staff_redirect_url') ?: route('staff-sso.callback'),
            ['state' => $state],
            UserManagement::AUTHORIZATION_PROVIDER_AUTHKIT,
        );

        // The WorkOS SDK has no max_age argument, so it is appended here.
        if ($request->boolean('switch_account')) {
            $authorizationUrl .= '&max_age=0';
        }

        return redirect()->away($authorizationUrl);
    }

    /**
     * Back from WorkOS: check the person has access to the location they
     * started from, then hand them over to it. Anyone else goes back to that
     * location's sign-in page with an explanation.
     */
    public function callback(Request $request, UserManagement $userManagement, StaffSignIn $staffSignIn): RedirectResponse
    {
        $pending = $request->session()->pull(self::SESSION_KEY);
        $returnedState = json_decode((string) $request->query('state'), true)['state'] ?? null;

        if (! is_array($pending) || ! is_string($returnedState) || ! hash_equals($pending['state'], $returnedState)) {
            abort(403);
        }

        $location = Store::active()->findOrFail($pending['store_id']);

        WorkOS::configure();

        try {
            $authenticated = $userManagement->authenticateWithCode(
                config('services.workos.client_id'),
                (string) $request->query('code'),
            );
        } catch (WorkOSException $exception) {
            report($exception);

            return $this->backToSignIn($location, 'failed');
        }

        $workOSUser = new WorkOSUser(
            id: $authenticated->user->id,
            organizationId: $authenticated->organizationId,
            firstName: $authenticated->user->firstName,
            lastName: $authenticated->user->lastName,
            email: $authenticated->user->email,
            avatar: $authenticated->user->profilePictureUrl,
        );

        $storeUser = $authenticated->user->emailVerified
            ? $staffSignIn->find($workOSUser, $location)
            : null;

        if (! $storeUser) {
            return $this->backToSignIn($location, 'no-access', $authenticated->user->email);
        }

        $staffSignIn->claim($storeUser, $workOSUser);

        return redirect()->away(LocationSwitchController::handoffUrl($storeUser, $location));
    }

    /**
     * The email of the WorkOS account that was turned away, for the sign-in
     * page to show once. Pulling it from the cache makes it single-use.
     */
    public static function pullTurnedAwayEmail(string $token): ?string
    {
        $email = Cache::pull(self::turnedAwayCacheKey($token));

        return is_string($email) ? $email : null;
    }

    /**
     * The location's own sign-in page. The reason travels in the query string
     * because the root domain's session is not shared with the subdomain. The
     * email does not: it goes through the cache behind a random token, so it
     * never appears in a URL.
     */
    private function backToSignIn(Store $location, string $reason, ?string $email = null): RedirectResponse
    {
        $parameters = ['store' => $location->slug, 'sso' => $reason];

        if ($email !== null) {
            $token = Str::random(40);
            Cache::put(self::turnedAwayCacheKey($token), $email, now()->addMinutes(5));
            $parameters['account'] = $token;
        }

        return redirect()->away(route('portal.login', $parameters));
    }

    private static function turnedAwayCacheKey(string $token): string
    {
        return 'staff-sso-turned-away:'.hash('sha256', $token);
    }
}
