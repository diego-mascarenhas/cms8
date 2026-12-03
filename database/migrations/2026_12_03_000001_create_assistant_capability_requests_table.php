<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_capability_requests', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('user_message');
            $table->string('message_hash', 64);
            $table->text('assistant_reply_excerpt')->nullable();
            $table->string('source', 32)->default('manual');
            $table->string('category', 32)->nullable();
            $table->string('status', 32)->default('new');
            $table->text('notes')->nullable();
            $table->string('external_url', 500)->nullable();
            $table->unsignedInteger('occurrence_count')->default(1);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['team_id', 'message_hash'], 'acr_team_msg_hash_unique');
            $table->index(['status', 'created_at'], 'acr_status_created_idx');
            $table->index('category', 'acr_category_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_capability_requests');
    }
};
