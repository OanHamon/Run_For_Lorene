{{-- Champs de l'événement (création et onglet Général). Avec des inscrits : date figée, plus de retour en brouillon. --}}
@php($aDesInscrits = $evenement->aDesInscrits())
<div class="grid gap-5 sm:grid-cols-2">
    <x-admin.champ name="nom" label="Nom" :value="$evenement->nom" required maxlength="150" class="sm:col-span-2" />
    <x-admin.champ name="date_evenement" label="Date de l'événement" type="date" :value="$evenement->date_evenement?->format('Y-m-d')" :min="$evenement->exists ? null : today()->format('Y-m-d')" :readonly="$aDesInscrits" :aide="$aDesInscrits ? 'Figée : l\'événement a des inscrits.' : null" required />
    <x-admin.champ name="statut" label="Statut" :aide="$aDesInscrits ? 'Plus de retour en brouillon : l\'événement a des inscrits.' : 'Seul un événement publié apparaît sur le site.'">
        <select id="statut" name="statut" class="rfl-champ-compact">
            @foreach (\App\Http\Controllers\Admin\EvenementController::STATUTS as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('statut', $evenement->statut) === $valeur) @disabled($aDesInscrits && $valeur === \App\Models\Evenement::BROUILLON)>{{ $libelle }}</option>
            @endforeach
        </select>
    </x-admin.champ>
    <x-admin.champ name="ouverture" label="Ouverture des inscriptions" type="datetime-local" :value="$evenement->ouverture?->format('Y-m-d\TH:i')" required />
    <x-admin.champ name="fermeture" label="Fermeture des inscriptions" type="datetime-local" :value="$evenement->fermeture?->format('Y-m-d\TH:i')" required aide="Chaque course peut avoir ses propres dates, dans cette période (fiche de la course)." />
</div>

<fieldset class="mt-6 border-t border-bordure pt-6">
    <legend class="mb-1 font-display text-vert">Retrait des bracelets et t-shirts</legend>
    <p class="mb-4 text-xs text-gris-texte">Affiché sur la confirmation, l'email et le billet. Laisse vide tant que ce n'est pas fixé.</p>
    <div class="grid gap-5 sm:grid-cols-2">
        <x-admin.champ name="retrait_debut" label="Début" type="datetime-local" :value="$evenement->retrait_debut?->format('Y-m-d\TH:i')" />
        <x-admin.champ name="retrait_fin" label="Fin (facultatif)" type="datetime-local" :value="$evenement->retrait_fin?->format('Y-m-d\TH:i')" />
        <x-admin.champ name="retrait_lieu" label="Lieu (facultatif)" :value="$evenement->retrait_lieu" maxlength="255" class="sm:col-span-2" placeholder="Ex : au village de l'événement" />
    </div>
</fieldset>
