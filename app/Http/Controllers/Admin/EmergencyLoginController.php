<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\EmergencyLoginUsedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Break-glass sign-in for super admins while WorkOS is unavailable. The link
 * is only ever created by the admin:emergency-login command on the server, so
 * there is no password form for anyone to attack. Each link is single-use and
 * expires quickly, and every use is logged and emailed to all super admins.
 */
class EmergencyLoginController extends Controller
{
    public const LINK_LIFETIME_MINUTES = 15;

    /**
     * Session key marking a session as started by an emergency link, so the
     * WorkOS session check lets it through (see ValidateWorkOSSession).
     */
    public const SESSION_KEY = 'emergency_login';

    /**
     * A single-use link that signs the super admin in to the admin area.
     */
    public static function linkFor(User $user): string
    {
        $token = Str::random(64);

        Cache::put(self::cacheKey($token), $user->id, now()->addMinutes(self::LINK_LIFETIME_MINUTES));

        return route('emergency-login', ['token' => $token]);
    }

    /**
     * Pulling the token from the cache is what makes the link single-use.
     */
    public function __invoke(Request $request, string $token): RedirectResponse
    {
        $userId = Cache::pull(self::cacheKey($token));
        $user = $userId ? User::whereKey($userId)->where('is_super_admin', true)->first() : null;

        abort_unless($user !== null, 403, __('This emergency sign-in link is invalid, expired or already used.'));

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, true);

        Log::warning('Emergency admin sign-in used.', ['user_id' => $user->id, 'email' => $user->email, 'ip' => $request->ip()]);

        Notification::send(
            User::where('is_super_admin', true)->get(),
            new EmergencyLoginUsedNotification($user, (string) $request->ip()),
        );

        return redirect()->route('admin.stores.index');
    }

    private static function cacheKey(string $token): string
    {
        return 'emergency-login:'.hash('sha256', $token);
    }
}
