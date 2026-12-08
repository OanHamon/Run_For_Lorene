<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Groupe (lot D) : une structure (école, club, entreprise…) dont le responsable inscrit
 * plusieurs participants. Chacun complète ses documents depuis le lien reçu par email ;
 * le paiement est fait par chacun (individuel) ou par la structure (centralise).
 */
class Groupe extends Model
{
    protected $table = 'groupes';

    protected $primaryKey = 'id_groupe';

    public const INDIVIDUEL = 'individuel';

    public const CENTRALISE = 'centralise';

    public const MODES = [
        self::INDIVIDUEL => 'Chaque participant paie son inscription',
        self::CENTRALISE => 'La structure paie pour tout le monde',
    ];

    /** Avancement d'un participant du groupe, du point de vue du responsable. */
    public const A_COMPLETER = 'a_completer';

    public const PRET = 'pret';

    public const A_PAYER_PAR_LUI = 'a_payer_par_lui';

    public const EN_PAIEMENT = 'en_paiement';

    public const INSCRIT = 'inscrit';

    public const INCOMPLET = 'incomplet';

    public const ANNULE = 'annule';

    public const LIBELLES_AVANCEMENT = [
        self::A_COMPLETER => 'Documents à compléter',
        self::PRET => 'Prêt, à régler',
        self::A_PAYER_PAR_LUI => 'Paiement à faire par le participant',
        self::EN_PAIEMENT => 'Paiement en cours',
        self::INSCRIT => 'Inscrit',
        self::INCOMPLET => 'Dossier incomplet',
        self::ANNULE => 'Annulé',
    ];

    protected $fillable = [
        'nom',
        'logo',
        'mode_paiement',
        'id_responsable',
        'id_evenement',
    ];

    public function centralise(): bool
    {
        return $this->mode_paiement === self::CENTRALISE;
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_responsable', 'id_user');
    }

    public function evenement(): BelongsTo
    {
        return $this->belongsTo(Evenement::class, 'id_evenement', 'id_evenement');
    }

    public function inscriptions(): HasMany
    {
        return $this->hasMany(Inscription::class, 'id_groupe', 'id_groupe');
    }

    /** Documents (décharge, santé, consentements) complets : l'inscription peut être réglée. */
    public static function documentsPrets(Inscription $inscription): bool
    {
        return $inscription->consentementsAcceptes() && ! $inscription->documentsManquants();
    }

    public static function avancement(Inscription $inscription): string
    {
        $groupe = $inscription->groupe;

        return match ($inscription->statut) {
            Inscription::VALIDEE => self::INSCRIT,
            Inscription::DOSSIER_INCOMPLET => self::INCOMPLET,
            Inscription::EN_ATTENTE_PAIEMENT => self::EN_PAIEMENT,
            Inscription::ANNULEE => self::ANNULE,
            default => match (true) {
                ! self::documentsPrets($inscription) => self::A_COMPLETER,
                (bool) $groupe?->centralise() => self::PRET,
                default => self::A_PAYER_PAR_LUI,
            },
        };
    }

    /** Inscriptions prêtes à être réglées par la structure (mode centralisé). */
    public function pretesARegler()
    {
        return $this->inscriptions()
            ->with('participant.user', 'tarif.course', 'declinaisons.declinaison.optionEvenement')
            ->where('statut', Inscription::BROUILLON)
            ->get()
            ->filter(fn (Inscription $i) => self::documentsPrets($i))
            ->values();
    }

    public static function cheminLogo(self $groupe, string $extension): string
    {
        return "groupes/groupe-{$groupe->id_groupe}-".Str::lower(Str::random(8)).".{$extension}";
    }

    public function aUnLogo(): bool
    {
        return $this->logo !== null && Storage::disk('local')->exists($this->logo);
    }

    /** Logo en data URI, pour le billet PDF (dompdf ne lit pas le disque privé). */
    public function logoDataUri(): ?string
    {
        if (! $this->aUnLogo()) {
            return null;
        }

        $mime = Storage::disk('local')->mimeType($this->logo) ?: 'image/png';

        return "data:{$mime};base64,".base64_encode(Storage::disk('local')->get($this->logo));
    }
}
