<?php

use App\Models\Commande;
use App\Models\Course;
use App\Models\Evenement;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\Participant;
use App\Models\User;
use App\Notifications\CommandeConfirmee;
use App\Services\Admin\AnnulerInscription;
use App\Services\Paiement\EnregistrerPaiement;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

beforeEach(function () {
    Notification::fake();
    $this->seed();
    config(['paiement.passerelle' => 'simulation']);

    $this->parent = User::factory()->create(['prenom' => 'Sam', 'nom' => 'Leroy']);
    $this->course = fn (string $nom) => Course::where('nom', $nom)->first();
});

/** Fait passer un participant par Participant → Épreuve → Documents. */
function inscrire($tunnel, string $choix, string $prenom, string $naissance, int $courseId)
{
    $tunnel->call('choisirParticipant', $choix)
        ->set('prenom', $prenom)
        ->set('dateNaissance', $naissance)
        ->call('participantSuivant')
        ->assertHasNoErrors()
        ->assertSet('etape', 'epreuve')
        ->call('choisirCourse', $courseId)
        ->call('epreuveSuivant')
        ->assertHasNoErrors()
        ->assertSet('etape', 'documents')
        ->remplirDocuments()
        ->assertHasNoErrors();

    return $tunnel;
}

test('un invité voit l\'identification dans le tunnel', function () {
    $this->get('/inscription')->assertOk()->assertSee('Connecte-toi')->assertDontSee('Mon espace');
});

test('un compte connecté peut quitter le tunnel pour retrouver son espace', function () {
    $this->actingAs($this->parent)->get('/inscription')
        ->assertOk()
        ->assertSee('Mon espace')
        ->assertSee(route('espace'));
});

test('un parent inscrit un enfant et lui-même, paie, et chacun reçoit un dossard', function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel')->assertSet('etape', 'participant');

    inscrire($tunnel, 'moi', 'Sam', '1985-06-01', ($this->course)('Course 10 km')->id_course)
        ->assertSet('etape', 'don')
        ->call('choisirDon', 10)
        ->call('donSuivant')
        ->assertSet('etape', 'recap');

    $tunnel->call('ajouterParticipant')->assertSet('etape', 'participant');
    inscrire($tunnel, 'nouveau', 'Lou', '2018-02-10', ($this->course)('Course enfants')->id_course)
        ->assertSet('etape', 'recap')
        ->assertSee('Lou Leroy')
        ->assertSee('Sam Leroy');

    $enfant = Participant::where('id_responsable', $this->parent->id_user)->first();
    expect($enfant->user->email)->toBeNull()
        ->and($enfant->user->mot_de_passe)->toBeNull();

    // 25 € + 5 € + 10 € de don
    $tunnel->assertSee('40 €')->call('payer')->assertHasNoErrors();

    $commande = Commande::first();
    expect((float) $commande->montant_total)->toBe(40.0)
        ->and($commande->statut)->toBe(Commande::EN_COURS)
        ->and((float) $commande->don->montant)->toBe(10.0)
        ->and($commande->inscriptions)->toHaveCount(2)
        ->and($commande->inscriptions->pluck('statut')->unique()->all())->toBe([Inscription::EN_ATTENTE_PAIEMENT]);

    $paiement = $commande->paiements()->sole();
    $tunnel->assertRedirect(route('paiement.simulation', $paiement));

    app(EnregistrerPaiement::class)->reussi($paiement->reference, 40.0, 0.93);

    $commande->refresh();
    expect($commande->statut)->toBe(Commande::PAYEE)
        ->and($paiement->fresh()->statut)->toBe(Paiement::REUSSI);

    $adulte = $commande->inscriptions->firstWhere('id_participant', $this->parent->id_user);
    $petit = $commande->inscriptions->firstWhere('id_participant', $enfant->id_user);
    expect($adulte->statut)->toBe(Inscription::VALIDEE)
        ->and($adulte->dossard)->toBe(1000)
        ->and((float) $adulte->prix_paye)->toBe(25.0)
        ->and($petit->statut)->toBe(Inscription::VALIDEE)
        ->and($petit->dossard)->toBe(4000);

    Notification::assertSentTo($this->parent, CommandeConfirmee::class);

    $this->get(route('inscription.confirmation', $commande))->assertOk()->assertSee('Dossard n° 1000');
    $this->get('/espace')->assertOk()->assertSee('Lou')->assertSee('Validée');
});

