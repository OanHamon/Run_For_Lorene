@php
    use App\Models\Tarif;
    use App\Support\Format;

    $peutModifier = auth()->user()->peutAdmin(3);
    $nouvelle = ! $course->exists;
    $verrouillee = ($engagees ?? 0) > 0;
@endphp
<x-admin-shell :title="$nouvelle ? 'Nouvelle course' : $course->nom">
    <p class="mb-2 text-sm">
        <a href="{{ route('admin.evenements.show', [$evenement, 'onglet' => 'courses']) }}" class="rfl-lien">{{ $evenement->nom }}</a>
    </p>
    <x-admin.titre :titre="$nouvelle ? 'Nouvelle course' : $course->nom" :sous-titre="$nouvelle ? null : ($inscriptions.' inscription(s) sur cette course')">
        @if (! $nouvelle && $peutModifier && $inscriptions === 0)
            <form method="POST" action="{{ route('admin.courses.destroy', $course) }}" onsubmit="return confirm('Supprimer cette course et ses tarifs ?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="rfl-btn-secondaire px-4 py-2 text-sm">Supprimer la course</button>
            </form>
        @endif
    </x-admin.titre>

    <div class="grid gap-6 xl:grid-cols-5">
        <form method="POST" action="{{ $nouvelle ? route('admin.courses.store', $evenement) : route('admin.courses.update', $course) }}" enctype="multipart/form-data" class="rfl-carte p-6 xl:col-span-3">
            @csrf
            @unless ($nouvelle) @method('PUT') @endunless
            <fieldset @disabled(! $peutModifier)>
                <legend class="mb-4 font-display text-vert">Course</legend>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.champ name="nom" label="Nom" :value="$course->nom" required maxlength="100" />
                    <x-admin.champ name="couleur" label="Couleur de la course" type="color" :value="$course->couleur ?? \App\Models\Course::COULEUR_DEFAUT" required class="[&_input]:h-11 [&_input]:w-24 [&_input]:cursor-pointer [&_input]:p-1" aide="Repère du jour J : bracelet, dossard, scan." />
                    <x-admin.champ name="heure_depart" label="Heure de départ" type="time" :value="$course->heure_depart ? substr($course->heure_depart, 0, 5) : null" required />
                    <x-admin.champ name="distance" label="Distance (km, facultatif)" type="number" step="0.01" min="0" :value="$course->distance" />
                    <x-admin.champ name="age_min" label="Âge minimum" type="number" min="0" max="120" :value="$course->age_min" :readonly="$verrouillee" :aide="$verrouillee ? 'Figé : la course a des inscrits.' : 'Vide : pas de minimum. Âge le jour de l\'événement.'" />
                    <x-admin.champ name="age_max" label="Âge maximum" type="number" min="0" max="120" :value="$course->age_max" :readonly="$verrouillee" :aide="$verrouillee ? 'Figé : la course a des inscrits.' : 'Vide : pas de maximum.'" />
                    <x-admin.champ name="quota" label="Quota" type="number" :min="max(1, $engagees ?? 0)" :value="$course->quota" :aide="$verrouillee ? 'Vide : places illimitées. Au moins '.$engagees.' (inscrits actuels).' : 'Vide : places illimitées.'" class="sm:col-span-2" />
                    <x-admin.champ name="dossard_debut" label="Premier dossard" type="number" min="1" :value="$course->dossard_debut" />
                    <x-admin.champ name="dossard_fin" label="Dernier dossard" type="number" min="1" :value="$course->dossard_fin" aide="Attribués dans l'ordre à la validation. Au moins autant de numéros que de places." />
                </div>
            </fieldset>

            <fieldset @disabled(! $peutModifier) class="mt-6 border-t border-bordure pt-6">
                <legend class="mb-1 font-display text-vert">Inscriptions à cette course</legend>
                <p class="mb-4 text-xs text-gris-texte">
                    Laisse vide pour suivre l'événement : du {{ $evenement->ouverture->format('d/m/Y H:i') }} au {{ $evenement->fermeture->format('d/m/Y H:i') }}.
                </p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-admin.champ name="ouverture" label="Ouverture (facultatif)" type="datetime-local" :value="$course->ouverture?->format('Y-m-d\TH:i')"
                        :min="$evenement->ouverture->format('Y-m-d\TH:i')" :max="$evenement->fermeture->format('Y-m-d\TH:i')" />
                    <x-admin.champ name="fermeture" label="Fermeture (facultatif)" type="datetime-local" :value="$course->fermeture?->format('Y-m-d\TH:i')"
                        :min="$evenement->ouverture->format('Y-m-d\TH:i')" :max="$evenement->fermeture->format('Y-m-d\TH:i')" />
                </div>
            </fieldset>

            <fieldset @disabled(! $peutModifier) class="mt-6 border-t border-bordure pt-6">
                <legend class="mb-1 font-display text-vert">Parcours</legend>
                <p class="mb-4 text-xs text-gris-texte">Le plan en PDF (10 Mo maximum), proposé sur la page de l'événement et au choix de l'épreuve.</p>
                @if ($course->aUnParcours())
                    <p class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                        <a href="{{ route('parcours.show', $course) }}" target="_blank" rel="noopener" class="rfl-lien">Voir le parcours actuel (PDF)</a>
                        <label class="inline-flex items-center gap-2 text-vert-sombre">
                            <input type="checkbox" name="retirer_parcours" value="1" class="h-4 w-4 rounded border-bordure text-vert focus:ring-vert">
                            Retirer le PDF
                        </label>
                    </p>
                @endif
                <x-admin.champ name="parcours" :label="$course->aUnParcours() ? 'Remplacer par un nouveau PDF' : 'Fichier PDF'" type="file" accept="application/pdf,.pdf" />
            </fieldset>
            @if (! $nouvelle && ($avertissement = $course->avertissementDossards()))
                <p class="mt-4 rfl-alerte text-sm" role="status">{{ $avertissement }}</p>
            @endif
            @if ($peutModifier)
                <div class="mt-6 flex justify-end">
                    <button type="submit" class="rfl-btn px-6 py-3">{{ $nouvelle ? 'Créer la course' : 'Enregistrer' }}</button>
                </div>
            @endif
        </form>

        @unless ($nouvelle)
            <div class="space-y-6 xl:col-span-2">
                @if ($trous->isNotEmpty())
                    <div class="rfl-alerte" role="alert">
                        <p class="font-display text-vert">Tarifs à compléter</p>
                        <p class="mt-1 text-sm text-gris-texte">Pendant ces périodes, la course ne peut pas être vendue à ces âges :</p>
                        <ul class="mt-2 list-disc space-y-0.5 pl-5 text-sm">
                            @foreach ($trous as $trou)
                                <li>{{ ucfirst(\App\Services\Admin\ControleTarifs::libelle($trou)) }}</li>
                            @endforeach
                        </ul>
                    </div>
                @else
                    <p class="rfl-alerte-info text-sm text-vert" role="status">Tarifs complets : un tarif pour chaque âge, chaque jour, de l'ouverture à la fermeture des inscriptions.</p>
                @endif

                <div class="rfl-carte overflow-hidden">
                    <h2 class="px-6 py-4 font-display text-vert">Tarifs</h2>
                    <table class="rfl-tableau">
                        <thead><tr><th>Tarif</th><th>Période</th><th class="text-right">Montant</th></tr></thead>
                        <tbody>
                            @forelse ($course->tarifs as $tarif)
                                <tr class="relative hover:bg-fond/60">
                                    <td class="font-bold">
                                        <a href="{{ route('admin.tarifs.edit', $tarif) }}" class="after:absolute after:inset-0">{{ $tarif->libelle }}</a>
                                        <span class="block text-xs font-normal text-gris-texte">{{ \App\Services\Admin\ControleTarifs::libelleAges($tarif->age_min, $tarif->age_max) }}</span>
                                    </td>
                                    <td class="text-gris-texte">{{ $tarif->valide_du->format('d/m/Y') }} → {{ $tarif->valide_au->format('d/m/Y') }}</td>
                                    <td class="text-right font-bold">{{ Format::euros($tarif->montant) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-gris-texte">Aucun tarif : la course n'est pas proposée.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($peutModifier)
                    <form method="POST" action="{{ route('admin.tarifs.store', $course) }}" class="rfl-carte p-6">
                        @csrf
                        <h2 class="mb-1 font-display text-vert">Ajouter un tarif</h2>
                        @if ($trous->isNotEmpty())
                            <p class="mb-4 text-xs text-gris-texte">Prérempli pour combler le premier trou.</p>
                        @else
                            <div class="mb-4"></div>
                        @endif
                        @include('admin.tarifs._champs', ['tarif' => $nouveauTarif, 'sac' => 'tarif'])
                        <button type="submit" class="mt-5 rfl-btn w-full px-5 py-2.5 text-sm">Ajouter le tarif</button>
                    </form>
                @endif
            </div>
        @endunless
    </div>
</x-admin-shell>
