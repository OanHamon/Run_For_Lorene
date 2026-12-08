<?php

namespace App\Notifications;

use App\Models\Inscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Inscription de groupe (lot D) : le participant est invité à compléter son inscription
 * (coordonnées, documents, t-shirt) et, si chacun paie, à la régler. Envoyé à l'ajout et
 * à chaque relance du responsable.
 */
class InvitationGroupe extends Notification implements ShouldQueue
{
    use Queueable;

    /** Validité du lien : il se renvoie depuis la page du groupe. */
    public const VALIDITE_JOURS = 30;

    public function __construct(public readonly Inscription $inscription) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public static function lien(Inscription $inscription): string
    {
        return URL::temporarySignedRoute('groupe.rejoindre', now()->addDays(self::VALIDITE_JOURS), ['inscription' => $inscription->id_inscription]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $inscription = $this->inscription->load('groupe.responsable', 'tarif.course', 'evenement');
        $groupe = $inscription->groupe;
        $evenement = $inscription->evenement;

        return (new MailMessage)
            ->subject("{$groupe->nom} t'inscrit à {$evenement->nom}")
            ->greeting("Bonjour {$notifiable->prenom} !")
            ->line("{$groupe->responsable->prenom} {$groupe->responsable->nom} t'a ajouté(e) au groupe {$groupe->nom} pour {$evenement->nom}, le {$evenement->date_evenement->translatedFormat('l j F Y')} : {$inscription->tarif->course->nom}.")
            ->line($groupe->centralise()
                ? "Il te reste à compléter ton inscription : tes coordonnées et les documents obligatoires (5 minutes). Rien à payer : {$groupe->nom} règle ton inscription."
                : 'Il te reste à compléter ton inscription : tes coordonnées, les documents obligatoires, puis le paiement (5 minutes).')
            ->action('Compléter mon inscription', self::lien($inscription))
            ->line('Ce lien est valable '.self::VALIDITE_JOURS.' jours. Une question ? Contacte la personne qui t\'a inscrit(e).')
            ->salutation("À très vite sur la ligne de départ,\nL'équipe Run For Lorène");
    }
}
