<?php

namespace App\Http\Controllers;

use App\Models\Evenement;
use App\Models\OptionEvenement;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Visuel d'une option (le t-shirt) : public pour un événement publié, visible des admins sinon. */
class VisuelOptionController extends Controller
{
    public function __invoke(OptionEvenement $option): Response
    {
        $visible = $option->evenement->statut === Evenement::PUBLIE || auth('admin')->check();
        abort_unless($visible && $option->aUnVisuel(), 404);

        return Storage::disk('local')->response($option->visuel, null, [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
