<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('custom_text_overrides')) {
            Schema::create('custom_text_overrides', function (Blueprint $table): void {
                $table->id();
                $table->string('scope_key', 32);
                $table->string('locale', 12)->default('fa');
                $table->char('source_hash', 64);
                $table->text('source_text');
                $table->text('replacement_text');
                $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['scope_key', 'locale', 'source_hash'], 'custom_text_scope_source_unique');
                $table->index(['scope_key', 'locale']);
            });
        }

        if (! Schema::hasTable('platform_customization_settings')) {
            Schema::create('platform_customization_settings', function (Blueprint $table): void {
                $table->string('setting_key', 80)->primary();
                $table->json('setting_value');
                $table->foreignUlid('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_customization_settings');
        Schema::dropIfExists('custom_text_overrides');
    }
};
