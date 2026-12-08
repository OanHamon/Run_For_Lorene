<!DOCTYPE html>
<html lang="fr">
<head>
    @include('partials.head', ['title' => 'Run For Lorène'.($evenement ? ' · '.$evenement->nom : '')])
</head>
<body class="bg-white font-sans text-vert-sombre antialiased">
    @include('partials.bandeau-beta')

    <header class="bg-white">
        <div class="mx-auto flex max-w-6xl items-center justify-between gap-6 px-5 py-4 sm:px-8">
            <a href="{{ route('home') }}" class="shrink-0 p-1">
                <img src="/images/logo-run-for-lorene.svg" alt="Run For Lorène, retour à l'accueil" class="h-16 w-auto">
            </a>

            <nav class="hidden items-center gap-7 font-display text-vert lg:flex" aria-label="Sections de la page">
                <a href="#epreuves" class="underline-offset-4 hover:underline">Les épreuves</a>
                <a href="#cause" class="underline-offset-4 hover:underline">La cause</a>
                <a href="{{ route('benevoles') }}" class="underline-offset-4 hover:underline">Bénévoles</a>
                <a href="{{ route('textes.show', 'reglement') }}" target="_blank" rel="noopener" class="underline-offset-4 hover:underline">Règlement</a>
                <a href="#contact" class="underline-offset-4 hover:underline">Contact</a>
            </nav>

            <div class="flex items-center gap-3 sm:gap-4">
                @auth
                    <a href="{{ route('espace') }}" class="rfl-btn px-5 py-2.5">Mon espace</a>
                @else
                    <a href="{{ route('login') }}" class="font-display text-vert underline-offset-4 hover:underline">Se connecter</a>
                    <a href="{{ route('inscription.tunnel') }}" class="rfl-btn px-5 py-2.5">S'inscrire</a>
                @endauth
            </div>
        </div>
    </header>

    {{-- Héro : aplat vert profond, la date en moutarde comme dans le bloc événement des signatures de la charte. --}}
    <section id="evenement" class="relative overflow-hidden bg-vert text-white">
        <div class="mx-auto grid max-w-6xl gap-12 px-5 pt-14 pb-24 sm:px-8 md:grid-cols-[1.15fr_1fr] md:items-center md:pt-20 md:pb-32">
            <div>
                <div class="flex items-end gap-4">
                    <p class="font-display leading-none">
                        <span class="block text-7xl text-moutarde sm:text-8xl">{{ $evenement?->date_evenement->format('d') ?? '03' }}</span>
                    </p>
                    <p class="pb-1.5 font-display leading-tight">
                        <span class="block text-2xl text-moutarde">{{ $evenement?->date_evenement->translatedFormat('F') ?? 'avril' }}</span>
                        <span class="block tracking-[0.3em] text-white/90">{{ $evenement?->date_evenement->format('Y') ?? '2027' }}</span>
                    </p>
                    <p class="mb-1.5 ml-2 border-l-2 border-vert-doux pl-4 leading-snug text-white/90">
                        {{ ucfirst($evenement?->date_evenement->translatedFormat('l') ?? 'samedi') }} à {{ $evenement?->vitrine('lieu') ?? 'Nantes' }}<br>3<sup>e</sup> édition
                    </p>
                </div>

                <h1 class="mt-8 font-display text-4xl leading-[1.15] sm:text-5xl">{{ $evenement?->vitrine('accroche') ?? \App\Models\Evenement::VITRINE_DEFAUTS['accroche'] }}</h1>
                <p class="mt-6 max-w-md text-lg leading-relaxed text-white/90">{{ $evenement?->vitrine('presentation') ?? \App\Models\Evenement::VITRINE_DEFAUTS['presentation'] }}</p>

                <div class="mt-9 flex flex-wrap items-center gap-3">
                    <a href="{{ route('inscription.tunnel') }}" class="rfl-btn-moutarde text-lg">Je m'inscris</a>
                    <a href="#cause" class="inline-flex items-center rounded-full border-2 border-white/70 px-7 py-3 font-display text-white hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">Faire un don</a>
                </div>

                <p class="mt-7 text-white/85">Déjà inscrit(e) ? <a href="{{ route('espace') }}" class="font-bold text-white underline decoration-moutarde decoration-2 underline-offset-4">Retrouve ton espace</a></p>
            </div>

            {{-- Le logo couleur ne se pose pas sur du vert : il vit dans le disque blanc, comme dans les diaporamas de la charte. --}}
            <div class="relative mx-auto w-full max-w-[250px] sm:max-w-[340px] md:max-w-[400px]">
                <img src="/images/etoile-filante.png" alt="" class="pointer-events-none absolute -top-8 -left-12 w-36 sm:-top-10 sm:-left-16 sm:w-56" aria-hidden="true">
                <x-charte.cercle arc="border-vert-doux">
                    <img src="/images/logo-run-for-lorene.svg" alt="Run For Lorène" class="w-[68%]">
                </x-charte.cercle>
            </div>
        </div>

        <x-charte.colline class="absolute inset-x-0 -bottom-px h-12 text-white sm:h-20" />
    </section>

    {{-- L'essentiel en quatre repères, chacun avec son picto de la charte. --}}
    <section class="bg-white" aria-label="L'essentiel">
        <dl class="mx-auto grid max-w-6xl grid-cols-1 gap-x-8 gap-y-7 px-5 pt-4 pb-14 sm:grid-cols-2 sm:px-8 lg:grid-cols-4">
            <div class="flex items-center gap-4">
                <img src="/images/pictos/soleil.png" alt="" class="h-14 w-14 shrink-0">
                <div><dt class="text-gris-texte">Quand</dt><dd class="font-display text-lg text-vert">{{ ucfirst($evenement?->date_evenement->translatedFormat('l j F Y') ?? 'samedi 3 avril 2027') }}</dd></div>
            </div>
            <div class="flex items-center gap-4">
                <img src="/images/pictos/evenement.png" alt="" class="h-14 w-14 shrink-0">
                <div><dt class="text-gris-texte">Où</dt><dd class="font-display text-lg text-vert">{{ $evenement?->vitrine('lieu') ?? 'Nantes' }}</dd></div>
            </div>
            <div class="flex items-center gap-4">
                <img src="/images/pictos/collectif.png" alt="" class="h-14 w-14 shrink-0">
                <div><dt class="text-gris-texte">Format</dt><dd class="font-display text-lg text-vert">{{ $courses->isNotEmpty() ? $courses->count().' '.($courses->count() > 1 ? 'épreuves' : 'épreuve').', sans chrono' : 'Sans chrono' }}</dd></div>
            </div>
            <div class="flex items-center gap-4">
                <img src="/images/pictos/don.png" alt="" class="h-14 w-14 shrink-0">
                <div><dt class="text-gris-texte">L'an dernier</dt><dd class="font-display text-lg text-vert">{{ $evenement?->vitrine('chiffre_cle') ?? \App\Models\Evenement::VITRINE_DEFAUTS['chiffre_cle'] }}</dd></div>
            </div>
        </dl>
    </section>

    <section id="epreuves" class="bg-fond py-16 sm:py-20">
        <div class="mx-auto max-w-6xl px-5 sm:px-8">
            <div class="mb-8 flex flex-wrap items-end justify-between gap-5">
                <div>
                    <h2 class="rfl-ruban text-2xl">Les épreuves</h2>
                    <p class="mt-4 text-lg text-vert-sombre">Choisis ton format : chacun avance à son rythme.</p>
                </div>
                <div class="flex flex-wrap gap-3">
                    @if ($ouvert)<a href="{{ route('groupes') }}" class="rfl-btn-secondaire px-5 py-2.5">Inscrire un groupe</a>@endif
                    <a href="{{ route('textes.show', 'reglement') }}" target="_blank" rel="noopener" class="rfl-btn-secondaire px-5 py-2.5">Lire le règlement (PDF)</a>
                </div>
            </div>

            <div class="rounded-[28px] bg-white px-2 py-2 ring-1 ring-bordure">
                <table class="w-full text-left max-md:block">
                    <thead class="text-sm text-gris-texte max-md:hidden">
                        <tr>
                            <th class="px-6 pt-4 pb-3 font-normal">Épreuve</th>
                            <th class="px-6 pt-4 pb-3 font-normal">Départ</th>
                            <th class="px-6 pt-4 pb-3 font-normal">Public</th>
                            <th class="px-6 pt-4 pb-3 font-normal">Tarif</th>
                            <th class="px-6 pt-4 pb-3 font-normal">Places</th>
                            <th class="px-6 pt-4 pb-3"><span class="sr-only">Action</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-bordure md:border-t md:border-bordure max-md:block">
                        @forelse ($courses as $course)
                            @php
                                $restantes = $course->placesRestantes();
                                $complet = $restantes !== null && $restantes <= 0;
                                $prix = $course->tarifs->filter(fn ($t) => $t->valide_du->lte(today()) && $t->valide_au->gte(today()))->min('montant');
                                $prix = $prix !== null ? (float) $prix + ($supplement ?? 0) : null;
                                $public = match (true) {
                                    $course->age_min && $course->age_max => "{$course->age_min} à {$course->age_max} ans",
                                    (bool) $course->age_min => "Dès {$course->age_min} ans",
                                    (bool) $course->age_max => "Jusqu'à {$course->age_max} ans",
                                    default => 'Tout public',
                                };
                            @endphp
                            <tr @class(['opacity-50' => $complet, 'max-md:grid max-md:grid-cols-2 max-md:gap-x-4 max-md:gap-y-1 max-md:px-4 max-md:py-5'])>
                                <td class="px-6 py-4 max-md:col-span-2 max-md:p-0">
                                    <p class="font-display text-lg text-vert">{{ $course->nom }}</p>
                                    @if ($course->distance)<p class="text-gris-texte">{{ rtrim(rtrim(number_format((float) $course->distance, 2, ',', ''), '0'), ',') }} km</p>@endif
                                    @if ($course->aUnParcours())
                                        <a href="{{ route('parcours.show', $course) }}" target="_blank" rel="noopener" class="rfl-lien text-sm">Voir le parcours (PDF)</a>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-vert-sombre max-md:p-0"><span class="text-gris-texte md:hidden">Départ </span>{{ \Illuminate\Support\Carbon::parse($course->heure_depart)->format('G\hi') }}</td>
                                <td class="px-6 py-4 text-vert-sombre max-md:p-0">{{ $public }}</td>
                                <td class="px-6 py-4 font-bold max-md:p-0 {{ $complet ? 'text-vert-sombre' : 'text-vert' }}">{{ $prix !== null ? number_format((float) $prix, fmod((float) $prix, 1.0) == 0.0 ? 0 : 2, ',', ' ').' €' : '–' }}@if ($prix !== null && ($supplement ?? 0) > 0)<span class="block text-xs font-normal text-gris-texte">t-shirt inclus</span>@endif</td>
                                <td class="px-6 py-4 text-vert-sombre max-md:p-0">
                                    @if ($complet)
                                        Complet
                                    @elseif ($restantes === null)
                                        Sans limite
                                    @elseif ($restantes <= 10 || $restantes / max($course->quota, 1) < 0.2)
                                        <span class="rfl-surligne bg-moutarde/25 font-bold text-vert-sombre">Plus que {{ $restantes }} {{ $restantes > 1 ? 'places' : 'place' }} !</span>
                                    @else
                                        {{ $restantes }} places
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-right max-md:col-span-2 max-md:p-0 max-md:pt-3 max-md:text-left">
                                    @if ($complet)
                                        <span class="inline-block rounded-full bg-bordure px-5 py-2 font-display text-sm text-gris-texte">Complet</span>
                                    @elseif ($ouvert && $course->inscriptionsOuvertes())
                                        <a href="{{ route('inscription.tunnel') }}" class="rfl-btn px-5 py-2 text-sm">Choisir</a>
                                    @elseif ($ouvert && $course->pasEncoreOuverte())
                                        <span class="text-sm text-gris-texte">Ouvre le {{ $course->ouvertureEffective()->translatedFormat('j F') }}</span>
                                    @elseif ($ouvert)
                                        <span class="inline-block rounded-full bg-bordure px-5 py-2 font-display text-sm text-gris-texte">Inscriptions closes</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr class="max-md:block"><td colspan="6" class="max-md:block px-6 py-10 text-center text-gris-texte">Les épreuves seront bientôt annoncées.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <p class="mt-5 text-gris-texte">L'âge pris en compte est celui du participant le jour de l'événement.</p>
        </div>
    </section>

    <section id="cause" class="bg-white py-16 sm:py-24">
        <div class="mx-auto grid max-w-6xl gap-14 px-5 sm:px-8 md:grid-cols-2 md:items-center">
            <div class="mx-auto w-full max-w-[260px] sm:max-w-[380px]">
                <x-charte.cercle disque="bg-vert-clair" arc="border-moutarde">
                    @if ($photo = $photos->first())
                        <img src="{{ route('vitrine.photo', $photo) }}" alt="{{ $photo->legende }}" class="h-full w-full object-cover">
                    @else
                        <span class="px-10 text-center text-vert">Photo de l'édition précédente</span>
                    @endif
                </x-charte.cercle>
            </div>

            <div>
                <h2 class="rfl-ruban text-2xl">Pourquoi on court</h2>
                <p class="mt-6 text-lg leading-relaxed whitespace-pre-line text-vert-sombre">{{ $evenement?->vitrine('texte_cause') ?? \App\Models\Evenement::VITRINE_DEFAUTS['texte_cause'] }}</p>

                <ul class="mt-8 grid gap-5 sm:grid-cols-3">
                    <li class="flex items-center gap-3 sm:flex-col sm:items-start">
                        <img src="/images/pictos/ecoute.png" alt="" class="h-12 w-12">
                        <span class="font-display text-vert">Sensibiliser</span>
                    </li>
                    <li class="flex items-center gap-3 sm:flex-col sm:items-start">
                        <img src="/images/pictos/protection.png" alt="" class="h-12 w-12">
                        <span class="font-display text-vert">Prévenir</span>
                    </li>
                    <li class="flex items-center gap-3 sm:flex-col sm:items-start">
                        <img src="/images/pictos/solidarite.png" alt="" class="h-12 w-12">
                        <span class="font-display text-vert">Créer du lien</span>
                    </li>
                </ul>

                <div class="mt-10 flex flex-wrap items-center gap-x-6 gap-y-4">
                    <a href="{{ route('inscription.tunnel', ['don' => 1]) }}" class="rfl-btn">Faire un don</a>
                    <a href="https://effervescence-jeunes.fr/" class="rfl-lien">Découvrir l'association</a>
                </div>

                <img src="/images/logo-effervescence-jeunes.png" alt="Effervescence Jeunes" class="mt-12 h-20 w-auto">
            </div>
        </div>
    </section>

    {{-- Galerie (lot E) : les photos suivantes de l'admin --}}
    @if ($photos->count() > 1)
        <section id="en-images" class="bg-fond py-16 sm:py-20">
            <div class="mx-auto max-w-6xl px-5 sm:px-8">
                <h2 class="rfl-ruban text-2xl">En images</h2>
                <div class="mt-8 grid grid-cols-2 gap-4 md:grid-cols-3">
                    @foreach ($photos->skip(1) as $photo)
                        <figure class="overflow-hidden rounded-3xl bg-white ring-1 ring-bordure">
                            <img src="{{ route('vitrine.photo', $photo) }}" alt="{{ $photo->legende }}" loading="lazy" class="aspect-[4/3] w-full object-cover">
                            <figcaption class="px-4 py-3 text-sm text-gris-texte">{{ $photo->legende }}</figcaption>
                        </figure>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    {{-- Partenaires (lot E) --}}
    @if ($partenaires->isNotEmpty())
        <section id="partenaires" class="bg-white pt-14 pb-24 sm:pt-16 sm:pb-28" aria-labelledby="titre-partenaires">
            <div class="mx-auto max-w-6xl px-5 sm:px-8">
                <h2 id="titre-partenaires" class="rfl-ruban text-2xl">Ils nous soutiennent</h2>
                <ul class="mt-8 grid grid-cols-2 gap-4 sm:flex sm:flex-wrap sm:items-center sm:gap-6">
                    @foreach ($partenaires as $partenaire)
                        <li>
                            @if ($partenaire->lien)
                                <a href="{{ $partenaire->lien }}" target="_blank" rel="noopener" class="block rounded-2xl p-3 ring-1 ring-bordure hover:ring-vert/50">
                                    <img src="{{ route('partenaires.logo', $partenaire) }}" alt="{{ $partenaire->nom }}" loading="lazy" class="h-16 w-full object-contain sm:w-36">
                                </a>
                            @else
                                <span class="block rounded-2xl p-3 ring-1 ring-bordure">
                                    <img src="{{ route('partenaires.logo', $partenaire) }}" alt="{{ $partenaire->nom }}" loading="lazy" class="h-16 w-full object-contain sm:w-36">
                                </span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    @include('partials.pied-site')

</body>
</html>
