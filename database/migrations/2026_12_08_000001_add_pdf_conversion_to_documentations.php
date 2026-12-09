<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** PDF no editable de los contratos y anexos: cada PDF apunta al Word del que salió y a la huella de ese Word. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentations', function (Blueprint $table) {
            $table->unsignedBigInteger('converted_from_id')->nullable()->index()->comment('Documento de Word del que se generó este PDF');
            $table->char('source_sha256', 64)->nullable()->comment('Huella del Word al convertirlo; si cambia, el PDF está desactualizado');
        });
    }

    public function down(): void
    {
        Schema::table('documentations', function (Blueprint $table) {
            $table->dropColumn(['converted_from_id', 'source_sha256']);
        });
    }
};
