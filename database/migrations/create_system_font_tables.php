<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $created = $this->createdObjects();

        if (! Schema::hasTable('system_font_settings')) {
            $this->rememberCreatedObject('system_font_settings', $created);
            Schema::create('system_font_settings', function (Blueprint $table): void {
                $table->unsignedTinyInteger('id')->primary();
                $table->string('family_key', 80)->default('aradvf');
                $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('system_font_faces')) {
            $this->rememberCreatedObject('system_font_faces', $created);
            Schema::create('system_font_faces', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('family_key', 80);
                $table->string('family_label', 120);
                $table->unsignedSmallInteger('weight_from')->default(400);
                $table->unsignedSmallInteger('weight_to')->default(400);
                $table->string('font_style', 8)->default('normal');
                $table->string('file_name', 80)->unique();
                $table->string('font_format', 8);
                $table->unsignedInteger('file_size');
                $table->char('sha256', 64);
                $table->foreignUlid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['family_key', 'font_style', 'weight_from', 'weight_to'], 'system_font_face_variant_unique');
            });
        }

        $this->persistCreatedObjects($created);
    }

    public function down(): void
    {
        if (Schema::hasTable('lms_migration_modes')) {
            $baselineMode = DB::table('lms_migration_modes')
                ->where('migration_name', 'create_lms_schema')
                ->value('mode');

            if ($baselineMode === 'legacy_upgrade') {
                throw new RuntimeException(
                    'Font-table rollback is blocked for an adopted legacy database; restore the pre-upgrade backup instead.',
                );
            }
        }

        foreach (array_reverse($this->createdObjects()) as $table) {
            if ($table === 'system_font_faces') {
                Schema::dropIfExists($table);
            } elseif ($table === 'system_font_settings') {
                Schema::dropIfExists($table);
            }
        }

        if (Schema::hasTable('lms_migration_modes')) {
            DB::table('lms_migration_modes')->where('migration_name', 'create_system_font_tables')->delete();
        }
    }

    /** @return list<string> */
    private function createdObjects(): array
    {
        if (! Schema::hasTable('lms_migration_modes')) {
            return [];
        }

        $encoded = DB::table('lms_migration_modes')
            ->where('migration_name', 'create_system_font_tables')
            ->value('created_objects');

        if (! is_string($encoded) || $encoded === '') {
            return [];
        }

        $decoded = json_decode($encoded, true);

        return is_array($decoded) ? array_values(array_intersect($decoded, ['system_font_settings', 'system_font_faces'])) : [];
    }

    /** @param list<string> $created */
    private function rememberCreatedObject(string $table, array &$created): void
    {
        if (! in_array($table, $created, true)) {
            $created[] = $table;
            $this->persistCreatedObjects($created);
        }
    }

    /** @param list<string> $created */
    private function persistCreatedObjects(array $created): void
    {
        DB::table('lms_migration_modes')->updateOrInsert(
            ['migration_name' => 'create_system_font_tables'],
            [
                'mode' => 'owned_objects',
                'created_objects' => json_encode($created, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }
};
