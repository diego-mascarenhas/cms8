<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_product_presences', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product', 40);
            $table->string('role', 30)->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['user_id', 'product'], 'upp_user_product_unique');
            $table->index(['last_seen_at', 'team_id'], 'upp_seen_team_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_product_presences');
    }
};
