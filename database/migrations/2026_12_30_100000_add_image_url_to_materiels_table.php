<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cahier des charges : "Photo ou document : facultatif". Ici, le lien d'une image existante.
        Schema::table('materiels', function (Blueprint $table) {
            $table->string('image_url', 2048)->nullable()->after('commentaire');
        });
    }

    public function down(): void
    {
        Schema::table('materiels', function (Blueprint $table) {
            $table->dropColumn('image_url');
        });
    }
};
