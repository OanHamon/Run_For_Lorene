<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lot D (retours de l'association, novembre 2026) : inscription de groupe. Un responsable
 * (compte) crée son groupe, y ajoute des participants ; chacun complète ses documents.
 * Paiement par chacun (« individuel ») ou par la structure (« centralise »).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groupes', function (Blueprint $table) {
            $table->increments('id_groupe');
            $table->string('nom', 150);
            $table->string('logo', 255)->nullable()->comment('Image sur le disque local (justificatif d\'inscription)');
            $table->string('mode_paiement', 20)->default('individuel')->comment('individuel : chacun paie ; centralise : la structure paie');
            $table->unsignedInteger('id_responsable');
            $table->unsignedSmallInteger('id_evenement');
            $table->timestamps();

            $table->foreign('id_responsable')->references('id_user')->on('users')->onDelete('restrict');
            $table->foreign('id_evenement')->references('id_evenement')->on('evenements')->onDelete('restrict');
        });

        Schema::table('inscriptions', function (Blueprint $table) {
            $table->unsignedInteger('id_groupe')->nullable()->after('id_commande');
            $table->foreign('id_groupe')->references('id_groupe')->on('groupes')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('inscriptions', function (Blueprint $table) {
            $table->dropForeign(['id_groupe']);
            $table->dropColumn('id_groupe');
        });

        Schema::dropIfExists('groupes');
    }
};
