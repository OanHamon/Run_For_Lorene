{{-- Groupes du responsable (lot D) : liste et création. --}}
<x-espace-shell title="Mes groupes">
    <div class="mb-6">
        <h1 class="font-display text-3xl text-vert">Mes groupes</h1>
        <p class="mt-1 text-sm text-gris-texte">Une école, un club, une entreprise ? Crée ton groupe, ajoute ses participants : chacun reçoit un email pour compléter son inscription.</p>
    </div>

    @if (session('erreur'))
        <p class="mb-6 rfl-alerte-erreur" role="alert">{{ session('erreur') }}</p>
    @endif
    @if (session('statut'))
        <p class="mb-6 rfl-alerte-info text-sm text-vert" role="status">{{ session('statut') }}</p>
    @endif

    @if ($groupes->isNotEmpty())
        <div class="mb-8 grid gap-4 md:grid-cols-2">
            @foreach ($groupes as $groupe)
                <a href="{{ route('espace.groupes.show', $groupe) }}" class="rfl-carte flex items-center gap-4 p-5 hover:ring-vert/50">
                    @if ($groupe->aUnLogo())
                        <img src="{{ route('espace.groupes.logo', $groupe) }}" alt="" class="h-14 w-14 shrink-0 rounded-2xl object-contain ring-1 ring-bordure">
                    @endif
                    <span class="min-w-0">
                        <span class="block font-display text-lg text-vert">{{ $groupe->nom }}</span>
                        <span class="block text-sm text-gris-texte">{{ $groupe->evenement->nom }} &middot; {{ $groupe->inscriptions_count }} {{ $groupe->inscriptions_count > 1 ? 'participants' : 'participant' }}</span>
                        <span class="block text-sm text-gris-texte">{{ \App\Models\Groupe::MODES[$groupe->mode_paiement] }}</span>
                    </span>
                </a>
            @endforeach
        </div>
    @endif

    @if ($evenement?->inscriptionsOuvertes())
        <form method="POST" action="{{ route('espace.groupes.store') }}" enctype="multipart/form-data" class="rfl-carte max-w-xl p-6">
            @csrf
            <h2 class="font-display text-xl text-vert">{{ $groupes->isEmpty() ? 'Créer mon groupe' : 'Créer un autre groupe' }}</h2>
            <p class="mt-1 mb-5 text-sm text-gris-texte">Pour {{ $evenement->nom }}, le {{ $evenement->date_evenement->translatedFormat('j F Y') }}.</p>

            <label for="nom" class="rfl-label">Nom du groupe</label>
            <input id="nom" name="nom" value="{{ old('nom') }}" required maxlength="150" placeholder="Ex : Lycée Jules-Verne, 2nde B" class="rfl-champ">
            @error('nom') <p class="rfl-erreur">{{ $message }}</p> @enderror

            <fieldset class="mt-5">
                <legend class="rfl-label">Qui paie les inscriptions ?</legend>
                <div class="space-y-2">
                    @foreach (\App\Models\Groupe::MODES as $valeur => $libelle)
                        <label class="flex items-start gap-3 rounded-2xl border-2 border-bordure px-4 py-3 text-sm has-[:checked]:border-vert has-[:checked]:bg-vert-clair">
                            <input type="radio" name="mode_paiement" value="{{ $valeur }}" @checked(old('mode_paiement', \App\Models\Groupe::INDIVIDUEL) === $valeur) class="mt-0.5 h-4 w-4 border-bordure text-vert focus:ring-vert">
                            <span>
                                <span class="block font-bold text-vert-sombre">{{ $libelle }}</span>
                                <span class="block text-gris-texte">{{ $valeur === \App\Models\Groupe::CENTRALISE ? 'Les participants remplissent leurs documents, sans rien payer. Tu règles ensuite tout le monde en une fois.' : 'Chacun remplit ses documents et paie à la fin, depuis le lien reçu par email.' }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                <p class="mt-2 text-xs text-gris-texte">Ce choix ne se change plus une fois le groupe créé.</p>
                @error('mode_paiement') <p class="rfl-erreur">{{ $message }}</p> @enderror
            </fieldset>

            <label for="logo" class="mt-5 rfl-label">Logo <span class="font-normal text-gris-texte">(facultatif : il figure sur le billet de chacun)</span></label>
            <input id="logo" name="logo" type="file" accept="image/jpeg,image/png,image/webp" class="block w-full text-sm text-vert-sombre file:mr-3 file:rounded-full file:border-0 file:bg-vert-clair file:px-4 file:py-2 file:text-vert">
            @error('logo') <p class="rfl-erreur">{{ $message }}</p> @enderror

            <button type="submit" class="mt-6 rfl-btn">Créer le groupe</button>
        </form>
    @else
        <p class="rfl-alerte text-sm">Les inscriptions ne sont pas ouvertes en ce moment : la création de groupe reviendra avec elles.</p>
    @endif
</x-espace-shell>
