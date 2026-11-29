@php
    $euros = fn ($m) => number_format((float) $m, fmod((float) $m, 1.0) == 0.0 ? 0 : 2, ',', ' ').' €';
    $incompletes = $commande->inscriptions->where('statut', \App\Models\Inscription::DOSSIER_INCOMPLET);
    $evenement = $commande->inscriptions->first()?->evenement;
    // Inscription sans compte : pas encore de mot de passe, on propose de le choisir (lien d'activation).
    $sansMotDePasse = $commande->user->mot_de_passe === null;
    $lienCompte = $sansMotDePasse ? \App\Support\Activation::url($commande->user, route('espace', absolute: false)) : route('espace');
@endphp

<x-tunnel-shell :title="($enAttente ? 'Paiement en cours' : 'Confirmation').' · Run For Lorène'">
    @if ($enAttente && $rechargerAuto)
        <x-slot:head>
            {{-- Le webhook Stripe fait foi : on recharge tant qu'il n'est pas arrivé, une minute au plus. --}}
            <meta http-equiv="refresh" content="3;url={{ route('inscription.confirmation', ['commande' => $commande, 'essai' => $essai + 1]) }}">
        </x-slot:head>

        <div class="flex flex-col items-center py-6 text-center">
            <svg class="mb-6 h-14 w-14 animate-spin text-vert" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M12 3a9 9 0 1 0 9 9" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" />
            </svg>
            {{-- Annoncé une seule fois au lecteur d'écran, pas à chaque rechargement. --}}
            <h1 class="font-display text-2xl text-vert" @if ($essai === 0) role="status" @endif>On confirme ton paiement…</h1>
            <p class="mt-3 text-sm text-gris-texte">Cela ne prend que quelques secondes. Cette page se met à jour toute seule.</p>
            <p class="mt-6 text-xs text-gris-texte">Si rien ne bouge d'ici une minute, pas d'inquiétude : tu recevras un email dès que le paiement sera confirmé.</p>
        </div>
    @elseif ($enAttente)
        <div class="py-2" role="status">
            <h1 class="font-display text-2xl text-vert">Ton paiement est en cours de vérification</h1>
            <p class="mt-3 text-sm text-gris-texte">La confirmation prend plus de temps que d'habitude. Rien n'est perdu : si ton paiement a abouti, ton inscription sera validée dès qu'on aura la réponse de la banque, et tu recevras un email.</p>
            <p class="mt-3 text-sm text-gris-texte">Ne repaie pas : ta commande est bien gardée.</p>
            <div class="mt-8 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                <a href="{{ route('inscription.confirmation', $commande) }}" class="rfl-lien">Vérifier à nouveau</a>
                @unless ($sansMotDePasse)
                    <a href="{{ route('espace') }}" class="rfl-btn">Aller à mon espace</a>
                @endunless
            </div>
        </div>
    @elseif ($commande->statut === \App\Models\Commande::PAYEE)
        <div class="py-2">
            {{-- L'étoile filante de la charte : l'élan, pour le moment où l'inscription est faite. --}}
            <img src="/images/etoile-filante.png" alt="" class="mb-5 -ml-2 w-36" aria-hidden="true">

            @if ($commande->inscriptions->isEmpty())
                <h1 class="font-display text-2xl text-vert">Merci pour ton don !</h1>
                <p class="mt-3 text-sm text-gris-texte">
                    Il va droit à la cause de Run For Lorène : la santé mentale des jeunes. Un email de confirmation part vers {{ $commande->user->email }}.
                </p>
            @else
                <h1 class="font-display text-2xl text-vert">C'est dans la boîte !</h1>
                <p class="mt-3 text-sm text-gris-texte">
                    {{ $commande->inscriptions->count() > 1 ? 'Les inscriptions sont enregistrées' : 'Ton inscription est enregistrée' }}{{ $evenement ? ' pour '.$evenement->nom.', le '.$evenement->date_evenement->translatedFormat('l j F Y') : '' }}.
                    Un email récapitulatif part vers {{ $commande->user->email }}.
                </p>
            @endif

            <ul class="mt-6 divide-y divide-bordure rounded-2xl border border-bordure">
                @foreach ($commande->inscriptions as $i)
                    <li class="flex items-center justify-between gap-4 px-4 py-3 text-sm">
                        <span>
                            <span class="font-bold text-vert-sombre">{{ $i->participant->user->prenom }} {{ $i->participant->user->nom }}</span><br>
                            <span class="text-gris-texte">{{ $i->tarif->course->nom }}</span>
                        </span>
                        @if ($i->statut === \App\Models\Inscription::VALIDEE)
                            <span class="shrink-0 rounded-full bg-vert-clair px-3 py-1 text-xs font-bold text-vert">{{ $i->dossard ? 'Dossard n° '.$i->dossard : 'Validée' }}</span>
                        @else
                            <span class="shrink-0 rounded-full bg-moutarde/20 px-3 py-1 text-xs font-bold text-vert-sombre">{{ $i->libelleStatut() }}</span>
                        @endif
                    </li>
                @endforeach
                @if ($commande->don)
                    <li class="flex items-center justify-between px-4 py-3 text-sm">
                        <span class="text-vert-sombre">Don · merci !</span>
                        <span class="font-bold text-vert-sombre">{{ $euros($commande->don->montant) }}</span>
                    </li>
                @endif
            </ul>

            @if ($commande->inscriptions->isNotEmpty() && ($retrait = $evenement?->retraitEnClair()))
                <p class="mt-6 rounded-2xl bg-vert-clair px-4 py-3 text-sm text-vert">
                    <span class="font-bold">Retrait des bracelets et t-shirts</span><br>{{ $retrait }}.
                </p>
            @endif

            @if ($incompletes->isNotEmpty())
                <div class="mt-6 rounded-2xl border-2 border-moutarde bg-moutarde/15 px-4 py-3 text-sm text-vert-sombre" role="alert">
                    <p class="font-bold">Pas de départ sans ces documents, à remplir dès maintenant depuis ton espace :</p>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($incompletes as $i)
                            <li>{{ $i->participant->user->prenom }} : {{ implode(' et ', $i->documentsManquants()) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($sansMotDePasse)
                <div class="mt-6 rounded-2xl bg-vert-clair px-4 py-4 text-sm text-vert">
                    <p class="font-display text-lg">Crée ton mot de passe</p>
                    <p class="mt-1 text-vert-sombre">Ton compte est prêt avec {{ $commande->user->email }}. Choisis un mot de passe pour retrouver ton inscription, ton billet et tes documents quand tu veux. Le lien est aussi dans ton email.</p>
                    <a href="{{ $lienCompte }}" class="mt-3 inline-block rfl-btn px-5 py-2.5">Créer mon mot de passe</a>
                </div>
            @endif

            <div class="mt-8 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
                <a href="{{ route('inscription.tunnel', ['nouveau' => 1]) }}" class="rfl-lien">{{ $commande->inscriptions->isEmpty() ? 'M\'inscrire à la course' : 'Inscrire une autre personne' }}</a>
                @unless ($sansMotDePasse)
                    <a href="{{ route('espace') }}" class="rfl-btn">Aller à mon espace</a>
                @endunless
            </div>
        </div>
    @else
        <h1 class="font-display text-2xl text-vert">Commande introuvable</h1>
        <p class="mt-3 text-sm text-gris-texte">Cette commande n'est plus active.</p>
        <div class="mt-8"><a href="{{ route('inscription.tunnel') }}" class="rfl-btn">Reprendre mon inscription</a></div>
    @endif
</x-tunnel-shell>
