<?php

namespace App\Http\Controllers;

use App\Models\Inscription;
use App\Support\PayeurTunnel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Lien « Compléter mon inscription » de l'email d'un groupe (lot D, lien signé, 30 jours).
 * Sans mot de passe : la personne entre dans le tunnel comme payeur de la visite, sur son
 * inscription. Compte avec mot de passe : connexion d'abord, puis retour au tunnel.
 */
class RejoindreGroupeController extends Controller
{
    public function __invoke(Request $request, Inscription $inscription): RedirectResponse
    {
        abort_unless($inscription->id_groupe, 404);

        if ($inscription->statut !== Inscription::BROUILLON) {
            return redirect()->route('home')->with('statut', 'Ton inscription est déjà enregistrée : regarde tes emails pour ton billet.');
        }

        $user = $inscription->participant->user;
        session(['tunnel.reprendre' => $inscription->id_inscription]);

        if ($user->mot_de_passe !== null) {
            if (Auth::id() === $user->id_user) {
                return redirect()->route('inscription.tunnel');
            }

            Auth::guard('web')->logout();
            $request->session()->regenerate();
            session(['tunnel.reprendre' => $inscription->id_inscription, 'url.intended' => route('inscription.tunnel')]);

            return redirect()->route('login')->with('statut', 'Connecte-toi pour compléter ton inscription.');
        }

        // Un autre compte connecté sur ce navigateur : on le déconnecte, c'est la personne invitée qui s'inscrit.
        if (Auth::check() && Auth::id() !== $user->id_user) {
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            session(['tunnel.reprendre' => $inscription->id_inscription]);
        }

        PayeurTunnel::retenir($user);

        return redirect()->route('inscription.tunnel');
    }
}
