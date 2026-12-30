<?php

namespace App\Console\Commands;

use App\Models\PilotUser;
use App\Support\OAuthMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class CreatePilotUserCommand extends Command
{
    protected $signature = 'obi:oauth-user
        {--email= : Synthetic pilot identity email}
        {--name= : Optional display label}';

    protected $description = 'Create the isolated synthetic pilot user with a hidden password prompt and strong hash';

    public function handle(): int
    {
        if (! OAuthMode::enabled()) {
            $this->components->error('OAuth pilot is not enabled/ready in staging.');

            return self::FAILURE;
        }

        $email = $this->option('email');
        if (! is_string($email) || trim($email) === '') {
            $email = $this->ask('Synthetic pilot email');
        }

        $email = Str::lower(trim((string) $email));
        $validator = Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']]);

        if ($validator->fails()) {
            $this->components->error('A valid email is required.');

            return self::FAILURE;
        }

        if (PilotUser::query()->where('email', $email)->exists()) {
            $this->components->error('A pilot user with that email already exists.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min 16 characters)');
        $confirmation = (string) $this->secret('Confirm password');

        if (strlen($password) < 16) {
            $this->components->error('Password must contain at least 16 characters.');

            return self::FAILURE;
        }

        if (! hash_equals($password, $confirmation)) {
            $this->components->error('Password confirmation does not match.');

            return self::FAILURE;
        }

        $name = $this->option('name');
        if (! is_string($name) || trim($name) === '') {
            $name = 'Synthetic Pilot';
        }

        $user = PilotUser::query()->create([
            'email' => $email,
            'name' => trim($name),
            'password' => Hash::make($password),
            'is_active' => true,
        ]);

        $this->components->info('Synthetic pilot user created.');
        $this->line('User ID: '.$user->getKey());
        $this->line('Email: '.$email);
        $this->line('Password: not displayed');

        return self::SUCCESS;
    }
}
