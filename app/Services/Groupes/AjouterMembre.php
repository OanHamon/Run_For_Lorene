<?php

namespace App\Services\Groupes;

use App\Models\Groupe;
use App\Models\Inscription;
use App\Models\Participant;
use App\Models\User;
use App\Notifications\InvitationGroupe;
use App\Services\Inscriptions\Eligibilite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Le responsable d'un groupe ajoute un participant : son compte (email, sans mot de passe)
 * s'il n'existe pas, son inscription en brouillon sur la course choisie (âge et places
 * vérifiés), puis l'email qui l'invite à compléter ses documents (et à payer, si chacun paie).
 *
 * Email déjà connu : c'est la même personne ; sa date de naissance déjà enregistrée est gardée.
 */
class AjouterMembre
{
    public function __construct(private Eligibilite $eligibilite) {}

    /** @param  array{prenom: string, nom: string, email: string, date_naissance: string, id_course: int}  $donnees */
    public function __invoke(Groupe $groupe, array $donnees): Inscription
    {
        $evenement = $groupe->evenement;
        $email = Str::lower(trim($donnees['email']));
        $erreur = fn (string $message) => throw ValidationException::withMessages(['email' => $message]);

        $course = $evenement->courses()->find($donnees['id_course']);
        if (! $course) {
            throw ValidationException::withMessages(['id_course' => 'Choisis une course dans la liste.']);
        }

        $inscription = DB::transaction(function () use ($groupe, $donnees, $email, $course, $evenement, $erreur) {
            $user = User::where('email', $email)->lockForUpdate()->first();

            if ($user?->admin) {
                $erreur('Cet email est celui d\'un compte de l\'association : utilise une autre adresse.');
            }

            $user ??= User::create(['email' => $email, 'prenom' => trim($donnees['prenom']), 'nom' => trim($donnees['nom'])]);

            $participant = $user->participant ?? Participant::create([
                'id_user' => $user->id_user,
                'date_naissance' => $donnees['date_naissance'],
                'pays' => 'France',
            ]);
            $participant->setRelation('user', $user);

            if ($this->eligibilite->dejaInscrit($participant, $evenement)) {
                $erreur("{$user->prenom} {$user->nom} est déjà inscrit(e) à {$evenement->nom}.");
            }

            if ($this->eligibilite->annuleeApresReglement($participant, $evenement)) {
                $erreur("L'inscription de {$user->prenom} {$user->nom} a été annulée par l'association : contacte-la pour la refaire.");
            }

            if ($message = $this->eligibilite->erreur($participant, $course, $evenement)) {
                throw ValidationException::withMessages(['id_course' => $message]);
            }

            $existante = Inscription::where('id_evenement', $evenement->id_evenement)
                ->where('id_participant', $participant->id_user)
                ->lockForUpdate()
                ->first();

            if ($existante?->id_groupe && $existante->id_groupe !== $groupe->id_groupe) {
                $erreur("{$user->prenom} {$user->nom} est déjà dans un autre groupe.");
            }

            $inscription = $existante ?? new Inscription([
                'id_evenement' => $evenement->id_evenement,
                'id_participant' => $participant->id_user,
            ]);

            $inscription->forceFill([
                'id_tarif' => $this->eligibilite->tarif($participant, $course, $evenement)->id_tarif,
                'id_groupe' => $groupe->id_groupe,
                'statut' => Inscription::BROUILLON,
                'id_commande' => null,
                'prix_paye' => 0,
                'dossard' => null,
            ])->save();

            return $inscription;
        });

        $inscription->participant->user->notify(new InvitationGroupe($inscription));

        return $inscription;
    }
}
