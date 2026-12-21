<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLD: presentación trimestral de operaciones relevantes, capacitación anual del personal y documentos del
 * programa de cumplimiento (manual, metodología de riesgo, auditoría), con sus versiones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pld_quarterly_filings', function (Blueprint $table) {
            $table->id();
            $table->string('period', 7)->unique()->comment('AAAA-T1 … AAAA-T4');
            $table->unsignedInteger('operations')->default(0);
            $table->decimal('total_amount', 14)->default(0);
            $table->timestamp('due_at');
            $table->timestamp('filed_at');
            $table->string('folio', 120);
            $table->string('receipt_path')->nullable();
            $table->unsignedBigInteger('filed_by')->nullable();
            $table->timestamps();
        });

        Schema::create('pld_trainings', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->date('held_at');
            $table->decimal('hours', 5, 1);
            $table->string('modality', 20)->comment('presencial, en_linea');
            $table->string('instructor')->nullable();
            $table->text('topics')->nullable();
            $table->string('evidence_path')->nullable()->comment('Constancias, lista de asistencia o evaluación');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('pld_training_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pld_training_id')->constrained('pld_trainings')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->decimal('score', 5, 1)->nullable()->comment('Calificación de la evaluación (0 a 100)');
            $table->boolean('passed')->default(true);
            $table->unique(['pld_training_id', 'user_id']);
        });

        Schema::create('pld_documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30)->comment('manual, metodologia, auditoria, informe, otro');
            $table->string('title');
            $table->string('version', 30);
            $table->date('approved_at');
            $table->string('approved_by_body', 120)->comment('Órgano que lo aprobó: consejo, comité, auditor externo…');
            $table->string('path');
            $table->string('sha256', 64);
            $table->string('notes', 1000)->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
            $table->index(['type', 'approved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pld_documents');
        Schema::dropIfExists('pld_training_user');
        Schema::dropIfExists('pld_trainings');
        Schema::dropIfExists('pld_quarterly_filings');
    }
};
