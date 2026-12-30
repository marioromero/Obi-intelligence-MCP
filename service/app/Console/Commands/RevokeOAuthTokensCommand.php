<?php

namespace App\Console\Commands;

use App\Models\PilotUser;
use App\Support\ControlDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

final class RevokeOAuthTokensCommand extends Command
{
    protected $signature = 'obi:oauth-revoke {--email= : Synthetic pilot email whose access/refresh tokens should be revoked}';

    protected $description = 'Revoke all OAuth access tokens, refresh tokens and authorization codes for a synthetic pilot user';

    public function handle(): int
    {
        if (! app()->environment(['staging', 'testing']) || ! ControlDatabase::ready()) {
            $this->components->error('Control database is not ready in staging/testing.');

            return self::FAILURE;
        }

        $email = $this->option('email');
        if (! is_string($email) || trim($email) === '') {
            $this->components->error('--email is required.');

            return self::FAILURE;
        }

        $user = PilotUser::query()->where('email', Str::lower(trim($email)))->first();

        if ($user === null) {
            $this->components->error('Pilot user not found.');

            return self::FAILURE;
        }

        $tokens = Passport::token()->newQuery()->where('user_id', $user->getKey())->get();
        $tokenCount = 0;

        foreach ($tokens as $token) {
            $token->refreshToken?->revoke();
            if (! $token->revoked) {
                $token->revoke();
                $tokenCount++;
            }
        }

        $codeCount = Passport::authCode()->newQuery()
            ->where('user_id', $user->getKey())
            ->where('revoked', false)
            ->update(['revoked' => true]);

        $this->components->info('Pilot OAuth credentials revoked.');
        $this->line('Access tokens revoked: '.$tokenCount);
        $this->line('Authorization codes revoked: '.$codeCount);

        return self::SUCCESS;
    }
}
