@php use App\Models\Groupe; @endphp
<x-admin-shell title="Groupes">
    <x-admin.titre titre="Groupes" :sous-titre="$evenement?->nom" />

    @if (! $evenement)
        <div class="rfl-carte px-6 py-10 text-center text-gris-texte">Aucun événement.</div>
    @else
        <div class="rfl-carte overflow-hidden">
            <div class="overflow-x-auto">
                <table class="rfl-tableau min-w-[720px]">
                    <thead>
                        <tr><th>Groupe</th><th>Responsable</th><th>Paiement</th><th class="text-right">Participants</th><th class="text-right">Inscrits</th><th class="text-right">À compléter</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($groupes as $groupe)
                            @php $avancements = $groupe->inscriptions->map(fn ($i) => Groupe::avancement($i)); @endphp
                            <tr class="relative hover:bg-fond/60">
                                <td class="font-bold"><a href="{{ route('admin.groupes.show', $groupe) }}" class="after:absolute after:inset-0">{{ $groupe->nom }}</a></td>
                                <td>
                                    {{ $groupe->responsable->name }}
                                    <span class="block text-xs text-gris-texte">{{ $groupe->responsable->email }}</span>
                                </td>
                                <td>{{ $groupe->centralise() ? 'La structure paie' : 'Chacun paie' }}</td>
                                <td class="text-right">{{ $groupe->inscriptions->count() }}</td>
                                <td class="text-right">{{ $avancements->filter(fn ($a) => $a === Groupe::INSCRIT)->count() }}</td>
                                <td class="text-right">{{ $avancements->filter(fn ($a) => $a === Groupe::A_COMPLETER)->count() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="py-10 text-center text-gris-texte">Aucun groupe pour cet événement.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-admin-shell>
