<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateOrganization extends Command
{
    protected $signature = 'lms:organization:create {name} {slug} {admin_email}';

    protected $description = 'Create a school organization and assign its initial administrator.';

    public function handle(): int
    {
        $email = strtolower((string) $this->argument('admin_email'));
        $user = User::where('email', $email)->where('status', 'active')->first();
        if (! $user) {
            $this->error('An active user with that email must exist first.');

            return self::FAILURE;
        }
        $slug = strtolower((string) $this->argument('slug'));
        if (! preg_match('/^[a-z0-9][a-z0-9-]{1,118}[a-z0-9]$/', $slug)) {
            $this->error('Slug must use lowercase Latin letters, digits and dashes.');

            return self::FAILURE;
        }
        if (Organization::where('slug', $slug)->exists()) {
            $this->error('Organization slug already exists.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($slug, $user) {
            $org = Organization::create(['id' => (string) Str::ulid(), 'name' => (string) $this->argument('name'), 'slug' => $slug, 'type' => 'school', 'status' => 'active']);
            OrganizationMembership::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'user_id' => $user->id, 'role_key' => 'organization_admin', 'status' => 'active', 'permissions' => []]);
        });
        $this->info('Organization created. Send this id as X-Organization-ID: '.Organization::where('slug', $slug)->value('id'));

        return self::SUCCESS;
    }
}
