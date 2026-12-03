<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_tool_invocations', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tool_name', 120);
            $table->boolean('success')->default(true);
            $table->string('error_snippet', 500)->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['team_id', 'created_at'], 'ati_team_created_idx');
            $table->index(['tool_name', 'created_at'], 'ati_tool_created_idx');
            $table->index(['success', 'created_at'], 'ati_success_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_tool_invocations');
    }
};
