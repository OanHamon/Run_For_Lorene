<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Retours de l'association (novembre 2026) : un parcours en PDF pour chaque course, et des
 * dates d'inscription propres à chaque course. Vides, ces dates reprennent celles de l'événement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->string('parcours_pdf', 255)->nullable()->after('couleur')
                ->comment('Chemin sur le disque local, servi par la route publique parcours.show');
            $table->dateTime('ouverture')->nullable()->after('dossard_fin')
                ->comment("Ouverture des inscriptions de la course ; NULL = celle de l'événement");
            $table->dateTime('fermeture')->nullable()->after('ouverture')
                ->comment("Fermeture des inscriptions de la course ; NULL = celle de l'événement");
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn(['parcours_pdf', 'ouverture', 'fermeture']);
        });
    }
};
