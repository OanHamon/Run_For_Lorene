<?php

namespace App\Http\Controllers;

use App\Models\Evenement;
use App\Models\Partenaire;
use App\Models\PhotoVitrine;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Images de la page vitrine (lot E) : publiques pour un événement publié, visibles des admins sinon. */
class VitrineImageController extends Controller
{
    public function photo(PhotoVitrine $photo): Response
    {
        return $this->servir($photo->evenement, $photo->fichier);
    }

    public function logo(Partenaire $partenaire): Response
    {
        return $this->servir($partenaire->evenement, $partenaire->logo);
    }

    private function servir(Evenement $evenement, string $fichier): Response
    {
        $visible = $evenement->statut === Evenement::PUBLIE || auth('admin')->check();
        abort_unless($visible && Storage::disk('local')->exists($fichier), 404);

        return Storage::disk('local')->response($fichier, null, ['Cache-Control' => 'public, max-age=86400']);
    }
}
