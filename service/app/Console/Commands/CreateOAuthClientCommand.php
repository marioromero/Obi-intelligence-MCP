<?php

namespace App\Console\Commands;

use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

final class CreateOAuthClientCommand extends Command
{
    protected $signature = 'obi:oauth-client
        {--redirect-uri= : Exact HTTPS redirect URI shown by the client UI (defaults to OBI_OAUTH_REDIRECT_URI)}
        {--name= : Public client name}';

    protected $description = 'Register the single static public OAuth client for the synthetic pilot (PKCE, no secret)';

    public function handle(ClientRepository $clients): int
    {
        if (! OAuthMode::enabled()) {
            $this->components->error('OAuth pilot is not enabled/ready in staging.');

            return self::FAILURE;
        }

        $redirect = $this->option('redirect-uri');
        if (! is_string($redirect) || trim($redirect) === '') {
            $redirect = config('obi.oauth.redirect_uri');
        }

        if (! is_string($redirect) || ! $this->isValidRedirectUri($redirect)) {
            $this->components->error('An exact HTTPS redirect URI without wildcards or credentials is required.');

            return self::FAILURE;
        }

        $redirect = trim($redirect);
        $name = $this->option('name');
        if (! is_string($name) || trim($name) === '') {
            $name = (string) config('obi.oauth.client_name', config('app.name'));
        }

        $existing = Passport::client()->newQuery()
            ->where('revoked', false)
            ->get()
            ->first(fn ($client): bool => $client->redirect_uris === [$redirect]);

        if ($existing !== null) {
            $this->components->error('An active OAuth client already exists for that redirect URI: '.$existing->getKey());

            return self::FAILURE;
        }

        $client = $clients->createAuthorizationCodeGrantClient(
            name: trim($name),
            redirectUris: [$redirect],
            confidential: false,
            enableDeviceFlow: false,
        );

        $this->components->info('Static public PKCE OAuth client registered.');
        $this->line('Client ID: '.$client->getKey());
        $this->line('Redirect URI: '.$redirect);
        $this->line('Scopes: '.OAuthMode::SCOPE);

        return self::SUCCESS;
    }

    private function isValidRedirectUri(string $uri): bool
    {
        $uri = trim($uri);

        if ($uri === '' || preg_match('/[\s\x00-\x1f\x7f*]/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);

        if (! is_array($parts)) {
            return false;
        }

        if (($parts['scheme'] ?? null) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])) {
            return false;
        }

        $validator = Validator::make(['uri' => $uri], ['uri' => ['url:https']]);

        return ! $validator->fails();
    }
}
