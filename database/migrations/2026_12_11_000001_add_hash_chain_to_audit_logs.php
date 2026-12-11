<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cadena de hashes en la bitácora: cada registro guarda el hash del anterior, así una edición o un borrado hecho
 * directamente en la base se detecta con `php artisan audit:verify`. Los registros anteriores a esta migración
 * quedan sin hash y la cadena empieza en el primero que se escriba después.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->char('prev_hash', 64)->nullable()->after('ip');
            $table->char('hash', 64)->nullable()->after('prev_hash')->index();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['hash']);
            $table->dropColumn(['prev_hash', 'hash']);
        });
    }
};
