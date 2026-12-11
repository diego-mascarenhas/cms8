<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('invoices', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained()->onDelete('cascade');
            $table->unsignedBigInteger('enterprise_id');
            $table->unsignedBigInteger('billing_id')->nullable();
            $table->unsignedTinyInteger('type_id');
            $table->enum('operation', ['buy', 'sell'])->default('sell');
            $table->string('number')->default(1);
            $table->date('date');
            $table->date('due_date')->nullable();
            $table->decimal('gross_amount', 10, 2)->unsigned();
            $table->decimal('discount', 10, 2)->unsigned()->nullable();
            $table->decimal('total_amount', 10, 2)->unsigned();
            $table->decimal('balance', 10, 2)->unsigned();
            $table->unsignedInteger('currency_id')->nullable();
            $table->unsignedTinyInteger('status')->default(1);
            $table->enum('source_provider', ['manual', 'stripe', 'mercadopago', 'paypal', 'cuentica'])
                ->default('manual');
            $table->string('source_reference_id')->nullable();
            $table->timestamp('source_synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('enterprise_id')->references('id')->on('enterprises')->onDelete('cascade');
            $table->foreign('billing_id')->references('id')->on('enterprise_billing_addresses')->onDelete('set null');
            $table->foreign('type_id')->references('id')->on('invoice_types')->onDelete('cascade');
            $table->foreign('currency_id')->references('id')->on('currencies')->nullOnDelete();

            $table->index('source_provider');
            $table->index('source_reference_id');
            $table->unique(['source_provider', 'source_reference_id'], 'invoices_source_provider_reference_unique');
            $table->index(['team_id', 'date']);
            $table->index('enterprise_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('invoices');
    }
};
