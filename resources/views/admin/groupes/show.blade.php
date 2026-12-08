@php use App\Models\Groupe; @endphp
<x-admin-shell :title="$groupe->nom">
    <p class="mb-2 text-sm"><a href="{{ route('admin.groupes.index') }}" class="rfl-lien">Groupes</a></p>
    <x-admin.titre :titre="$groupe->nom" :sous-titre="$groupe->evenement->nom.' · '.Groupe::MODES[$groupe->mode_paiement]" />

    <div class="mb-6 flex flex-wrap items-center gap-4 rfl-carte p-5">
        @if ($groupe->aUnLogo())
            <img src="{{ route('admin.groupes.logo', $groupe) }}" alt="Logo de {{ $groupe->nom }}" class="h-16 w-16 rounded-2xl object-contain ring-1 ring-bordure">
        @endif
        <div class="text-sm">
            <p class="text-gris-texte">Responsable</p>
            <p class="font-bold text-vert-sombre">{{ $groupe->responsable->name }}</p>
            <p class="text-gris-texte">{{ $groupe->responsable->email }}@if ($groupe->responsable->telephone) &middot; {{ \App\Support\Telephone::lisible($groupe->responsable->telephone) }}@endif</p>
        </div>
    </div>

    <div class="rfl-carte overflow-hidden">
        <div class="overflow-x-auto">
            <table class="rfl-tableau min-w-[640px]">
                <thead><tr><th>Participant</th><th>Course</th><th>Avancement</th><th class="text-right">Dossard</th></tr></thead>
                <tbody>
                    @forelse ($groupe->inscriptions as $i)
                        <tr class="relative hover:bg-fond/60">
                            <td class="font-bold">
                                @if (Route::has('admin.inscriptions.show'))
                                    <a href="{{ route('admin.inscriptions.show', $i) }}" class="after:absolute after:inset-0">{{ $i->participant->user->name }}</a>
                                @else
                                    {{ $i->participant->user->name }}
                                @endif
                                <span class="block text-xs font-normal text-gris-texte">{{ $i->participant->user->email }}</span>
                            </td>
                            <td>{{ $i->tarif->course->nom }}</td>
                            <td>{{ Groupe::LIBELLES_AVANCEMENT[Groupe::avancement($i)] }}</td>
                            <td class="text-right">{{ $i->dossard ?? '–' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-10 text-center text-gris-texte">Aucun participant.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-admin-shell>
