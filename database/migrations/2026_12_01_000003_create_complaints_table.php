<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Consultas, reclamaciones y aclaraciones atendidas por la Unidad Especializada (UNE). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table) {
            $table->id();
            $table->string('folio', 20)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->foreignId('loan_id')->nullable()->constrained('loans');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('type', 20)->comment('consulta, reclamacion, aclaracion');
            $table->string('channel', 20)->comment('portal, telefono, correo, sucursal, condusef');
            $table->text('description');
            $table->decimal('amount_claimed', 12)->nullable();
            $table->timestamp('received_at');
            $table->date('due_at')->comment('Fecha límite de respuesta en días hábiles');
            $table->string('status', 20)->default('abierta')->comment('abierta, respondida');
            $table->string('resolution', 20)->nullable()->comment('favorable, parcial, desfavorable');
            $table->text('response')->nullable();
            $table->decimal('amount_refunded', 12)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->unsignedBigInteger('responded_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaints');
    }
};
