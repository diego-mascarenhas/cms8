<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('meeting_votes'))
        {
            return;
        }

        Schema::create('meeting_votes', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('meeting_report_id');
            $table->foreignId('team_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('target', 64);
            $table->text('topic');
            $table->text('point')->nullable();
            $table->enum('vote', ['yes', 'no', 'abstain']);
            $table->timestamps();

            $table->foreign(['meeting_report_id', 'team_id'], 'mv_report_team_fk')
                ->references(['id', 'team_id'])->on('meeting_reports')->cascadeOnDelete();
            $table->unique(['meeting_report_id', 'user_id', 'target'], 'mv_one_vote');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_votes');
    }
};
