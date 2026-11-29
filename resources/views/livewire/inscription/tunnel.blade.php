<?php

use App\Models\Commande;
use App\Models\Course;
use App\Models\Evenement;
use App\Models\Inscription;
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
use App\Support\Telephone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/*
 * Tunnel d'inscription (écrans 02 à 09), en panneaux sans rechargement.
 *
 * Ordre : Compte → Participant → Épreuve → Documents → Don → Récap → Paiement.
 * L'étape Documents se fait en volets : décharge, questionnaire de santé (mineurs seulement),
 * puis conditions (règlement, RGPD, droit à l'image). Tout est exigé avant de payer.
 * Le compte et la date de naissance sont connus avant de proposer les épreuves, pour ne
 * montrer que celles ouvertes à l'âge du participant (âge au jour de l'événement).
 *
 * Tout est enregistré côté serveur à chaque « Continuer » : le panier est l'ensemble des
 * inscriptions en brouillon des participants dont le compte est responsable (lui-même et
 * ses participants gérés). Le don, qui appartient à la commande, est gardé en session.
 *
 * Inscription d'une traite : le récapitulatif mène directement au paiement. Une commande
 * restée en cours (paiement quitté puis retour ici) est abandonnée à l'arrivée : ses
 * inscriptions redeviennent des brouillons et on reprend au récapitulatif.
 */
