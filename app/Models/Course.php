<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Course extends Model
{
    /** Couleur proposée à la création d'une course (vert profond de la charte), modifiable. */
    public const COULEUR_DEFAUT = '#006B61';

    protected $table = 'courses';

    protected $primaryKey = 'id_course';

    protected $fillable = [
        'nom',
        'couleur',
        'parcours_pdf',
        'distance',
        'heure_depart',
        'age_min',
        'age_max',
        'quota',
        'dossard_debut',
        'dossard_fin',
        'ouverture',
        'fermeture',
        'id_evenement',
    ];

    protected function casts(): array
    {
        return [
            'ouverture' => 'datetime',
            'fermeture' => 'datetime',
        ];
    }

    /** Ouverture effective des inscriptions : celle de la course, à défaut celle de l'événement. */
    public function ouvertureEffective(): Carbon
    {
        return $this->ouverture ?? $this->evenement->ouverture;
    }

    public function fermetureEffective(): Carbon
    {
        return $this->fermeture ?? $this->evenement->fermeture;
    }

    /** Événement ouvert aux inscriptions et date du jour dans la période propre à la course. */
    public function inscriptionsOuvertes(): bool
    {
        return $this->evenement->inscriptionsOuvertes()
            && now()->between($this->ouvertureEffective(), $this->fermetureEffective());
    }

    /** Pas encore ouverte (l'événement l'est peut-être déjà). */
    public function pasEncoreOuverte(): bool
    {
        return now()->lt($this->ouvertureEffective());
    }

    /** Emplacement d'un nouveau PDF de parcours : nom unique, pour qu'aucun navigateur ne garde l'ancien plan en cache. */
    public static function cheminParcours(self $course): string
    {
        return "parcours/evenement-{$course->id_evenement}/course-{$course->id_course}-".Str::lower(Str::random(8)).'.pdf';
    }

    /** Le PDF de parcours a-t-il été déposé (et est-il bien sur le disque) ? */
    public function aUnParcours(): bool
    {
        return $this->parcours_pdf !== null && Storage::disk('local')->exists($this->parcours_pdf);
    }

    public function evenement(): BelongsTo
    {
        return $this->belongsTo(Evenement::class, 'id_evenement', 'id_evenement');
    }

    public function tarifs(): HasMany
    {
        return $this->hasMany(Tarif::class, 'id_course', 'id_course');
    }

    public function accepteAge(int $age): bool
    {
        return ($this->age_min === null || $age >= $this->age_min)
            && ($this->age_max === null || $age <= $this->age_max);
    }

    /**
     * Tarif applicable (spec) : période de validité contenant la date du jour et tranche d'âge
     * correspondante si elle est renseignée. À plusieurs candidats, le moins cher l'emporte.
     */
    public function tarifPour(int $age, ?Carbon $date = null): ?Tarif
    {
        $date ??= today();

        return $this->tarifs()
            ->whereDate('valide_du', '<=', $date)
            ->whereDate('valide_au', '>=', $date)
            ->where(fn ($q) => $q->whereNull('age_min')->orWhere('age_min', '<=', $age))
            ->where(fn ($q) => $q->whereNull('age_max')->orWhere('age_max', '>=', $age))
            ->orderBy('montant')
            ->first();
    }

    /**
     * Places occupées : inscriptions payées (validées ou dossier incomplet) et inscriptions
     * dont une tentative de paiement est encore ouverte (place réservée pendant le paiement,
     * spec : 30 minutes). La place est tenue tant que la session Stripe peut être payée, plus
     * une minute de marge pour le webhook : sinon un paiement de dernière minute pourrait
     * dépasser le quota. Une tentative plus ancienne ne bloque plus la place.
     */
    public function placesPrises(?int $saufCommande = null): int
    {
        $reserveeDepuis = now()->subMinutes(config('paiement.session_minutes') + 1);

        return Inscription::whereIn('id_tarif', $this->tarifs()->select('id_tarif'))
            ->when($saufCommande, fn ($q) => $q->where(fn ($q2) => $q2->whereNull('id_commande')->orWhere('id_commande', '!=', $saufCommande)))
            ->where(function ($q) use ($reserveeDepuis) {
                $q->whereIn('statut', [Inscription::VALIDEE, Inscription::DOSSIER_INCOMPLET])
                    ->orWhere(fn ($q2) => $q2->where('statut', Inscription::EN_ATTENTE_PAIEMENT)
                        ->whereHas('commande.paiements', fn ($p) => $p->where('statut', Paiement::EN_ATTENTE)
                            ->where('created_at', '>', $reserveeDepuis)));
            })
            ->count();
    }

    /** Null = illimité. $saufCommande : ne pas compter les places déjà tenues par cette commande. */
    public function placesRestantes(?int $saufCommande = null): ?int
    {
        if ($this->quota === null) {
            return null;
        }

        return max($this->quota - $this->placesPrises($saufCommande), 0);
    }

    /** Inscriptions engagées (payées ou en cours de paiement) sur la course. */
    public function nombreEngagees(): int
    {
        return Inscription::whereIn('id_tarif', $this->tarifs()->select('id_tarif'))
            ->whereIn('statut', Inscription::ENGAGEES)
            ->count();
    }

    /** Nombre de numéros d'une plage de dossards (bornes incluses). */
    public static function taillePlage(int $debut, int $fin): int
    {
        return max($fin - $debut + 1, 0);
    }

    /**
     * Décalage entre places et dossards, non bloquant (le cas bloquant, plage plus petite que
     * le quota, est refusé à l'enregistrement) : places illimitées avec une plage finie, ou
     * quota sans plage. Null si tout va bien.
     */
    public function avertissementDossards(): ?string
    {
        $plage = $this->dossard_debut !== null && $this->dossard_fin !== null
            ? self::taillePlage($this->dossard_debut, $this->dossard_fin)
            : null;

        return match (true) {
            $plage === null => "Aucune plage de dossards : les inscriptions validées n'auront pas de numéro.",
            $this->quota === null => "Places illimitées, mais la plage ne contient que {$plage} dossards : au-delà de {$plage} inscriptions validées, les suivantes n'auront pas de numéro.",
            $plage < $this->quota => "La plage ne contient que {$plage} dossards pour {$this->quota} places : élargis-la.",
            default => null,
        };
    }

    public function estComplete(): bool
    {
        $restantes = $this->placesRestantes();

        return $restantes !== null && $restantes <= 0;
    }
}
