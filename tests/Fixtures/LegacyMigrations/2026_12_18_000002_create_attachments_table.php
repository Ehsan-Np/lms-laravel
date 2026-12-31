<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUlid('uploader_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('conversation_id')->nullable()->constrained()->nullOnDelete();
            $t->string('disk_path')->unique();
            $t->string('original_name');
            $t->string('mime_type', 150);
            $t->unsignedBigInteger('size_bytes');
            $t->timestamps();
            $t->index(['organization_id', 'uploader_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
