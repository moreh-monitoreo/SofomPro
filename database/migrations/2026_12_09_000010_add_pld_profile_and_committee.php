<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLD: perfil transaccional que declara el cliente (para alertar operaciones fuera de perfil), propietario real,
 * fecha de la última revisión del expediente y el comité de cumplimiento con sus altas y bajas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('funds_source', 60)->nullable()->comment('Origen de los recursos con los que pagará');
            $table->boolean('owner_is_self')->nullable()->comment('El cliente es el propietario real de los recursos');
            $table->string('beneficial_owner', 255)->nullable()->comment('Nombre y relación del propietario real si es otra persona');
            $table->decimal('expected_monthly_amount', 12)->nullable()->comment('Monto que espera pagar al mes');
            $table->unsignedTinyInteger('expected_monthly_operations')->nullable()->comment('Pagos que espera hacer al mes');
            $table->string('expected_payment_method', 20)->nullable()->comment('Forma de pago habitual (LoanPayment::METHODS)');
            $table->timestamp('kyc_reviewed_at')->nullable()->comment('Última captura o revisión del expediente de identificación');
            $table->unsignedBigInteger('kyc_reviewed_by')->nullable();
        });

        Schema::create('compliance_committee_members', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('position', 120)->comment('Puesto en la empresa');
            $table->string('role', 30)->comment('presidente, secretario, vocal, oficial');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('appointed_at');
            $table->string('appointment_reference', 255)->nullable()->comment('Acta o sesión en que se nombró');
            $table->timestamp('appointment_notified_at')->nullable()->comment('Aviso del alta a la autoridad');
            $table->date('removed_at')->nullable();
            $table->string('removal_reason', 500)->nullable();
            $table->timestamp('removal_notified_at')->nullable()->comment('Aviso de la baja a la autoridad');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compliance_committee_members');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['funds_source', 'owner_is_self', 'beneficial_owner', 'expected_monthly_amount', 'expected_monthly_operations', 'expected_payment_method', 'kyc_reviewed_at', 'kyc_reviewed_by']);
        });
    }
};
