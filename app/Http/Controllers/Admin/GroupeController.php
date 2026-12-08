<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Groupe;
use App\Support\EvenementAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Groupes de l'événement suivi (lot D) : responsable, mode de paiement, avancement. Lecture seule. */
class GroupeController extends Controller
{
    public function index(Request $request): View
    {
        $evenement = EvenementAdmin::choisi($request);

        $groupes = $evenement
            ? Groupe::with(['responsable', 'inscriptions' => fn ($q) => $q->with('groupe', 'documents')])
                ->where('id_evenement', $evenement->id_evenement)
                ->orderBy('nom')
                ->get()
            : collect();

        return view('admin.groupes.index', ['evenement' => $evenement, 'groupes' => $groupes]);
    }

    public function show(Groupe $groupe): View
    {
        $groupe->load(['responsable', 'evenement', 'inscriptions' => fn ($q) => $q->with('participant.user', 'tarif.course', 'groupe')->orderBy('id_inscription')]);

        return view('admin.groupes.show', ['groupe' => $groupe]);
    }

    public function logo(Groupe $groupe): Response
    {
        abort_unless($groupe->aUnLogo(), 404);

        return Storage::disk('local')->response($groupe->logo);
    }
}
