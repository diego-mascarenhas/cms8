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
        Schema::create('enterprise_departments', function (Blueprint $table)
        {
            $table->tinyIncrements('id');
            $table->foreignId('team_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->string('key', 40)->nullable()->unique();
            $table->string('name');
            $table->string('color');
            $table->string('icon', 32)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('enterprise_departments');
    }
};
