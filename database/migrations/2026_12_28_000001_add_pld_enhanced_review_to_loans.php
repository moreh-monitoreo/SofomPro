<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLD: formato de conocimiento del cliente reforzado. Las respuestas de la debida diligencia reforzada (entrevista,
 * propósito de la relación, comprobación del origen de los recursos e ingresos, visita, referencias, conclusión)
 * se guardan en el crédito; el PDF va al expediente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->json('pld_enhanced')->nullable()->comment('Formato KYC reforzado: respuestas de la debida diligencia reforzada');
            $table->timestamp('pld_enhanced_at')->nullable();
        });

        // Formato KYC: número de la identificación oficial y serie de la e.firma (opcional)
        Schema::table('customers', function (Blueprint $table) {
            $table->string('ine_key', 18)->nullable()->comment('Clave de elector de la INE');
            $table->string('efirma_serial', 20)->nullable()->comment('Número de serie del certificado de la e.firma (opcional)');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['ine_key', 'efirma_serial']);
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn(['pld_enhanced', 'pld_enhanced_at']);
        });
    }
};
