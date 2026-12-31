<?php

namespace App\Providers;

use App\Pilot\MemoryReader;
use App\Pilot\PilotMode;
use App\Query\MariaReader;
use App\Query\ReadAdapter;
use App\Support\OAuthMode;
use DateInterval;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // OAuth routes are declared explicitly so only the pilot endpoints
        // exist (no device, JSON API or refresh-cookie routes).
        $this->app->bind(ReadAdapter::class, fn ($app) => $app->make(
            PilotMode::memory() ? MemoryReader::class : MariaReader::class
        ));
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::loadKeysFrom(OAuthMode::keysPath());
        Passport::authorizationView(
            fn (array $parameters) => view('oauth.authorize', $parameters),
        );
        Passport::tokensCan([
            OAuthMode::SCOPE => 'Use the OBI Intelligence MCP synthetic pilot',
        ]);

        $accessMinutes = max(1, (int) config('obi.oauth.access_token_ttl_minutes', 15));
        $refreshDays = max(1, (int) config('obi.oauth.refresh_token_ttl_days', 30));

        Passport::tokensExpireIn(new DateInterval('PT'.$accessMinutes.'M'));
        Passport::refreshTokensExpireIn(new DateInterval('P'.$refreshDays.'D'));

        config(['mcp.authorization_server' => OAuthMode::issuer()]);

        AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(
            static function (Request $request): ?string {
                if (! OAuthMode::enabled()) {
                    return null;
                }

                return OAuthMode::protectedResourceMetadataUrl($request->path());
            },
        );
    }
}
