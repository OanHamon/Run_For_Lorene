<?php

namespace App\Http\Controllers;

use App\Models\Commande;
use App\Models\Evenement;
use App\Models\Groupe;
use App\Models\Inscription;
use App\Notifications\InvitationGroupe;
use App\Services\Groupes\AjouterMembre;
use App\Services\Inscriptions\PasserCommande;
use App\Services\Paiement\DemarrerPaiement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace du responsable de groupe (lot D) : créer son groupe, ajouter des participants,
 * suivre leur avancement, les relancer et, si la structure paie, régler les inscriptions
 * prêtes en une fois.
 */
class GroupeController extends Controller
{
    public function index(Request $request): View
    {
        return view('espace.groupes.index', [
            'groupes' => $request->user()->groupes()->with('evenement')->withCount('inscriptions')->latest()->get(),
            'evenement' => Evenement::courant(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $evenement = Evenement::courant();
        abort_unless($evenement?->inscriptionsOuvertes(), 403, 'Les inscriptions ne sont pas ouvertes.');

        $donnees = $request->validate([
            'nom' => ['required', 'string', 'max:150'],
            'mode_paiement' => ['required', Rule::in(array_keys(Groupe::MODES))],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'logo.image' => 'Le logo doit être une image (JPG, PNG ou WebP).',
            'logo.mimes' => 'Le logo doit être une image (JPG, PNG ou WebP).',
            'logo.max' => 'Le logo ne doit pas dépasser 2 Mo.',
        ], ['nom' => 'nom du groupe', 'mode_paiement' => 'mode de paiement']);

        $groupe = $request->user()->groupes()->create([
            'nom' => trim($donnees['nom']),
            'mode_paiement' => $donnees['mode_paiement'],
            'id_evenement' => $evenement->id_evenement,
        ]);

        $this->enregistrerLogo($request, $groupe);

        return redirect()->route('espace.groupes.show', $groupe)->with('statut', 'Groupe créé : ajoute maintenant ses participants.');
    }

    public function show(Request $request, Groupe $groupe): View
    {
        $this->autoriser($request, $groupe);

        $groupe->load(['evenement', 'inscriptions' => fn ($q) => $q->with('participant.user', 'tarif.course', 'groupe', 'declinaisons.declinaison.optionEvenement')->orderBy('id_inscription')]);
        $pretes = $groupe->centralise() ? $groupe->pretesARegler() : collect();

        return view('espace.groupes.show', [
            'groupe' => $groupe,
            'courses' => $groupe->evenement->courses()->orderBy('heure_depart')->get(),
            'pretes' => $pretes,
            'aRegler' => $pretes->sum(fn (Inscription $i) => (float) $i->tarif->montant + (float) $i->declinaisons->sum(fn ($c) => (float) $c->declinaison->optionEvenement->prix * $c->quantite)),
        ]);
    }

    public function update(Request $request, Groupe $groupe): RedirectResponse
    {
        $this->autoriser($request, $groupe);

        $donnees = $request->validate([
            'nom' => ['required', 'string', 'max:150'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], ['logo.*' => 'Le logo doit être une image (JPG, PNG ou WebP) de 2 Mo maximum.'], ['nom' => 'nom du groupe']);

        $groupe->update(['nom' => trim($donnees['nom'])]);
        $this->enregistrerLogo($request, $groupe);

        return back()->with('statut', 'Groupe enregistré.');
    }

    public function ajouter(Request $request, Groupe $groupe, AjouterMembre $ajouter): RedirectResponse
    {
        $this->autoriser($request, $groupe);
        abort_unless($groupe->evenement->inscriptionsOuvertes(), 403, 'Les inscriptions sont fermées.');

        $donnees = $request->validateWithBag('membre', [
            'prenom' => ['required', 'string', 'max:100'],
            'nom' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'date_naissance' => ['required', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'id_course' => ['required', 'integer'],
        ], [
            'date_naissance.before' => 'La date de naissance doit être dans le passé.',
            'id_course.required' => 'Choisis une course.',
        ], ['date_naissance' => 'date de naissance', 'prenom' => 'prénom', 'email' => 'adresse email']);

        try {
            $inscription = $ajouter($groupe, $donnees);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors(), 'membre')->withInput();
        }

        return back()->with('statut', "{$inscription->participant->user->prenom} est ajouté(e) : un email l'invite à compléter son inscription.");
    }

    public function relancer(Request $request, Groupe $groupe, Inscription $inscription): RedirectResponse
    {
        $this->autoriser($request, $groupe, $inscription);
        abort_unless($inscription->statut === Inscription::BROUILLON, 403);

        $cle = "groupe-relance:{$inscription->id_inscription}";
        if (RateLimiter::tooManyAttempts($cle, 3)) {
            return back()->with('erreur', 'Relance déjà envoyée plusieurs fois aujourd\'hui : réessaie demain.');
        }
        RateLimiter::hit($cle, 86400);

        $inscription->participant->user->notify(new InvitationGroupe($inscription));

        return back()->with('statut', "Relance envoyée à {$inscription->participant->user->prenom}.");
    }

    /** Retirer quelqu'un du groupe : seulement tant que rien n'est réglé. */
    public function retirer(Request $request, Groupe $groupe, Inscription $inscription): RedirectResponse
    {
        $this->autoriser($request, $groupe, $inscription);
        abort_unless($inscription->statut === Inscription::BROUILLON, 403);

        $prenom = $inscription->participant->user->prenom;
        $inscription->delete(); // brouillon : ses documents partent avec lui

        return back()->with('statut', "{$prenom} est retiré(e) du groupe.");
    }

    /** Mode « la structure paie » : une commande pour toutes les inscriptions prêtes. */
    public function payer(Request $request, Groupe $groupe, PasserCommande $passer, DemarrerPaiement $demarrer): RedirectResponse
    {
        $this->autoriser($request, $groupe);
        abort_unless($groupe->centralise(), 403);

        $pretes = $groupe->pretesARegler();
        if ($pretes->isEmpty()) {
            return back()->with('erreur', 'Aucune inscription n\'est prête à être réglée.');
        }

        try {
            $commande = $passer($request->user(), $groupe->evenement, $pretes, 0);
        } catch (ValidationException $e) {
            return back()->with('erreur', $e->validator->errors()->first());
        }

        if ($commande->statut === Commande::PAYEE) {
            return redirect()->route('inscription.confirmation', $commande);
        }

        try {
            return redirect()->away($demarrer($commande));
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('inscription.echec', $commande)->with('erreur', 'Le service de paiement ne répond pas. Réessaie dans un instant.');
        }
    }

    public function logo(Request $request, Groupe $groupe): Response
    {
        $this->autoriser($request, $groupe);
        abort_unless($groupe->aUnLogo(), 404);

        return Storage::disk('local')->response($groupe->logo);
    }

    private function autoriser(Request $request, Groupe $groupe, ?Inscription $inscription = null): void
    {
        abort_unless($groupe->id_responsable === $request->user()->id_user, 404);
        abort_if($inscription && $inscription->id_groupe !== $groupe->id_groupe, 404);
    }

    private function enregistrerLogo(Request $request, Groupe $groupe): void
    {
        if (! $request->hasFile('logo')) {
            return;
        }

        $ancien = $groupe->logo;
        $fichier = $request->file('logo');
        $chemin = Groupe::cheminLogo($groupe, $fichier->extension());
        Storage::disk('local')->putFileAs(dirname($chemin), $fichier, basename($chemin));
        $groupe->update(['logo' => $chemin]);

        if ($ancien) {
            Storage::disk('local')->delete($ancien);
        }
    }
}
