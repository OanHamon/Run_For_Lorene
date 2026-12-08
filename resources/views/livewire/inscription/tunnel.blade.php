<?php

use App\Models\Commande;
use App\Models\Course;
use App\Models\Evenement;
use App\Models\Inscription;
use App\Models\InscriptionDeclinaison;
use App\Models\OptionEvenement;
use App\Models\Participant;
use App\Models\QuestionSante;
use App\Models\TexteLegal;
use App\Models\User;
use App\Services\Inscriptions\Consentements;
use App\Services\Inscriptions\Eligibilite;
use App\Services\Inscriptions\PasserCommande;
use App\Services\Inscriptions\Questionnaires;
use App\Services\Paiement\AbandonnerCommande;
use App\Services\Paiement\DemarrerPaiement;
use App\Support\PayeurTunnel;
use App\Support\Telephone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/*
 * Tunnel d'inscription (écrans 02 à 09), en panneaux sans rechargement.
 *
 * Ordre (retours de l'association, novembre 2026) : Épreuve → Tes infos → Documents → Don
 * → Récap → Paiement. Pas de compte à créer avant de s'inscrire : à « Tes infos », la personne
 * qui inscrit donne son email, et le tunnel lui crée un compte sans mot de passe, retenu pour
 * la visite (App\Support\PayeurTunnel). Elle choisit son mot de passe après le paiement.
 * Un email qui a déjà un compte : « connecte-toi » (identification, puis retour ici).
 * Le don seul (sans inscription) passe toujours par l'identification (reçu fiscal).
 *
 * L'étape Documents se fait en volets : décharge, questionnaire de santé (mineurs seulement),
 * puis conditions (règlement, RGPD, droit à l'image). Tout est exigé avant de payer.
 * L'âge (au jour de l'événement) est vérifié pour l'épreuve choisie dès « Tes infos ».
 *
 * Tout est enregistré côté serveur à chaque « Continuer » : le panier est l'ensemble des
 * inscriptions en brouillon des participants dont le payeur est responsable (lui-même et
 * ses participants gérés). Le don, qui appartient à la commande, est gardé en session.
 *
 * Inscription d'une traite : le récapitulatif mène directement au paiement. Une commande
 * restée en cours (paiement quitté puis retour ici) est abandonnée à l'arrivée : ses
 * inscriptions redeviennent des brouillons et on reprend au récapitulatif.
 */
