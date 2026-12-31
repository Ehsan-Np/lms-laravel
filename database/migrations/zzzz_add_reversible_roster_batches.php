<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roster_change_batches')) {
            Schema::create('roster_change_batches', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
                $table->foreignUlid('classroom_id')->constrained('classrooms')->restrictOnDelete();
                $table->foreignUlid('actor_id')->constrained('users')->restrictOnDelete();
                $table->string('academic_year', 20);
                $table->date('effective_on');
                $table->string('source', 20)->default('manual');
                $table->string('status', 20)->default('applied');
                $table->unsignedInteger('change_count')->default(0);
                $table->foreignUlid('rolled_back_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('applied_at')->nullable();
                $table->timestamp('rolled_back_at')->nullable();
                $table->timestamps();
                $table->index(['organization_id', 'classroom_id', 'created_at'], 'roster_batch_org_class_created_idx');
                $table->index(['organization_id', 'status', 'created_at'], 'roster_batch_org_status_created_idx');
            });
        }

        if (! Schema::hasTable('roster_change_items')) {
            Schema::create('roster_change_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('batch_id')->constrained('roster_change_batches')->cascadeOnDelete();
                $table->foreignUlid('organization_id')->constrained()->restrictOnDelete();
                $table->foreignUlid('student_id')->constrained('students')->restrictOnDelete();
                $table->string('operation', 20);
                $table->json('before_enrollments');
                $table->string('before_grade', 40)->nullable();
                $table->string('after_grade', 40)->nullable();
                $table->foreignUlid('applied_enrollment_id')->nullable()->constrained('student_enrollments')->nullOnDelete();
                $table->timestamps();
                $table->unique(['batch_id', 'student_id'], 'roster_batch_student_unique');
                $table->index(['organization_id', 'student_id', 'created_at'], 'roster_item_org_student_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('roster_change_items');
        Schema::dropIfExists('roster_change_batches');
    }
};
