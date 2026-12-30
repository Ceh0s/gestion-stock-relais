<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Restaurer une sauvegarde antérieure à cette table la laisse en place, puis rejoue cette
        // migration : sans cette ligne, elle échouerait (« table already exists »).
        Schema::dropIfExists('photos');

        // Photo envoyée pour un matériel, gardée dans la base pour être incluse dans les sauvegardes.
        // Table à part : les listes de matériels ne chargent jamais le contenu des images.
        Schema::create('photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('materiel_id')->unique()->constrained('materiels')->cascadeOnDelete();
            $table->string('nom_origine');
            $table->string('type_mime', 50);
            $table->unsignedInteger('taille'); // octets, après réduction
            $table->binary('contenu');
            $table->timestamps();
        });

        // binary() donne un BLOB (64 Ko maximum) sur MariaDB : trop petit pour une photo.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE photos MODIFY contenu MEDIUMBLOB NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('photos');
    }
};
