<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class DemoWorkspaceManager
{
    public function __construct(
        private readonly DemoEnvironmentGuard $guard,
        private readonly DemoSeeder $seeder,
        private readonly IdentityHasher $hasher,
        private readonly DemoSettingsService $settings,
        private readonly AuditLogger $audit,
    ) {}

    public function import(): Organization
    {
        $this->guard->assertDemoDatabase();
        if (Organization::query()->where('slug', config('demo.organization_slug'))->exists()) {
            throw new RuntimeException('فضای دمو از قبل وجود دارد؛ ابتدا آن را حذف یا بازنشانی کنید.');
        }

        $this->seeder->run($this->guard);
        $organization = Organization::query()->where('slug', config('demo.organization_slug'))->firstOrFail();
        $this->settings->setDemoEnabled(true);
        $this->audit->record('platform.demo_workspace_imported', null, null, ['organization_id' => $organization->id]);

        return $organization;
    }

    public function remove(): bool
    {
        if (! config('demo.reset_enabled')) {
            throw new RuntimeException('DEMO_RESET_ENABLED=true برای حذف یا بازسازی namespace دمو الزامی است.');
        }
        $this->guard->assertDemoDatabase();
        $organization = Organization::withTrashed()->where('slug', config('demo.organization_slug'))->first();
        if (! $organization) {
            $this->settings->setDemoEnabled(false);

            return false;
        }
        $this->assertDemoMarker($organization);
        $demoUserIds = $this->verifiedDemoUserIds($organization);

        DB::transaction(function () use ($organization, $demoUserIds): void {
            $this->queueDemoFilesForPruning($organization->id);
            $this->purgeTenantScopedRows($organization->id);
            DB::table('custom_text_overrides')->where('scope_key', $organization->id)->delete();
            // Force-delete only this positively marked synthetic tenant after its namespace-scoped rows are gone.
            $organization->forceDelete();
            if ($demoUserIds !== []) {
                $blockers = $this->restrictedUserReferences($demoUserIds);
                if ($blockers !== []) {
                    throw new RuntimeException('Demo rows remain in restrictive references after the tenant cascade: '.implode(', ', $blockers));
                }
                DB::table('users')->whereIn('id', $demoUserIds)->delete();
            }
        }, 3);
        $filePruneResult = app(PrivateFilePruneQueue::class)->process();
        $this->settings->setDemoEnabled(false);
        $this->audit->record('platform.demo_workspace_removed', null, null, [
            'organization_id' => $organization->id,
            'private_files_deleted' => $filePruneResult[0],
            'private_files_failed' => $filePruneResult[1],
        ]);

        return true;
    }

    public function reset(): Organization
    {
        $this->remove();

        return $this->import();
    }

    public function status(): array
    {
        $organization = Organization::query()->where('slug', config('demo.organization_slug'))->first();
        $valid = $organization && $this->hasDemoMarker($organization);

        return [
            'imported' => (bool) $valid,
            'organization' => $valid ? ['id' => $organization->id, 'name' => $organization->name] : null,
        ];
    }

    private function assertDemoMarker(Organization $organization): void
    {
        if (! $this->hasDemoMarker($organization)) {
            throw new RuntimeException('سازمان هدف نشانگر معتبر دمو ندارد؛ عملیات حذف متوقف شد.');
        }
    }

    private function hasDemoMarker(Organization $organization): bool
    {
        $settings = is_array($organization->settings) ? $organization->settings : [];

        return ($settings['demo'] ?? false) === true && ($settings['demo_fixture_version'] ?? null) === 1;
    }

    private function queueDemoFilesForPruning(string $organizationId): void
    {
        $fileTables = [
            'attachments' => 'disk_path',
            'family_documents' => 'disk_path',
            'exam_question_assets' => 'storage_path',
        ];
        $tenantPaths = [];
        $otherTenantPaths = [];
        foreach ($fileTables as $table => $pathColumn) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'organization_id') || ! Schema::hasColumn($table, $pathColumn)) {
                continue;
            }
            $tenantPaths = array_merge($tenantPaths, DB::table($table)->where('organization_id', $organizationId)->pluck($pathColumn)->map(fn ($path) => (string) $path)->all());
            $otherTenantPaths = array_merge($otherTenantPaths, DB::table($table)->where('organization_id', '!=', $organizationId)->pluck($pathColumn)->map(fn ($path) => (string) $path)->all());
        }
        if ($tenantPaths !== [] && ! Schema::hasTable('attachment_prune_queue')) {
            throw new RuntimeException('صف حذف امن فایل‌های خصوصی موجود نیست؛ حذف فضای دمو متوقف شد.');
        }
        $otherTenantPaths = array_fill_keys($otherTenantPaths, true);
        foreach (array_unique($tenantPaths) as $path) {
            if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, chr(92)) || str_contains($path, chr(0))) {
                logger()->warning('Skipped unsafe demo file path while removing demo tenant.');

                continue;
            }
            if (isset($otherTenantPaths[$path])) {
                logger()->warning('Skipped demo file path still referenced by another tenant.');

                continue;
            }
            if (! DB::table('attachment_prune_queue')->where('disk_path', $path)->exists()) {
                DB::table('attachment_prune_queue')->insert([
                    'id' => (string) Str::ulid(), 'attachment_id' => (string) Str::ulid(), 'disk_path' => $path,
                    'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    private function purgeTenantScopedRows(string $organizationId): void
    {
        $tables = array_values(array_filter(
            Schema::getTableListing(),
            fn (string $table): bool => $table !== 'organizations' && Schema::hasColumn($table, 'organization_id'),
        ));
        $tableByName = [];
        foreach ($tables as $table) {
            $tableByName[substr($table, strrpos('.'.$table, '.') + 1)] = $table;
        }
        $indegree = array_fill_keys($tables, 0);
        $children = array_fill_keys($tables, []);
        foreach ($tables as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                $foreignTable = $foreignKey['foreign_table'] ?? null;
                if (! is_string($foreignTable)) {
                    continue;
                }
                $parentName = substr($foreignTable, strrpos('.'.$foreignTable, '.') + 1);
                $parent = $tableByName[$parentName] ?? null;
                if ($parent !== null && ! in_array($parent, $children[$table], true)) {
                    // A row in $table depends on $parent, so the child gets deleted first.
                    $children[$table][] = $parent;
                    $indegree[$parent]++;
                }
            }
        }
        $ready = [];
        foreach ($indegree as $table => $degree) {
            if ($degree === 0) {
                $ready[] = $table;
            }
        }
        $order = [];
        while ($ready !== []) {
            $table = array_shift($ready);
            $order[] = $table;
            foreach ($children[$table] as $parent) {
                $indegree[$parent]--;
                if ($indegree[$parent] === 0) {
                    $ready[] = $parent;
                }
            }
        }
        foreach ($tables as $table) {
            if (! in_array($table, $order, true)) {
                $order[] = $table;
            }
        }
        foreach ($order as $table) {
            DB::table($table)->where('organization_id', $organizationId)->delete();
        }
    }

    /** @param list<string> $userIds @return list<string> */
    private function restrictedUserReferences(array $userIds): array
    {
        $blocked = [];
        foreach (Schema::getTableListing() as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if (($foreignKey['foreign_table'] ?? null) !== 'users' || count($foreignKey['columns'] ?? []) !== 1) {
                    continue;
                }
                $column = $foreignKey['columns'][0];
                if (DB::table($table)->whereIn($column, $userIds)->exists()) {
                    $blocked[] = $table.'.'.$column;
                }
            }
        }

        return array_values(array_unique($blocked));
    }

    /** @return list<string> */
    private function verifiedDemoUserIds(Organization $organization): array
    {
        $ids = [];
        $settings = is_array($organization->settings) ? $organization->settings : [];
        $markedIds = collect($settings['demo_user_ids'] ?? [])->map(fn ($id) => (string) $id)->all();
        foreach (config('demo.accounts', []) as $account) {
            $role = (string) $account['role'];
            $hash = $this->hasher->hash((string) $account['id']);
            $user = User::query()->where('national_id_hash', $hash)->first();
            if (! $user) {
                continue;
            }
            if ($user->email !== $role.'@demo.schoolyar.invalid' || ($markedIds !== [] && ! in_array((string) $user->id, $markedIds, true))) {
                throw new RuntimeException('حسابی با شناسهٔ دمو تغییر کرده یا قابل‌تأیید نیست؛ برای محافظت از حساب‌های واقعی، حذف متوقف شد.');
            }
            $otherMembership = $user->memberships()->where('organization_id', '!=', $organization->id)->exists();
            if ($otherMembership) {
                throw new RuntimeException('یکی از حساب‌های دمو به سازمان دیگری متصل شده است؛ حذف خودکار حساب متوقف شد.');
            }
            $ids[] = $user->id;
        }

        return $ids;
    }
}