test('téléphone et email facultatifs : enregistrés pour un enfant, téléphone seul pour soi', function () {
    $this->actingAs($this->parent);
    $this->parent->update(['email' => 'sam@example.org']);
    $tunnel = Volt::test('inscription.tunnel');

    // Facultatifs : on passe sans les remplir.
    $tunnel->call('choisirParticipant', 'moi')
        ->assertSee('Téléphone')
        ->assertDontSee('id="email"', false)
        ->assertSee('Tes emails arrivent sur sam@example.org')
        ->set('dateNaissance', '1985-06-01')
        ->set('telephone', '+33 6 12 34 56 78')
        ->call('participantSuivant')
        ->assertHasNoErrors()
        ->assertSet('etape', 'epreuve');

    expect($this->parent->fresh()->telephone)->toBe('0612345678');

    // Enfant : formats vérifiés, puis enregistrés sur son profil (pas d'email de connexion).
    $tunnel->call('ajouterParticipant')
        ->call('choisirParticipant', 'nouveau')
        ->set('prenom', 'Lou')
        ->set('dateNaissance', '2015-01-01')
        ->set('telephone', '12')
        ->set('email', 'pas-un-email')
        ->call('participantSuivant')
        ->assertHasErrors(['telephone', 'email'])
        ->set('telephone', '07 11 22 33 44')
        ->set('email', ' Lou@Example.org ')
        ->call('participantSuivant')
        ->assertHasNoErrors()
        ->assertSet('etape', 'epreuve');

    $lou = Participant::where('id_responsable', $this->parent->id_user)->sole();
    expect($lou->email_contact)->toBe('lou@example.org')
        ->and($lou->user->telephone)->toBe('0711223344')
        ->and($lou->user->email)->toBeNull();

    // Reprise du participant géré : champs pré-remplis.
    $tunnel->call('ajouterParticipant')
        ->call('choisirParticipant', (string) $lou->id_user)
        ->assertSet('telephone', '07 11 22 33 44')
        ->assertSet('email', 'lou@example.org');
});

test("seules les épreuves ouvertes à l'âge le jour J sont proposées", function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'nouveau')
        ->set('prenom', 'Lou')
        ->set('dateNaissance', '2018-02-10')
        ->call('participantSuivant');

    $noms = $tunnel->instance()->courses->pluck('nom')->all();
    expect($noms)->toContain('Course enfants', 'Marche 5 km')->not->toContain('Course 10 km');

    // Forcer une épreuve non éligible est refusé côté serveur.
    $tunnel->call('choisirCourse', ($this->course)('Course 10 km')->id_course)
        ->call('epreuveSuivant')
        ->assertHasErrors('courseId')
        ->assertSet('etape', 'epreuve');
});

test("l'âge est calculé à la date de l'événement et non à la date d'inscription", function () {
    $this->actingAs($this->parent);

    // 15 ans aujourd'hui, 16 ans le 3 avril 2027 : le 10 km (dès 16 ans) est ouvert.
    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'nouveau')
        ->set('prenom', 'Noé')
        ->set('dateNaissance', '2011-03-01')
        ->call('participantSuivant')
        ->call('choisirCourse', ($this->course)('Course 10 km')->id_course)
        ->call('epreuveSuivant')
        ->assertHasNoErrors()
        ->assertSet('etape', 'documents');
});

