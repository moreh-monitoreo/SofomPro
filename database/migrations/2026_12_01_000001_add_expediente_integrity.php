<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conservación íntegra e inalterable del expediente:
 * - Huella SHA-256 y tamaño de cada documento, con el resultado de su última verificación.
 * - Versiones anteriores de los documentos que se reemplazan después de sellar el expediente (nunca se pierden).
 * - Sellos del expediente encadenados: cada sello guarda el índice de documentos y la huella del sello anterior,
 *   así que cambiar cualquier archivo o registro rompe la cadena y se detecta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentations', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('integrity_status', 20)->nullable()->comment('ok, altered, missing');
        });

        Schema::create('document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('documentation_id')->constrained('documentations');
            $table->foreignId('loan_id')->constrained('loans');
            $table->string('name');
            $table->string('type');
            $table->string('path');
            $table->char('sha256', 64)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('integrity_status', 20)->nullable();
            $table->timestamp('replaced_at');
            $table->unsignedBigInteger('replaced_by')->nullable();
        });

        Schema::create('loan_seals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('loans');
            $table->unsignedInteger('sequence');
            $table->string('reason');
            $table->json('manifest');
            $table->char('manifest_sha256', 64);
            $table->char('previous_sha256', 64)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->unique(['loan_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_seals');
        Schema::dropIfExists('document_versions');

        Schema::table('documentations', function (Blueprint $table) {
            $table->dropColumn(['sha256', 'size', 'verified_at', 'integrity_status']);
        });
    }
};
