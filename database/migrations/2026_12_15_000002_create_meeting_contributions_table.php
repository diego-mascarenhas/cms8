<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_contributions', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('meeting_report_id');
            $table->foreignId('team_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('channel', ['public_chat', 'chat', 'email', 'whatsapp', 'phone', 'other']);
            $table->string('author');
            $table->text('topic')->nullable();
            $table->text('point')->nullable();
            $table->text('text');
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->foreign(['meeting_report_id', 'team_id'], 'mc_report_team_fk')
                ->references(['id', 'team_id'])->on('meeting_reports')->cascadeOnDelete();
            $table->index(['meeting_report_id', 'occurred_at', 'id'], 'mc_report_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_contributions');
    }
};
