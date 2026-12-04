<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\EmergencyLoginController;
use Closure;
use Illuminate\Http\Request;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use Symfony\Component\HttpFoundation\Response;

/**
 * WorkOS's own session check, except for sessions started with an emergency
 * sign-in link. Those have no WorkOS tokens, and exist precisely because
 * WorkOS may be unreachable, so checking them with WorkOS would sign the
 * super admin straight back out.
 */
class ValidateWorkOSSession extends ValidateSessionWithWorkOS
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->session()->get(EmergencyLoginController::SESSION_KEY) === true) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
