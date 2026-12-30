<?php

namespace App\Http\Middleware;

use App\Support\StagingAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateStaging
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Local and testing keep their existing demo behavior. Production and
        // other environments are blocked by DemoMode instead of this gate.
        if (! app()->environment('staging')) {
            return $next($request);
        }

        if (! StagingAccess::configured()) {
            return $this->unauthorized();
        }

        if (! StagingAccess::accepts($this->bearerToken($request))) {
            return $this->unauthorized();
        }

        return $next($request);
    }

    private function bearerToken(Request $request): ?string
    {
        $header = $request->headers->get('Authorization');

        if (! is_string($header) || preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function unauthorized(): Response
    {
        return response()->json([
            'error' => [
                'code' => 'AUTH_REQUIRED',
                'message' => 'Authentication required',
            ],
        ], 401)->header('WWW-Authenticate', 'Bearer realm="obi-staging"');
    }
}
