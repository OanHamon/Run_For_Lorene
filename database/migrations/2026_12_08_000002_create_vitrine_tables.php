<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lot E (retours de l'association, novembre 2026) : la page vitrine se met à jour depuis
 * l'admin : textes, photos (avec leur légende) et partenaires (logo et lien).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evenements', function (Blueprint $table) {
            $table->string('lieu', 100)->nullable()->after('date_evenement')->comment('Ville affichée ; vide = Nantes');
            $table->string('accroche', 150)->nullable()->after('retrait_lieu')->comment('Titre du héro ; vide = texte par défaut');
            $table->text('presentation')->nullable()->after('accroche');
            $table->text('texte_cause')->nullable()->after('presentation');
            $table->string('chiffre_cle', 60)->nullable()->after('texte_cause')->comment('« L\'an dernier » : ex. 23 000 € collectés');
        });

        Schema::create('photos_vitrine', function (Blueprint $table) {
            $table->smallIncrements('id_photo');
            $table->string('fichier', 255)->comment('Image sur le disque local, servie par la route vitrine.photo');
            $table->string('legende', 200)->comment('Texte alternatif et légende');
            $table->unsignedTinyInteger('ordre')->default(0);
            $table->unsignedSmallInteger('id_evenement');
            $table->timestamps();

            $table->foreign('id_evenement')->references('id_evenement')->on('evenements')->onDelete('cascade');
        });

        Schema::create('partenaires', function (Blueprint $table) {
            $table->smallIncrements('id_partenaire');
            $table->string('nom', 150);
            $table->string('logo', 255)->comment('Image sur le disque local, servie par la route partenaires.logo');
            $table->string('lien', 255)->nullable();
            $table->unsignedTinyInteger('ordre')->default(0);
            $table->unsignedSmallInteger('id_evenement');
            $table->timestamps();

            $table->foreign('id_evenement')->references('id_evenement')->on('evenements')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partenaires');
        Schema::dropIfExists('photos_vitrine');

        Schema::table('evenements', function (Blueprint $table) {
            $table->dropColumn(['lieu', 'accroche', 'presentation', 'texte_cause', 'chiffre_cle']);
        });
    }
};
