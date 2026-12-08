@php
    use App\Models\Groupe;

    $euros = fn ($m) => number_format((float) $m, fmod((float) $m, 1.0) == 0.0 ? 0 : 2, ',', ' ').' €';
    $badges = [
        Groupe::A_COMPLETER => 'bg-bordure text-gris-texte',
        Groupe::PRET => 'bg-moutarde/20 text-vert-sombre',
        Groupe::A_PAYER_PAR_LUI => 'bg-moutarde/20 text-vert-sombre',
        Groupe::EN_PAIEMENT => 'bg-moutarde/20 text-vert-sombre',
        Groupe::INSCRIT => 'bg-vert-clair text-vert',
        Groupe::INCOMPLET => 'bg-erreur-fond text-erreur',
        Groupe::ANNULE => 'bg-bordure text-gris-texte',
    ];
    $avancements = $groupe->inscriptions->map(fn ($i) => Groupe::avancement($i));
    $ouvert = $groupe->evenement->inscriptionsOuvertes();
@endphp
<x-espace-shell :title="$groupe->nom">
    <p class="mb-2 text-sm"><a href="{{ route('espace.groupes') }}" class="rfl-lien">Mes groupes</a></p>
    <div class="mb-6 flex flex-wrap items-center gap-4">
        @if ($groupe->aUnLogo())
            <img src="{{ route('espace.groupes.logo', $groupe) }}" alt="Logo de {{ $groupe->nom }}" class="h-16 w-16 rounded-2xl object-contain ring-1 ring-bordure">
        @endif
        <div>
            <h1 class="font-display text-3xl text-vert">{{ $groupe->nom }}</h1>
            <p class="mt-1 text-sm text-gris-texte">{{ $groupe->evenement->nom }} &middot; {{ Groupe::MODES[$groupe->mode_paiement] }}</p>
        </div>
    </div>

    @if (session('erreur'))
        <p class="mb-6 rfl-alerte-erreur" role="alert">{{ session('erreur') }}</p>
    @endif
    @if (session('statut'))
        <p class="mb-6 rfl-alerte-info text-sm text-vert" role="status">{{ session('statut') }}</p>
    @endif

    {{-- Avancement --}}
    <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ([['Participants', $groupe->inscriptions->count()], ['Inscrits', $avancements->filter(fn ($a) => $a === Groupe::INSCRIT)->count()], ['Documents à compléter', $avancements->filter(fn ($a) => $a === Groupe::A_COMPLETER)->count()], [$groupe->centralise() ? 'Prêts à régler' : 'Paiement attendu', $avancements->filter(fn ($a) => in_array($a, [Groupe::PRET, Groupe::A_PAYER_PAR_LUI], true))->count()]] as [$libelle, $nombre])
            <div class="rfl-carte px-4 py-3">
                <p class="text-sm text-gris-texte">{{ $libelle }}</p>
                <p class="font-display text-2xl text-vert">{{ $nombre }}</p>
            </div>
        @endforeach
    </div>

    {{-- La structure paie : un seul paiement pour toutes les inscriptions prêtes --}}
    @if ($groupe->centralise() && $pretes->isNotEmpty())
        <form method="POST" action="{{ route('espace.groupes.payer', $groupe) }}" data-envoi-unique class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-3xl bg-vert px-6 py-5 text-white">
            @csrf
            <div>
                <p class="font-display text-lg">{{ $pretes->count() }} {{ $pretes->count() > 1 ? 'inscriptions prêtes' : 'inscription prête' }} à régler</p>
                <p class="text-sm text-white/90">Documents complets. Le paiement valide les inscriptions et chacun reçoit son billet.</p>
            </div>
            <button type="submit" class="rfl-btn-moutarde px-6 py-3">Régler {{ $euros($aRegler) }}</button>
        </form>
    @endif

    <div class="rfl-carte mb-8 overflow-hidden">
        <h2 class="px-6 pt-5 pb-3 font-display text-xl text-vert">Participants</h2>
        @if ($groupe->inscriptions->isEmpty())
            <p class="px-6 pb-6 text-sm text-gris-texte">Personne pour l'instant : ajoute le premier participant ci-dessous.</p>
        @else
            <ul class="divide-y divide-bordure">
                @foreach ($groupe->inscriptions as $i)
                    @php $avancement = Groupe::avancement($i); @endphp
                    <li class="flex flex-wrap items-center justify-between gap-3 px-6 py-4">
                        <div class="min-w-0">
                            <p class="font-bold text-vert-sombre">{{ $i->participant->user->prenom }} {{ $i->participant->user->nom }}</p>
                            <p class="text-sm text-gris-texte">{{ $i->tarif->course->nom }} &middot; {{ $i->participant->user->email }}@if ($i->dossard) &middot; dossard n° {{ $i->dossard }}@endif</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="rfl-badge {{ $badges[$avancement] }}">{{ Groupe::LIBELLES_AVANCEMENT[$avancement] }}</span>
                            @if ($i->statut === \App\Models\Inscription::BROUILLON)
                                <form method="POST" action="{{ route('espace.groupes.relancer', [$groupe, $i]) }}">
                                    @csrf
                                    <button type="submit" class="text-sm rfl-lien">Renvoyer l'email</button>
                                </form>
                                <form method="POST" action="{{ route('espace.groupes.retirer', [$groupe, $i]) }}" onsubmit="return confirm('Retirer {{ $i->participant->user->prenom }} du groupe ?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-sm font-bold text-erreur hover:underline">Retirer</button>
                                </form>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    @if ($ouvert)
        <form method="POST" action="{{ route('espace.groupes.ajouter', $groupe) }}" class="rfl-carte mb-8 max-w-2xl p-6">
            @csrf
            <h2 class="font-display text-xl text-vert">Ajouter un participant</h2>
            <p class="mt-1 mb-5 text-sm text-gris-texte">Il ou elle reçoit un email pour compléter son inscription{{ $groupe->centralise() ? ' (sans rien payer)' : ' et la régler' }}. Pour un mineur, mets l'email d'un parent.</p>
            @php $erreurs = $errors->getBag('membre'); @endphp
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="prenom" class="rfl-label">Prénom</label>
                    <input id="prenom" name="prenom" value="{{ old('prenom') }}" required maxlength="100" class="rfl-champ">
                    @if ($erreurs->has('prenom'))<p class="rfl-erreur">{{ $erreurs->first('prenom') }}</p>@endif
                </div>
                <div>
                    <label for="nom" class="rfl-label">Nom</label>
                    <input id="nom" name="nom" value="{{ old('nom') }}" required maxlength="100" class="rfl-champ">
                    @if ($erreurs->has('nom'))<p class="rfl-erreur">{{ $erreurs->first('nom') }}</p>@endif
                </div>
                <div>
                    <label for="email" class="rfl-label">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required maxlength="254" class="rfl-champ">
                    @if ($erreurs->has('email'))<p class="rfl-erreur">{{ $erreurs->first('email') }}</p>@endif
                </div>
                <div>
                    <label for="date_naissance" class="rfl-label">Date de naissance</label>
                    <input id="date_naissance" name="date_naissance" type="date" value="{{ old('date_naissance') }}" required min="1900-01-01" max="{{ now()->subDay()->toDateString() }}" class="rfl-champ">
                    @if ($erreurs->has('date_naissance'))<p class="rfl-erreur">{{ $erreurs->first('date_naissance') }}</p>@endif
                </div>
                <div class="sm:col-span-2">
                    <label for="id_course" class="rfl-label">Course</label>
                    <select id="id_course" name="id_course" required class="rfl-champ">
                        <option value="">Choisis une course</option>
                        @foreach ($courses as $course)
                            <option value="{{ $course->id_course }}" @selected((int) old('id_course') === $course->id_course)>{{ $course->nom }}</option>
                        @endforeach
                    </select>
                    @if ($erreurs->has('id_course'))<p class="rfl-erreur">{{ $erreurs->first('id_course') }}</p>@endif
                </div>
            </div>
            <button type="submit" class="mt-6 rfl-btn">Ajouter et envoyer l'email</button>
        </form>
    @endif

    <form method="POST" action="{{ route('espace.groupes.update', $groupe) }}" enctype="multipart/form-data" class="rfl-carte max-w-2xl p-6">
        @csrf
        @method('PUT')
        <h2 class="mb-4 font-display text-xl text-vert">Le groupe</h2>
        <label for="nom-groupe" class="rfl-label">Nom du groupe</label>
        <input id="nom-groupe" name="nom" value="{{ $groupe->nom }}" required maxlength="150" class="rfl-champ">
        <label for="logo" class="mt-4 rfl-label">{{ $groupe->aUnLogo() ? 'Remplacer le logo' : 'Logo' }} <span class="font-normal text-gris-texte">(sur le billet de chacun)</span></label>
        <input id="logo" name="logo" type="file" accept="image/jpeg,image/png,image/webp" class="block w-full text-sm text-vert-sombre file:mr-3 file:rounded-full file:border-0 file:bg-vert-clair file:px-4 file:py-2 file:text-vert">
        <button type="submit" class="mt-5 rfl-btn-secondaire px-5 py-2.5 text-sm">Enregistrer</button>
    </form>
</x-espace-shell>
