<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Retrait des bracelets et t-shirts : créneau et lieu, réglés sur l'événement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evenements', function (Blueprint $table) {
            $table->dateTime('retrait_debut')->nullable()->after('fermeture')->comment('Début du retrait des bracelets et t-shirts');
            $table->dateTime('retrait_fin')->nullable()->after('retrait_debut')->comment('Fin du retrait');
            $table->string('retrait_lieu', 255)->nullable()->after('retrait_fin');
        });
    }

    public function down(): void
    {
        Schema::table('evenements', function (Blueprint $table) {
            $table->dropColumn(['retrait_debut', 'retrait_fin', 'retrait_lieu']);
        });
    }
};
