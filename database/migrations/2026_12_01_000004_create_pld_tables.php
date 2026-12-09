<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prevención de lavado de dinero: listas de personas sancionadas (OFAC, ONU y Personas Bloqueadas de la UIF),
 * coincidencias de clientes contra esas listas, grado de riesgo del cliente, declaración de PEP y alertas
 * de operaciones relevantes, inusuales e internas preocupantes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchlist_entries', function (Blueprint $table) {
            $table->id();
            $table->string('source', 10)->comment('OFAC, ONU, UIF');
            $table->string('external_id', 60);
            $table->string('name');
            $table->string('normalized_name');
            $table->json('aliases')->nullable()->comment('Nombres alternos normalizados');
            $table->json('birth_years')->nullable();
            $table->string('rfc', 13)->nullable()->index();
            $table->string('curp', 18)->nullable()->index();
            $table->string('program')->nullable();
            $table->timestamps();
            $table->unique(['source', 'external_id']);
        });

        Schema::create('watchlist_imports', function (Blueprint $table) {
            $table->id();
            $table->string('source', 10);
            $table->string('status', 20)->comment('ok, error');
            $table->unsignedInteger('entries')->default(0);
            $table->string('message', 500)->nullable();
            $table->unsignedBigInteger('imported_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('pld_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('loan_id')->nullable()->constrained('loans');
            $table->foreignId('watchlist_entry_id')->nullable()->constrained('watchlist_entries')->nullOnDelete();
            $table->string('source', 10);
            $table->string('listed_name');
            $table->string('matched_on', 20)->comment('nombre, rfc, curp');
            $table->decimal('score', 4, 3);
            $table->string('status', 20)->default('pendiente')->comment('pendiente, descartada, confirmada');
            $table->string('resolution_note', 1000)->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['customer_id', 'watchlist_entry_id']);
        });

        Schema::create('pld_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->comment('relevante, inusual, interna');
            $table->string('rule', 40);
            $table->foreignId('loan_id')->nullable()->constrained('loans');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->foreignId('loan_payment_id')->nullable()->constrained('loan_payments');
            $table->string('description', 1000);
            $table->decimal('amount', 12)->nullable();
            $table->string('status', 20)->default('pendiente')->comment('pendiente, reportar, no_reportar');
            $table->string('resolution_note', 1000)->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['rule', 'loan_payment_id']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('is_pep')->nullable()->comment('Declara ser persona políticamente expuesta o familiar cercano');
            $table->string('pep_details', 500)->nullable();
            $table->string('risk_level', 10)->nullable()->comment('bajo, medio, alto');
            $table->json('risk_factors')->nullable();
            $table->timestamp('risk_evaluated_at')->nullable();
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->string('pld_review_note', 1000)->nullable()->comment('Debida diligencia reforzada para clientes de riesgo alto');
            $table->unsignedBigInteger('pld_reviewed_by')->nullable();
        });

        if (Schema::hasTable('roles') && ! DB::table('roles')->where('name', 'Oficial de cumplimiento')->where('guard_name', 'web')->exists()) {
            DB::table('roles')->insert(['name' => 'Oficial de cumplimiento', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            app()->make(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn(['pld_review_note', 'pld_reviewed_by']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['is_pep', 'pep_details', 'risk_level', 'risk_factors', 'risk_evaluated_at']);
        });
        Schema::dropIfExists('pld_alerts');
        Schema::dropIfExists('pld_matches');
        Schema::dropIfExists('watchlist_imports');
        Schema::dropIfExists('watchlist_entries');

        if (Schema::hasTable('roles')) {
            DB::table('roles')->where('name', 'Oficial de cumplimiento')->delete();
        }
    }
};