test('les consentements obligatoires bloquent la suite, le droit à l\'image est facultatif et enregistré', function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('dateNaissance', '1985-06-01')
        ->call('participantSuivant')
        ->call('choisirCourse', ($this->course)('Marche 5 km')->id_course)
        ->call('epreuveSuivant')
        ->set(documentsRemplis())
        ->call('dechargeSuivant')
        ->assertSet('volet', 'conditions')
        ->set(['reglementLu' => true, 'accepteReglement' => true, 'accepteRgpd' => false])
        ->call('conditionsSuivant')
        ->assertHasErrors(['accepteRgpd'])
        ->assertSet('volet', 'conditions');

    $tunnel->set(['accepteRgpd' => true, 'accepteImage' => false])->call('conditionsSuivant')->assertSet('etape', 'don');

    $inscription = Inscription::sole();
    expect($inscription->consentementsComplets())->toBeTrue()
        ->and($inscription->documents()->has('consentement')->count())->toBe(4) // 3 obligatoires + droit à l'image (refusé)
        ->and($inscription->documents()->has('consentement')->with('consentement')->get()->pluck('consentement.ip')->unique()->all())->toBe(['127.0.0.1']);
});

test('une épreuve complète ne peut pas être choisie', function () {
    $this->actingAs($this->parent);
    $course = ($this->course)('Course 5 km');
    $course->update(['quota' => 1]);
    inscriptionPayee(User::factory()->create(), $course);

    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('dateNaissance', '1985-06-01')
        ->call('participantSuivant')
        ->call('choisirCourse', $course->id_course)
        ->call('epreuveSuivant')
        ->assertHasErrors('courseId');
});

test('un participant déjà inscrit ne peut pas être réinscrit (unicité par événement)', function () {
    $this->actingAs($this->parent);
    inscriptionPayee($this->parent, ($this->course)('Marche 5 km'));

    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('dateNaissance', '1985-06-01')
        ->call('participantSuivant')
        ->assertHasErrors('choix')
        ->assertSet('etape', 'participant');
});

test('un participant déjà inscrit ne change ni de nom ni de date de naissance par le tunnel', function () {
    $this->actingAs($this->parent);
    $inscription = inscriptionPayee($this->parent, ($this->course)('Marche 5 km'));
    $naissance = $inscription->participant->date_naissance->toDateString();

    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('prenom', 'Autre')
        ->set('dateNaissance', '2012-01-01') // deviendrait mineur : questionnaire de santé contourné
        ->call('participantSuivant')
        ->assertHasErrors('choix');

    expect($inscription->participant->fresh()->date_naissance->toDateString())->toBe($naissance)
        ->and($this->parent->fresh()->prenom)->toBe('Sam');
});

test('le brouillon est repris là où on s\'était arrêté', function () {
    $this->actingAs($this->parent);

    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('dateNaissance', '1985-06-01')
        ->call('participantSuivant')
        ->call('choisirCourse', ($this->course)('Marche 5 km')->id_course)
        ->call('epreuveSuivant')
        ->assertSet('etape', 'documents');

    // Nouvelle visite : on revient aux documents du même participant, épreuve conservée.
    Volt::test('inscription.tunnel')
        ->assertSet('etape', 'documents')
        ->assertSet('volet', 'decharge')
        ->assertSet('participantId', $this->parent->id_user)
        ->assertSet('courseId', ($this->course)('Marche 5 km')->id_course);
});

test('retirer une personne du panier', function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel');
    inscrire($tunnel, 'moi', 'Sam', '1985-06-01', ($this->course)('Marche 5 km')->id_course)->call('donPasser');

    $id = Inscription::sole()->id_inscription;
    $tunnel->call('retirer', $id)->assertSet('etape', 'participant');

    expect(Inscription::count())->toBe(0);
});

test('inscriptions fermées', function () {
    Evenement::query()->update(['fermeture' => now()->subDay()]);
    $this->actingAs($this->parent);

    Volt::test('inscription.tunnel')->assertSet('etape', 'ferme')->assertSee('Inscriptions fermées');
});

test("inscriptions fermées pendant le parcours : aucun participant n'est créé", function () {
    $this->actingAs($this->parent);
    $tunnel = Volt::test('inscription.tunnel')->call('choisirParticipant', 'nouveau');

    Evenement::query()->update(['fermeture' => now()->subMinute()]);

    $tunnel->set('prenom', 'Lou')->set('dateNaissance', '2018-02-10')
        ->call('participantSuivant')
        ->assertSet('etape', 'ferme');

    expect(Participant::where('id_responsable', $this->parent->id_user)->exists())->toBeFalse();
});

