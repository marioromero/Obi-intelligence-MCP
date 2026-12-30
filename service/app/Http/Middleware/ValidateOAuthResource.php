<?php

namespace App\Http\Middleware;

use App\Support\OAuthMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ValidateOAuthResource
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->exists('resource')) {
            $resource = $request->input('resource');

            if (! is_string($resource) || ! OAuthMode::allowsResource($resource)) {
                return response()->json([
                    'error' => 'invalid_target',
                    'error_description' => 'The requested resource is not this OBI MCP resource.',
                ], 400);
            }
        }

        return $next($request);
    }
}
