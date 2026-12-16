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
        Schema::create('game_experiences', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('action', 32);
            $table->string('subject', 150);
            $table->unsignedSmallInteger('xp');
            $table->timestamps();
            $table->unique(['team_id', 'action', 'subject'], 'gx_event');
            $table->index(['team_id', 'user_id', 'created_at'], 'gx_history');
            $table->index(['team_id', 'created_at'], 'gx_period');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('game_experiences');
    }
};
