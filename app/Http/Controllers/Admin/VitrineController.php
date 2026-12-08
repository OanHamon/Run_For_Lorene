<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Evenement;
use App\Models\Partenaire;
use App\Models\PhotoVitrine;
use App\Services\Admin\Journal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Page vitrine de l'événement (lot E) : textes, photos et partenaires, onglet « Page vitrine »
 * de l'événement. Niveau 3 (paramétrage), comme le reste de l'événement.
 */
class VitrineController extends Controller
{
    private const IMAGE = ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

    private const MESSAGES = [
        'photo.image' => 'La photo doit être une image (JPG, PNG ou WebP).',
        'photo.mimes' => 'La photo doit être une image (JPG, PNG ou WebP).',
        'photo.max' => 'La photo ne doit pas dépasser 5 Mo.',
        'logo.image' => 'Le logo doit être une image (JPG, PNG ou WebP).',
        'logo.mimes' => 'Le logo doit être une image (JPG, PNG ou WebP).',
        'logo.max' => 'Le logo ne doit pas dépasser 5 Mo.',
        'lien.url' => 'Le lien doit être une adresse web complète, par exemple https://exemple.fr.',
    ];

    public function __construct(private Journal $journal) {}

    public function textes(Request $request, Evenement $evenement): RedirectResponse
    {
        $donnees = $request->validateWithBag('vitrine', [
            'lieu' => ['nullable', 'string', 'max:100'],
            'accroche' => ['nullable', 'string', 'max:150'],
            'presentation' => ['nullable', 'string', 'max:600'],
            'texte_cause' => ['nullable', 'string', 'max:2000'],
            'chiffre_cle' => ['nullable', 'string', 'max:60'],
        ]);

        $evenement->fill($donnees);
        $modifs = array_keys($evenement->getDirty());
        $evenement->save();

        if ($modifs) {
            $this->journal->noter('vitrine.textes', $evenement, ['champs' => implode(', ', $modifs)]);
        }

        return $this->retour($evenement, 'Textes de la page enregistrés.');
    }

    public function ajouterPhoto(Request $request, Evenement $evenement): RedirectResponse
    {
        $donnees = $request->validateWithBag('photo', [
            'photo' => ['required', ...self::IMAGE],
            'legende' => ['required', 'string', 'max:200'],
        ], [...self::MESSAGES, 'legende.required' => 'Décris la photo en quelques mots (lue par les lecteurs d\'écran).']);

        $photo = $evenement->photosVitrine()->create([
            'fichier' => $this->stocker($request->file('photo'), PhotoVitrine::chemin($evenement, $request->file('photo')->extension())),
            'legende' => trim($donnees['legende']),
            'ordre' => (int) $evenement->photosVitrine()->max('ordre') + 1,
        ]);
        $this->journal->noter('vitrine.photo', $evenement, ['photo ajoutée' => $photo->legende]);

        return $this->retour($evenement, 'Photo ajoutée.');
    }

    public function modifierPhoto(Request $request, PhotoVitrine $photo): RedirectResponse
    {
        $donnees = $request->validateWithBag("photo{$photo->id_photo}", [
            'legende' => ['required', 'string', 'max:200'],
            'ordre' => ['required', 'integer', 'min:0', 'max:255'],
        ]);
        $photo->update(['legende' => trim($donnees['legende']), 'ordre' => $donnees['ordre']]);

        return $this->retour($photo->evenement, 'Photo enregistrée.');
    }

    public function supprimerPhoto(PhotoVitrine $photo): RedirectResponse
    {
        Storage::disk('local')->delete($photo->fichier);
        $photo->delete();
        $this->journal->noter('vitrine.photo', $photo->evenement, ['photo supprimée' => $photo->legende]);

        return $this->retour($photo->evenement, 'Photo supprimée.');
    }

    public function ajouterPartenaire(Request $request, Evenement $evenement): RedirectResponse
    {
        $donnees = $request->validateWithBag('partenaire', [
            'nom' => ['required', 'string', 'max:150'],
            'logo' => ['required', ...self::IMAGE],
            'lien' => ['nullable', 'url:http,https', 'max:255'],
        ], self::MESSAGES);

        $partenaire = $evenement->partenaires()->create([
            'nom' => trim($donnees['nom']),
            'logo' => $this->stocker($request->file('logo'), Partenaire::chemin($evenement, $request->file('logo')->extension())),
            'lien' => $donnees['lien'] ?? null,
            'ordre' => (int) $evenement->partenaires()->max('ordre') + 1,
        ]);
        $this->journal->noter('vitrine.partenaire', $evenement, ['partenaire ajouté' => $partenaire->nom]);

        return $this->retour($evenement, "Partenaire {$partenaire->nom} ajouté.");
    }

    public function modifierPartenaire(Request $request, Partenaire $partenaire): RedirectResponse
    {
        $donnees = $request->validateWithBag("partenaire{$partenaire->id_partenaire}", [
            'nom' => ['required', 'string', 'max:150'],
            'lien' => ['nullable', 'url:http,https', 'max:255'],
            'ordre' => ['required', 'integer', 'min:0', 'max:255'],
            'logo' => ['nullable', ...self::IMAGE],
        ], self::MESSAGES);

        $ancien = null;
        if ($request->hasFile('logo')) {
            $ancien = $partenaire->logo;
            $partenaire->logo = $this->stocker($request->file('logo'), Partenaire::chemin($partenaire->evenement, $request->file('logo')->extension()));
        }

        $partenaire->fill(['nom' => trim($donnees['nom']), 'lien' => $donnees['lien'] ?? null, 'ordre' => $donnees['ordre']])->save();

        if ($ancien) {
            Storage::disk('local')->delete($ancien);
        }

        return $this->retour($partenaire->evenement, "Partenaire {$partenaire->nom} enregistré.");
    }

    public function supprimerPartenaire(Partenaire $partenaire): RedirectResponse
    {
        Storage::disk('local')->delete($partenaire->logo);
        $partenaire->delete();
        $this->journal->noter('vitrine.partenaire', $partenaire->evenement, ['partenaire supprimé' => $partenaire->nom]);

        return $this->retour($partenaire->evenement, "Partenaire {$partenaire->nom} supprimé.");
    }

    private function stocker(UploadedFile $fichier, string $chemin): string
    {
        Storage::disk('local')->putFileAs(dirname($chemin), $fichier, basename($chemin));

        return $chemin;
    }

    private function retour(Evenement $evenement, string $message): RedirectResponse
    {
        return redirect()->route('admin.evenements.show', [$evenement, 'onglet' => 'vitrine'])->with('statut', $message);
    }
}
