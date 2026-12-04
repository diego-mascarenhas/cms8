<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_name_aliases', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('source');
            $table->string('normalized');
            $table->timestamps();

            $table->unique(['team_id', 'normalized']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_name_aliases');
    }
};