test('les actions du tunnel sont refusées sans compte vérifié', function () {
    $avant = Participant::count();

    Volt::test('inscription.tunnel')->assertSet('etape', 'compte')->call('participantSuivant')->assertForbidden();
    Volt::test('inscription.tunnel')->call('payer')->assertForbidden();

    $tunnel = Volt::test('inscription.tunnel');
    $this->actingAs(User::factory()->unverified()->create());
    $tunnel->call('choisirParticipant', 'moi')->assertForbidden();

    expect(Participant::count())->toBe($avant);
});

test("inscription d'une traite : revenir dans le tunnel sans avoir payé repart du récapitulatif, sans place gardée", function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel');
    inscrire($tunnel, 'moi', 'Sam', '1985-06-01', ($this->course)('Marche 5 km')->id_course)
        ->set('don', '5')
        ->call('donSuivant')
        ->call('payer');
    $commande = Commande::sole();

    Volt::test('inscription.tunnel')
        ->assertSet('etape', 'recap')
        ->assertSet('don', '5')
        ->assertDontSee('Un paiement t\'attend', false);

    expect($commande->fresh()->statut)->toBe(Commande::ABANDONNEE)
        ->and(Inscription::sole()->statut)->toBe(Inscription::BROUILLON)
        ->and(Inscription::sole()->id_commande)->toBeNull()
        ->and(Paiement::sole()->statut)->toBe(Paiement::ECHOUE);
});

test('une commande à 0 € est validée sans passer par le paiement', function () {
    $this->actingAs($this->parent);
    ($this->course)('Marche 5 km')->tarifs()->update(['montant' => 0]);

    $tunnel = Volt::test('inscription.tunnel');
    inscrire($tunnel, 'moi', 'Sam', '1985-06-01', ($this->course)('Marche 5 km')->id_course)
        ->call('donPasser')
        ->call('payer');

    $commande = Commande::sole();
    $tunnel->assertRedirect(route('inscription.confirmation', $commande));
    expect($commande->statut)->toBe(Commande::PAYEE)
        ->and($commande->paiements()->count())->toBe(0)
        ->and(Inscription::sole()->statut)->toBe(Inscription::VALIDEE);
});

test('le don accepte la virgule et refuse les montants farfelus', function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel');
    inscrire($tunnel, 'moi', 'Sam', '1985-06-01', ($this->course)('Marche 5 km')->id_course)
        ->set('don', '-5')->call('donSuivant')->assertHasErrors('don')
        ->set('don', '12,345')->call('donSuivant')->assertHasErrors('don')
        ->set('don', '12,50')->call('donSuivant')->assertHasNoErrors()->assertSet('etape', 'recap')
        ->assertSee('12,50 €');
});

test("on ne peut pas modifier le participant géré d'un autre compte", function () {
    $autre = User::factory()->create();
    $enfant = User::create(['prenom' => 'Zoé', 'nom' => 'X']);
    Participant::create(['id_user' => $enfant->id_user, 'date_naissance' => '2015-01-01', 'id_responsable' => $autre->id_user]);

    $this->actingAs($this->parent);

    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', (string) $enfant->id_user)
        ->assertSet('choix', '');
});

test("inscription réglée puis annulée par l'association : pas de réinscription en ligne, la commande payée garde son lien", function () {
    $inscription = inscriptionPayee($this->parent, ($this->course)('Marche 5 km'));
    app(AnnulerInscription::class)($inscription);
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel', ['nouveau' => 1]);
    expect($tunnel->get('choixParticipants')->firstWhere('cle', 'moi')->annulee)->toBeTrue();
    $tunnel->assertSee('Inscription annulée');

    $tunnel->call('choisirParticipant', 'moi')
        ->set('dateNaissance', '1980-01-01')
        ->call('participantSuivant')
        ->assertHasErrors('choix')
        ->assertSee("a été annulée par l'association");

    expect($inscription->fresh())
        ->statut->toBe(Inscription::ANNULEE)
        ->id_commande->not->toBeNull()
        ->and((float) $inscription->fresh()->prix_paye)->toBe(10.0);
});

