<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_challenges', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('phone', 20)->index();
            $t->string('purpose');
            $t->char('code_hash', 64);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('verified_at')->nullable();
            $t->string('provider')->nullable();
            $t->timestamps();
            $t->index(['phone', 'purpose', 'expires_at']);
        });
        Schema::create('bot_link_tokens', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $t->string('platform');
            $t->char('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'platform', 'expires_at']);
        });
        Schema::create('password_reset_audits', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignUlid('target_user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor_type');
            $t->string('reason')->nullable();
            $t->timestamp('occurred_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_audits');
        Schema::dropIfExists('bot_link_tokens');
        Schema::dropIfExists('otp_challenges');
    }
};
