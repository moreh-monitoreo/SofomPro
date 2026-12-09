<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Foto mensual de cada crédito al cierre de mes: lo que pide una Sociedad de Información Crediticia (saldos,
 * atraso, forma de pago MOP, datos del acreditado). Se guarda desde ya para poder reportar el historial completo
 * cuando la SOFOM se afilie; el archivo en el formato de Buró o Círculo se genera a partir de estas fotos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_report_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('period')->comment('Primer día del mes reportado');
            $table->foreignId('loan_id')->constrained('loans');
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('account_status', 10)->comment('abierta, cerrada');
            $table->decimal('credit_amount', 12);
            $table->decimal('installment_amount', 12);
            $table->unsignedSmallInteger('installments_total');
            $table->decimal('current_balance', 12)->comment('Saldo total pendiente al cierre');
            $table->decimal('past_due_amount', 12)->comment('Monto vencido al cierre');
            $table->unsignedSmallInteger('past_due_installments');
            $table->unsignedInteger('days_past_due');
            $table->string('mop', 2)->comment('Forma de pago actual (MOP)');
            $table->date('opened_at');
            $table->date('last_payment_at')->nullable();
            $table->date('closed_at')->nullable();
            $table->json('borrower')->comment('Nombre, RFC, CURP, nacimiento y domicilio del acreditado al cierre');
            $table->timestamp('created_at');
            $table->unique(['period', 'loan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_report_snapshots');
    }
};
