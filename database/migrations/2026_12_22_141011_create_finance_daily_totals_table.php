<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_daily_totals', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->date('booked_on');
            $table->string('reporting_currency', 3);
            $table->decimal('income', 15, 2)->default(0);
            $table->decimal('expense', 15, 2)->default(0);
            $table->timestamp('computed_at')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'booked_on', 'reporting_currency'], 'fdt_team_day_curr_uq');
            $table->index(['team_id', 'reporting_currency', 'booked_on'], 'fdt_team_curr_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_daily_totals');
    }
};
