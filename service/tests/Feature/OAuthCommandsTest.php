<?php

namespace Tests\Feature;

use App\Models\PilotUser;
use App\Support\ControlDatabase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;

class OAuthCommandsTest extends OAuthTestCase
{
    public function test_control_migration_targets_only_isolated_sqlite_connection(): void
    {
        $this->enableOAuth();

        $this->assertTrue(Schema::connection('obi_control')->hasTable('obi_pilot_users'));
        $this->assertTrue(Schema::connection('obi_control')->hasTable('oauth_clients'));
        $this->assertTrue(Schema::connection('obi_control')->hasTable('oauth_access_tokens'));

        $this->app['env'] = 'production';
        $this->artisan('obi:control-migrate')->assertFailed();
    }

    public function test_control_migration_creates_missing_file_only_in_canonical_private_parent(): void
    {
        $this->enableOAuth();

        $dir = $this->makeTempDir('obi-new-control');
        $path = $dir.'/control.sqlite';
        config(['database.connections.obi_control.database' => $path]);

        $this->assertTrue(ControlDatabase::configured());
        $this->assertFalse(ControlDatabase::ready());
        $this->assertFileDoesNotExist($path);

        $this->artisan('obi:control-migrate')->assertSuccessful();

        $this->assertFileExists($path);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        $this->assertTrue(Schema::connection('obi_control')->hasTable('obi_pilot_users'));
    }

    public function test_control_migration_rejects_traversal_public_default_and_alias_paths(): void
    {
        $this->enableOAuth();

        $public = $this->makeTempDir('obi-public');
        $this->app->usePublicPath($public);
        $publicControl = $public.'/control.sqlite';
        touch($publicControl);

        $invalid = [];

        $invalid['direct public'] = $publicControl;

        $private = $this->makeTempDir('obi-private');
        $invalid['traversal public'] = $private.'/../'.basename($public).'/control.sqlite';

        symlink($public, $private.'/public-link');
        $invalid['symlink parent public'] = $private.'/public-link/control.sqlite';

        $defaultDb = $this->makeTempFile('obi-default-db', '');
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $defaultDb,
        ]);
        $invalid['same as default'] = $defaultDb;

        $aliasDir = $this->makeTempDir('obi-db-alias');
        symlink($defaultDb, $aliasDir.'/control-link.sqlite');
        $invalid['symlink to default'] = $aliasDir.'/control-link.sqlite';

        $invalid['missing parent'] = $private.'/missing/control.sqlite';

        foreach ($invalid as $case => $path) {
            config(['database.connections.obi_control.database' => $path]);
            $this->assertFalse(ControlDatabase::configured(), $case);
            $this->assertFalse(ControlDatabase::ready(), $case);
            $this->artisan('obi:control-migrate')->assertFailed();
        }
    }

    public function test_control_migration_propagates_failure_from_migrate_command(): void
    {
        $this->enableOAuth();

        $corrupt = $this->makeTempFile('obi-corrupt-control', 'not-a-sqlite-database');
        config(['database.connections.obi_control.database' => $corrupt]);

        $this->assertTrue(ControlDatabase::configured());
        $this->artisan('obi:control-migrate')->assertFailed();
    }

    public function test_pilot_user_command_uses_hidden_prompt_and_strong_hash_without_echo(): void
    {
        $this->enableOAuth();

        $password = 'hidden-interactive-pilot-password-0123456789';

        $this->artisan('obi:oauth-user', ['--email' => 'newpilot@example.test'])
            ->expectsQuestion('Password (min 16 characters)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $user = PilotUser::query()->where('email', 'newpilot@example.test')->first();
        $this->assertNotNull($user);
        $this->assertNotSame($password, $user->password);
        $this->assertStringStartsWith('$2y$', $user->password);
        $this->assertTrue(Hash::check($password, $user->password));

        // Duplicate fails before prompting; short password fails; no --password option exists.
        $this->artisan('obi:oauth-user', ['--email' => 'newpilot@example.test'])->assertFailed();

        $this->artisan('obi:oauth-user', ['--email' => 'short@example.test'])
            ->expectsQuestion('Password (min 16 characters)', 'too-short')
            ->expectsQuestion('Confirm password', 'too-short')
            ->assertFailed();
        $this->assertNull(PilotUser::query()->where('email', 'short@example.test')->first());

        $commands = $this->app[Kernel::class]->all();
        $this->assertArrayHasKey('obi:oauth-user', $commands);
        $this->assertFalse($commands['obi:oauth-user']->getDefinition()->hasOption('password'));
    }

    public function test_static_oauth_client_command_validates_exact_redirect_and_creates_public_pkce_client(): void
    {
        $this->enableOAuth();

        foreach ([
            'http://client.example.test/callback',
            'https://client.example.test/*',
            'https://client.example.test/callback#fragment',
            'not-a-url',
        ] as $invalid) {
            $this->artisan('obi:oauth-client', ['--redirect-uri' => $invalid])->assertFailed();
        }

        $this->assertSame(0, Passport::client()->newQuery()->where('revoked', false)->count());

        $this->artisan('obi:oauth-client')
            ->doesntExpectOutputToContain('secret')
            ->assertSuccessful();

        $client = Passport::client()->newQuery()->where('revoked', false)->firstOrFail();
        $this->assertSame([self::REDIRECT_URI], $client->redirect_uris);
        $this->assertFalse($client->confidential());
        $this->assertNull($client->secret);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);

        // Duplicate registration for same exact redirect is refused.
        $this->artisan('obi:oauth-client')->assertFailed();
    }
}
