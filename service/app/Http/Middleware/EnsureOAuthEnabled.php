<?php

namespace App\Http\Middleware;

use App\Support\OAuthMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureOAuthEnabled
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (self::isOAuthPath($request)) {
            abort_unless(OAuthMode::enabled(), 404);
        }

        return $next($request);
    }

    private static function isOAuthPath(Request $request): bool
    {
        return $request->is(
            'login',
            'oauth/*',
            '.well-known/oauth-protected-resource',
            '.well-known/oauth-protected-resource/*',
            '.well-known/oauth-authorization-server',
            '.well-known/oauth-authorization-server/*',
        );
    }
}
