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
        Schema::create('team_whatsapp_shares', function (Blueprint $table): void
        {
            $table->foreignId('source_team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('target_team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('shared_by')->constrained('users')->cascadeOnDelete();
            $table->string('line_number', 32);
            $table->timestamps();
            $table->primary(['source_team_id', 'target_team_id'], 'wa_share_pk');
            $table->index('target_team_id', 'wa_share_target');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_whatsapp_shares');
    }
};
