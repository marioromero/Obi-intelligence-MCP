<?php

namespace App\Http\Middleware;

use App\Models\PilotUser;
use App\Support\OAuthMode;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateMcp
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! OAuthMode::requested()) {
            // Preserve the previous synthetic staging Bearer mode only when
            // OAuth is explicitly off. If OAuth is requested but not ready,
            // there is no downgrade to the legacy bearer or anonymous access.
            return app(AuthenticateStaging::class)->handle($request, $next);
        }

        $user = $this->verifyOAuth($request);
        if ($user instanceof Response) {
            return $user;
        }
        $request->setUserResolver(static fn () => $user);

        return $next($request);
    }

    public function verifyOAuth(Request $request): PilotUser|Response
    {
        if (! OAuthMode::enabled()) {
            return $this->unauthorized();
        }

        try {
            $resourceServer = app(ResourceServer::class);
            $psrRequest = (new PsrHttpFactory)->createRequest($request);
            $psrRequest = $resourceServer->validateAuthenticatedRequest($psrRequest);
        } catch (OAuthServerException) {
            return $this->unauthorized();
        }

        $clientId = $psrRequest->getAttribute('oauth_client_id');
        $client = is_string($clientId) || is_int($clientId)
            ? Passport::client()->newQuery()->where('revoked', false)->find($clientId)
            : null;
        $grantTypes = is_array($client?->grant_types) ? $client->grant_types : [];

        if ($client === null
            || $client->confidential()
            || $client->secret !== null
            || ! $client->hasGrantType('authorization_code')
            || array_diff($grantTypes, ['authorization_code', 'refresh_token']) !== []
            || ($client->provider !== null && $client->provider !== 'users')) {
            return $this->unauthorized();
        }

        $userId = $psrRequest->getAttribute('oauth_user_id');
        $user = is_string($userId) || is_int($userId)
            ? PilotUser::query()->find($userId)
            : null;

        if (! $user instanceof PilotUser || ! $user->is_active) {
            return $this->unauthorized();
        }

        $scopes = $psrRequest->getAttribute('oauth_scopes');
        $scopes = is_array($scopes) ? $scopes : [];

        if (! in_array(OAuthMode::SCOPE, $scopes, true)) {
            return $this->forbidden();
        }

        $user->withAccessToken(AccessToken::fromPsrRequest($psrRequest));

        return $user;
    }

    private function unauthorized(): Response
    {
        $metadata = OAuthMode::protectedResourceMetadataUrl('mcp');

        return response()->json([
            'error' => [
                'code' => 'AUTH_REQUIRED',
                'message' => 'Authentication required',
            ],
        ], 401)->header(
            'WWW-Authenticate',
            'Bearer realm="mcp", resource_metadata="'.$metadata.'"',
        );
    }

    private function forbidden(): Response
    {
        return response()->json([
            'error' => [
                'code' => 'FORBIDDEN',
                'message' => 'Token lacks the required mcp:use scope',
            ],
        ], 403);
    }
}
