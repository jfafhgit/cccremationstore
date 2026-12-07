<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\AdminSignIn;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Laravel\WorkOS\Http\Requests\AuthKitAuthenticationRequest;
use Laravel\WorkOS\User as WorkOSUser;
use WorkOS\WorkOS;

/**
 * An admin coming back from WorkOS AuthKit. This is the package's own
 * authenticate() flow (state check, code exchange, sign-in, session tokens),
 * except that the WorkOS SDK is resolved from the container, so the whole
 * sign-in can be exercised in tests without calling WorkOS.
 */
class AdminAuthenticationRequest extends AuthKitAuthenticationRequest
{
    public function signIn(WorkOS $workOS, AdminSignIn $adminSignIn): User
    {
        $this->ensureStateIsValid();

        $response = $workOS->userManagement()->authenticateWithCode(
            code: (string) $this->query('code'),
        );

        $workOSUser = new WorkOSUser(
            id: $response->user->id,
            organizationId: $response->organizationId,
            firstName: $response->user->firstName,
            lastName: $response->user->lastName,
            email: $response->user->email,
            avatar: $response->user->profilePictureUrl,
        );

        $user = $adminSignIn->find($workOSUser);

        if ($user) {
            $user = $adminSignIn->update($user, $workOSUser);
        } else {
            $user = $adminSignIn->create($workOSUser);

            event(new Registered($user));
        }

        Auth::guard('web')->login($user);

        $this->session()->put('workos_access_token', $response->accessToken);
        $this->session()->put('workos_refresh_token', $response->refreshToken);

        $this->session()->regenerate();

        return $user;
    }
}
