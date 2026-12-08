<?php

namespace App\Http\Controllers;

use App\Models\Evenement;
use App\Models\OptionEvenement;
use Illuminate\View\View;

/** Page publique de l'événement (écran 01). */
class AccueilController extends Controller
{
    public function __invoke(): View
    {
        $evenement = Evenement::courant();

        return view('site.evenement', [
            'evenement' => $evenement,
            'ouvert' => $evenement?->inscriptionsOuvertes() ?? false,
            // Page vitrine (lot E) : photos et partenaires réglés dans l'admin.
            'photos' => $evenement?->photosVitrine()->get()->filter->present()->values() ?? collect(),
            'partenaires' => $evenement?->partenaires()->get()->filter->logoPresent()->values() ?? collect(),
            // T-shirt inclus par défaut : le prix affiché le comprend (« 10 € t-shirt inclus »).
            'supplement' => ($tshirt = OptionEvenement::duTunnel($evenement))?->incluse_par_defaut ? (float) $tshirt->prix : 0.0,
            'courses' => $evenement?->courses()->with('tarifs')->orderBy('heure_depart')->get()
                ->each->setRelation('evenement', $evenement) ?? collect(),
        ]);
    }
}
