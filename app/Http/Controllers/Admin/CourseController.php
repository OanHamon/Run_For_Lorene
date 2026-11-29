<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Evenement;
use App\Models\Inscription;
use App\Models\Tarif;
use App\Services\Admin\ControleTarifs;
use App\Services\Admin\Journal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Illuminate\View\View;

/** Courses d'un événement : âges, quota, plage de dossards ; les tarifs se gèrent sur la fiche de la course. */
class CourseController extends Controller
{
    public function __construct(private Journal $journal) {}

    public function create(Evenement $evenement): View
    {
        return view('admin.courses.form', ['evenement' => $evenement, 'course' => new Course]);
    }

    public function store(Request $request, Evenement $evenement): RedirectResponse
    {
        $course = $evenement->courses()->create($this->valider($request, $evenement));
        $this->enregistrerParcours($request, $course);
        $this->journal->noter('course.creation', $course, ['nom' => $course->nom]);

        return redirect()->route('admin.courses.edit', $course)->with('statut', 'Course créée. Ajoute maintenant son tarif.');
    }

    public function edit(Course $course, ControleTarifs $controle): View
    {
        $course->load(['evenement', 'tarifs' => fn ($q) => $q->orderBy('valide_du')->withCount('inscriptions')]);
        $trous = $controle->trous($course);

        // Le formulaire d'ajout propose de combler le premier trou, sinon toute la période d'inscription.
        $premier = $trous->first();
        $nouveauTarif = new Tarif([
            'libelle' => $course->tarifs->isEmpty() ? 'Plein tarif' : null,
            'valide_du' => $premier?->du ?? $course->ouvertureEffective()->copy()->startOfDay(),
            'valide_au' => $premier?->au ?? $course->fermetureEffective()->copy()->startOfDay(),
            'age_min' => $premier && $premier->age_min > 0 ? $premier->age_min : null,
            'age_max' => $premier && $premier->age_max < ControleTarifs::AGE_MAX ? $premier->age_max : null,
        ]);

        return view('admin.courses.form', [
            'evenement' => $course->evenement,
            'course' => $course,
            'inscriptions' => $this->inscriptions($course)->count(),
            'engagees' => $course->nombreEngagees(),
            'trous' => $trous,
            'nouveauTarif' => $nouveauTarif,
        ]);
    }

    public function update(Request $request, Course $course): RedirectResponse
    {
        $course->fill($this->valider($request, $course->evenement, $course));
        $modifs = $course->getDirty();
        $course->save();

        if ($parcours = $this->enregistrerParcours($request, $course)) {
            $modifs['parcours_pdf'] = $parcours;
        }

        if ($modifs) {
            $this->journal->noter('course.modification', $course, array_map(fn ($v) => (string) $v, $modifs));
        }

        return redirect()->route('admin.courses.edit', $course)->with('statut', 'Course enregistrée.');
    }

    public function destroy(Course $course): RedirectResponse
    {
        if ($this->inscriptions($course)->exists()) {
            return back()->with('erreur', 'Cette course a déjà des inscriptions : elle ne peut plus être supprimée.');
        }

        DB::transaction(function () use ($course) {
            $course->tarifs()->delete();
            $course->delete();
        });

        if ($course->parcours_pdf) {
            Storage::disk('local')->delete($course->parcours_pdf);
        }

        $this->journal->noter('course.suppression', $course, ['nom' => $course->nom]);

        return redirect()->route('admin.evenements.show', [$course->id_evenement, 'onglet' => 'courses'])->with('statut', 'Course supprimée.');
    }

    /**
     * PDF du parcours : nouveau fichier (l'ancien est effacé) ou retrait demandé.
     *
     * @return string|null ce qui a changé, pour le journal
     */
    private function enregistrerParcours(Request $request, Course $course): ?string
    {
        $ancien = $course->parcours_pdf;

        if ($request->hasFile('parcours')) {
            $chemin = Course::cheminParcours($course);
            Storage::disk('local')->putFileAs(dirname($chemin), $request->file('parcours'), basename($chemin));
            $course->update(['parcours_pdf' => $chemin]);
            $changement = 'nouveau PDF';
        } elseif ($request->boolean('retirer_parcours') && $ancien) {
            $course->update(['parcours_pdf' => null]);
            $changement = 'PDF retiré';
        } else {
            return null;
        }

        if ($ancien) {
            Storage::disk('local')->delete($ancien);
        }

        return $changement;
    }

    private function inscriptions(Course $course)
    {
        return Inscription::whereIn('id_tarif', $course->tarifs()->select('id_tarif'));
    }

