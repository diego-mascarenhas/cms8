<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_imports', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedBigInteger('team_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('department_id')->nullable()->index();
            $table->string('status', 32)->default('queued')->index();
            $table->unsignedSmallInteger('total')->default(0);
            $table->unsignedSmallInteger('processed')->default(0);
            $table->unsignedSmallInteger('failed')->default(0);
            $table->unsignedSmallInteger('ready')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_import_items', function (Blueprint $table)
        {
            $table->id();
            $table->unsignedBigInteger('import_id')->index();
            $table->unsignedBigInteger('team_id')->index();
            $table->string('original_name');
            $table->string('disk', 32)->default('local');
            $table->string('path');
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('status', 32)->default('queued')->index();
            $table->unsignedBigInteger('invoice_id')->nullable()->index();
            $table->json('extraction')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->foreign('import_id')->references('id')->on('invoice_imports')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_import_items');
        Schema::dropIfExists('invoice_imports');
    }
};
