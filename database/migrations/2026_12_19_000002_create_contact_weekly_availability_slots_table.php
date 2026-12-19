<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_weekly_availability_slots', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->foreignId('contact_weekly_availability_id')
                ->constrained('contact_weekly_availability')
                ->cascadeOnDelete();
            $table->string('weekday', 16);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedTinyInteger('position')->default(0);
            $table->timestamps();
            $table->index(['contact_weekly_availability_id', 'weekday'], 'cwas_weekly_weekday_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_weekly_availability_slots');
    }
};
