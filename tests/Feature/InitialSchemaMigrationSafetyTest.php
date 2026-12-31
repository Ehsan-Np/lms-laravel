<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InitialSchemaMigrationSafetyTest extends TestCase
{
    public function test_consolidated_baseline_refuses_a_nonempty_database_before_creating_any_lms_tables(): void
    {
        $originalDefault = config('database.default');
        config(['database.connections.migration_guard_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        config(['database.default' => 'migration_guard_test']);
        DB::purge('migration_guard_test');

        try {
            Schema::create('migrations', function (Blueprint $table): void {
                $table->id();
                $table->string('migration');
                $table->integer('batch');
            });
            Schema::create('legacy_table', function (Blueprint $table): void {
                $table->id();
            });

            $migration = require database_path('migrations/create_lms_schema.php');

            try {
                $migration->up();
                $this->fail('A populated database must not run the consolidated baseline.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('only initialize an empty database or upgrade a recognized Schoolyar legacy schema', $exception->getMessage());
            }

            $this->assertTrue(Schema::hasTable('legacy_table'));
            $this->assertFalse(Schema::hasTable('organizations'));
        } finally {
            DB::purge('migration_guard_test');
            config(['database.default' => $originalDefault]);
        }
    }
}