new #[Layout('components.tunnel-shell', ['title' => 'Inscription · Run For Lorène'])] class extends Component {
    /**
     * Étapes affichées (le paiement, chez Stripe, vient en dernier). Le t-shirt, seulement s'il est proposé.
     * Le don n'est plus une étape : il est proposé dans une fenêtre au moment de payer (sauf don seul).
     */
    public const ETAPES = [
        'epreuve' => 'Épreuve',
        'participant' => 'Tes infos',
        'documents' => 'Documents',
        'tshirt' => 'T-shirt',
        'recap' => 'Récapitulatif',
    ];

    /** Champs de l'étape Documents, propres à chaque participant. */
    private const CHAMPS_DOCUMENTS = [
        'accepteReglement', 'reglementLu', 'accepteDecharge', 'accepteRgpd', 'accepteImage',
        'reponsesDecharge', 'reponsesSante', 'attestationSante', 'volet',
    ];

    /** Changée seulement par les actions du serveur : sinon on pourrait sauter une étape. */
    #[Locked]
    public string $etape = 'epreuve';

    /** 'avant' ou 'arriere' : sens de glissement du panneau. */
    public string $sens = 'avant';

    // Participant
    public string $choix = '';

    public string $prenom = '';

    public string $nom = '';

    public string $dateNaissance = '';

    public string $telephone = '';

    /**
     * Email : celui du compte pour « moi » (saisi une fois, sans compte), sinon l'email de
     * contact du participant (par défaut celui de la personne qui inscrit).
     */
    public string $email = '';

    public string $adresse = '';

    public string $codePostal = '';

    public string $ville = '';

    // Sans compte, quand on inscrit d'abord quelqu'un d'autre : coordonnées de qui inscrit (et paie).
    public string $payeurPrenom = '';

    public string $payeurNom = '';

    public string $payeurEmail = '';

    public string $payeurTelephone = '';

    // T-shirt (option du tunnel) : pris ou non, et taille (id_declinaison).
    public bool $tshirtPris = false;

    public ?int $tshirtTaille = null;

    /** Email saisi déjà associé à un compte : on propose de se connecter. */
    #[Locked]
    public bool $compteExistant = false;

    // Épreuve
    public ?int $courseId = null;

    // Documents
    /** Volet en cours de l'étape Documents : 'decharge', 'sante' ou 'conditions'. */
    #[Locked]
    public string $volet = 'decharge';

    public bool $accepteReglement = false;

    /** Règlement défilé jusqu'en bas (ou ouvert en entier) : condition pour pouvoir l'accepter. */
    public bool $reglementLu = false;

    public bool $accepteDecharge = false;

    public bool $accepteRgpd = false;

    public bool $accepteImage = false;

    /** @var array<int, bool> affirmations de la décharge cochées, par id_question */
    public array $reponsesDecharge = [];

    /** @var array<int, string> 'oui' | 'non' par id_question */
    public array $reponsesSante = [];

    public bool $attestationSante = false;

    // Don
    public string $don = '';

    public bool $recuFiscal = false;

    public bool $anonyme = false;

    /** Don seul, sans inscription (bouton « Faire un don » de la page de l'événement, spec). */
    #[Locked]
    public bool $donSeul = false;

    // Résolus côté serveur, jamais modifiables depuis le navigateur.
    #[Locked]
    public ?int $participantId = null;

    #[Locked]
    public ?int $inscriptionId = null;

    public function mount(): void
    {
        $evenement = $this->evenement;

        // Le don reste possible quand les inscriptions sont fermées (« Tu peux toujours soutenir la cause »).
        $this->donSeul = request()->boolean('don') && $evenement !== null;

        if (Auth::check() && ! Auth::user()->hasVerifiedEmail()) {
            session(['url.intended' => route('inscription.tunnel', $this->donSeul ? ['don' => 1] : [])]);
            $this->redirectRoute('verification.notice');

            return;
        }

        // Personne d'identifié : on commence par l'épreuve (le don seul demande un compte).
        if (! $this->payeur()) {
            $this->etape = match (true) {
                $this->donSeul => 'compte',
                (bool) $evenement?->inscriptionsOuvertes() => 'epreuve',
                default => 'ferme',
            };
            $this->reprendreEpreuveChoisie();

            return;
        }

        if ($commande = $this->commandeEnAttente) {
            $don = $commande->don;
            $donSeul = $commande->inscriptions->isEmpty();

            // Refusé si le paiement vient d'aboutir chez Stripe : la confirmation attend le webhook.
            if (! app(AbandonnerCommande::class)($commande)) {
                $this->redirectRoute('inscription.confirmation', $commande);

                return;
            }

            // Le don choisi est repris tel quel : on revient directement au récapitulatif.
            session([
                'tunnel.don' => $don ? (string) (float) $don->montant : '',
                'tunnel.recu' => (bool) $don?->recu_fiscal_demande,
                'tunnel.anonyme' => (bool) $don?->anonyme,
            ]);

            $this->donSeul = $this->donSeul || $donSeul;
            unset($this->commandeEnAttente, $this->brouillons, $this->panier);
        }

        $this->don = (string) session('tunnel.don', '');
        $this->recuFiscal = (bool) session('tunnel.recu', false);
        $this->anonyme = (bool) session('tunnel.anonyme', false);

        // Don seul : directement au panneau Don. Avec des inscriptions en cours, le don rejoint
        // simplement leur commande (parcours habituel).
        if ($this->donSeul && $this->panier->isEmpty()) {
            $this->etape = 'don';

            return;
        }

        $this->donSeul = false;

        if (! $evenement?->inscriptionsOuvertes()) {
            $this->etape = 'ferme';

            return;
        }

        if (request()->boolean('nouveau')) {
            $this->allerEpreuve();
            $this->reprendreEpreuveChoisie();

            return;
        }

        // Lien d'un groupe (lot D) : on ouvre l'inscription préparée par le responsable, à « Tes infos ».
        if ($id = session()->pull('tunnel.reprendre')) {
            $invitation = $this->brouillons->firstWhere('id_inscription', (int) $id);

            if ($invitation) {
                $this->chargerInscription($invitation);
                $this->aller('participant');

                return;
            }
        }

        // Reprise : un brouillon aux documents incomplets reprend au premier volet manquant, sinon récapitulatif.
        $aCompleter = $this->panier->first(fn (Inscription $i) => $this->voletManquant($i));

        if ($aCompleter) {
            $this->chargerInscription($aCompleter);
            $this->etape = 'documents';
            $this->volet = $this->voletManquant($aCompleter);
        } elseif ($this->panier->isNotEmpty() && ! session()->has('tunnel.course')) {
            $this->etape = 'recap';
        } else {
            $this->allerEpreuve();
            $this->reprendreEpreuveChoisie();
        }
    }

    /**
     * Un compte connecté doit avoir vérifié son email. Sans compte, seules l'épreuve et
     * « Tes infos » servent tant que le payeur n'existe pas : les autres actions passent par
     * le panier, vide sans payeur (inscriptionEnCours() refuse alors).
     */
    public function hydrate(): void
    {
        abort_if(Auth::check() && ! Auth::user()->hasVerifiedEmail(), 403);
    }

    /** Épreuve choisie avant de partir se connecter (email déjà connu) : on reprend à « Tes infos ». */
    private function reprendreEpreuveChoisie(): void
    {
        $id = session()->pull('tunnel.course');

        if ($this->etape === 'epreuve' && $id && $this->evenement?->courses()->whereKey($id)->exists()) {
            $this->courseId = (int) $id;
            $this->aller('participant');
        }
    }

    /** Qui passe la commande : le compte connecté ou la personne inscrite sans compte (même visite). */
    private function payeur(): ?User
    {
        return PayeurTunnel::user();
    }

    /** Nom de qui signe la décharge : la personne qui inscrit (et paie). */
    #[Computed]
    public function signataire(): string
    {
        $payeur = $this->payeur();

        return trim($payeur?->nom.' '.$payeur?->prenom);
    }

    /** Personne n'est encore identifié : « Tes infos » demande aussi qui inscrit. */
    #[Computed]
    public function sansCompte(): bool
    {
        return $this->payeur() === null;
    }

    // ------------------------------------------------------------------
    // Données calculées
    // ------------------------------------------------------------------

    #[Computed]
    public function evenement(): ?Evenement
    {
        return Evenement::courant();
    }

    /** Commande restée en attente de paiement pour cet événement (abandonnée au retour dans le tunnel). */
    #[Computed]
    public function commandeEnAttente(): ?Commande
    {
        return Commande::where('id_user', $this->payeur()?->id_user)
            ->where('statut', Commande::EN_COURS)
            ->where(fn ($q) => $q->whereHas('inscriptions', fn ($i) => $i->where('id_evenement', $this->evenement?->id_evenement))
                ->orWhereDoesntHave('inscriptions')) // don seul
            ->with('inscriptions.participant.user', 'inscriptions.tarif.course', 'don')
            ->latest('id_commande')
            ->first();
    }

    /** @return Collection<int, Participant> moi + participants gérés */
    private function mesParticipants(): Collection
    {
        $user = $this->payeur();

        if (! $user) {
            return collect();
        }

        return Participant::with('user')
            ->where('id_user', $user->id_user)
            ->orWhere('id_responsable', $user->id_user)
            ->get();
    }

    /** @return Collection<int, Inscription> tous les brouillons du payeur, y compris ceux qu'un groupe règlera */
    #[Computed]
    public function brouillons(): Collection
    {
        return Inscription::with('participant.user', 'tarif.course', 'declinaisons.declinaison.optionEvenement', 'groupe')
            ->where('id_evenement', $this->evenement->id_evenement)
            ->where('statut', Inscription::BROUILLON)
            ->whereIn('id_participant', $this->mesParticipants()->pluck('id_user'))
            ->orderBy('id_inscription')
            ->get();
    }

    /**
     * @return Collection<int, Inscription> brouillons à payer ici : sans ceux d'un groupe dont la
     *                                     structure paie (le responsable les règle depuis son espace)
     */
    #[Computed]
    public function panier(): Collection
    {
        return $this->brouillons->reject(fn (Inscription $i) => (bool) $i->groupe?->centralise())->values();
    }

    /** Après les documents et le t-shirt : le récapitulatif, ou la fin pour un groupe qui paie. */
    private function etapeApresOptions(): string
    {
        $inscription = $this->inscriptionId ? $this->brouillons->firstWhere('id_inscription', $this->inscriptionId) : null;

        return $inscription?->groupe?->centralise() ? 'groupe' : 'recap';
    }

    /** Options de l'écran « Pour qui ? ». */
    #[Computed]
    public function choixParticipants(): Collection
    {
        $user = $this->payeur();

        // Sans compte, première personne : soi-même ou quelqu'un d'autre (on demande alors qui inscrit).
        if (! $user) {
            return collect([
                (object) ['cle' => 'moi', 'libelle' => 'Moi-même', 'detail' => 'Je participe', 'inscrit' => false, 'annulee' => false, 'dansPanier' => false],
                (object) ['cle' => 'nouveau', 'libelle' => 'Une autre personne', 'detail' => 'Un enfant, un proche… Tu restes son contact', 'inscrit' => false, 'annulee' => false, 'dansPanier' => false],
            ]);
        }

        $eligibilite = app(Eligibilite::class);
        $participants = $this->mesParticipants()->keyBy('id_user');
        $options = collect();

        $moi = $participants->get($user->id_user);
        $options->push((object) [
            'cle' => 'moi',
            'libelle' => 'Moi-même',
            'detail' => trim($user->prenom.' '.$user->nom),
            'inscrit' => $moi && $eligibilite->dejaInscrit($moi, $this->evenement),
            'annulee' => $moi && $eligibilite->annuleeApresReglement($moi, $this->evenement),
        ]);

        foreach ($participants->except($user->id_user)->sortBy('user.prenom') as $p) {
            $options->push((object) [
                'cle' => (string) $p->id_user,
                'libelle' => trim($p->user->prenom.' '.$p->user->nom),
                'detail' => $p->ageAu($this->evenement->date_evenement).' ans le jour J',
                'inscrit' => $eligibilite->dejaInscrit($p, $this->evenement),
                'annulee' => $eligibilite->annuleeApresReglement($p, $this->evenement),
            ]);
        }

        $options->push((object) [
            'cle' => 'nouveau',
            'libelle' => 'Une autre personne',
            'detail' => 'Un enfant, un proche… sans compte à créer',
            'inscrit' => false,
            'annulee' => false,
        ]);

        $dansPanier = $this->panier->pluck('id_participant')->map(fn ($id) => $id === $user->id_user ? 'moi' : (string) $id)->all();

        return $options->map(function ($o) use ($dansPanier) {
            $o->dansPanier = in_array($o->cle, $dansPanier, true);

            return $o;
        });
    }

    #[Computed]
    public function participant(): ?Participant
    {
        return $this->participantId ? Participant::with('user')->find($this->participantId) : null;
    }

    #[Computed]
    public function estMoi(): bool
    {
        return $this->participantId !== null && $this->participantId === $this->payeur()?->id_user;
    }

    /**
     * Épreuves proposées, avec tarif et places. Participant connu (modification depuis le
     * récapitulatif) : seulement celles ouvertes à son âge, à son tarif. Sinon toutes, avec
     * leur public et le tarif le plus bas du jour ; l'âge est vérifié à « Tes infos ».
     */
    #[Computed]
    public function courses(): Collection
    {
        $participant = $this->participant;
        $age = $participant?->ageAu($this->evenement->date_evenement);

        return $this->evenement->courses()->with('tarifs')->orderBy('heure_depart')->get()
            ->filter(fn (Course $c) => $age === null || $c->accepteAge($age))
            ->map(function (Course $course) use ($age) {
                $course->setRelation('evenement', $this->evenement);
                $restantes = $course->placesRestantes();
                $tarifsDuJour = $course->tarifs->filter(fn ($t) => $t->valide_du->lte(today()) && $t->valide_au->gte(today()));
                $prix = $age !== null ? $course->tarifPour($age)?->montant : $tarifsDuJour->min('montant');
                $ouverte = $course->inscriptionsOuvertes();

                return (object) [
                    'id' => $course->id_course,
                    'nom' => $course->nom,
                    'depart' => Carbon::parse($course->heure_depart)->format('G\hi'),
                    'distance' => $course->distance ? rtrim(rtrim(number_format((float) $course->distance, 2, ',', ''), '0'), ',').' km' : null,
                    'prix' => $prix !== null ? (float) $prix : null,
                    // Tarifs différents selon l'âge : « dès X € » tant que l'âge n'est pas connu.
                    'plusieursTarifs' => $age === null && $tarifsDuJour->pluck('montant')->map(fn ($m) => (float) $m)->unique()->count() > 1,
                    'public' => match (true) {
                        $course->age_min && $course->age_max => "{$course->age_min} à {$course->age_max} ans",
                        (bool) $course->age_min => "Dès {$course->age_min} ans",
                        (bool) $course->age_max => "Jusqu'à {$course->age_max} ans",
                        default => 'Tout public',
                    },
                    'complet' => $restantes !== null && $restantes <= 0,
                    'restantes' => $restantes,
                    'peuDePlaces' => $restantes !== null && $restantes > 0 && ($restantes <= 10 || $restantes / max($course->quota, 1) < 0.2),
                    // Dates propres à la course : pas encore ouverte (on dit quand) ou déjà close.
                    'ouverte' => $ouverte,
                    'etatDates' => $ouverte ? null : ($course->pasEncoreOuverte()
                        ? 'Ouvre le '.$course->ouvertureEffective()->translatedFormat('j F')
                        : 'Inscriptions closes'),
                    'parcours' => $course->aUnParcours() ? route('parcours.show', $course) : null,
                ];
            })
            ->values();
    }

    #[Computed]
    public function questionsDecharge(): Collection
    {
        return app(Questionnaires::class)->questions(QuestionSante::DECHARGE);
    }

    #[Computed]
    public function questionsSante(): Collection
    {
        return app(Questionnaires::class)->questions(QuestionSante::SANTE);
    }

    /** Le participant aura moins de 18 ans le jour de l'événement. */
    #[Computed]
    public function participantMineur(): bool
    {
        return $this->participant && $this->evenement
            && $this->participant->ageAu($this->evenement->date_evenement) < 18;
    }

    /** @return list<string> volets de l'étape Documents ; la santé seulement pour un mineur */
    #[Computed]
    public function volets(): array
    {
        return $this->participantMineur ? ['decharge', 'sante', 'conditions'] : ['decharge', 'conditions'];
    }

    #[Computed]
    public function totalPanier(): float
    {
        return round($this->panier->sum(fn (Inscription $i) => (float) ($this->tarifActuel($i)?->montant ?? $i->tarif->montant) + $this->montantOptions($i)) + $this->montantDon(), 2);
    }

    /** L'option proposée dans le tunnel (le t-shirt), null si aucune. */
    #[Computed]
    public function tshirt(): ?OptionEvenement
    {
        return OptionEvenement::duTunnel($this->evenement);
    }

    /** @return array<string, array{int, string}> numéro et libellé de chaque étape affichée */
    #[Computed]
    public function etapes(): array
    {
        $etapes = $this->tshirt ? self::ETAPES : array_diff_key(self::ETAPES, ['tshirt' => true]);
        $numero = 0;

        return array_map(function ($libelle) use (&$numero) {
            return [++$numero, $libelle];
        }, $etapes);
    }

    /** Options choisies pour une inscription, au prix du jour. */
    private function montantOptions(Inscription $i): float
    {
        return (float) $i->declinaisons->sum(fn ($c) => (float) $c->declinaison->optionEvenement->prix * $c->quantite);
    }

    /** Problèmes bloquants du panier (âge, places, tarif…), par inscription. */
    #[Computed]
    public function alertesPanier(): array
    {
        $eligibilite = app(Eligibilite::class);
        $alertes = [];

        foreach ($this->panier as $i) {
            $erreur = $eligibilite->dejaInscrit($i->participant, $this->evenement)
                ? 'Déjà inscrit(e) à cet événement.'
                : $eligibilite->erreur($i->participant, $i->tarif->course, $this->evenement);

            if (! $erreur && $this->voletManquant($i)) {
                $erreur = 'Documents à compléter.';
            }

            if ($erreur) {
                $alertes[$i->id_inscription] = $erreur;
            }
        }

        return $alertes;
    }

    private function tarifActuel(Inscription $i)
    {
        return $i->tarif->course->tarifPour($i->participant->ageAu($this->evenement->date_evenement));
    }

    private function montantDon(): float
    {
        return is_numeric($this->don) ? round(max((float) $this->don, 0), 2) : 0.0;
    }

    public function euros(float $montant): string
    {
        return number_format($montant, fmod($montant, 1.0) == 0.0 ? 0 : 2, ',', ' ').' €';
    }

    // ------------------------------------------------------------------
    // Navigation
    // ------------------------------------------------------------------

    private function aller(string $etape, string $sens = 'avant'): void
    {
        $this->sens = $sens;
        $this->etape = $etape;
        $this->resetErrorBag();
    }

    /**
     * Panneau précédent. Aussi appelé par le bouton « précédent » du navigateur : faux quand il
     * n'y a pas de panneau précédent dans le tunnel, le navigateur quitte alors la page.
     */
    public function retour(): bool
    {
        if (! in_array($this->etape, ['epreuve', 'documents', 'tshirt', 'don', 'recap', 'participant', 'compte'], true)) {
            return false;
        }

        match ($this->etape) {
            'epreuve' => $this->panier->isNotEmpty() ? $this->aller('recap', 'arriere') : $this->redirectRoute('home'),
            'participant', 'compte' => $this->aller('epreuve', 'arriere'),
            'documents' => ($precedent = $this->volets[array_search($this->volet, $this->volets, true) - 1] ?? null)
                ? $this->allerVolet($precedent, 'arriere')
                : $this->aller('participant', 'arriere'),
            'tshirt' => $this->allerVolet('conditions', 'arriere'),
            // Le panneau Don ne sert plus qu'au don seul, ouvert depuis la page de l'événement.
            'don' => $this->panier->isEmpty() ? $this->redirectRoute('home') : $this->aller('recap', 'arriere'),
            // Retour sur la dernière personne saisie (son t-shirt ou ses conditions), sinon la page de l'événement.
            'recap' => match (true) {
                ! $this->panier->firstWhere('id_inscription', $this->inscriptionId) => $this->redirectRoute('home'),
                (bool) $this->tshirt => $this->aller('tshirt', 'arriere'),
                default => $this->allerVolet('conditions', 'arriere'),
            },
        };

        return true;
    }

    private function allerVolet(string $volet, string $sens = 'avant'): void
    {
        $this->volet = $volet;
        $this->aller('documents', $sens);
    }

    /** Nouvelle personne à inscrire : on repart du choix de l'épreuve. */
    private function allerEpreuve(): void
    {
        $this->reset('choix', 'prenom', 'nom', 'dateNaissance', 'telephone', 'email', 'adresse', 'codePostal', 'ville', 'courseId', 'compteExistant', 'tshirtPris', 'tshirtTaille', ...self::CHAMPS_DOCUMENTS);
        $this->participantId = null;
        $this->inscriptionId = null;
        unset($this->participant, $this->courses, $this->estMoi);
        $this->aller('epreuve');
    }

    public function ajouterParticipant(): void
    {
        $this->allerEpreuve();
    }

    /** Depuis « Tes infos » (épreuve qui ne convient pas à l'âge, par exemple). */
    public function changerEpreuve(): void
    {
        $this->aller('epreuve', 'arriere');
    }

    /**
     * Email déjà associé à un compte : identification (mot de passe ou code par email), puis
     * retour au tunnel, à « Tes infos », avec l'épreuve déjà choisie.
     */
    public function seConnecter(): void
    {
        if ($this->courseId) {
            session(['tunnel.course' => $this->courseId]);
        }

        $this->aller('compte');
    }

    /** Charge une inscription du panier pour la modifier. */
    private function chargerInscription(Inscription $inscription): void
    {
        $participant = $inscription->participant;

        $this->participantId = $participant->id_user;
        $this->inscriptionId = $inscription->id_inscription;
        $moi = $participant->id_user === $this->payeur()?->id_user;
        $this->choix = $moi ? 'moi' : (string) $participant->id_user;
        $this->prenom = $participant->user->prenom;
        $this->nom = $participant->user->nom;
        $this->dateNaissance = $participant->date_naissance->format('Y-m-d');
        $this->telephone = Telephone::lisible($participant->user->telephone);
        $this->email = (string) ($moi ? $participant->user->email : $participant->email_contact);
        $this->chargerAdresse($participant);
        $this->courseId = $inscription->tarif->id_course;
        $this->chargerConsentements($inscription);
        $this->chargerTshirt($inscription);
    }

    /**
     * Choix de t-shirt déjà fait, sinon proposé par défaut. Le refus (« Je ne veux pas de t-shirt »)
     * n'a pas de ligne en base : il est retenu en session, pour ne pas recocher le t-shirt au retour.
     */
    private function chargerTshirt(Inscription $inscription): void
    {
        $option = $this->tshirt;
        $choix = $option ? $inscription->declinaisons()->whereIn('id_declinaison', $option->declinaisons->pluck('id_declinaison'))->first() : null;

        $this->tshirtPris = $option !== null && ($choix !== null || ! $this->tshirtRefuse($inscription->id_inscription));
        $this->tshirtTaille = $choix?->id_declinaison;
    }

    private function chargerConsentements(Inscription $inscription): void
    {
        $types = $inscription->typesConsentis();

        $this->accepteReglement = in_array('reglement', $types, true);
        $this->reglementLu = $this->accepteReglement;
        $this->accepteDecharge = in_array('decharge', $types, true);
        $this->accepteRgpd = in_array('rgpd', $types, true);
        $this->accepteImage = app(Consentements::class)->dernierDroitImage($inscription) ?? false;

        $questionnaires = app(Questionnaires::class);
        $this->reponsesDecharge = array_map(fn ($r) => $r === 'oui', $questionnaires->reponses($inscription, QuestionSante::DECHARGE));
        $this->reponsesSante = $questionnaires->reponses($inscription, QuestionSante::SANTE);
        $this->attestationSante = (bool) $questionnaires->dernier($inscription, QuestionSante::SANTE)?->attestation;
    }

    public function modifier(int $idInscription, string $etape): void
    {
        $inscription = $this->brouillons->firstWhere('id_inscription', $idInscription);

        if (! $inscription || ! in_array($etape, ['participant', 'epreuve', 'documents', 'tshirt'], true)) {
            return;
        }

        $this->chargerInscription($inscription);

        if ($etape === 'tshirt') {
            $this->tshirt ? $this->aller('tshirt', 'arriere') : null;

            return;
        }

        $etape === 'documents' ? $this->allerVolet('decharge', 'arriere') : $this->aller($etape, 'arriere');
    }

    /** Retire le don repris d'une commande abandonnée : la question sera reposée au moment de payer. */
    public function retirerDon(): void
    {
        $this->don = '';
        $this->recuFiscal = false;
        $this->anonyme = false;
        session()->forget(['tunnel.don', 'tunnel.recu', 'tunnel.anonyme']);
        unset($this->totalPanier);
    }

    public function retirer(int $idInscription): void
    {
        $inscription = $this->panier->firstWhere('id_inscription', $idInscription);

        // Inscrit par un groupe : c'est son responsable qui peut le retirer.
        if ($inscription?->id_groupe) {
            $this->addError('commande', "{$inscription->participant->user->prenom} fait partie du groupe {$inscription->groupe->nom} : demande à la personne qui t'a inscrit(e) de te retirer.");

            return;
        }

        // Brouillon jamais soumis : ses documents partent avec lui (clé étrangère en cascade).
        $inscription?->delete();

        unset($this->brouillons, $this->panier, $this->alertesPanier, $this->totalPanier, $this->choixParticipants);

        if ($this->panier->isEmpty()) {
            $this->allerEpreuve();
        }
    }

    // ------------------------------------------------------------------
    // Étape Participant (écran 05)
    // ------------------------------------------------------------------

    public function choisirParticipant(string $cle): void
    {
        $this->resetErrorBag();
        $this->compteExistant = false;
        $this->choix = $cle;
        $user = $this->payeur();

        // Sans compte : rien à préremplir, la saisie en cours est gardée.
        if (! $user) {
            $this->choix = in_array($cle, ['moi', 'nouveau'], true) ? $cle : '';

            return;
        }

        if ($cle === 'moi') {
            $this->prenom = $user->prenom;
            $this->nom = $user->nom;
            $this->dateNaissance = $user->participant?->date_naissance?->format('Y-m-d') ?? '';
            $this->telephone = Telephone::lisible($user->telephone);
            $this->email = (string) $user->email;
            $this->chargerAdresse($user->participant);
        } elseif ($cle === 'nouveau') {
            // Le plus souvent un enfant : même nom de famille, même adresse, et la personne qui
            // inscrit comme contact (email et téléphone), à corriger au besoin.
            $this->prenom = '';
            $this->nom = $user->nom;
            $this->dateNaissance = '';
            $this->telephone = Telephone::lisible($user->telephone);
            $this->email = (string) $user->email;
            $this->chargerAdresse($this->adresseConnue($user));
        } else {
            $p = $user->participantsGeres()->with('user')->find((int) $cle);
            if (! $p) {
                $this->choix = '';

                return;
            }
            $this->prenom = $p->user->prenom;
            $this->nom = $p->user->nom;
            $this->dateNaissance = $p->date_naissance->format('Y-m-d');
            $this->telephone = Telephone::lisible($p->user->telephone ?? $user->telephone);
            $this->email = (string) ($p->email_contact ?? $user->email);
            $this->chargerAdresse($p->adresse ? $p : $this->adresseConnue($user));
        }
    }

    private function chargerAdresse(?Participant $p): void
    {
        $this->adresse = (string) $p?->adresse;
        $this->codePostal = (string) $p?->code_postal;
        $this->ville = (string) $p?->ville;
    }

    /** Adresse déjà connue dans le foyer : celle de la personne qui inscrit, sinon d'un participant géré. */
    private function adresseConnue(User $user): ?Participant
    {
        return $this->mesParticipants()
            ->sortBy(fn (Participant $p) => $p->id_user === $user->id_user ? 0 : 1)
            ->first(fn (Participant $p) => filled($p->adresse));
    }

    public function participantSuivant(): void
    {
        // Inscriptions fermées pendant le parcours : on ne crée plus de participant.
        if (! $this->evenement?->inscriptionsOuvertes()) {
            $this->aller('ferme');

            return;
        }

        $payeur = $this->payeur();
        $sansCompte = $payeur === null;
        $this->compteExistant = false;

        // Compte connecté : son email ne change pas ici (« Mon compte »).
        if ($this->choix === 'moi' && Auth::check()) {
            $this->email = (string) $payeur->email;
        }

        $this->telephone = Telephone::normaliser($this->telephone);
        $this->payeurTelephone = Telephone::normaliser($this->payeurTelephone);
        $this->email = Str::lower(trim($this->email));
        $this->payeurEmail = Str::lower(trim($this->payeurEmail));

        // Pour un enfant ou un proche, email et téléphone vides = ceux de la personne qui inscrit.
        $contactDuPayeur = $this->choix !== 'moi';
        $telephone = ['required', 'regex:/^0[1-9]\d{8}$/'];
        $regles = [
            'courseId' => 'required|integer',
            'choix' => 'required|string',
            'prenom' => 'required|string|max:100',
            'nom' => 'required|string|max:100',
            'dateNaissance' => 'required|date_format:Y-m-d|before:today|after:1900-01-01',
            'telephone' => $contactDuPayeur ? Telephone::REGLE : $telephone,
            'email' => [$contactDuPayeur ? 'nullable' : 'required', 'email:rfc', 'max:254'],
            'adresse' => 'required|string|max:255',
            'codePostal' => 'required|string|max:10',
            'ville' => 'required|string|max:100',
        ];

        if ($sansCompte && $this->choix === 'nouveau') {
            $regles += [
                'payeurPrenom' => 'required|string|max:100',
                'payeurNom' => 'required|string|max:100',
                'payeurEmail' => 'required|email:rfc|max:254',
                'payeurTelephone' => $telephone,
            ];
        }

        $this->validate($regles, [
            'courseId.required' => "Choisis d'abord une épreuve.",
            'choix.required' => 'Choisis qui tu inscris.',
            'dateNaissance.before' => 'La date de naissance doit être dans le passé.',
            'dateNaissance.after' => 'Vérifie la date de naissance.',
            'telephone.regex' => Telephone::MESSAGE,
            'payeurTelephone.regex' => Telephone::MESSAGE,
        ], [
            'dateNaissance' => 'date de naissance',
            'prenom' => 'prénom',
            'email' => 'adresse email',
            'codePostal' => 'code postal',
            'payeurPrenom' => 'prénom',
            'payeurNom' => 'nom',
            'payeurEmail' => 'adresse email',
            'payeurTelephone' => 'téléphone',
        ]);

        // Sans compte, l'email de qui inscrit ne doit appartenir à aucun compte : sinon, connexion.
        $emailPayeur = $this->choix === 'moi' ? $this->email : $this->payeurEmail;
        if ($sansCompte && User::where('email', $emailPayeur)->exists()) {
            $this->compteExistant = true;
            $this->addError($this->choix === 'moi' ? 'email' : 'payeurEmail', 'Tu as déjà un compte avec cet email : connecte-toi pour continuer.');

            return;
        }

        // Sans compte, on peut encore corriger son email (faute de frappe) tant qu'il est libre.
        if (! $sansCompte && $this->choix === 'moi' && $this->email !== $payeur->email
            && User::where('email', $this->email)->whereKeyNot($payeur->id_user)->exists()) {
            $this->addError('email', 'Cet email est déjà celui d\'un autre compte.');

            return;
        }

        // Chaque passage sans compte crée un compte : 10 par heure et par adresse IP, pas plus.
        $cle = 'tunnel-compte:'.request()->ip();
        if ($sansCompte && RateLimiter::tooManyAttempts($cle, 10)) {
            $this->addError($this->choix === 'moi' ? 'email' : 'payeurEmail', 'Trop de tentatives. Réessaie dans '.ceil(RateLimiter::availableIn($cle) / 60).' minutes.');

            return;
        }

        DB::beginTransaction();

        try {
            if ($sansCompte) {
                RateLimiter::hit($cle, 3600);
                $payeur = $this->choix === 'moi'
                    ? User::create(['email' => $this->email, 'prenom' => trim($this->prenom), 'nom' => trim($this->nom), 'telephone' => $this->telephone])
                    : User::create(['email' => $this->payeurEmail, 'prenom' => trim($this->payeurPrenom), 'nom' => trim($this->payeurNom), 'telephone' => $this->payeurTelephone]);
            }

            $participant = $this->enregistrerParticipant($payeur);

            // Participant déjà inscrit : rien n'est enregistré. Sa date de naissance, qui fixe son
            // épreuve, son tarif et le questionnaire de santé, ne se change pas par le tunnel.
            $eligibilite = app(Eligibilite::class);
            $erreur = match (true) {
                $eligibilite->dejaInscrit($participant, $this->evenement) => "{$participant->user->prenom} est déjà inscrit(e) à Run For Lorène. Retrouve son inscription dans ton espace.",
                $eligibilite->annuleeApresReglement($participant, $this->evenement) => $this->messageAnnulee($participant->user->prenom),
                default => null,
            };

            if ($erreur) {
                DB::rollBack();
                $this->addError('choix', $erreur);

                return;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if ($sansCompte) {
            PayeurTunnel::retenir($payeur);
        }

        $participant->load('user');
        $this->telephone = Telephone::lisible($participant->user->telephone);
        $this->participantId = $participant->id_user;
        $this->choix = $participant->id_user === $payeur->id_user ? 'moi' : (string) $participant->id_user;
        unset($this->participant, $this->courses, $this->estMoi, $this->choixParticipants, $this->brouillons, $this->panier, $this->alertesPanier);

        $this->creerBrouillon();
    }

    /** Enregistre la personne inscrite (soi-même, nouveau participant géré ou participant déjà géré). */
    private function enregistrerParticipant(User $payeur): Participant
    {
        $prenom = trim($this->prenom);
        $nom = trim($this->nom);
        $adresse = ['adresse' => trim($this->adresse), 'code_postal' => trim($this->codePostal), 'ville' => trim($this->ville)];

        if ($this->choix === 'moi') {
            $payeur->fill(['prenom' => $prenom, 'nom' => $nom, 'telephone' => $this->telephone]);
            // Sans compte (pas encore de mot de passe) : correction d'une faute de frappe dans l'email.
            if ($payeur->mot_de_passe === null && ! Auth::check()) {
                $payeur->email = $this->email;
            }
            $payeur->save();

            $moi = Participant::firstOrNew(['id_user' => $payeur->id_user]);
            $moi->fill($adresse);
            $moi->date_naissance = $this->dateNaissance;
            $moi->pays ??= 'France';
            $moi->save();

            return $moi->setRelation('user', $payeur);
        }

        // Contact d'un enfant ou d'un proche : à défaut, celui de la personne qui inscrit.
        $telephone = $this->telephone ?: $payeur->telephone;
        $email = $this->email ?: $payeur->email;

        if ($this->choix === 'nouveau') {
            // Même prénom, nom et date de naissance qu'un participant déjà géré : c'est lui.
            $gere = $payeur->participantsGeres()
                ->whereDate('date_naissance', $this->dateNaissance)
                ->whereHas('user', fn ($q) => $q->where('prenom', $prenom)->where('nom', $nom))
                ->first();

            if (! $gere) {
                $compte = User::create(['prenom' => $prenom, 'nom' => $nom, 'telephone' => $telephone]);

                return Participant::create([
                    'id_user' => $compte->id_user,
                    'date_naissance' => $this->dateNaissance,
                    'email_contact' => $email,
                    ...$adresse,
                    'pays' => 'France',
                    'id_responsable' => $payeur->id_user,
                ])->setRelation('user', $compte);
            }
        } else {
            $gere = $payeur->participantsGeres()->find((int) $this->choix);
            abort_unless($gere, 403);
            $gere->date_naissance = $this->dateNaissance;
        }

        $gere->user->fill(['prenom' => $prenom, 'nom' => $nom, 'telephone' => $telephone])->save();
        $gere->fill(['email_contact' => $email, ...$adresse])->save();

        return $gere;
    }

    // ------------------------------------------------------------------
    // Étape Épreuve (écran 02)
    // ------------------------------------------------------------------

    public function choisirCourse(int $id): void
    {
        $this->courseId = $id;
        $this->resetErrorBag('courseId');
    }

    public function epreuveSuivant(): void
    {
        $this->validate(['courseId' => 'required|integer'], ['courseId.required' => 'Choisis une épreuve.']);

        $course = $this->evenement->courses()->find($this->courseId);

        if (! $course) {
            $this->addError('courseId', 'Choisis une épreuve dans la liste.');

            return;
        }

        // Participant déjà connu (modification depuis le récapitulatif) : on applique tout de suite.
        if ($this->participantId) {
            $this->creerBrouillon();

            return;
        }

        // Sinon, l'âge sera vérifié à « Tes infos » ; on écarte déjà ce qui n'est pas disponible.
        $course->setRelation('evenement', $this->evenement);
        $erreur = match (true) {
            ! $course->inscriptionsOuvertes() => $course->pasEncoreOuverte()
                ? "Les inscriptions à {$course->nom} ouvrent le {$course->ouvertureEffective()->translatedFormat('j F \à G\hi')}."
                : "Les inscriptions à {$course->nom} sont closes.",
            $course->estComplete() => "{$course->nom} est complète.",
            default => null,
        };

        if ($erreur) {
            $this->addError('courseId', $erreur);

            return;
        }

        $this->aller('participant');
    }

    /**
     * Inscription en brouillon du participant sur l'épreuve choisie (âge, tarif et places
     * vérifiés), puis premier volet de documents encore à remplir. En cas de souci, l'erreur
     * reste sur le panneau en cours (« Tes infos » ou « Épreuve »), avec « Changer d'épreuve ».
     */
    private function creerBrouillon(): void
    {
        $evenement = $this->evenement;
        $participant = $this->participant;
        abort_unless($participant, 403);

        $course = $evenement->courses()->find($this->courseId);

        if (! $course) {
            $this->addError('courseId', 'Choisis une épreuve dans la liste.');

            return;
        }

        $eligibilite = app(Eligibilite::class);

        if ($erreur = $eligibilite->erreur($participant, $course, $evenement)) {
            $this->addError('courseId', $erreur);

            return;
        }

        $tarif = $eligibilite->tarif($participant, $course, $evenement);

        $inscription = DB::transaction(function () use ($evenement, $participant, $tarif) {
            $inscription = Inscription::where('id_evenement', $evenement->id_evenement)
                ->where('id_participant', $participant->id_user)
                ->lockForUpdate()
                ->first();

            if ($inscription && ! in_array($inscription->statut, [Inscription::BROUILLON, Inscription::ANNULEE], true)) {
                return null;
            }

            if ($inscription && app(Eligibilite::class)->annuleeApresReglement($participant, $evenement)) {
                return false;
            }

            $inscription ??= new Inscription([
                'id_evenement' => $evenement->id_evenement,
                'id_participant' => $participant->id_user,
            ]);

            $inscription->forceFill([
                'id_tarif' => $tarif->id_tarif,
                'statut' => Inscription::BROUILLON,
                'id_commande' => null,
                'prix_paye' => 0,
                'dossard' => null,
            ])->save();

            return $inscription;
        });

        if ($inscription === false) {
            $this->addError('courseId', $this->messageAnnulee($participant->user->prenom));

            return;
        }

        if (! $inscription) {
            $this->addError('courseId', "{$participant->user->prenom} est déjà inscrit(e) à cet événement.");

            return;
        }

        $this->inscriptionId = $inscription->id_inscription;
        $this->chargerConsentements($inscription);
        $this->chargerTshirt($inscription);
        unset($this->brouillons, $this->panier, $this->totalPanier, $this->alertesPanier, $this->volets, $this->participantMineur);

        // Les documents se relisent à chaque passage (préremplis s'ils ont déjà été remplis).
        $this->allerVolet('decharge');
    }

    // ------------------------------------------------------------------
    // Étape Documents (écran 06) : décharge, santé (mineurs), conditions
    // ------------------------------------------------------------------

    private function messageAnnulee(string $prenom): string
    {
        return "L'inscription de {$prenom} à Run For Lorène a été annulée par l'association. Pour la refaire, contacte l'association.";
    }

    /** Premier volet encore à remplir pour cette inscription, ou null si tout est fait. */
    private function voletManquant(Inscription $inscription): ?string
    {
        return match (true) {
            $inscription->dechargeManquante() => 'decharge',
            $inscription->questionnaireManquant() => 'sante',
            ! $inscription->consentementsAcceptes() => 'conditions',
            default => null,
        };
    }

    private function inscriptionEnCours(): Inscription
    {
        $inscription = $this->inscriptionId ? $this->brouillons->firstWhere('id_inscription', $this->inscriptionId) : null;
        abort_unless($inscription, 403);

        return $inscription;
    }

    /** Tous les textes légaux obligatoires sont publiés ; sinon erreur sur $champ. */
    private function textesPublies(string $champ): bool
    {
        $textes = app(Consentements::class)->textes($this->evenement);
        // Publié en base ne suffit pas : le PDF doit être lisible (lien « Lire le règlement »).
        $manquants = collect(TexteLegal::OBLIGATOIRES)->reject(fn ($t) => $textes->get($t)?->fichierPresent());

        if ($manquants->isNotEmpty()) {
            report(new RuntimeException('Textes légaux manquants : '.$manquants->implode(', ')));
            $this->addError($champ, "Un document légal n'est pas encore publié. Réessaie plus tard ou contacte l'association.");

            return false;
        }

        return true;
    }

    /** Volet qui suit $fait dans l'étape Documents, puis le t-shirt ou le récapitulatif. */
    private function voletSuivant(string $fait): void
    {
        unset($this->brouillons, $this->panier, $this->alertesPanier);

        $suivant = $this->volets[array_search($fait, $this->volets, true) + 1] ?? null;

        if ($suivant) {
            $this->allerVolet($suivant);
        } elseif ($manquant = $this->voletManquant($this->inscriptionEnCours())) {
            // Volet sauté (reprise, changement d'âge) : on y retourne avant de quitter l'étape.
            $this->allerVolet($manquant, 'arriere');
        } else {
            $this->aller($this->tshirt ? 'tshirt' : $this->etapeApresOptions());
        }
    }

    // ------------------------------------------------------------------
    // Étape T-shirt : proposé par défaut (payant), taille, aperçu, case « Je ne veux pas de t-shirt »
    // ------------------------------------------------------------------

    private function tshirtRefuse(int $idInscription): bool
    {
        return in_array($idInscription, session('tunnel.sans_tshirt', []), true);
    }

    private function retenirRefusTshirt(int $idInscription, bool $refuse): void
    {
        $refus = array_values(array_diff(session('tunnel.sans_tshirt', []), [$idInscription]));
        session(['tunnel.sans_tshirt' => $refuse ? [...$refus, $idInscription] : $refus]);
    }

    /** Case « Je ne veux pas de t-shirt ». */
    public function refuserTshirt(bool $refuse): void
    {
        $this->tshirtPris = ! $refuse;
        $this->resetErrorBag('tshirtTaille');
    }

    public function choisirTaille(int $id): void
    {
        $this->tshirtTaille = $id;
        $this->tshirtPris = true;
        $this->resetErrorBag('tshirtTaille');
    }

    public function tshirtSuivant(): void
    {
        $inscription = $this->inscriptionEnCours();
        $option = $this->tshirt;
        abort_unless($option, 403);

        $taille = null;

        if ($this->tshirtPris) {
            $this->validate(['tshirtTaille' => 'required|integer'], ['tshirtTaille.required' => 'Choisis une taille, ou coche « Je ne veux pas de t-shirt ».']);

            $taille = $option->declinaisons->firstWhere('id_declinaison', $this->tshirtTaille);

            if (! $taille) {
                $this->addError('tshirtTaille', 'Choisis une taille dans la liste.');

                return;
            }

            if ($taille->epuisee()) {
                $this->addError('tshirtTaille', "Plus de taille {$taille->libelle} : choisis-en une autre.");

                return;
            }
        }

        DB::transaction(function () use ($inscription, $option, $taille) {
            InscriptionDeclinaison::where('id_inscription', $inscription->id_inscription)
                ->whereIn('id_declinaison', $option->declinaisons->pluck('id_declinaison'))
                ->delete();

            if ($taille) {
                InscriptionDeclinaison::create([
                    'id_inscription' => $inscription->id_inscription,
                    'id_declinaison' => $taille->id_declinaison,
                    'quantite' => 1,
                    'prix_unitaire' => $option->prix,
                ]);
            }
        });

        if (! $taille) {
            $this->tshirtTaille = null;
        }

        $this->retenirRefusTshirt($inscription->id_inscription, $taille === null);

        unset($this->brouillons, $this->panier, $this->totalPanier, $this->alertesPanier);
        $this->aller($this->etapeApresOptions());
    }

    public function dechargeSuivant(): void
    {
        $inscription = $this->inscriptionEnCours();

        $regles = ['accepteDecharge' => 'accepted'];
        foreach ($this->questionsDecharge as $q) {
            $regles["reponsesDecharge.{$q->id_question}"] = 'accepted';
        }

        $this->validate($regles, [
            'accepteDecharge.accepted' => "Coche « J'ai lu et j'approuve » pour valider la décharge.",
            'reponsesDecharge.*.accepted' => Questionnaires::AFFIRMATION_REQUISE,
        ]);

        if (! $this->textesPublies('accepteDecharge')) {
            return;
        }

        // Ni affirmations actives ni décharge publiée : rien à enregistrer, le volet
        // reviendrait en boucle sans explication.
        if ($this->questionsDecharge->isEmpty() && ! app(Consentements::class)->textes($this->evenement)->has('decharge')) {
            report(new RuntimeException('Décharge : ni affirmation active ni texte publié.'));
            $this->addError('accepteDecharge', "La décharge n'est pas encore publiée. Réessaie plus tard ou contacte l'association.");

            return;
        }

        app(Questionnaires::class)->remplirDecharge($inscription, $this->reponsesDecharge, $this->payeur()->id_user, request()->ip());

        $this->voletSuivant('decharge');
    }

    public function santeSuivant(): void
    {
        $inscription = $this->inscriptionEnCours();

        if (! $this->participantMineur) {
            $this->voletSuivant('sante');

            return;
        }

        $ouiNon = 'required|in:'.implode(',', Questionnaires::REPONSES);
        $regles = ['attestationSante' => 'accepted'];
        foreach ($this->questionsSante as $q) {
            $regles["reponsesSante.{$q->id_question}"] = $ouiNon;
        }

        $this->validate($regles, [
            'reponsesSante.*.required' => 'Réponds par oui ou par non.',
            'reponsesSante.*.in' => 'Réponds par oui ou par non.',
            'attestationSante.accepted' => "Coche l'attestation pour continuer.",
        ]);

        try {
            app(Questionnaires::class)->enregistrer($inscription, QuestionSante::SANTE, $this->reponsesSante, $this->attestationSante, $this->payeur()->id_user);
        } catch (ValidationException $e) {
            $this->addError('attestationSante', $e->validator->errors()->first());

            return;
        }

        $this->voletSuivant('sante');
    }

    public function conditionsSuivant(): void
    {
        $inscription = $this->inscriptionEnCours();

        $this->validate([
            'reglementLu' => 'accepted',
            'accepteReglement' => 'accepted',
            'accepteRgpd' => 'accepted',
        ], [
            'reglementLu.accepted' => "Fais défiler le règlement jusqu'en bas avant de l'accepter.",
            'accepteReglement.accepted' => 'Il faut accepter le règlement pour continuer.',
            'accepteRgpd.accepted' => 'Il faut accepter le traitement des données pour continuer.',
        ]);

        if (! $this->textesPublies('accepteReglement')) {
            return;
        }

        app(Consentements::class)->enregistrer($inscription, $this->accepteImage, $this->payeur()->id_user, request()->ip());

        $this->voletSuivant('conditions');
    }

    // ------------------------------------------------------------------
    // Étape Don (écran 07)
    // ------------------------------------------------------------------

    public function choisirDon(int $montant): void
    {
        $this->don = (string) $montant;
        $this->resetErrorBag('don');
    }

    public function donSuivant(): void
    {
        $this->validerDon();
        $this->enregistrerDon();
    }

    private function validerDon(): void
    {
        $this->don = str_replace([',', ' ', '€'], ['.', '', ''], trim($this->don));

        $this->validate([
            'don' => ['nullable', 'numeric', 'min:0', 'max:10000', 'regex:/^\d+(\.\d{1,2})?$/'],
        ], [
            'don.numeric' => 'Indique un montant en euros, par exemple 15.',
            'don.regex' => 'Indique un montant en euros, par exemple 15 ou 15,50.',
            'don.max' => 'Pour un don de plus de 10 000 €, contacte directement l\'association.',
        ]);
    }

    private function enregistrerDon(bool $versRecap = true): void
    {
        if ($this->montantDon() <= 0) {
            $this->recuFiscal = false;
            $this->anonyme = false;
        }

        session([
            'tunnel.don' => $this->montantDon() > 0 ? (string) $this->montantDon() : '',
            'tunnel.recu' => $this->recuFiscal,
            'tunnel.anonyme' => $this->anonyme,
        ]);

        unset($this->totalPanier);

        if ($versRecap) {
            $this->aller('recap');
        }
    }

    // ------------------------------------------------------------------
    // Étape Récapitulatif (écran 08) → fenêtre « Un don ? » → paiement (écran 09)
    // ------------------------------------------------------------------

    /** Fenêtre de don, réponse « Non » : on paie sans don. */
    public function payerSansDon()
    {
        $this->don = '';
        $this->recuFiscal = false;
        $this->anonyme = false;

        return $this->payer();
    }

    /** Fenêtre de don, réponse « Oui » puis montant : le don rejoint la commande. */
    public function payerAvecDon()
    {
        $this->validerDon();

        if ($this->montantDon() <= 0) {
            $this->addError('don', 'Choisis un montant, ou réponds « Non » pour passer au paiement.');

            return null;
        }

        $this->enregistrerDon(versRecap: false);

        return $this->payer();
    }

    public function payer()
    {
        abort_unless($this->payeur(), 403);
        unset($this->brouillons, $this->panier, $this->alertesPanier);

        if ($this->alertesPanier) {
            $this->addError('commande', 'Corrige les points signalés avant de payer.');

            return null;
        }

        try {
            $commande = app(PasserCommande::class)(
                $this->payeur(),
                $this->evenement,
                $this->panier,
                $this->montantDon(),
                $this->recuFiscal,
                $this->anonyme,
            );
        } catch (ValidationException $e) {
            unset($this->brouillons, $this->panier, $this->alertesPanier);
            $this->addError('commande', $e->validator->errors()->first());

            return null;
        }

        session()->forget(['tunnel.don', 'tunnel.recu', 'tunnel.anonyme']);

        if ($commande->statut === Commande::PAYEE) {
            return $this->redirectRoute('inscription.confirmation', $commande);
        }

        try {
            return $this->redirect(app(DemarrerPaiement::class)($commande));
        } catch (ValidationException $e) {
            session()->flash('erreur', $e->validator->errors()->first());
        } catch (\Throwable $e) {
            report($e);
            session()->flash('erreur', 'Le service de paiement ne répond pas. Réessaie dans un instant.');
        }

        return $this->redirectRoute('inscription.echec', $commande);
    }
}; ?>

{{--
    Bouton « précédent » du navigateur : le tunnel tient sur une seule adresse, il ferait donc
    quitter l'inscription. Une entrée d'historique est ajoutée ; « précédent » appelle alors le
    panneau précédent, puis quitte la page quand il n'y en a plus.
--}}
<div x-data="{
        init() {
            history.pushState({ rflTunnel: true }, '');
            window.addEventListener('popstate', async () => {
                if (await $wire.retour()) {
                    history.pushState({ rflTunnel: true }, '');
                } else {
                    history.back();
                }
            });
        },
    }">
    @php
        [$numero, $libelle] = $donSeul ? [null, null] : ($this->etapes[$etape] ?? [null, null]);
        $nbEtapes = count($this->etapes) + 1;
    @endphp

    @if ($numero)
        <div class="mb-6">
            <p class="mb-2 text-sm text-gris-texte">Étape {{ $numero }} sur {{ $nbEtapes }} &middot; {{ $libelle }}</p>
            <div class="h-1.5 w-full overflow-hidden rounded-full bg-bordure" role="progressbar" aria-valuemin="1" aria-valuemax="{{ $nbEtapes }}" aria-valuenow="{{ $numero }}" aria-label="Progression de l'inscription">
                <div class="h-full rounded-full bg-vert transition-all duration-300" style="width: {{ round($numero / $nbEtapes * 100) }}%"></div>
            </div>
        </div>
    @endif

    {{--
        Nouveau panneau (étape ou volet) : retour en haut de page, focus sur son titre pour le
        clavier et les lecteurs d'écran. Rien au premier affichage (les champs ont leur autofocus).
    --}}
    <div wire:key="panneau-{{ $etape }}-{{ $volet }}-{{ $participantId }}" class="{{ $sens === 'avant' ? 'rfl-glisse-avant' : 'rfl-glisse-arriere' }}"
        x-data x-init="
            if (! window.rflPanneauVu) { window.rflPanneauVu = true; return; }
            window.scrollTo({ top: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            $nextTick(() => {
                const titre = $el.querySelector('h1, h2');
                if (titre) { titre.setAttribute('tabindex', '-1'); titre.classList.add('outline-none'); titre.focus({ preventScroll: true }); }
            });
        ">

    {{-- Inscriptions fermées --}}
    @if ($etape === 'ferme')
        <h1 class="font-display text-2xl text-vert">Inscriptions fermées</h1>
        @if (! $this->evenement)
            <p class="mt-3 text-sm text-gris-texte">Aucun événement n'est ouvert aux inscriptions pour le moment.</p>
        @elseif (now()->lt($this->evenement->ouverture))
            <p class="mt-3 text-sm text-gris-texte">Les inscriptions à {{ $this->evenement->nom }} ouvrent le {{ $this->evenement->ouverture->translatedFormat('j F Y \à G\hi') }}. À très vite !</p>
        @else
            <p class="mt-3 text-sm text-gris-texte">Les inscriptions à {{ $this->evenement->nom }} sont closes. Tu peux toujours soutenir la cause par un don.</p>
        @endif
        <div class="mt-8 flex items-center justify-between">
            <a href="{{ route('home') }}" class="rfl-lien">Retour à l'événement</a>
            @auth
                <a href="{{ route('espace') }}" class="rfl-btn">Mon espace</a>
            @endauth
        </div>
    @endif

    {{-- Compte : don seul, ou email déjà connu (« connecte-toi »), puis retour ici --}}
    @if ($etape === 'compte')
        @if ($donSeul)
            <h1 class="font-display text-2xl text-vert">Soutenir Run For Lorène</h1>
            <p class="mt-1 mb-6 text-sm text-gris-texte">Identifie-toi d'abord : ton don est rattaché à ton compte, pour ton reçu fiscal et ton historique.</p>
        @else
            <p class="mb-4 rounded-2xl bg-vert-clair px-4 py-3 text-sm text-vert">Connecte-toi pour continuer ton inscription : ton épreuve reste choisie.</p>
        @endif
        <livewire:auth.identification :destination="route('inscription.tunnel', $donSeul ? ['don' => 1] : [])" />
        @unless ($donSeul)
            <div class="mt-6"><button type="button" wire:click="retour" class="rfl-lien">Retour</button></div>
        @endunless
    @endif

    {{-- Épreuve (écran 02) : en premier, avant de savoir qui s'inscrit --}}
    @if ($etape === 'epreuve')
        <h1 class="font-display text-2xl text-vert">{{ $this->participant && ! $this->estMoi ? 'Quelle épreuve pour '.$this->participant->user->prenom.' ?' : 'Choisis ton épreuve' }}</h1>
        <p class="mt-1 mb-6 text-sm text-gris-texte">{{ $this->evenement->nom }} &middot; {{ $this->evenement->date_evenement->translatedFormat('l j F Y') }}</p>

        @error('courseId') <p class="mb-4 rfl-alerte-erreur" role="alert">{{ $message }}</p> @enderror

        @if ($this->courses->isEmpty())
            <p class="rounded-2xl bg-moutarde/15 px-4 py-3 text-sm text-vert-sombre">
                @if ($this->participant)
                    Aucune épreuve n'est ouverte {{ $this->estMoi ? 'à ton âge' : 'à l\'âge de '.$this->participant->user->prenom }} ({{ $this->participant->ageAu($this->evenement->date_evenement) }} ans le jour J). Vérifie la date de naissance.
                @else
                    Les épreuves seront bientôt annoncées.
                @endif
            </p>
        @else
            <div class="space-y-3" role="radiogroup" aria-label="Épreuves">
                @foreach ($this->courses as $course)
                    @php $indisponible = $course->complet || $course->prix === null || ! $course->ouverte; @endphp
                    <div wire:key="course-{{ $course->id }}">
                    <button type="button"
                        role="radio"
                        aria-checked="{{ $courseId === $course->id ? 'true' : 'false' }}"
                        wire:click="choisirCourse({{ $course->id }})"
                        @disabled($indisponible)
                        class="w-full rounded-2xl border-2 p-4 text-left transition-colors focus-visible:outline-2 focus-visible:outline-vert {{ $indisponible ? 'cursor-not-allowed border-bordure opacity-50' : ($courseId === $course->id ? 'border-vert bg-vert-clair' : 'border-bordure hover:border-vert/50') }}">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <p class="font-display text-vert">{{ $course->nom }}</p>
                                <p class="text-sm text-gris-texte">
                                    Départ {{ $course->depart }}@if ($course->distance) &middot; {{ $course->distance }}@endif
                                    @unless ($this->participant) &middot; {{ $course->public }}@endunless
                                    &middot; {{ $course->prix === null ? 'Tarif indisponible' : ($course->plusieursTarifs ? 'dès ' : '').$this->euros($course->prix) }}
                                </p>
                            </div>
                            @if ($course->complet)
                                <span class="shrink-0 rounded-full bg-bordure px-3 py-1 text-sm font-bold text-gris-texte">Complet</span>
                            @elseif ($course->etatDates)
                                <span class="shrink-0 rounded-full bg-bordure px-3 py-1 text-sm font-bold text-gris-texte">{{ $course->etatDates }}</span>
                            @elseif ($course->peuDePlaces)
                                <span class="shrink-0 rounded-full bg-moutarde/20 px-3 py-1 text-sm font-bold text-vert-sombre">Plus que {{ $course->restantes }} {{ $course->restantes > 1 ? 'places' : 'place' }}</span>
                            @endif
                        </div>
                    </button>
                    @if ($course->parcours)
                        <a href="{{ $course->parcours }}" target="_blank" rel="noopener" class="mt-1 ml-4 inline-block rfl-lien text-sm">Voir le parcours {{ $course->nom }} (PDF)</a>
                    @endif
                    </div>
                @endforeach
            </div>
            @unless ($this->participant)
                <p class="mt-4 text-xs text-gris-texte">L'âge pris en compte est celui du jour de l'événement : il est vérifié à l'étape suivante.</p>
            @endunless
        @endif

        <div class="mt-8 flex items-center justify-between">
            <button type="button" wire:click="retour" class="rfl-lien">{{ $this->panier->isNotEmpty() ? 'Voir ma commande' : 'Retour' }}</button>
            <button type="button" wire:click="epreuveSuivant" @disabled(! $courseId) wire:loading.attr="disabled" class="rfl-btn">Continuer</button>
        </div>
    @endif

    {{-- Tes infos (écran 05) : qui s'inscrit, coordonnées complètes ; sans compte, qui inscrit --}}
    @if ($etape === 'participant')
        @php
            $sansCompte = $this->sansCompte;
            $courseChoisie = $courseId ? $this->evenement->courses()->find($courseId) : null;
        @endphp
        <form wire:submit="participantSuivant" novalidate>
            <h1 class="font-display text-2xl text-vert">Tes infos</h1>
            <p class="mt-1 mb-6 text-sm text-gris-texte">
                @if ($courseChoisie)
                    {{ $courseChoisie->nom }} &middot; <button type="button" wire:click="changerEpreuve" class="rfl-lien">changer d'épreuve</button>
                @endif
                @if ($sansCompte)
                    <span class="block mt-1">Pas besoin de compte : tu pourras en créer un après le paiement. Déjà un compte ? <button type="button" wire:click="seConnecter" class="rfl-lien">Connecte-toi</button></span>
                @endif
            </p>

            @error('courseId')
                <div class="mb-5 rfl-alerte-erreur" role="alert">
                    <p>{{ $message }}</p>
                    <button type="button" wire:click="changerEpreuve" class="mt-2 rfl-lien">Choisir une autre épreuve</button>
                </div>
            @enderror

            <fieldset>
                <legend class="mb-2 text-sm font-bold text-vert-sombre">Qui participe ?</legend>
                <div class="space-y-2">
                    @foreach ($this->choixParticipants as $option)
                        <button type="button"
                            wire:click="choisirParticipant('{{ $option->cle }}')"
                            @disabled($option->inscrit || $option->annulee)
                            aria-pressed="{{ $choix === $option->cle ? 'true' : 'false' }}"
                            class="flex w-full items-center justify-between gap-3 rounded-2xl border-2 px-4 py-3 text-left transition-colors focus-visible:outline-2 focus-visible:outline-vert {{ $option->inscrit || $option->annulee ? 'cursor-not-allowed border-bordure opacity-50' : ($choix === $option->cle ? 'border-vert bg-vert-clair' : 'border-bordure hover:border-vert/50') }}">
                            <span>
                                <span class="block font-bold text-vert-sombre">{{ $option->libelle }}</span>
                                <span class="block text-sm text-gris-texte">{{ $option->detail }}</span>
                            </span>
                            @if ($option->inscrit)
                                <span class="shrink-0 rounded-full bg-vert-clair px-3 py-1 text-xs font-bold text-vert">Déjà inscrit(e)</span>
                            @elseif ($option->annulee)
                                <span class="shrink-0 rounded-full bg-bordure px-3 py-1 text-xs font-bold text-gris-texte">Inscription annulée</span>
                            @elseif ($option->dansPanier)
                                <span class="shrink-0 rounded-full bg-moutarde/20 px-3 py-1 text-xs font-bold text-vert-sombre">Dans ta commande</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            </fieldset>
            @error('choix') <p class="rfl-erreur">{{ $message }}</p> @enderror

            @if ($choix !== '')
                {{-- Sans compte, on inscrit quelqu'un d'autre : d'abord la personne qui inscrit (et paie). --}}
                @if ($sansCompte && $choix === 'nouveau')
                    <div class="mt-6 border-t border-bordure pt-6"><fieldset>
                        <legend class="mb-1 font-display text-lg text-vert">Toi, qui inscris</legend>
                        <p class="mb-4 text-sm text-gris-texte">Tu reçois la confirmation et restes le contact de la personne inscrite.</p>
                        <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="payeurPrenom" class="rfl-label">Ton prénom</label>
                                <input wire:model="payeurPrenom" id="payeurPrenom" type="text" autocomplete="given-name" required class="rfl-champ">
                                @error('payeurPrenom') <p class="rfl-erreur">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="payeurNom" class="rfl-label">Ton nom</label>
                                <input wire:model="payeurNom" id="payeurNom" type="text" autocomplete="family-name" required class="rfl-champ">
                                @error('payeurNom') <p class="rfl-erreur">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="payeurEmail" class="rfl-label">Ton email</label>
                                <input wire:model="payeurEmail" id="payeurEmail" type="email" inputmode="email" autocomplete="email" required class="rfl-champ">
                                @error('payeurEmail')
                                    <p class="rfl-erreur">{{ $message }}</p>
                                    @if ($compteExistant)<button type="button" wire:click="seConnecter" class="mt-1 rfl-btn px-4 py-2 text-sm">Me connecter</button>@endif
                                @enderror
                            </div>
                            <div>
                                <label for="payeurTelephone" class="rfl-label">Ton téléphone</label>
                                <input wire:model="payeurTelephone" id="payeurTelephone" type="tel" inputmode="tel" autocomplete="tel" placeholder="06 12 34 56 78" required class="rfl-champ">
                                @error('payeurTelephone') <p class="rfl-erreur">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </fieldset></div>
                @endif

                <div class="mt-6 border-t border-bordure pt-6"><fieldset>
                    <legend class="mb-4 font-display text-lg text-vert">{{ $choix === 'moi' ? 'Toi' : 'La personne inscrite' }}</legend>
                    <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="prenom" class="rfl-label">Prénom</label>
                            <input wire:model="prenom" id="prenom" type="text" autocomplete="{{ $choix === 'moi' ? 'given-name' : 'off' }}" required class="rfl-champ">
                            @error('prenom') <p class="rfl-erreur">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="nom" class="rfl-label">Nom</label>
                            <input wire:model="nom" id="nom" type="text" autocomplete="{{ $choix === 'moi' ? 'family-name' : 'off' }}" required class="rfl-champ">
                            @error('nom') <p class="rfl-erreur">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <label for="dateNaissance" class="rfl-label">Date de naissance</label>
                    <input wire:model="dateNaissance" id="dateNaissance" type="date" required min="1900-01-01" max="{{ now()->subDay()->toDateString() }}" class="rfl-champ" aria-describedby="naissance-aide">
                    <p id="naissance-aide" class="mt-2 text-xs text-gris-texte">L'âge le jour de l'événement doit correspondre à l'épreuve.</p>
                    @error('dateNaissance') <p class="rfl-erreur">{{ $message }}</p> @enderror

                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="email" class="rfl-label">Email</label>
                            @if ($choix === 'moi' && auth()->check())
                                <p id="email" class="rfl-champ flex items-center bg-fond text-gris-texte">{{ auth()->user()->email }}</p>
                            @else
                                <input wire:model="email" id="email" type="email" inputmode="email" autocomplete="{{ $choix === 'moi' ? 'email' : 'off' }}" @if ($choix === 'moi') required @endif class="rfl-champ" @if ($choix !== 'moi') aria-describedby="contact-aide" @endif>
                            @endif
                            @error('email')
                                <p class="rfl-erreur">{{ $message }}</p>
                                @if ($compteExistant)<button type="button" wire:click="seConnecter" class="mt-1 rfl-btn px-4 py-2 text-sm">Me connecter</button>@endif
                            @enderror
                        </div>
                        <div>
                            <label for="telephone" class="rfl-label">Téléphone</label>
                            <input wire:model="telephone" id="telephone" type="tel" inputmode="tel" autocomplete="{{ $choix === 'moi' ? 'tel' : 'off' }}" placeholder="06 12 34 56 78" @if ($choix === 'moi') required @endif class="rfl-champ" @if ($choix !== 'moi') aria-describedby="contact-aide" @endif>
                            @error('telephone') <p class="rfl-erreur">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @if ($choix !== 'moi')
                        <p id="contact-aide" class="mt-2 text-xs text-gris-texte">Pour un enfant, laisse les tiens : laissés vides, ce sont ceux de la personne qui inscrit.</p>
                    @endif

                    <div class="mt-4">
                        <label for="adresse" class="rfl-label">Adresse</label>
                        <input wire:model="adresse" id="adresse" type="text" autocomplete="{{ $choix === 'moi' ? 'street-address' : 'off' }}" required class="rfl-champ">
                        @error('adresse') <p class="rfl-erreur">{{ $message }}</p> @enderror
                    </div>
                    <div class="mt-4 grid grid-cols-[8rem_1fr] gap-4">
                        <div>
                            <label for="codePostal" class="rfl-label">Code postal</label>
                            <input wire:model="codePostal" id="codePostal" type="text" inputmode="numeric" autocomplete="{{ $choix === 'moi' ? 'postal-code' : 'off' }}" required maxlength="10" class="rfl-champ">
                            @error('codePostal') <p class="rfl-erreur">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="ville" class="rfl-label">Ville</label>
                            <input wire:model="ville" id="ville" type="text" autocomplete="{{ $choix === 'moi' ? 'address-level2' : 'off' }}" required class="rfl-champ">
                            @error('ville') <p class="rfl-erreur">{{ $message }}</p> @enderror
                        </div>
                    </div>
                </fieldset></div>
            @endif

            <div class="mt-8 flex items-center justify-between">
                <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
                <button type="submit" class="rfl-btn" @disabled($choix === '') wire:loading.attr="disabled">Continuer</button>
            </div>
        </form>
    @endif

    {{-- Documents (écran 06), en volets : décharge, questionnaire de santé (mineurs), conditions --}}
    @if ($etape === 'documents' && $this->participant)
        @php $pour = $this->estMoi ? null : $this->participant->user->prenom; @endphp
        @php $rang = array_search($volet, $this->volets, true); @endphp
        @php $nbVolets = count($this->volets); @endphp

        <div class="mb-4 flex items-center gap-3" aria-live="polite">
            <p class="shrink-0 text-xs font-bold text-gris-texte">{{ $pour ? "Les documents de {$pour}" : 'Tes documents' }} &middot; {{ $rang + 1 }} sur {{ $nbVolets }}</p>
            <div class="flex flex-1 gap-1.5" aria-hidden="true">
                @for ($n = 0; $n < $nbVolets; $n++)
                    <span class="h-1.5 flex-1 rounded-full {{ $rang >= $n ? 'bg-vert' : 'bg-bordure' }}"></span>
                @endfor
            </div>
        </div>

        @if ($volet === 'decharge')
            <h1 class="font-display text-2xl text-vert">Décharge de responsabilité</h1>
            <p class="mt-1 text-sm text-gris-texte">
                {{ $pour ? "En tant que responsable, tu remplis la décharge pour {$pour}. " : '' }}Toutes les cases sont obligatoires.
            </p>

            <x-questionnaire-decharge class="mt-6" :questions="$this->questionsDecharge" :evenement="$this->evenement" :signataire="$this->signataire" />

            @if ($errors->has('reponsesDecharge.*'))
                <p class="mt-6 rfl-alerte-erreur" role="alert">Il manque des cases à cocher : elles sont signalées plus haut.</p>
            @endif

            <div class="mt-8 flex items-center justify-between">
                <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
                <button type="button" wire:click="dechargeSuivant" wire:loading.attr="disabled" class="rfl-btn">Continuer</button>
            </div>
        @endif

        @if ($volet === 'sante')
            <h1 class="font-display text-2xl text-vert">Questionnaire de santé</h1>
            <p class="mt-1 text-sm text-gris-texte">
                {{ $pour ? "{$pour} sera mineur(e) le jour de la course : ce questionnaire est obligatoire. Réponds par oui ou par non pour {$pour}." : 'Tu seras mineur(e) le jour de la course : ce questionnaire est obligatoire. Réponds par oui ou par non.' }}
                Les réponses sont confidentielles : seules les personnes habilitées de l'association peuvent les consulter.
            </p>

            <x-questionnaire-sante :questions="$this->questionsSante" :mineur="true" :pour="$pour">
                <x-slot:actions>
                    <button type="button" wire:click="santeSuivant" wire:loading.attr="disabled" class="rfl-btn">Continuer</button>
                </x-slot:actions>
            </x-questionnaire-sante>

            @if ($errors->has('reponsesSante.*'))
                <p class="mt-6 rfl-alerte-erreur" role="alert">Il manque des réponses : elles sont signalées plus haut.</p>
            @endif

            <div class="mt-8">
                <button type="button" wire:click="retour" class="rfl-lien">Retour à la décharge</button>
            </div>
        @endif

        @if ($volet === 'conditions')
            <h1 class="font-display text-2xl text-vert">Conditions</h1>
            <p class="mt-1 mb-6 text-sm text-gris-texte">
                {{ session()->has('tunnel.don') ? 'Dernière étape avant le récapitulatif.' : 'Dernière étape avant le don.' }}
                @if ($pour) En tant que responsable, tu acceptes pour {{ $pour }}. @endif
            </p>

            <div class="space-y-4">
                <div>
                    {{-- Le règlement s'affiche dans le panneau : la case ne s'active qu'une fois arrivé en bas
                         (ou après l'avoir ouvert en entier dans un nouvel onglet, pour les lecteurs d'écran). --}}
                    <p class="mb-2 text-sm font-bold text-vert-sombre">Le règlement de l'événement</p>
                    <div wire:ignore x-data="lecteurPdf(@js(route('textes.show', 'reglement')), @js($reglementLu))" x-on:reglement-lu="$wire.set('reglementLu', true)">
                        <div x-ref="defilement" x-on:scroll.throttle.150ms="verifier()" tabindex="0" aria-label="Règlement de l'événement, à faire défiler"
                            class="max-h-80 overflow-y-auto rounded-2xl bg-fond p-2 ring-1 ring-bordure focus-visible:outline-2 focus-visible:outline-vert">
                            <p x-show="etat === 'chargement'" class="px-3 py-8 text-center text-sm text-gris-texte">Chargement du règlement…</p>
                            <p x-show="etat === 'erreur'" x-cloak class="px-3 py-6 text-center text-sm text-vert-sombre">Le règlement ne s'affiche pas ici : ouvre-le avec le lien ci-dessous.</p>
                            <div x-ref="pages" class="space-y-2"></div>
                        </div>
                        <p class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                            <span x-show="! lu" class="text-gris-texte">Fais défiler jusqu'en bas pour pouvoir l'accepter.</span>
                            <span x-show="lu" x-cloak class="text-vert">Règlement lu jusqu'au bout.</span>
                            <a href="{{ route('textes.show', 'reglement') }}" target="_blank" rel="noopener" x-on:click="marquerLu()" class="rfl-lien">Ouvrir en PDF</a>
                        </p>
                    </div>
                    @error('reglementLu') <p class="rfl-erreur">{{ $message }}</p> @enderror

                    <label @class(['mt-3 flex items-start gap-3 text-sm text-vert-sombre', 'opacity-50' => ! $reglementLu])>
                        <input wire:model.live="accepteReglement" type="checkbox" @disabled(! $reglementLu) class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                        <span>J'ai lu et j'accepte le règlement de l'événement <span class="text-gris-texte">(obligatoire)</span></span>
                    </label>
                    @error('accepteReglement') <p class="rfl-erreur">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="flex items-start gap-3 text-sm text-vert-sombre">
                        <input wire:model.live="accepteRgpd" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                        <span>J'accepte le <a href="{{ route('textes.show', 'rgpd') }}" target="_blank" rel="noopener" class="rfl-lien underline">traitement des données personnelles</a> pour l'organisation de l'événement <span class="text-gris-texte">(obligatoire)</span></span>
                    </label>
                    @error('accepteRgpd') <p class="rfl-erreur">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="flex items-start gap-3 text-sm text-vert-sombre">
                        <input wire:model="accepteImage" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                        <span>J'autorise l'utilisation de {{ $pour ? "l'image de {$pour}" : 'mon image' }} sur les photos et vidéos de l'événement <span class="text-gris-texte">(facultatif)</span></span>
                    </label>
                </div>
            </div>

            <p class="mt-6 rounded-2xl bg-vert-clair px-4 py-3 text-sm text-vert">Aucun certificat médical ni licence : Run For Lorène est un événement non compétitif.</p>

            <div class="mt-8 flex items-center justify-between">
                <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
                <button type="button" wire:click="conditionsSuivant" @disabled(! ($accepteReglement && $accepteRgpd)) wire:loading.attr="disabled" class="rfl-btn">Continuer</button>
            </div>
        @endif
    @endif

    {{-- T-shirt : proposé par défaut (payant), aperçu, taille, case « Je ne veux pas de t-shirt » --}}
    @if ($etape === 'tshirt' && $this->tshirt && $this->participant)
        @php
            $option = $this->tshirt;
            $prixTshirt = (float) $option->prix;
            $retrait = $this->evenement->retraitEnClair();
        @endphp
        <h1 class="font-display text-2xl text-vert">{{ $this->estMoi ? 'Ton t-shirt' : 'Le t-shirt de '.$this->participant->user->prenom }}</h1>
        <p class="mt-1 mb-6 text-sm text-gris-texte">
            {{ $option->libelle }} de l'événement{{ $prixTshirt > 0 ? ' : '.$this->euros($prixTshirt).' en plus de l\'inscription.' : ', offert avec l\'inscription.' }}
        </p>

        <div @class(['mb-6 transition-opacity', 'opacity-40' => ! $tshirtPris])>
            @if ($option->aUnVisuel())
                <img src="{{ route('options.visuel', $option) }}" alt="{{ $option->libelle }} de {{ $this->evenement->nom }}" class="mx-auto max-h-64 w-auto rounded-3xl ring-1 ring-bordure">
            @else
                {{-- Placeholder en attendant le visuel définitif (envoyé depuis l'admin, fiche de l'option) --}}
                <figure class="mx-auto flex max-w-xs flex-col items-center rounded-3xl bg-vert-clair px-6 py-6 ring-1 ring-bordure">
                    <svg viewBox="0 0 200 180" class="h-40 w-auto" role="img" aria-label="Aperçu du t-shirt">
                        <path d="M70 12 L40 22 L8 52 L32 80 L50 66 L50 170 L150 170 L150 66 L168 80 L192 52 L160 22 L130 12 C124 28 112 36 100 36 C88 36 76 28 70 12 Z"
                            class="fill-white stroke-vert" stroke-width="4" stroke-linejoin="round" />
                        <path d="M70 12 C76 28 88 36 100 36 C112 36 124 28 130 12" class="fill-none stroke-vert-doux" stroke-width="4" stroke-linecap="round" />
                    </svg>
                    <figcaption class="mt-3 text-sm text-vert">Visuel du t-shirt bientôt disponible</figcaption>
                </figure>
            @endif
        </div>

        <fieldset @disabled(! $tshirtPris)>
            <legend class="mb-2 text-sm font-bold text-vert-sombre">Taille</legend>
            <div class="grid grid-cols-3 gap-2 sm:grid-cols-5" role="radiogroup" aria-label="Taille du t-shirt">
                @foreach ($option->declinaisons as $taille)
                    @php $epuisee = $taille->epuisee(); @endphp
                    <button type="button" role="radio" wire:key="taille-{{ $taille->id_declinaison }}"
                        aria-checked="{{ $tshirtPris && $tshirtTaille === $taille->id_declinaison ? 'true' : 'false' }}"
                        wire:click="choisirTaille({{ $taille->id_declinaison }})"
                        @disabled($epuisee || ! $tshirtPris)
                        @class([
                            'rounded-2xl border-2 px-3 py-3 text-center font-display transition-colors focus-visible:outline-2 focus-visible:outline-vert',
                            'cursor-not-allowed border-bordure text-gris-texte line-through opacity-50' => $epuisee,
                            'cursor-not-allowed border-bordure text-gris-texte opacity-50' => ! $epuisee && ! $tshirtPris,
                            'border-vert bg-vert-clair text-vert' => ! $epuisee && $tshirtPris && $tshirtTaille === $taille->id_declinaison,
                            'border-bordure text-vert-sombre hover:border-vert/50' => ! $epuisee && $tshirtPris && $tshirtTaille !== $taille->id_declinaison,
                        ])>
                        {{ $taille->libelle }}
                        @if ($epuisee)<span class="sr-only">(épuisée)</span>@endif
                    </button>
                @endforeach
            </div>
        </fieldset>
        @error('tshirtTaille') <p class="rfl-erreur">{{ $message }}</p> @enderror

        <label class="mt-5 flex items-start gap-3 text-sm text-vert-sombre">
            <input type="checkbox" @checked(! $tshirtPris) wire:click="refuserTshirt($event.target.checked)" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
            <span>Je ne veux pas de t-shirt</span>
        </label>

        @if ($tshirtPris)
            <p class="mt-6 rounded-2xl bg-vert-clair px-4 py-3 text-sm text-vert">
                {{ $retrait ? "À récupérer avec le bracelet au retrait : {$retrait}." : 'À récupérer avec le bracelet au retrait : la date et le lieu te seront communiqués.' }}
            </p>
        @endif

        <div class="mt-8 flex items-center justify-between">
            <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
            <button type="button" wire:click="tshirtSuivant" wire:loading.attr="disabled" @disabled($tshirtPris && ! $tshirtTaille) class="rfl-btn">
                {{ $tshirtPris && $prixTshirt > 0 ? 'Continuer (+ '.$this->euros($prixTshirt).')' : 'Continuer' }}
            </button>
        </div>
    @endif

    {{-- Groupe dont la structure paie (lot D) : le dossier est complet, rien à payer ici --}}
    @if ($etape === 'groupe')
        @php $groupeFini = $this->brouillons->firstWhere('id_inscription', $inscriptionId)?->groupe; @endphp
        <img src="/images/etoile-filante.png" alt="" class="mb-5 -ml-2 w-36" aria-hidden="true">
        <h1 class="font-display text-2xl text-vert">C'est tout bon !</h1>
        <p class="mt-3 text-sm text-gris-texte">
            Ton dossier est complet. {{ $groupeFini?->nom ?? 'Ton groupe' }} règle ton inscription : tu recevras ton billet par email dès que c'est fait.
        </p>
        <div class="mt-8 flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
            <button type="button" wire:click="modifier({{ (int) $inscriptionId }}, 'documents')" class="rfl-lien">Revoir mes documents</button>
            <a href="{{ route('home') }}" class="rfl-btn">Retour à l'événement</a>
        </div>
    @endif

    {{-- Don seul (bouton « Faire un don » de la page de l'événement). Avec des inscriptions, le don est proposé au moment de payer. --}}
    @if ($etape === 'don')
        <form wire:submit="donSuivant" novalidate>
            <h1 class="font-display text-2xl text-vert">Faire un don</h1>
            <p class="mt-1 mb-6 text-sm text-gris-texte">Chaque euro va à la cause de Run For Lorène : la santé mentale des jeunes.</p>

            <div class="flex flex-wrap gap-2">
                @foreach ([5, 10, 20, 50] as $montant)
                    <button type="button" wire:click="choisirDon({{ $montant }})" aria-pressed="{{ $don === (string) $montant ? 'true' : 'false' }}" class="rounded-full border px-5 py-2 text-sm font-bold transition-colors focus-visible:outline-2 focus-visible:outline-vert {{ $don === (string) $montant ? 'border-vert bg-vert-clair text-vert' : 'border-bordure text-vert-sombre hover:border-vert/50' }}">
                        {{ $montant }} €
                    </button>
                @endforeach
            </div>

            <label for="don" class="rfl-label mt-6">Autre montant (en euros)</label>
            <input wire:model.live.debounce.400ms="don" id="don" type="text" inputmode="decimal" placeholder="0" class="rfl-champ">
            @error('don') <p class="rfl-erreur">{{ $message }}</p> @enderror

            @if ($this->montantDon() > 0)
                <div class="mt-4 space-y-3">
                    <label class="flex items-start gap-3 text-sm text-vert-sombre">
                        <input wire:model="recuFiscal" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                        <span>Je souhaite un reçu fiscal <span class="text-gris-texte">(réduction d'impôt de 66 % du don)</span></span>
                    </label>
                    <label class="flex items-start gap-3 text-sm text-vert-sombre">
                        <input wire:model="anonyme" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                        <span>Rester anonyme dans les remerciements publics</span>
                    </label>
                </div>
            @endif

            <div class="mt-8 flex items-center justify-between">
                <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
                <button type="submit" class="rfl-btn" @disabled($this->montantDon() <= 0)>Continuer {{ $this->euros($this->montantDon()) }}</button>
            </div>
        </form>
    @endif

    {{-- Récapitulatif (écran 08) --}}
    @if ($etape === 'recap')
        <h1 class="font-display text-2xl text-vert">On vérifie ensemble ?</h1>

        @if (session('erreur'))
            <p class="mt-4 rfl-alerte-erreur" role="alert">{{ session('erreur') }}</p>
        @endif
        @error('commande') <p class="mt-4 rfl-alerte-erreur" role="alert">{{ $message }}</p> @enderror

        <div class="mt-4 divide-y divide-bordure">
            @foreach ($this->panier as $i)
                <div class="py-4" wire:key="ligne-{{ $i->id_inscription }}">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="font-display text-vert">{{ $i->participant->user->prenom }} {{ $i->participant->user->nom }}</p>
                            <p class="text-sm text-gris-texte">{{ $i->tarif->course->nom }} &middot; {{ $i->participant->ageAu($this->evenement->date_evenement) }} ans le jour J</p>
                        </div>
                        <p class="shrink-0 font-display text-vert">{{ $this->euros((float) ($this->tarifActuel($i)?->montant ?? $i->tarif->montant)) }}</p>
                    </div>
                    @if ($this->tshirt)
                        @php $choixTshirt = $i->declinaisons->first(); @endphp
                        <div class="mt-1 flex items-start justify-between gap-3 text-sm">
                            <p class="text-vert-sombre">{{ $choixTshirt ? $choixTshirt->declinaison->optionEvenement->libelle.' taille '.$choixTshirt->declinaison->libelle : 'Sans t-shirt' }}</p>
                            @if ($choixTshirt)<p class="shrink-0 text-vert-sombre">{{ (float) $choixTshirt->declinaison->optionEvenement->prix > 0 ? $this->euros((float) $choixTshirt->declinaison->optionEvenement->prix) : 'offert' }}</p>@endif
                        </div>
                    @endif
                    @if ($i->consentementsComplets() && ! $i->questionnaireManquant())
                        <p class="mt-2 text-sm text-gris-texte">{{ $i->santeRequise() ? 'Décharge, questionnaire de santé et conditions remplis' : 'Décharge et conditions remplies' }}</p>
                    @endif
                    @isset($this->alertesPanier[$i->id_inscription])
                        <p class="mt-2 rfl-alerte-erreur">{{ $this->alertesPanier[$i->id_inscription] }}</p>
                    @endisset
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        <button type="button" wire:click="modifier({{ $i->id_inscription }}, 'participant')" class="rfl-lien">Participant</button>
                        <button type="button" wire:click="modifier({{ $i->id_inscription }}, 'epreuve')" class="rfl-lien">Épreuve</button>
                        <button type="button" wire:click="modifier({{ $i->id_inscription }}, 'documents')" class="rfl-lien">Documents</button>
                        @if ($this->tshirt)
                            <button type="button" wire:click="modifier({{ $i->id_inscription }}, 'tshirt')" class="rfl-lien">T-shirt</button>
                        @endif
                        <button type="button" wire:click="retirer({{ $i->id_inscription }})" wire:confirm="Retirer {{ $i->participant->user->prenom }} de la commande ?" class="font-bold text-erreur hover:underline">Retirer</button>
                    </div>
                </div>
            @endforeach

            @if ($this->montantDon() > 0)
                <div class="flex items-start justify-between gap-3 py-4">
                    <div>
                        <p class="text-sm text-gris-texte">Don</p>
                        <p class="font-display text-vert">{{ $this->euros($this->montantDon()) }}</p>
                        @if ($recuFiscal) <p class="text-sm text-gris-texte">Reçu fiscal demandé</p> @endif
                    </div>
                    <button type="button" wire:click="retirerDon" class="text-sm font-bold text-erreur hover:underline">Retirer</button>
                </div>
            @endif
        </div>

        @if ($this->evenement->inscriptionsOuvertes())
            <button type="button" wire:click="ajouterParticipant" class="mt-2 w-full rounded-2xl border-2 border-dashed border-bordure px-4 py-3 text-sm font-bold text-vert hover:border-vert/50">{{ $this->panier->isEmpty() ? '+ Inscrire quelqu\'un à la course' : '+ Inscrire une autre personne' }}</button>
        @endif

        <div class="mt-6 flex items-center justify-between border-t border-bordure pt-4">
            <p class="font-display text-lg text-vert">Total</p>
            <p class="font-display text-lg text-vert">{{ $this->euros($this->totalPanier) }}</p>
        </div>

        @php
            $payable = ! $this->alertesPanier && ($this->panier->isNotEmpty() || $this->montantDon() > 0);
            $libellePayer = fn (float $total) => $total > 0 ? 'Payer '.$this->euros($total) : 'Valider mon inscription';
        @endphp

        {{--
            « Payer » : sans don déjà choisi, une fenêtre demande d'abord « Un don ? ».
            Non → paiement direct. Oui → montants, reçu fiscal, puis paiement avec le don.
        --}}
        <div x-data="{ ouvert: false, oui: false }" x-on:keydown.escape.window="ouvert = false">
            <div class="mt-8 flex items-center justify-between">
                <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
                @if ($this->montantDon() > 0)
                    <button type="button" wire:click="payer" wire:loading.attr="disabled" @disabled(! $payable) class="rfl-btn">
                        <span wire:loading.remove wire:target="payer">{{ $libellePayer($this->totalPanier) }}</span>
                        <span wire:loading wire:target="payer">Un instant…</span>
                    </button>
                @else
                    <button type="button" x-on:click="ouvert = true; oui = false" @disabled(! $payable) class="rfl-btn">{{ $libellePayer($this->totalPanier) }}</button>
                @endif
            </div>
            @if ($this->totalPanier > 0)
                <p class="mt-4 text-center text-xs text-gris-texte">Paiement sécurisé par carte, Apple Pay ou Google Pay.{{ $this->panier->isNotEmpty() ? ' Ta place est réservée 30 minutes pendant le paiement.' : '' }}</p>
            @endif

            @if ($this->montantDon() <= 0)
                <div x-cloak x-show="ouvert" x-transition.opacity class="fixed inset-0 z-50 flex items-end justify-center bg-vert-sombre/60 p-4 sm:items-center"
                    role="dialog" aria-modal="true" aria-labelledby="titre-don" x-on:click.self="ouvert = false">
                    <div class="w-full max-w-md rounded-[28px] bg-white p-6 sm:p-8" x-trap.noscroll="ouvert">
                        <img src="/images/pictos/don.png" alt="" class="mb-3 h-14 w-14" aria-hidden="true">
                        <h2 id="titre-don" class="font-display text-xl text-vert">Tu veux faire un don pour la cause ?</h2>
                        <p class="mt-2 text-sm text-gris-texte">Facultatif. Chaque euro va à la santé mentale des jeunes.</p>

                        {{-- Question --}}
                        <div x-show="! oui" class="mt-6 flex flex-col gap-3">
                            <button type="button" x-on:click="oui = true" class="rfl-btn w-full justify-center">Oui, je fais un don</button>
                            <button type="button" wire:click="payerSansDon" wire:loading.attr="disabled" class="rfl-btn-secondaire w-full justify-center">
                                <span wire:loading.remove wire:target="payerSansDon">Non, passer au paiement</span>
                                <span wire:loading wire:target="payerSansDon">Un instant…</span>
                            </button>
                        </div>

                        {{-- Montant du don --}}
                        <form x-show="oui" x-cloak wire:submit="payerAvecDon" novalidate class="mt-6">
                            <div class="flex flex-wrap gap-2">
                                @foreach ([5, 10, 20, 50] as $montant)
                                    <button type="button" wire:click="choisirDon({{ $montant }})" aria-pressed="{{ $don === (string) $montant ? 'true' : 'false' }}" class="rounded-full border px-5 py-2 text-sm font-bold transition-colors focus-visible:outline-2 focus-visible:outline-vert {{ $don === (string) $montant ? 'border-vert bg-vert-clair text-vert' : 'border-bordure text-vert-sombre hover:border-vert/50' }}">
                                        {{ $montant }} €
                                    </button>
                                @endforeach
                            </div>

                            <label for="don-modal" class="rfl-label mt-5">Autre montant (en euros)</label>
                            <input wire:model.live.debounce.400ms="don" id="don-modal" type="text" inputmode="decimal" placeholder="0" class="rfl-champ">
                            @error('don') <p class="rfl-erreur">{{ $message }}</p> @enderror

                            @if ($this->montantDon() > 0)
                                <div class="mt-4 space-y-3">
                                    <label class="flex items-start gap-3 text-sm text-vert-sombre">
                                        <input wire:model="recuFiscal" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                                        <span>Je souhaite un reçu fiscal <span class="text-gris-texte">(réduction d'impôt de 66 % du don)</span></span>
                                    </label>
                                    <label class="flex items-start gap-3 text-sm text-vert-sombre">
                                        <input wire:model="anonyme" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-bordure text-vert focus:ring-vert">
                                        <span>Rester anonyme dans les remerciements publics</span>
                                    </label>
                                </div>
                            @endif

                            @error('commande') <p class="mt-4 rfl-alerte-erreur" role="alert">{{ $message }}</p> @enderror

                            <button type="submit" wire:loading.attr="disabled" @disabled($this->montantDon() <= 0) class="rfl-btn mt-6 w-full justify-center">
                                <span wire:loading.remove wire:target="payerAvecDon">{{ $libellePayer($this->totalPanier) }}{{ $this->montantDon() > 0 ? ' (don de '.$this->euros($this->montantDon()).' compris)' : '' }}</span>
                                <span wire:loading wire:target="payerAvecDon">Un instant…</span>
                            </button>
                            <button type="button" x-on:click="oui = false" class="rfl-lien mt-4 block w-full text-center">Finalement, non</button>
                        </form>

                        <button type="button" x-on:click="ouvert = false" class="rfl-lien mt-4 block w-full text-center text-sm" x-show="! oui">Revenir au récapitulatif</button>
                    </div>
                </div>
            @endif
        </div>
    @endif

    </div>
</div>
