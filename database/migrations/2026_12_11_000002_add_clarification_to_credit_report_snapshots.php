<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca los créditos que al cierre del mes tenían una aclaración abierta en la UNE: mientras no se resuelva, las
 * cantidades aclaradas no se reportan como vencidas a la Sociedad de Información Crediticia (cláusula de aclaraciones).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_report_snapshots', function (Blueprint $table) {
            $table->boolean('in_clarification')->default(false)->after('mop');
        });
    }

    public function down(): void
    {
        Schema::table('credit_report_snapshots', function (Blueprint $table) {
            $table->dropColumn('in_clarification');
        });
    }
};
