{{-- Onglet « Page vitrine » (lot E) : textes, photos et partenaires de la page publique. --}}
@php
    use App\Models\Evenement;
    $textes = $errors->getBag('vitrine');
@endphp
<div class="grid gap-6 xl:grid-cols-2">
    <form method="POST" action="{{ route('admin.vitrine.textes', $evenement) }}" class="rfl-carte space-y-4 p-6 xl:row-span-2">
        @csrf
        @method('PUT')
        <fieldset @disabled(! $peutModifier) class="space-y-4">
            <legend class="mb-1 font-display text-vert">Textes</legend>
            <p class="text-sm text-gris-texte">Laisse un champ vide pour garder le texte par défaut, affiché en gris.</p>
            <x-admin.champ name="accroche" label="Titre du haut de page" sac="vitrine" :value="$evenement->accroche" maxlength="150" :placeholder="Evenement::VITRINE_DEFAUTS['accroche']" />
            <x-admin.champ name="presentation" label="Présentation" sac="vitrine">
                <textarea id="vitrine-presentation" name="presentation" rows="3" maxlength="600" placeholder="{{ Evenement::VITRINE_DEFAUTS['presentation'] }}" class="rfl-champ-compact">{{ $textes->any() ? old('presentation', $evenement->presentation) : $evenement->presentation }}</textarea>
            </x-admin.champ>
            <x-admin.champ name="texte_cause" label="Texte « Pourquoi on court »" sac="vitrine">
                <textarea id="vitrine-texte_cause" name="texte_cause" rows="5" maxlength="2000" placeholder="{{ Evenement::VITRINE_DEFAUTS['texte_cause'] }}" class="rfl-champ-compact">{{ $textes->any() ? old('texte_cause', $evenement->texte_cause) : $evenement->texte_cause }}</textarea>
            </x-admin.champ>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-admin.champ name="lieu" label="Lieu" sac="vitrine" :value="$evenement->lieu" maxlength="100" :placeholder="Evenement::VITRINE_DEFAUTS['lieu']" />
                <x-admin.champ name="chiffre_cle" label="Chiffre clé « L'an dernier »" sac="vitrine" :value="$evenement->chiffre_cle" maxlength="60" :placeholder="Evenement::VITRINE_DEFAUTS['chiffre_cle']" />
            </div>
        </fieldset>
        @if ($peutModifier)
            <button type="submit" class="rfl-btn w-full px-5 py-2.5 text-sm">Enregistrer les textes</button>
        @endif
        <a href="{{ route('home') }}" target="_blank" rel="noopener" class="block text-center text-sm rfl-lien">Voir la page publique</a>
    </form>

    {{-- Photos --}}
    <div class="rfl-carte p-6">
        <h2 class="font-display text-vert">Photos</h2>
        <p class="mt-1 mb-4 text-sm text-gris-texte">La première s'affiche dans le cercle « Pourquoi on court », les suivantes dans la galerie « En images ». Des personnes réelles, des moments de partage, des images lumineuses (charte).</p>

        <div class="space-y-3">
            @forelse ($evenement->photosVitrine as $photo)
                <div class="flex flex-wrap items-center gap-3 rounded-2xl bg-fond p-3">
                    <img src="{{ route('vitrine.photo', $photo) }}" alt="{{ $photo->legende }}" class="h-16 w-16 shrink-0 rounded-2xl object-cover">
                    @if ($peutModifier)
                        <form method="POST" action="{{ route('admin.vitrine.photos.update', $photo) }}" class="flex min-w-0 flex-1 flex-wrap items-end gap-2">
                            @csrf
                            @method('PUT')
                            <label class="min-w-40 flex-1 text-xs text-gris-texte">Légende
                                <input name="legende" value="{{ $photo->legende }}" required maxlength="200" class="rfl-champ-compact">
                            </label>
                            <label class="w-20 text-xs text-gris-texte">Ordre
                                <input name="ordre" type="number" min="0" max="255" value="{{ $photo->ordre }}" class="rfl-champ-compact">
                            </label>
                            <button type="submit" class="rfl-btn-secondaire px-3 py-1.5 text-sm">OK</button>
                        </form>
                        <form method="POST" action="{{ route('admin.vitrine.photos.destroy', $photo) }}" onsubmit="return confirm('Supprimer cette photo ?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-sm font-bold text-erreur hover:underline">Supprimer</button>
                        </form>
                    @else
                        <p class="text-sm">{{ $photo->legende }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gris-texte">Aucune photo : le cercle garde son texte provisoire.</p>
            @endforelse
        </div>

        @if ($peutModifier)
            <form method="POST" action="{{ route('admin.vitrine.photos.store', $evenement) }}" enctype="multipart/form-data" class="mt-5 space-y-3 border-t border-bordure pt-5">
                @csrf
                <x-admin.champ name="photo" label="Nouvelle photo (JPG, PNG ou WebP, 5 Mo max.)" type="file" sac="photo" accept="image/jpeg,image/png,image/webp" required />
                <x-admin.champ name="legende" label="Légende" sac="photo" maxlength="200" required placeholder="Ex : départ de la marche, édition 2026" />
                <button type="submit" class="rfl-btn px-5 py-2.5 text-sm">Ajouter la photo</button>
            </form>
        @endif
    </div>

    {{-- Partenaires --}}
    <div class="rfl-carte p-6">
        <h2 class="font-display text-vert">Partenaires</h2>
        <p class="mt-1 mb-4 text-sm text-gris-texte">Leur logo, avec un lien vers leur site, dans le bandeau « Ils nous soutiennent ».</p>

        <div class="space-y-3">
            @forelse ($evenement->partenaires as $partenaire)
                @php $sac = $errors->getBag("partenaire{$partenaire->id_partenaire}"); @endphp
                <div class="rounded-2xl bg-fond p-3">
                    <div class="flex items-center gap-3">
                        <img src="{{ route('partenaires.logo', $partenaire) }}" alt="Logo de {{ $partenaire->nom }}" class="h-12 w-20 shrink-0 rounded-xl bg-white object-contain p-1">
                        <p class="min-w-0 truncate text-sm font-bold">{{ $partenaire->nom }}</p>
                    </div>
                    @if ($peutModifier)
                        <form method="POST" action="{{ route('admin.vitrine.partenaires.update', $partenaire) }}" enctype="multipart/form-data" class="mt-3 grid gap-2 sm:grid-cols-[1fr_1fr_5rem]">
                            @csrf
                            @method('PUT')
                            <input name="nom" value="{{ $partenaire->nom }}" required maxlength="150" aria-label="Nom" class="rfl-champ-compact">
                            <input name="lien" type="url" value="{{ $partenaire->lien }}" maxlength="255" placeholder="https://…" aria-label="Lien" class="rfl-champ-compact">
                            <input name="ordre" type="number" min="0" max="255" value="{{ $partenaire->ordre }}" aria-label="Ordre" class="rfl-champ-compact">
                            <input name="logo" type="file" accept="image/jpeg,image/png,image/webp" aria-label="Nouveau logo" class="text-xs sm:col-span-2">
                            <button type="submit" class="rfl-btn-secondaire px-3 py-1.5 text-sm">OK</button>
                        </form>
                        @if ($sac->any())<p class="rfl-erreur">{{ $sac->first() }}</p>@endif
                        <form method="POST" action="{{ route('admin.vitrine.partenaires.destroy', $partenaire) }}" onsubmit="return confirm('Retirer {{ $partenaire->nom }} des partenaires ?')" class="mt-2">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-sm font-bold text-erreur hover:underline">Retirer</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gris-texte">Aucun partenaire : le bandeau n'apparaît pas.</p>
            @endforelse
        </div>

        @if ($peutModifier)
            <form method="POST" action="{{ route('admin.vitrine.partenaires.store', $evenement) }}" enctype="multipart/form-data" class="mt-5 space-y-3 border-t border-bordure pt-5">
                @csrf
                <x-admin.champ name="nom" label="Nom" sac="partenaire" maxlength="150" required />
                <x-admin.champ name="logo" label="Logo (JPG, PNG ou WebP, 5 Mo max.)" type="file" sac="partenaire" accept="image/jpeg,image/png,image/webp" required />
                <x-admin.champ name="lien" label="Lien (facultatif)" type="url" sac="partenaire" maxlength="255" placeholder="https://…" />
                <button type="submit" class="rfl-btn px-5 py-2.5 text-sm">Ajouter le partenaire</button>
            </form>
        @endif
    </div>
</div>
