<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\IdentityHasher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CreatePlatformAdmin extends Command
{
    protected $signature = 'lms:platform-admin:create {name} {national_id} {email} {phone}';

    protected $description = 'Create the first platform administrator account.';

    public function handle(IdentityHasher $hasher): int
    {
        $idHash = $hasher->hash((string) $this->argument('national_id'));
        if (User::where('national_id_hash', $idHash)->orWhere('email', $this->argument('email'))->exists()) {
            $this->error('An account with this identity or email already exists.');

            return self::FAILURE;
        }
        $password = $this->secret('Set a strong initial password (12+ characters)');
        if (! $password || strlen($password) < 12 || $password !== $this->secret('Confirm password')) {
            $this->error('Password confirmation failed or is too short.');

            return self::FAILURE;
        }
        $user = User::create(['id' => (string) Str::ulid(), 'name' => $this->argument('name'), 'national_id' => $hasher->normalize((string) $this->argument('national_id')), 'national_id_hash' => $idHash, 'email' => $this->argument('email'), 'phone' => $this->argument('phone'), 'phone_verified_at' => now(), 'password' => Hash::make($password), 'status' => 'active', 'is_platform_admin' => true]);
        $this->info('Platform administrator created: '.$user->email);

        return self::SUCCESS;
    }
}
