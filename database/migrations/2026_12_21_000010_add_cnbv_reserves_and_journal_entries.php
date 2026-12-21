<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - Reservas con la metodología de la CNBV: cada foto guarda la PI, la SP y las variables con que se calculó.
 * - Pólizas manuales (gastos, aportaciones, saldos iniciales…). Las de la operación de crédito (desembolsos, cobros,
 *   devengo, reservas) no se guardan: se generan de los movimientos cada vez, así siempre cuadran con la cartera.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reserve_snapshots', function (Blueprint $table) {
            $table->decimal('pi', 9, 6)->nullable()->after('reserve')->comment('Probabilidad de incumplimiento (0 a 1)');
            $table->decimal('sp', 9, 6)->nullable()->after('pi')->comment('Severidad de la pérdida (0 a 1)');
            $table->json('variables')->nullable()->after('sp')->comment('ATR, MAXATR, %PAGO, MESES… del cálculo');
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('type', 10)->comment('ingreso, egreso o diario');
            $table->string('concept', 100);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('date');
        });

        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->string('account', 30);
            $table->decimal('debit', 14)->default(0);
            $table->decimal('credit', 14)->default(0);
            $table->string('reference', 30)->nullable();
            $table->string('concept', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::table('reserve_snapshots', fn (Blueprint $table) => $table->dropColumn(['pi', 'sp', 'variables']));
    }
};