new #[Layout('components.tunnel-shell', ['title' => 'Inscription · Run For Lorène'])] class extends Component {
    public const ETAPES = [
        'compte' => [1, 'Compte'],
        'participant' => [2, 'Participant'],
        'epreuve' => [3, 'Épreuve'],
        'documents' => [4, 'Documents'],
        'don' => [5, 'Don'],
        'recap' => [6, 'Récapitulatif'],
    ];

    /** Champs de l'étape Documents, propres à chaque participant. */
    private const CHAMPS_DOCUMENTS = [
        'accepteReglement', 'reglementLu', 'accepteDecharge', 'accepteRgpd', 'accepteImage',
        'reponsesDecharge', 'reponsesSante', 'attestationSante', 'volet',
    ];

    /** Changée seulement par les actions du serveur : sinon on pourrait sauter une étape. */
    #[Locked]
    public string $etape = 'compte';

    /** 'avant' ou 'arriere' : sens de glissement du panneau. */
    public string $sens = 'avant';

    // Participant
    public string $choix = '';

    public string $prenom = '';

    public string $nom = '';

    public string $dateNaissance = '';

    public string $telephone = '';

    /** Email de contact d'un participant géré ; le titulaire garde son email de compte. */
    public string $email = '';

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

        if (! Auth::check()) {
            $this->etape = $this->donSeul || $evenement?->inscriptionsOuvertes() ? 'compte' : 'ferme';

            return;
        }

        if (! Auth::user()->hasVerifiedEmail()) {
            session(['url.intended' => route('inscription.tunnel', $this->donSeul ? ['don' => 1] : [])]);
            $this->redirectRoute('verification.notice');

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
            unset($this->commandeEnAttente, $this->panier);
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
            $this->allerParticipant();

            return;
        }

        // Reprise : un brouillon aux documents incomplets reprend au premier volet manquant, sinon récapitulatif.
        $aCompleter = $this->panier->first(fn (Inscription $i) => $this->voletManquant($i));

        if ($aCompleter) {
            $this->chargerInscription($aCompleter);
            $this->etape = 'documents';
            $this->volet = $this->voletManquant($aCompleter);
        } elseif ($this->panier->isNotEmpty()) {
            $this->etape = session()->has('tunnel.don') ? 'recap' : 'don';
        } else {
            $this->allerParticipant();
        }
    }

    /**
     * Chaque action du tunnel suppose un compte connecté et vérifié : un invité ne voit que
     * l'identification (composant à part), il n'a aucune action à appeler ici.
     */
    public function hydrate(): void
    {
        abort_unless(Auth::check() && Auth::user()->hasVerifiedEmail(), 403);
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
        return Commande::where('id_user', Auth::id())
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
        $user = Auth::user();

        return Participant::with('user')
            ->where('id_user', $user->id_user)
            ->orWhere('id_responsable', $user->id_user)
            ->get();
    }

    /** @return Collection<int, Inscription> brouillons du panier */
    #[Computed]
    public function panier(): Collection
    {
        return Inscription::with('participant.user', 'tarif.course')
            ->where('id_evenement', $this->evenement->id_evenement)
            ->where('statut', Inscription::BROUILLON)
            ->whereIn('id_participant', $this->mesParticipants()->pluck('id_user'))
            ->orderBy('id_inscription')
            ->get();
    }

    /** Options de l'écran « Pour qui ? ». */
    #[Computed]
    public function choixParticipants(): Collection
    {
        $user = Auth::user();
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
        return $this->participantId === Auth::id();
    }

    /** Épreuves ouvertes à l'âge du participant, avec tarif et places. */
    #[Computed]
    public function courses(): Collection
    {
        $participant = $this->participant;
        $age = $participant->ageAu($this->evenement->date_evenement);

        return $this->evenement->courses()->orderBy('heure_depart')->get()
            ->filter(fn (Course $c) => $c->accepteAge($age))
            ->map(function (Course $course) use ($age) {
                $course->setRelation('evenement', $this->evenement);
                $restantes = $course->placesRestantes();
                $tarif = $course->tarifPour($age);
                $ouverte = $course->inscriptionsOuvertes();

                return (object) [
                    'id' => $course->id_course,
                    'nom' => $course->nom,
                    'depart' => Carbon::parse($course->heure_depart)->format('G\hi'),
                    'distance' => $course->distance ? rtrim(rtrim(number_format((float) $course->distance, 2, ',', ''), '0'), ',').' km' : null,
                    'prix' => $tarif ? (float) $tarif->montant : null,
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
        return round($this->panier->sum(fn (Inscription $i) => (float) ($this->tarifActuel($i)?->montant ?? $i->tarif->montant)) + $this->montantDon(), 2);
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
        if (! in_array($this->etape, ['epreuve', 'documents', 'don', 'recap', 'participant'], true)) {
            return false;
        }

        match ($this->etape) {
            'epreuve' => $this->aller('participant', 'arriere'),
            'documents' => ($precedent = $this->volets[array_search($this->volet, $this->volets, true) - 1] ?? null)
                ? $this->allerVolet($precedent, 'arriere')
                : $this->aller('epreuve', 'arriere'),
            'don' => match (true) {
                (bool) $this->inscriptionId => $this->allerVolet('conditions', 'arriere'),
                $this->donSeul && $this->panier->isEmpty() => $this->redirectRoute('home'),
                default => $this->aller('recap', 'arriere'),
            },
            'recap' => $this->aller('don', 'arriere'),
            'participant' => $this->panier->isNotEmpty() ? $this->aller('recap', 'arriere') : $this->redirectRoute('home'),
        };

        return true;
    }

    private function allerVolet(string $volet, string $sens = 'avant'): void
    {
        $this->volet = $volet;
        $this->aller('documents', $sens);
    }

    private function allerParticipant(): void
    {
        $this->reset('choix', 'prenom', 'nom', 'dateNaissance', 'telephone', 'email', 'courseId', ...self::CHAMPS_DOCUMENTS);
        $this->participantId = null;
        $this->inscriptionId = null;
        $this->aller('participant');
    }

    public function ajouterParticipant(): void
    {
        $this->allerParticipant();
    }

    /** Charge une inscription du panier pour la modifier. */
    private function chargerInscription(Inscription $inscription): void
    {
        $participant = $inscription->participant;

        $this->participantId = $participant->id_user;
        $this->inscriptionId = $inscription->id_inscription;
        $this->choix = $participant->id_user === Auth::id() ? 'moi' : (string) $participant->id_user;
        $this->prenom = $participant->user->prenom;
        $this->nom = $participant->user->nom;
        $this->dateNaissance = $participant->date_naissance->format('Y-m-d');
        $this->telephone = Telephone::lisible($participant->user->telephone);
        $this->email = (string) $participant->email_contact;
        $this->courseId = $inscription->tarif->id_course;
        $this->chargerConsentements($inscription);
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
        $inscription = $this->panier->firstWhere('id_inscription', $idInscription);

        if (! $inscription || ! in_array($etape, ['participant', 'epreuve', 'documents'], true)) {
            return;
        }

        $this->chargerInscription($inscription);
        $etape === 'documents' ? $this->allerVolet('decharge', 'arriere') : $this->aller($etape, 'arriere');
    }

    public function modifierDon(): void
    {
        $this->inscriptionId = null;
        $this->aller('don', 'arriere');
    }

    public function retirer(int $idInscription): void
    {
        $inscription = $this->panier->firstWhere('id_inscription', $idInscription);

        // Brouillon jamais soumis : ses documents partent avec lui (clé étrangère en cascade).
        $inscription?->delete();

        unset($this->panier, $this->alertesPanier, $this->totalPanier, $this->choixParticipants);

        if ($this->panier->isEmpty()) {
            $this->allerParticipant();
        }
    }

    // ------------------------------------------------------------------
    // Étape Participant (écran 05)
    // ------------------------------------------------------------------

    public function choisirParticipant(string $cle): void
    {
        $this->resetErrorBag();
        $this->choix = $cle;
        $user = Auth::user();

        if ($cle === 'moi') {
            $this->prenom = $user->prenom;
            $this->nom = $user->nom;
            $this->dateNaissance = $user->participant?->date_naissance?->format('Y-m-d') ?? '';
            $this->telephone = Telephone::lisible($user->telephone);
            $this->email = '';
        } elseif ($cle === 'nouveau') {
            // Le plus souvent un enfant : même nom de famille, à corriger au besoin.
            $this->prenom = '';
            $this->nom = $user->nom;
            $this->dateNaissance = '';
            $this->telephone = '';
            $this->email = '';
        } else {
            $p = $user->participantsGeres()->with('user')->find((int) $cle);
            if (! $p) {
                $this->choix = '';

                return;
            }
            $this->prenom = $p->user->prenom;
            $this->nom = $p->user->nom;
            $this->dateNaissance = $p->date_naissance->format('Y-m-d');
            $this->telephone = Telephone::lisible($p->user->telephone);
            $this->email = (string) $p->email_contact;
        }
    }

    public function participantSuivant(): void
    {
        // Inscriptions fermées pendant le parcours : on ne crée plus de participant.
        if (! $this->evenement?->inscriptionsOuvertes()) {
            $this->aller('ferme');

            return;
        }

        $user = Auth::user();

        $this->telephone = Telephone::normaliser($this->telephone);
        $this->email = $this->choix === 'moi' ? '' : Str::lower(trim($this->email));

        $this->validate([
            'choix' => 'required|string',
            'prenom' => 'required|string|max:100',
            'nom' => 'required|string|max:100',
            'dateNaissance' => 'required|date_format:Y-m-d|before:today|after:1900-01-01',
            'telephone' => Telephone::REGLE,
            'email' => 'nullable|email:rfc|max:254',
        ], [
            'choix.required' => 'Choisis qui tu inscris.',
            'dateNaissance.before' => 'La date de naissance doit être dans le passé.',
            'dateNaissance.after' => 'Vérifie la date de naissance.',
            'telephone.regex' => Telephone::MESSAGE,
        ], [
            'dateNaissance' => 'date de naissance',
            'prenom' => 'prénom',
            'email' => 'adresse email',
        ]);

        $prenom = trim($this->prenom);
        $nom = trim($this->nom);
        $telephone = $this->telephone ?: null;
        $email = $this->email ?: null;

        $enregistrer = function () use ($user, $prenom, $nom, $telephone, $email) {
            if ($this->choix === 'moi') {
                $user->fill(['prenom' => $prenom, 'nom' => $nom, 'telephone' => $telephone])->save();

                $moi = Participant::firstOrNew(['id_user' => $user->id_user]);
                $moi->date_naissance = $this->dateNaissance;
                $moi->pays ??= 'France';
                $moi->save();

                return $moi;
            }

            if ($this->choix === 'nouveau') {
                // Même prénom, nom et date de naissance qu'un participant déjà géré : c'est lui.
                $existant = $user->participantsGeres()
                    ->whereDate('date_naissance', $this->dateNaissance)
                    ->whereHas('user', fn ($q) => $q->where('prenom', $prenom)->where('nom', $nom))
                    ->first();

                if ($existant) {
                    // Champs laissés vides : on garde ce qui était déjà connu.
                    $existant->user->fill(['telephone' => $telephone ?? $existant->user->telephone])->save();
                    $existant->fill(['email_contact' => $email ?? $existant->email_contact])->save();

                    return $existant;
                }

                $compte = User::create(['prenom' => $prenom, 'nom' => $nom, 'telephone' => $telephone]);

                return Participant::create([
                    'id_user' => $compte->id_user,
                    'date_naissance' => $this->dateNaissance,
                    'email_contact' => $email,
                    'pays' => 'France',
                    'id_responsable' => $user->id_user,
                ]);
            }

            $gere = $user->participantsGeres()->find((int) $this->choix);
            abort_unless($gere, 403);

            $gere->user->fill(['prenom' => $prenom, 'nom' => $nom, 'telephone' => $telephone])->save();
            $gere->date_naissance = $this->dateNaissance;
            $gere->email_contact = $email;
            $gere->save();

            return $gere;
        };

        // Participant déjà inscrit : rien n'est enregistré. Sa date de naissance, qui fixe son
        // épreuve, son tarif et le questionnaire de santé, ne se change pas par le tunnel.
        DB::beginTransaction();

        try {
            $participant = $enregistrer();

            if (app(Eligibilite::class)->dejaInscrit($participant, $this->evenement)) {
                DB::rollBack();
                $user->refresh();
                $this->addError('choix', "{$participant->user->prenom} est déjà inscrit(e) à Run For Lorène. Retrouve son inscription dans ton espace.");

                return;
            }

            if (app(Eligibilite::class)->annuleeApresReglement($participant, $this->evenement)) {
                DB::rollBack();
                $user->refresh();
                $this->addError('choix', $this->messageAnnulee($participant->user->prenom));

                return;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $participant->load('user');
        $this->telephone = Telephone::lisible($telephone);

        $this->participantId = $participant->id_user;
        $this->choix = $participant->id_user === $user->id_user ? 'moi' : (string) $participant->id_user;

        // Brouillon existant pour ce participant : on reprend son épreuve et ses consentements.
        $brouillon = $this->panier->firstWhere('id_participant', $participant->id_user);
        if ($brouillon) {
            $this->inscriptionId = $brouillon->id_inscription;
            $this->courseId = $brouillon->tarif->id_course;
            $this->chargerConsentements($brouillon);
        } else {
            $this->inscriptionId = null;
            $this->courseId = null;
            $this->reset(...self::CHAMPS_DOCUMENTS);
        }

        unset($this->participant, $this->courses, $this->estMoi);
        $this->aller('epreuve');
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
        abort_unless($this->participantId, 403);

        $this->validate(['courseId' => 'required|integer'], ['courseId.required' => 'Choisis une épreuve.']);

        $evenement = $this->evenement;
        $course = $evenement->courses()->find($this->courseId);
        $participant = $this->participant;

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
        unset($this->panier, $this->totalPanier, $this->alertesPanier);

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
        $inscription = $this->inscriptionId ? $this->panier->firstWhere('id_inscription', $this->inscriptionId) : null;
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

    /** Volet qui suit $fait dans l'étape Documents, puis le don (ou le récapitulatif s'il est déjà choisi). */
    private function voletSuivant(string $fait): void
    {
        unset($this->panier, $this->alertesPanier);

        $suivant = $this->volets[array_search($fait, $this->volets, true) + 1] ?? null;

        if ($suivant) {
            $this->allerVolet($suivant);
        } elseif ($manquant = $this->voletManquant($this->inscriptionEnCours())) {
            // Volet sauté (reprise, changement d'âge) : on y retourne avant de quitter l'étape.
            $this->allerVolet($manquant, 'arriere');
        } else {
            $this->aller(session()->has('tunnel.don') ? 'recap' : 'don');
        }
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

        app(Questionnaires::class)->remplirDecharge($inscription, $this->reponsesDecharge, Auth::id(), request()->ip());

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
            app(Questionnaires::class)->enregistrer($inscription, QuestionSante::SANTE, $this->reponsesSante, $this->attestationSante, Auth::id());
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

        app(Consentements::class)->enregistrer($inscription, $this->accepteImage, Auth::id(), request()->ip());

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

    public function donPasser(): void
    {
        $this->don = '';
        $this->recuFiscal = false;
        $this->anonyme = false;
        $this->enregistrerDon();
    }

    public function donSuivant(): void
    {
        $this->don = str_replace([',', ' ', '€'], ['.', '', ''], trim($this->don));

        $this->validate([
            'don' => ['nullable', 'numeric', 'min:0', 'max:10000', 'regex:/^\d+(\.\d{1,2})?$/'],
        ], [
            'don.numeric' => 'Indique un montant en euros, par exemple 15.',
            'don.regex' => 'Indique un montant en euros, par exemple 15 ou 15,50.',
            'don.max' => 'Pour un don de plus de 10 000 €, contacte directement l\'association.',
        ]);

        $this->enregistrerDon();
    }

    private function enregistrerDon(): void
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
        $this->aller('recap');
    }

    // ------------------------------------------------------------------
    // Étape Récapitulatif (écran 08) → paiement (écran 09)
    // ------------------------------------------------------------------

    public function payer()
    {
        unset($this->panier, $this->alertesPanier);

        if ($this->alertesPanier) {
            $this->addError('commande', 'Corrige les points signalés avant de payer.');

            return null;
        }

        try {
            $commande = app(PasserCommande::class)(
                Auth::user(),
                $this->evenement,
                $this->panier,
                $this->montantDon(),
                $this->recuFiscal,
                $this->anonyme,
            );
        } catch (ValidationException $e) {
            unset($this->panier, $this->alertesPanier);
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
<div @auth x-data="{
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
    }" @endauth>
    @php
        [$numero, $libelle] = $donSeul ? [null, null] : ($this::ETAPES[$etape] ?? [null, null]);
    @endphp

    @if ($numero)
        <div class="mb-6">
            <p class="mb-2 text-sm text-gris-texte">Étape {{ $numero }} sur 7 &middot; {{ $libelle }}</p>
            <div class="h-1.5 w-full overflow-hidden rounded-full bg-bordure" role="progressbar" aria-valuemin="1" aria-valuemax="7" aria-valuenow="{{ $numero }}" aria-label="Progression de l'inscription">
                <div class="h-full rounded-full bg-vert transition-all duration-300" style="width: {{ round($numero / 7 * 100) }}%"></div>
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

    {{-- Compte (écrans 03-04) --}}
    @if ($etape === 'compte')
        @if ($donSeul)
            <h1 class="font-display text-2xl text-vert">Soutenir Run For Lorène</h1>
            <p class="mt-1 mb-6 text-sm text-gris-texte">Identifie-toi d'abord : ton don est rattaché à ton compte, pour ton reçu fiscal et ton historique.</p>
        @endif
        <livewire:auth.identification :destination="route('inscription.tunnel', $donSeul ? ['don' => 1] : [])" />
    @endif

    {{-- Participant (écran 05) --}}
    @if ($etape === 'participant')
        <form wire:submit="participantSuivant" novalidate>
            <h1 class="font-display text-2xl text-vert">Pour qui ?</h1>
            <p class="mt-1 mb-6 text-sm text-gris-texte">Tu peux inscrire plusieurs personnes dans la même commande : toi, tes enfants, un proche…</p>

            <fieldset>
                <legend class="sr-only">Participant</legend>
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
                <div class="mt-6 border-t border-bordure pt-6">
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
                    <p id="naissance-aide" class="mt-2 text-xs text-gris-texte">Les épreuves proposées dépendent de l'âge le jour de l'événement.</p>
                    @error('dateNaissance') <p class="rfl-erreur">{{ $message }}</p> @enderror

                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div class="{{ $choix === 'moi' ? 'sm:col-span-2' : '' }}">
                            <label for="telephone" class="rfl-label">Téléphone <span class="font-normal text-gris-texte">(facultatif)</span></label>
                            <input wire:model="telephone" id="telephone" type="tel" inputmode="tel" autocomplete="{{ $choix === 'moi' ? 'tel' : 'off' }}" placeholder="06 12 34 56 78" class="rfl-champ">
                            @error('telephone') <p class="rfl-erreur">{{ $message }}</p> @enderror
                        </div>
                        @if ($choix !== 'moi')
                            <div>
                                <label for="email" class="rfl-label">Email <span class="font-normal text-gris-texte">(facultatif)</span></label>
                                <input wire:model="email" id="email" type="email" inputmode="email" autocomplete="off" class="rfl-champ">
                                @error('email') <p class="rfl-erreur">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>
                    @if ($choix === 'moi')
                        <p class="mt-2 text-xs text-gris-texte">Tes emails arrivent sur {{ auth()->user()->email }}.</p>
                    @endif
                </div>
            @endif

            <div class="mt-8 flex items-center justify-between">
                <button type="button" wire:click="retour" class="rfl-lien">{{ $this->panier->isNotEmpty() ? 'Voir ma commande' : 'Retour' }}</button>
                <button type="submit" class="rfl-btn" @disabled($choix === '') wire:loading.attr="disabled">Continuer</button>
            </div>
        </form>
    @endif

    {{-- Épreuve (écran 02) --}}
    @if ($etape === 'epreuve' && $this->participant)
        <h1 class="font-display text-2xl text-vert">{{ $this->estMoi ? 'Choisis ton épreuve' : 'Quelle épreuve pour '.$this->participant->user->prenom.' ?' }}</h1>
        <p class="mt-1 mb-6 text-sm text-gris-texte">{{ $this->evenement->nom }} &middot; {{ $this->evenement->date_evenement->translatedFormat('l j F Y') }}</p>

        @error('courseId') <p class="mb-4 rfl-alerte-erreur" role="alert">{{ $message }}</p> @enderror

        @if ($this->courses->isEmpty())
            <p class="rounded-2xl bg-moutarde/15 px-4 py-3 text-sm text-vert-sombre">Aucune épreuve n'est ouverte {{ $this->estMoi ? 'à ton âge' : 'à l\'âge de '.$this->participant->user->prenom }} ({{ $this->participant->ageAu($this->evenement->date_evenement) }} ans le jour J). Vérifie la date de naissance.</p>
        @else
            <div class="space-y-3" role="radiogroup" aria-label="Épreuves">
                @foreach ($this->courses as $course)
                    @php($indisponible = $course->complet || $course->prix === null || ! $course->ouverte)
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
                                    &middot; {{ $course->prix === null ? 'Tarif indisponible' : $this->euros($course->prix) }}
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
        @endif

        <div class="mt-8 flex items-center justify-between">
            <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
            <button type="button" wire:click="epreuveSuivant" @disabled(! $courseId) wire:loading.attr="disabled" class="rfl-btn">Continuer</button>
        </div>
    @endif

    {{-- Documents (écran 06), en volets : décharge, questionnaire de santé (mineurs), conditions --}}
    @if ($etape === 'documents' && $this->participant)
        @php($pour = $this->estMoi ? null : $this->participant->user->prenom)
        @php($rang = array_search($volet, $this->volets, true))
        @php($nbVolets = count($this->volets))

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

            <x-questionnaire-decharge class="mt-6" :questions="$this->questionsDecharge" :evenement="$this->evenement" :signataire="auth()->user()->nom.' '.auth()->user()->prenom" />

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

    {{-- Don (écran 07) --}}
    @if ($etape === 'don')
        <form wire:submit="donSuivant" novalidate>
            @if ($donSeul && $this->panier->isEmpty())
                <h1 class="font-display text-2xl text-vert">Faire un don</h1>
                <p class="mt-1 mb-6 text-sm text-gris-texte">Chaque euro va à la cause de Run For Lorène : la santé mentale des jeunes.</p>
            @else
                <h1 class="font-display text-2xl text-vert">Un coup de pouce en plus ?</h1>
                <p class="mt-1 mb-6 text-sm text-gris-texte">Facultatif. Chaque euro va à la cause de Run For Lorène : la santé mentale des jeunes.</p>
            @endif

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
                <div class="flex items-center gap-4">
                    @unless ($donSeul && $this->panier->isEmpty())
                        <button type="button" wire:click="donPasser" class="rfl-lien">Passer</button>
                    @endunless
                    <button type="submit" class="rfl-btn" @disabled($this->montantDon() <= 0)>{{ $donSeul && $this->panier->isEmpty() ? 'Continuer' : 'Ajouter' }} {{ $this->euros($this->montantDon()) }}</button>
                </div>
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
                        <button type="button" wire:click="retirer({{ $i->id_inscription }})" wire:confirm="Retirer {{ $i->participant->user->prenom }} de la commande ?" class="font-bold text-erreur hover:underline">Retirer</button>
                    </div>
                </div>
            @endforeach

            <div class="flex items-start justify-between gap-3 py-4">
                <div>
                    <p class="text-sm text-gris-texte">Don</p>
                    <p class="font-display text-vert">{{ $this->montantDon() > 0 ? $this->euros($this->montantDon()) : 'Pas de don' }}</p>
                    @if ($this->montantDon() > 0 && $recuFiscal) <p class="text-sm text-gris-texte">Reçu fiscal demandé</p> @endif
                </div>
                <button type="button" wire:click="modifierDon" class="text-sm rfl-lien">Modifier</button>
            </div>
        </div>

        @if ($this->evenement->inscriptionsOuvertes())
            <button type="button" wire:click="ajouterParticipant" class="mt-2 w-full rounded-2xl border-2 border-dashed border-bordure px-4 py-3 text-sm font-bold text-vert hover:border-vert/50">{{ $this->panier->isEmpty() ? '+ Inscrire quelqu\'un à la course' : '+ Inscrire une autre personne' }}</button>
        @endif

        <div class="mt-6 flex items-center justify-between border-t border-bordure pt-4">
            <p class="font-display text-lg text-vert">Total</p>
            <p class="font-display text-lg text-vert">{{ $this->euros($this->totalPanier) }}</p>
        </div>

        <div class="mt-8 flex items-center justify-between">
            <button type="button" wire:click="retour" class="rfl-lien">Retour</button>
            <button type="button" wire:click="payer" wire:loading.attr="disabled" @disabled($this->alertesPanier || ($this->panier->isEmpty() && $this->montantDon() <= 0)) class="rfl-btn">
                <span wire:loading.remove wire:target="payer">{{ $this->totalPanier > 0 ? 'Payer '.$this->euros($this->totalPanier) : 'Valider mon inscription' }}</span>
                <span wire:loading wire:target="payer">Un instant…</span>
            </button>
        </div>
        @if ($this->totalPanier > 0)
            <p class="mt-4 text-center text-xs text-gris-texte">Paiement sécurisé par carte, Apple Pay ou Google Pay.{{ $this->panier->isNotEmpty() ? ' Ta place est réservée 30 minutes pendant le paiement.' : '' }}</p>
        @endif
    @endif

    </div>
</div>