test('inscription annulée avant tout paiement : la réinscription en ligne reste possible', function () {
    $this->actingAs($this->parent);
    $tunnel = inscrire(Volt::test('inscription.tunnel'), 'moi', 'Sam', '1985-06-01', ($this->course)('Marche 5 km')->id_course)
        ->call('donPasser')
        ->call('payer');
    app(AnnulerInscription::class)(Inscription::sole());
    expect(Inscription::sole()->statut)->toBe(Inscription::ANNULEE);

    inscrire(Volt::test('inscription.tunnel', ['nouveau' => 1]), 'moi', 'Sam', '1985-06-01', ($this->course)('Marche 5 km')->id_course);

    expect(Inscription::sole()->statut)->toBe(Inscription::BROUILLON);
});

test("règlement publié en base mais PDF absent du serveur : on ne le fait pas accepter, l'admin est prévenu", function () {
    $evenement = Evenement::courant();
    $reglement = $evenement->texteLegals()->where('type_texte', 'reglement')->latest('version')->first();
    Storage::disk('local')->delete($reglement->fichier);
    $this->actingAs($this->parent);

    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('dateNaissance', '1985-06-01')
        ->call('participantSuivant')
        ->call('choisirCourse', ($this->course)('Marche 5 km')->id_course)
        ->call('epreuveSuivant')
        ->remplirDocuments()
        ->assertHasErrors('accepteReglement')
        ->assertSet('etape', 'documents');

    $this->actingAs(admin(1))->get(route('admin.evenements.show', $evenement))
        ->assertSee('PDF introuvable sur le serveur : Règlement');
});

test('don seul depuis « Faire un don » : sans inscription, même inscriptions fermées, payé et confirmé', function () {
    Evenement::courant()->update(['fermeture' => now()->subDay()]);
    $this->actingAs($this->parent);

    $tunnel = Livewire\Livewire::withQueryParams(['don' => 1])->test('inscription.tunnel')
        ->assertSet('etape', 'don')
        ->assertSee('Faire un don')
        ->assertDontSee('Étape 5 sur 7')
        ->set('don', '15')
        ->set('recuFiscal', true)
        ->call('donSuivant')
        ->assertSet('etape', 'recap')
        ->assertSee('Payer 15 €')
        ->assertDontSee('Inscrire');

    $tunnel->call('payer')->assertHasNoErrors();

    $commande = Commande::where('id_user', $this->parent->id_user)->sole();
    expect($commande->inscriptions()->count())->toBe(0)
        ->and((float) $commande->montant_total)->toBe(15.0)
        ->and($commande->don->recu_fiscal_demande)->toBeTrue();

    app(EnregistrerPaiement::class)->reussi(Paiement::sole()->reference, 15.0);

    expect($commande->fresh()->statut)->toBe(Commande::PAYEE);
    Notification::assertSentTo($this->parent, CommandeConfirmee::class, fn ($n) => $n->toMail($this->parent)->subject === 'Merci pour ton don à Run For Lorène');
    $this->get(route('inscription.confirmation', $commande))->assertSee('Merci pour ton don !');
});

test('don seul non payé : revenir dans le tunnel ramène au don, montant gardé', function () {
    $this->actingAs($this->parent);
    Livewire\Livewire::withQueryParams(['don' => 1])->test('inscription.tunnel')
        ->set('don', '20')->call('donSuivant')->call('payer');
    $commande = Commande::sole();

    Volt::test('inscription.tunnel')->assertSet('etape', 'don')->assertSet('don', '20');

    expect($commande->fresh()->statut)->toBe(Commande::ABANDONNEE);
});

test('« Modifier ma commande » sur un don seul ramène au don', function () {
    $this->actingAs($this->parent);
    Livewire\Livewire::withQueryParams(['don' => 1])->test('inscription.tunnel')
        ->set('don', '20')->call('donSuivant')->call('payer');
    $commande = Commande::sole();

    $this->post(route('inscription.modifier', $commande))->assertRedirect(route('inscription.tunnel', ['don' => 1]));
    expect($commande->fresh()->statut)->toBe(Commande::ABANDONNEE);
});

test("le bouton « Faire un don » de la page de l'événement mène au don", function () {
    $this->get('/')->assertSee(route('inscription.tunnel', ['don' => 1]), false);
});
