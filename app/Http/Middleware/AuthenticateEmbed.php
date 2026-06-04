<?php

namespace App\Http\Middleware;

use App\Models\Device;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateEmbed
{
    /**
     * Allow authentication via user embed_token or fall back to Sanctum.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken()
            ?: $request->header('X-Auth-Token')
            ?: $request->query('auth_token');
        if (is_string($token) && trim($token) !== '') {
            $token = trim($token);

            $user = User::where('embed_token', $token)->first();
            if (!$user) {
                $device = Device::query()
                    ->where('embed_token', $token)
                    ->orWhere('current_auth_token', $token)
                    ->first();
                if ($device) {
                    $user = User::find($device->user_id);
                    if ($user) {
                        // Optional hint for downstream handlers that need device context.
                        $request->attributes->set('auth_device_id', (int) $device->id);
                    }
                }
            }

            if ($user) {
                auth()->setUser($user);
                return $next($request);
            }
        }

        return app(\App\Http\Middleware\Authenticate::class)->handle($request, $next, 'sanctum');
    }
}
