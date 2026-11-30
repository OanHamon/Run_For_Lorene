<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lot C (retours de l'association, novembre 2026) : le t-shirt est proposé dans le tunnel,
 * coché par défaut (« épreuve à 10 € t-shirt inclus, 5 € sans »), avec son visuel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('option_evenements', function (Blueprint $table) {
            $table->string('visuel', 255)->nullable()->after('prix')
                ->comment('Image (JPG, PNG, WebP) sur le disque local, servie par la route publique options.visuel');
            $table->boolean('incluse_par_defaut')->default(false)->after('visuel')
                ->comment('Cochée par défaut dans le tunnel, on peut la décocher');
        });
    }

    public function down(): void
    {
        Schema::table('option_evenements', function (Blueprint $table) {
            $table->dropColumn(['visuel', 'incluse_par_defaut']);
        });
    }
};
