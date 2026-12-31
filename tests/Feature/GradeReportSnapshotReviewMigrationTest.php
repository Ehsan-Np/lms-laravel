<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GradeReportSnapshotReviewMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_schema_is_in_the_install_baseline_with_required_columns_and_indexes(): void
    {
        $this->assertTrue(Schema::hasTable('grade_report_snapshot_reviews'));
        $this->assertTrue(Schema::hasColumns('grade_report_snapshot_reviews', [
            'id', 'organization_id', 'snapshot_id', 'reviewer_id', 'decision', 'reason', 'reviewed_at', 'created_at', 'updated_at',
        ]));
        $indexes = collect(Schema::getIndexes('grade_report_snapshot_reviews'))->pluck('name')->all();
        $this->assertContains('grade_report_snapshot_review_once', $indexes);
        $this->assertContains('grade_report_snapshot_review_queue', $indexes);
        $this->assertStringContainsString('Consolidated from 2026_12_18_000013_create_grade_report_snapshot_reviews_table', file_get_contents(database_path('migrations/create_lms_schema.php')));
    }
}
