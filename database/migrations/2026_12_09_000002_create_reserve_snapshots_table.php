<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estimación preventiva para riesgos crediticios de cada crédito al cierre de mes, con los parámetros con que se
 * calculó. Una foto tomada no se recalcula aunque después cambien los parámetros.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reserve_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('period')->comment('Primer día del mes');
            $table->foreignId('loan_id')->constrained('loans');
            $table->unsignedTinyInteger('stage')->comment('Etapa de riesgo 1, 2 o 3');
            $table->string('bucket', 20);
            $table->unsignedInteger('days_overdue');
            $table->decimal('principal_balance', 12);
            $table->decimal('interest_balance', 12)->default(0)->comment('Interés devengado no cobrado, sin IVA');
            $table->decimal('base_balance', 12)->comment('Saldo sobre el que se calcula la reserva');
            $table->decimal('rate', 7, 4)->comment('Porcentaje aplicado al capital');
            $table->decimal('reserve', 12);
            $table->string('method', 40);
            $table->boolean('params_validated')->default(false);
            $table->string('params_hash', 64);
            $table->timestamp('created_at');
            $table->unique(['period', 'loan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reserve_snapshots');
    }
};
