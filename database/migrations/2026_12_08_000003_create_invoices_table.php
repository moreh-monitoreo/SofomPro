<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturación (CFDI) de intereses, moratorios, comisiones y penalizaciones cobrados (con IVA; el capital no se
 * factura). Cada factura nace "por timbrar" y se timbra con el PAC (Facturapi) cuando está configurado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('wants_invoice')->default(false)->comment('Pidió factura a su nombre');
            $table->string('tax_name')->nullable()->comment('Nombre o razón social como en la constancia fiscal');
            $table->string('tax_regime', 3)->nullable()->comment('Régimen fiscal SAT (ej. 605, 612, 626)');
            $table->string('tax_zip', 5)->nullable()->comment('Código postal del domicilio fiscal');
            $table->string('cfdi_use', 4)->nullable()->comment('Uso del CFDI (ej. G03, S01)');
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10)->comment('pago, global');
            $table->foreignId('loan_id')->nullable()->constrained('loans');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->foreignId('loan_payment_id')->nullable()->unique()->constrained('loan_payments');
            $table->date('period')->nullable()->comment('Mes de la factura global');
            $table->string('payment_form', 2)->comment('Forma de pago SAT: 01 efectivo, 03 transferencia, 04 tarjeta, 99 por definir');
            $table->json('receiver')->comment('RFC, nombre, régimen, C.P. y uso de CFDI del receptor');
            $table->json('concepts')->comment('Conceptos con importe sin IVA e IVA');
            $table->decimal('subtotal', 12);
            $table->decimal('iva', 12);
            $table->decimal('total', 12);
            $table->string('status', 25)->default('por_timbrar')->comment('por_timbrar, timbrada, error, cancelacion_pendiente, cancelada');
            $table->string('pac_id')->nullable();
            $table->string('uuid', 40)->nullable()->index();
            $table->string('error', 1000)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('pdf_path')->nullable();
            $table->string('xml_path')->nullable();
            $table->timestamp('stamped_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['wants_invoice', 'tax_name', 'tax_regime', 'tax_zip', 'cfdi_use']);
        });
    }
};
