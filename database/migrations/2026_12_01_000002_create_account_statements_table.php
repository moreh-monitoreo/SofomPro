<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Estados de cuenta mensuales: un PDF por crédito y periodo, guardado en el expediente. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained('loans');
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('documentation_id')->nullable()->constrained('documentations');
            $table->json('totals')->comment('Cifras del estado de cuenta al generarlo');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['loan_id', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_statements');
    }
};