    /** @return array<string, mixed> */
    private function valider(Request $request, Evenement $evenement, ?Course $course = null): array
    {
        $donnees = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'couleur' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'distance' => ['nullable', 'numeric', 'min:0', 'max:999.99'],
            'heure_depart' => ['required', 'date_format:H:i,H:i:s'],
            'age_min' => ['nullable', 'integer', 'min:0', 'max:120'],
            'age_max' => ['nullable', 'integer', 'min:0', 'max:120', Rule::when($request->filled('age_min'), 'gte:age_min')],
            'quota' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'dossard_debut' => ['nullable', 'required_with:dossard_fin', 'integer', 'min:1', 'max:65535'],
            'dossard_fin' => ['nullable', 'required_with:dossard_debut', 'integer', 'min:1', 'max:65535', 'gte:dossard_debut'],
            // Dates propres à la course : vides, on garde celles de l'événement ; sinon, dans sa période.
            'ouverture' => ['nullable', 'date', 'after_or_equal:'.$evenement->ouverture->format('Y-m-d H:i'), 'before:'.$evenement->fermeture->format('Y-m-d H:i')],
            'fermeture' => ['nullable', 'date', 'before_or_equal:'.$evenement->fermeture->format('Y-m-d H:i'), 'after:'.$evenement->ouverture->format('Y-m-d H:i'), Rule::when($request->filled('ouverture'), 'after:ouverture')],
            'parcours' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'retirer_parcours' => ['nullable', 'boolean'],
        ], [
            'ouverture.after_or_equal' => "La course ne peut pas ouvrir avant l'événement ({$evenement->ouverture->format('d/m/Y H:i')}).",
            'ouverture.before' => "La course doit ouvrir avant la fermeture de l'événement ({$evenement->fermeture->format('d/m/Y H:i')}).",
            'fermeture.before_or_equal' => "La course ne peut pas fermer après l'événement ({$evenement->fermeture->format('d/m/Y H:i')}).",
            'fermeture.after' => "La fermeture doit venir après l'ouverture.",
            'parcours.mimes' => 'Le parcours doit être un fichier PDF.',
            'parcours.max' => 'Le PDF du parcours ne doit pas dépasser 10 Mo.',
            'age_max.gte' => "L'âge maximum doit être supérieur ou égal à l'âge minimum.",
            'couleur.*' => 'Choisis la couleur de la course.',
            'dossard_fin.gte' => 'Le dernier dossard doit être supérieur ou égal au premier.',
        ]);

        // La plage ne doit chevaucher celle d'aucune autre course de l'événement (dossard unique par événement),
        // ni laisser de côté des dossards déjà attribués à cette course, ni compter moins de numéros que de places.
        validator($donnees)->after(function (Validator $v) use ($donnees, $evenement, $course) {
            // Course avec des inscrits : âges figés (un inscrit ne doit pas devenir inéligible),
            // quota jamais sous le nombre d'inscrits.
            $inscrits = $course?->nombreEngagees() ?? 0;
            if ($inscrits > 0) {
                $ageMin = isset($donnees['age_min']) && $donnees['age_min'] !== '' ? (int) $donnees['age_min'] : null;
                $ageMax = isset($donnees['age_max']) && $donnees['age_max'] !== '' ? (int) $donnees['age_max'] : null;

                if ($ageMin !== $course->age_min || $ageMax !== $course->age_max) {
                    $v->errors()->add('age_min', "La course a déjà {$inscrits} inscrit(s) : ses âges ne peuvent plus changer.");
                }

                if (! empty($donnees['quota']) && (int) $donnees['quota'] < $inscrits) {
                    $v->errors()->add('quota', "La course a déjà {$inscrits} inscrit(s) : le quota ne peut pas descendre en dessous.");
                }
            }

            if (! isset($donnees['dossard_debut'], $donnees['dossard_fin'])) {
                return;
            }

            $taille = Course::taillePlage((int) $donnees['dossard_debut'], (int) $donnees['dossard_fin']);
            if (! empty($donnees['quota']) && $taille < (int) $donnees['quota']) {
                $finMinimale = (int) $donnees['dossard_debut'] + (int) $donnees['quota'] - 1;
                $v->errors()->add('dossard_fin', "La plage ne contient que {$taille} dossard(s) pour {$donnees['quota']} places : va au moins jusqu'à {$finMinimale}, ou baisse le quota.");
            }

            $chevauche = $evenement->courses()
                ->when($course, fn ($q) => $q->whereKeyNot($course->id_course))
                ->whereNotNull('dossard_debut')
                ->where('dossard_debut', '<=', $donnees['dossard_fin'])
                ->where('dossard_fin', '>=', $donnees['dossard_debut'])
                ->first();

            if ($chevauche) {
                $v->errors()->add('dossard_debut', "Cette plage chevauche celle de « {$chevauche->nom} » ({$chevauche->dossard_debut}–{$chevauche->dossard_fin}).");
            }

            if ($course && $this->inscriptions($course)->whereNotNull('dossard')
                ->where(fn ($q) => $q->where('dossard', '<', $donnees['dossard_debut'])->orWhere('dossard', '>', $donnees['dossard_fin']))
                ->exists()) {
                $v->errors()->add('dossard_debut', 'Des dossards déjà attribués sortent de cette plage : élargis-la plutôt.');
            }
        })->validate();

        // Le fichier est enregistré à part ; des dates vides reviennent à celles de l'événement.
        unset($donnees['parcours'], $donnees['retirer_parcours']);
        $donnees['ouverture'] ??= null;
        $donnees['fermeture'] ??= null;

        return $donnees;
    }
}
