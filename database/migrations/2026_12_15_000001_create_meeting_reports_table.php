<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_reports', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('calendar_event_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->enum('kind', ['simulation', 'live']);
            $table->enum('recording_mode', ['audio', 'video'])->nullable();
            $table->json('journal');
            $table->json('discussion')->nullable();
            $table->string('audio_path')->nullable();
            $table->string('video_path')->nullable();
            $table->string('public_token', 64)->nullable()->unique('mr_token_unique');
            $table->string('password_hash')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('share_media')->default(false);
            $table->boolean('allow_comments')->default(false);
            $table->boolean('allow_votes')->default(false);
            $table->timestamps();

            $table->unique(['id', 'team_id'], 'mr_id_team_unique');
            $table->index('calendar_event_id', 'mr_calendar_event');
            $table->index(['team_id', 'created_at', 'id'], 'mr_team_latest');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_reports');
    }
};
