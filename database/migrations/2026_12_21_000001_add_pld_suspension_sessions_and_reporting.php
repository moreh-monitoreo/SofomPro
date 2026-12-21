<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLD: suspensión de operaciones con clientes en listas, cotejo del propietario real, sesiones del comité de
 * cumplimiento (dictamen de alertas) y plazos y acuses de los reportes a la autoridad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('pld_suspended_at')->nullable()->comment('Operaciones suspendidas por coincidencia confirmada en listas');
            $table->string('pld_suspension_reason', 500)->nullable();
            $table->unsignedBigInteger('pld_suspended_by')->nullable();
        });

        Schema::table('pld_matches', function (Blueprint $table) {
            $table->string('subject', 20)->default('cliente')->comment('cliente o propietario_real');
            $table->string('subject_name')->nullable()->comment('Nombre cotejado cuando no es el cliente');
        });

        Schema::create('compliance_committee_sessions', function (Blueprint $table) {
            $table->id();
            $table->date('held_at');
            $table->string('folio', 60)->nullable()->comment('Número de sesión o de acta');
            $table->json('attendees')->comment('Integrantes presentes (ids de compliance_committee_members)');
            $table->text('agreements')->nullable();
            $table->string('minutes_path')->nullable()->comment('Acta firmada');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('pld_alerts', function (Blueprint $table) {
            $table->foreignId('committee_session_id')->nullable()->constrained('compliance_committee_sessions')->nullOnDelete();
            $table->timestamp('report_due_at')->nullable()->comment('Fecha límite para presentar el reporte');
            $table->timestamp('reported_at')->nullable();
            $table->string('report_folio', 120)->nullable()->comment('Folio del acuse');
            $table->string('report_receipt_path')->nullable();
            $table->unsignedBigInteger('reported_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pld_alerts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('committee_session_id');
            $table->dropColumn(['report_due_at', 'reported_at', 'report_folio', 'report_receipt_path', 'reported_by']);
        });
        Schema::dropIfExists('compliance_committee_sessions');
        Schema::table('pld_matches', function (Blueprint $table) {
            $table->dropColumn(['subject', 'subject_name']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['pld_suspended_at', 'pld_suspension_reason', 'pld_suspended_by']);
        });
    }
};
