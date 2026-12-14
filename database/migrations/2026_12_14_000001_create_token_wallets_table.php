<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('token_wallets', function (Blueprint $table)
        {
            $table->foreignId('team_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('mode', 12)->default('postpaid');
            $table->bigInteger('bonus')->default(0);
            $table->bigInteger('paid')->default(0);
            $table->unsignedBigInteger('monthly_free')->default(0);
        });
        Schema::create('token_wallet_entries', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('reference')->unique();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('mode', 12);
            $table->string('kind', 20);
            $table->bigInteger('bonus');
            $table->bigInteger('paid');
            $table->bigInteger('covered')->default(0);
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['team_id', 'used_at'], 'token_wallet_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('token_wallet_entries');
        Schema::dropIfExists('token_wallets');
    }
};
