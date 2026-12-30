<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class NormalizeOAuthMetadata
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET')
            || ! $request->is('.well-known/oauth-authorization-server', '.well-known/oauth-authorization-server/*')
            || $response->getStatusCode() !== 200) {
            return $response;
        }

        $payload = json_decode((string) $response->getContent(), true);

        if (! is_array($payload) || ! array_key_exists('token_endpoint_auth_methods_supported', $payload)) {
            return $response;
        }

        // Only the static public PKCE client is supported (no confidential
        // client_secret_* methods). Do not advertise unimplemented options.
        $payload['token_endpoint_auth_methods_supported'] = ['none'];
        $response->setContent(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $response->headers->set('Content-Type', 'application/json');

        return $response;
    }
}
