<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('review_items', function (Blueprint $table): void
        {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('responsible_id')->constrained('users')->cascadeOnDelete();
            $table->morphs('reviewable', 'review_source_idx');
            $table->text('note')->nullable();
            $table->string('priority', 12)->default('normal');
            $table->string('status', 16)->default('pending');
            $table->boolean('shared')->default(false);
            $table->timestamp('remind_at')->nullable();
            $table->timestamp('alert_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['team_id', 'responsible_id', 'status'], 'review_inbox_idx');
            $table->index(['team_id', 'creator_id', 'status'], 'review_author_idx');
            $table->index(['team_id', 'shared', 'status'], 'review_board_idx');
        });

        Schema::create('review_comments', function (Blueprint $table): void
        {
            $table->id();
            $table->foreignId('review_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['review_item_id', 'id'], 'review_thread_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('review_comments');
        Schema::dropIfExists('review_items');
    }
};
