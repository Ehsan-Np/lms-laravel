<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NutritionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_nutrition_schema_is_in_the_install_baseline_with_required_columns_and_indexes(): void
    {
        $this->assertTrue(Schema::hasTable('nutrition_menus'));
        $this->assertTrue(Schema::hasTable('nutrition_orders'));
        $this->assertTrue(Schema::hasColumns('nutrition_menus', [
            'id', 'organization_id', 'title', 'description', 'service_at', 'order_closes_at', 'capacity', 'status', 'created_by',
        ]));
        $this->assertTrue(Schema::hasColumns('nutrition_orders', [
            'id', 'organization_id', 'menu_id', 'student_id', 'placed_by', 'status', 'updated_by', 'created_at', 'updated_at',
        ]));
        $menuIndexes = collect(Schema::getIndexes('nutrition_menus'))->pluck('name')->all();
        $orderIndexes = collect(Schema::getIndexes('nutrition_orders'))->pluck('name')->all();
        $this->assertContains('nutrition_menu_schedule_idx', $menuIndexes);
        $this->assertContains('nutrition_menu_student_unique', $orderIndexes);
        $this->assertContains('nutrition_order_queue_idx', $orderIndexes);
        $this->assertStringContainsString('Consolidated from 2026_12_18_000015_create_nutrition_menus_and_orders', file_get_contents(database_path('migrations/create_lms_schema.php')));
    }
}
