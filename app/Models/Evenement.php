<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Evenement extends Model
{
    protected $table = 'evenements';

    protected $primaryKey = 'id_evenement';

    /** Brouillon : en préparation, invisible. Publié : sur le site. Clôturé : édition terminée, retirée du site. */
    public const BROUILLON = 'brouillon';

    public const PUBLIE = 'publie';

    public const CLOTURE = 'cloture';

    public const LIBELLES = [
        self::BROUILLON => 'Brouillon',
        self::PUBLIE => 'Publié',
        self::CLOTURE => 'Clôturé',
    ];

    protected $fillable = [
        'nom',
        'date_evenement',
        'ouverture',
        'fermeture',
        'retrait_debut',
        'retrait_fin',
        'retrait_lieu',
        'lieu',
        'accroche',
        'presentation',
        'texte_cause',
        'chiffre_cle',
        'statut',
    ];

    /** Textes de la page vitrine quand l'admin n'a rien saisi (lot E). */
    public const VITRINE_DEFAUTS = [
        'lieu' => 'Nantes',
        'accroche' => 'Ensemble pour la santé mentale des jeunes',
        'presentation' => 'Courses et marche ouvertes à toutes et tous, sans chrono. Un événement organisé par Effervescence Jeunes.',
        'texte_cause' => 'Effervescence Jeunes est une association engagée pour la santé mentale des jeunes. Elle sensibilise, prévient et agit concrètement en créant du lien, de l\'écoute et de l\'engagement.',
        'chiffre_cle' => '23 000 € collectés',
    ];

    /** Texte de la vitrine : celui de l'admin, sinon le texte par défaut. */
    public function vitrine(string $champ): string
    {
        return filled($this->{$champ}) ? (string) $this->{$champ} : self::VITRINE_DEFAUTS[$champ];
    }

    public function photosVitrine(): HasMany
    {
        return $this->hasMany(PhotoVitrine::class, 'id_evenement', 'id_evenement')->orderBy('ordre')->orderBy('id_photo');
    }

    public function partenaires(): HasMany
    {
        return $this->hasMany(Partenaire::class, 'id_evenement', 'id_evenement')->orderBy('ordre')->orderBy('nom');
    }

    protected function casts(): array
    {
        return [
            'date_evenement' => 'date',
            'ouverture' => 'datetime',
            'fermeture' => 'datetime',
            'documents_purges_le' => 'datetime',
            'retrait_debut' => 'datetime',
            'retrait_fin' => 'datetime',
        ];
    }

    /**
     * L'événement sur lequel porte le parcours d'inscription : le prochain événement publié
     * (à défaut le dernier publié). Une seule édition est ouverte à la fois en V1.
     */
    public static function courant(): ?self
    {
        return static::where('statut', self::PUBLIE)
            ->whereDate('date_evenement', '>=', today())
            ->orderBy('date_evenement')
            ->first()
            ?? static::where('statut', self::PUBLIE)->orderByDesc('date_evenement')->first();
    }

    /** Au moins une inscription engagée (payée ou en cours de paiement) : date figée, plus de dépublication. */
    public function aDesInscrits(): bool
    {
        return $this->exists && $this->inscriptions()->whereIn('statut', Inscription::ENGAGEES)->exists();
    }

    /** Brouillon sans aucune inscription (même brouillon) : on peut le supprimer. */
    public function supprimable(): bool
    {
        return $this->statut === self::BROUILLON && ! $this->inscriptions()->exists();
    }

    public function inscriptionsOuvertes(): bool
    {
        return $this->statut === self::PUBLIE && now()->between($this->ouverture, $this->fermeture);
    }

    /**
     * Retrait des bracelets et t-shirts en une phrase (confirmation, email, billet), null s'il
     * n'est pas encore réglé. « Le vendredi 2 avril de 14h à 19h, au Village · Parc de… »
     */
    public function retraitEnClair(): ?string
    {
        if (! $this->retrait_debut) {
            return null;
        }

        $debut = $this->retrait_debut;
        $fin = $this->retrait_fin;
        $heure = fn ($d) => $d->minute === 0 ? $d->format('G\\h') : $d->format('G\\hi');

        $quand = match (true) {
            $fin === null => 'Le '.$debut->translatedFormat('l j F').' à partir de '.$heure($debut),
            $fin->isSameDay($debut) => 'Le '.$debut->translatedFormat('l j F').' de '.$heure($debut).' à '.$heure($fin),
            default => 'Du '.$debut->translatedFormat('l j F').' '.$heure($debut).' au '.$fin->translatedFormat('l j F').' '.$heure($fin),
        };

        return $this->retrait_lieu ? "{$quand}, {$this->retrait_lieu}" : $quand;
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class, 'id_evenement', 'id_evenement');
    }

    public function optionEvenements(): HasMany
    {
        return $this->hasMany(OptionEvenement::class, 'id_evenement', 'id_evenement');
    }

    public function texteLegals(): HasMany
    {
        return $this->hasMany(TexteLegal::class, 'id_evenement', 'id_evenement');
    }

    public function inscriptions(): HasMany
    {
        return $this->hasMany(Inscription::class, 'id_evenement', 'id_evenement');
    }

    public function candidaturesBenevoles(): HasMany
    {
        return $this->hasMany(CandidatureBenevole::class, 'id_evenement', 'id_evenement');
    }
}
