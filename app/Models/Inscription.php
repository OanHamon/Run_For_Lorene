<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Inscription extends Model
{
    protected $table = 'inscriptions';

    protected $primaryKey = 'id_inscription';

    public const BROUILLON = 'brouillon';

    public const EN_ATTENTE_PAIEMENT = 'en_attente_paiement';

    public const VALIDEE = 'validee';

    public const DOSSIER_INCOMPLET = 'dossier_incomplet';

    public const ANNULEE = 'annulee';

    public const LIBELLES = [
        self::BROUILLON => 'Brouillon',
        self::EN_ATTENTE_PAIEMENT => 'En attente de paiement',
        self::VALIDEE => 'Validée',
        self::DOSSIER_INCOMPLET => 'Dossier incomplet',
        self::ANNULEE => 'Annulée',
    ];

    /**
     * Inscriptions qui engagent l'événement (payées ou en cours de paiement) : dès la première,
     * le paramétrage se verrouille (âges, date, montants des tarifs commencés, quota minimal).
     */
    public const ENGAGEES = [self::EN_ATTENTE_PAIEMENT, self::VALIDEE, self::DOSSIER_INCOMPLET];

    protected $fillable = [
        'prix_paye',
        'statut',
        'dossard',
        'urgence_nom',
        'urgence_tel',
        'date_retrait',
        'id_participant',
        'id_tarif',
        'id_commande',
        'id_groupe',
        'id_evenement',
    ];

    protected function casts(): array
    {
        return [
            'prix_paye' => 'decimal:2',
            'date_retrait' => 'date',
        ];
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'id_participant', 'id_user');
    }

    public function tarif(): BelongsTo
    {
        return $this->belongsTo(Tarif::class, 'id_tarif', 'id_tarif');
    }

    /** Groupe (lot D) qui a inscrit ce participant, s'il y en a un. */
    public function groupe(): BelongsTo
    {
        return $this->belongsTo(Groupe::class, 'id_groupe', 'id_groupe');
    }

    public function commande(): BelongsTo
    {
        return $this->belongsTo(Commande::class, 'id_commande', 'id_commande');
    }

    public function evenement(): BelongsTo
    {
        return $this->belongsTo(Evenement::class, 'id_evenement', 'id_evenement');
    }

    /** Notes internes des admins, la plus récente d'abord. */
    public function notes(): HasMany
    {
        return $this->hasMany(NoteInterne::class, 'id_inscription', 'id_inscription')->orderByDesc('id_note');
    }

    /** Relances envoyées depuis l'admin pour cette inscription, la plus récente d'abord. */
    public function relances(): BelongsToMany
    {
        return $this->belongsToMany(Relance::class, 'relance_destinataires', 'id_inscription', 'id_relance')
            ->withPivot('email')
            ->orderByDesc('relances.created_at');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'id_inscription', 'id_inscription');
    }

    /** Options choisies (taille de t-shirt…), avec leur prix historisé. */
    public function declinaisons(): HasMany
    {
        return $this->hasMany(InscriptionDeclinaison::class, 'id_inscription', 'id_inscription');
    }

    /** Participants mineurs le jour de l'événement (moins de 18 ans à cette date). */
    /**
     * Inscriptions d'un compte : celles qu'il a payées, celles de ses participants gérés et la
     * sienne. Le compte titulaire d'une inscription est celui de la commande, à défaut le
     * responsable du participant, à défaut le participant (comme titulaire()).
     */
    public function scopeDuCompte(Builder $query, int $idUser): void
    {
        $query->where(fn ($q) => $q->whereHas('commande', fn ($c) => $c->where('id_user', $idUser))
            ->orWhereHas('participant', fn ($p) => $p->where('id_responsable', $idUser)->orWhere('participants.id_user', $idUser)));
    }

    /** Expression SQL du compte titulaire, pour regrouper la liste par compte. */
    public const SQL_COMPTE = 'coalesce((select c.id_user from commandes c where c.id_commande = inscriptions.id_commande), '
        .'(select p.id_responsable from participants p where p.id_user = inscriptions.id_participant), inscriptions.id_participant)';

    public function scopeMineurs(Builder $query, Evenement $evenement): void
    {
        $query->whereHas('participant', fn ($q) => $q->whereDate('date_naissance', '>', $evenement->date_evenement->copy()->subYears(18)));
    }

    /** Même règle que documentsManquants() : décharge absente, ou questionnaire de santé absent pour un mineur. */
    public function scopeAvecDocumentsManquants(Builder $query, Evenement $evenement): void
    {
        if ($evenement->documents_purges_le !== null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($q) use ($evenement) {
            self::questionsDechargeActives()
                ? $q->whereDoesntHave('documents.questionnaireSante', fn ($qs) => $qs->where('type_questionnaire', QuestionSante::DECHARGE))
                : $q->whereDoesntHave('documents.consentement', fn ($c) => $c->where('accepte', true)
                    ->whereHas('texteLegal', fn ($t) => $t->where('type_texte', 'decharge')));

            $q->orWhere(fn ($mineur) => $mineur->mineurs($evenement)
                ->whereDoesntHave('documents.questionnaireSante', fn ($qs) => $qs->where('type_questionnaire', QuestionSante::SANTE)));
        });
    }

    /**
     * Titulaire du compte qui suit l'inscription : le payeur, sinon le responsable ou le
     * participant lui-même. Inscription de groupe : le participant d'abord (son billet), même
     * quand la structure a payé.
     */
    public function titulaire(): ?User
    {
        $ordre = $this->id_groupe
            ? [$this->participant->user, $this->participant->responsable, $this->commande?->user]
            : [$this->commande?->user, $this->participant->responsable, $this->participant->user];

        return collect($ordre)->first(fn (?User $user) => $user?->email !== null);
    }

    public function libelleStatut(): string
    {
        return self::LIBELLES[$this->statut] ?? $this->statut;
    }

    /** Règlement et RGPD acceptés : exigés dans le tunnel avant de payer. */
    public function consentementsAcceptes(): bool
    {
        if ($this->documentsPurges()) {
            return true;
        }

        $types = $this->typesConsentis();

        return collect(TexteLegal::AVANT_PAIEMENT)->every(fn ($type) => in_array($type, $types, true));
    }

    /** Tous les consentements obligatoires, décharge comprise (questionnaire et acceptation). */
    public function consentementsComplets(): bool
    {
        return $this->consentementsAcceptes() && ! $this->dechargeManquante();
    }

    /**
     * Décharge pas encore faite. Elle se fait par les affirmations à cocher du tunnel (le PDF
     * est facultatif) ; sans affirmations publiées, il faut accepter le PDF de la décharge.
     * Exigée dans le tunnel avant de payer ; sans elle, pas de départ.
     */
    public function dechargeManquante(): bool
    {
        if ($this->documentsPurges()) {
            return false;
        }

        if (self::questionsDechargeActives()) {
            return ! $this->aRempli(QuestionSante::DECHARGE);
        }

        return ! in_array('decharge', $this->typesConsentis(), true);
    }

    public static function questionsDechargeActives(): bool
    {
        return QuestionSante::where('type_questionnaire', QuestionSante::DECHARGE)->where('active', true)->exists();
    }

    /** @return list<string> libellés des documents à remplir pour pouvoir prendre le départ */
    public function documentsManquants(): array
    {
        return array_values(array_filter([
            $this->dechargeManquante() ? 'la décharge de responsabilité' : null,
            $this->questionnaireManquant() ? 'le questionnaire de santé' : null,
        ]));
    }

    /** @return list<string> types de textes acceptés pour cette inscription */
    public function typesConsentis(): array
    {
        return Consentement::query()
            ->join('documents', 'documents.id_document', '=', 'consentements.id_document')
            ->join('texte_legals', 'texte_legals.id_texte', '=', 'consentements.id_texte')
            ->where('documents.id_inscription', $this->id_inscription)
            ->whereNull('documents.deleted_at')
            ->where('consentements.accepte', true)
            ->pluck('texte_legals.type_texte')
            ->unique()
            ->values()
            ->all();
    }

    /** Le questionnaire de santé n'est demandé qu'aux participants mineurs le jour de l'événement. */
    public function santeRequise(): bool
    {
        return $this->participant->ageAu($this->evenement->date_evenement) < 18;
    }

    /** Questionnaire de santé demandé (participant mineur) et pas encore rempli. */
    public function questionnaireManquant(): bool
    {
        return ! $this->documentsPurges() && $this->santeRequise() && ! $this->aRempli(QuestionSante::SANTE);
    }

    /**
     * Documents purgés 12 mois après l'événement (PurgerDocuments) : plus rien n'est « manquant »,
     * l'inscription garde le statut qu'elle avait.
     */
    public function documentsPurges(): bool
    {
        return $this->evenement?->documents_purges_le !== null;
    }

    private function aRempli(string $type): bool
    {
        return $this->documents()
            ->whereHas('questionnaireSante', fn ($q) => $q->where('type_questionnaire', $type))
            ->exists();
    }
}
