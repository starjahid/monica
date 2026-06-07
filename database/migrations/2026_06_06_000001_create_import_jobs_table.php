<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('import_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('account_id')->index(); // Monica uses UUIDs for accounts
            $table->uuid('user_id')->index();    // Monica uses UUIDs for users
            $table->string('filename');
            $table->string('file_path');
            $table->string('file_hash');
            $table->integer('total_rows')->default(0);
            $table->integer('processed_rows')->default(0);
            $table->integer('failed_rows')->default(0);
            $table->enum('status', ['pending', 'processing', 'completed', 'failed', 'cancelled'])->default('pending');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // ADR 2: Composite index for optimized idempotency checks
            $table->index(['account_id', 'file_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_jobs');
    }
};