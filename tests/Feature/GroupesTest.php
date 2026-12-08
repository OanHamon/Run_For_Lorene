<?php

use App\Models\Commande;
use App\Models\Course;
use App\Models\Groupe;
use App\Models\Inscription;
use App\Models\Paiement;
use App\Models\TexteLegal;
use App\Models\User;
use App\Notifications\CommandeConfirmee;
use App\Notifications\InscriptionValidee;
use App\Notifications\InvitationGroupe;
use App\Services\Paiement\EnregistrerPaiement;
use App\Support\Billet;
use App\Support\PayeurTunnel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

/*
 * Lot D (retours de l'association, novembre 2026) : inscription de groupe. Le responsable crée
 * son groupe et ajoute les participants ; chacun complète ses documents depuis son email ;
 * paiement par chacun ou par la structure ; nom et logo du groupe sur le billet.
 */

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->seed();
    // Le seed écrit les textes légaux sur le disque réel : on les recopie sur le disque factice.
    foreach (TexteLegal::all() as $texte) {
        Storage::disk('local')->put($texte->fichier, '%PDF-1.4');
    }
    config(['paiement.passerelle' => 'simulation']);

    $this->responsable = User::factory()->create(['prenom' => 'Claire', 'nom' => 'Prof', 'email' => 'claire@lycee.fr']);
    $this->marche = Course::where('nom', 'Marche 5 km')->first();
});

function creerGroupe(string $mode = Groupe::INDIVIDUEL): Groupe
{
    test()->actingAs(test()->responsable)
        ->post(route('espace.groupes.store'), ['nom' => 'Lycée Jules-Verne', 'mode_paiement' => $mode, 'logo' => UploadedFile::fake()->image('logo.png', 120, 120)])
        ->assertRedirect();

    return Groupe::sole();
}

function ajouterMembre(Groupe $groupe, array $plus = [])
{
    return test()->post(route('espace.groupes.ajouter', $groupe), [
        'prenom' => 'Noé', 'nom' => 'Élève', 'email' => 'noe@exemple.fr', 'date_naissance' => '2010-05-01',
        'id_course' => test()->marche->id_course, ...$plus,
    ]);
}

/** Le participant suit le lien de son email et complète son inscription jusqu'aux documents compris. */
function completerDepuisLeLien(Inscription $inscription)
{
    auth()->logout();
    test()->get(InvitationGroupe::lien($inscription))->assertRedirect(route('inscription.tunnel'));

    return Volt::test('inscription.tunnel')
        ->assertSet('etape', 'participant')
        ->assertSet('courseId', $inscription->tarif->id_course)
        ->assertSet('prenom', 'Noé')
        ->set(coordonnees())
        ->call('participantSuivant')
        ->assertHasNoErrors()
        ->remplirDocuments()
        ->assertHasNoErrors();
}

test("un responsable crée son groupe et ajoute un participant, qui reçoit l'email d'invitation", function () {
    $this->get('/groupes')->assertRedirect('/espace/groupes');
    $this->get('/espace/groupes')->assertRedirect(route('login'));

    $groupe = creerGroupe();
    expect($groupe->id_responsable)->toBe($this->responsable->id_user)
        ->and($groupe->aUnLogo())->toBeTrue();

    $this->get(route('espace.groupes.show', $groupe))->assertOk()->assertSee('Ajouter un participant');

    ajouterMembre($groupe)->assertSessionHasNoErrors();

    $noe = User::where('email', 'noe@exemple.fr')->sole();
    $inscription = Inscription::where('id_participant', $noe->id_user)->sole();
    expect($noe->mot_de_passe)->toBeNull()
        ->and($inscription->id_groupe)->toBe($groupe->id_groupe)
        ->and($inscription->statut)->toBe(Inscription::BROUILLON);
    Notification::assertSentTo($noe, InvitationGroupe::class);

    $this->get(route('espace.groupes.show', $groupe))->assertSee('Noé Élève')->assertSee('Documents à compléter');

    // Âge non admis sur la course, déjà inscrit : refusés.
    ajouterMembre($groupe, ['email' => 'bebe@exemple.fr', 'date_naissance' => '2024-01-01', 'id_course' => Course::where('nom', 'Course 10 km')->value('id_course')])
        ->assertSessionHasErrors('id_course', null, 'membre');
    inscriptionPayee(User::factory()->create(['email' => 'deja@exemple.fr']), $this->marche);
    ajouterMembre($groupe, ['email' => 'deja@exemple.fr'])->assertSessionHasErrors('email', null, 'membre');

    // Un autre compte ne voit pas ce groupe.
    $this->actingAs(User::factory()->create())->get(route('espace.groupes.show', $groupe))->assertNotFound();
});

test('chacun paie : le participant complète son inscription depuis le lien, paie, et son billet porte le groupe', function () {
    $groupe = creerGroupe(Groupe::INDIVIDUEL);
    ajouterMembre($groupe);
    $inscription = Inscription::where('id_groupe', $groupe->id_groupe)->sole();

    completerDepuisLeLien($inscription)
        ->assertSet('etape', 'don')
        ->call('donPasser')
        ->assertSee('Noé Élève')
        ->call('payer')
        ->assertHasNoErrors();

    $noe = User::where('email', 'noe@exemple.fr')->sole();
    $commande = Commande::sole();
    expect($commande->id_user)->toBe($noe->id_user)
        ->and($noe->participant->ville)->toBe('Nantes');

    app(EnregistrerPaiement::class)->reussi(Paiement::sole()->reference, (float) $commande->montant_total);
    expect($inscription->fresh()->statut)->toBe(Inscription::VALIDEE);

    $this->get(Billet::url($inscription->fresh()))->assertOk()->assertSee('Avec le groupe Lycée Jules-Verne');

    $this->actingAs($this->responsable)->get(route('espace.groupes.show', $groupe))->assertSee('Inscrit');
});

test('la structure paie : rien à payer pour le participant ; le responsable règle les inscriptions prêtes', function () {
    $groupe = creerGroupe(Groupe::CENTRALISE);
    ajouterMembre($groupe);
    ajouterMembre($groupe, ['prenom' => 'Lina', 'email' => 'lina@exemple.fr']);
    $noe = Inscription::whereHas('participant.user', fn ($q) => $q->where('email', 'noe@exemple.fr'))->sole();

    completerDepuisLeLien($noe)
        ->assertSet('etape', 'groupe')
        ->assertSee("C'est tout bon", false)
        ->assertSee('Lycée Jules-Verne règle ton inscription');

    expect(Commande::count())->toBe(0);

    // Le tunnel ne propose pas de payer cette inscription.
    Volt::test('inscription.tunnel')->assertSet('etape', 'epreuve');

    session()->forget(PayeurTunnel::CLE);
    $this->actingAs($this->responsable)->get(route('espace.groupes.show', $groupe))
        ->assertSee('1 inscription prête')
        ->assertSee('Prêt, à régler')
        ->assertSee('Documents à compléter');

    $this->post(route('espace.groupes.payer', $groupe))->assertRedirect();

    $commande = Commande::sole();
    expect($commande->id_user)->toBe($this->responsable->id_user)
        ->and($commande->inscriptions->pluck('id_inscription')->all())->toBe([$noe->id_inscription]);

    app(EnregistrerPaiement::class)->reussi(Paiement::sole()->reference, (float) $commande->montant_total);

    expect($noe->fresh()->statut)->toBe(Inscription::VALIDEE);
    Notification::assertSentTo($this->responsable, CommandeConfirmee::class);
    Notification::assertSentTo($noe->participant->user, InscriptionValidee::class);
});

test('paiement de groupe non abouti : « Modifier » ramène à la page du groupe', function () {
    $groupe = creerGroupe(Groupe::CENTRALISE);
    ajouterMembre($groupe);
    completerDepuisLeLien(Inscription::sole());

    session()->forget(PayeurTunnel::CLE);
    $this->actingAs($this->responsable)->post(route('espace.groupes.payer', $groupe));
    $commande = Commande::sole();

    $this->get(route('inscription.echec', $commande))->assertOk()->assertSee('Modifier ma commande');
    $this->post(route('inscription.modifier', $commande))->assertRedirect(route('espace.groupes.show', $groupe));
    expect(Inscription::sole()->statut)->toBe(Inscription::BROUILLON);
});

test('participant qui a déjà un compte avec mot de passe : connexion, puis reprise de son inscription', function () {
    $groupe = creerGroupe();
    $lou = User::factory()->create(['prenom' => 'Lou', 'email' => 'lou@exemple.fr']);
    ajouterMembre($groupe, ['prenom' => 'Lou', 'email' => 'lou@exemple.fr']);
    $inscription = Inscription::where('id_groupe', $groupe->id_groupe)->sole();

    auth()->logout();
    $this->get(InvitationGroupe::lien($inscription))->assertRedirect(route('login'));

    $this->actingAs($lou);
    Volt::test('inscription.tunnel')->assertSet('etape', 'participant')->assertSet('inscriptionId', $inscription->id_inscription);
});

test("lien modifié ou inscription d'un autre : refusés", function () {
    $groupe = creerGroupe();
    ajouterMembre($groupe);
    $inscription = Inscription::sole();

    $this->get(route('groupe.rejoindre', $inscription))->assertForbidden();
    $this->get(InvitationGroupe::lien($inscription).'x')->assertForbidden();
});

test('relancer et retirer un participant tant que rien n\'est réglé', function () {
    $groupe = creerGroupe();
    ajouterMembre($groupe);
    $inscription = Inscription::sole();
    Notification::fake();

    $this->post(route('espace.groupes.relancer', [$groupe, $inscription]))->assertSessionHas('statut');
    Notification::assertSentTo($inscription->participant->user, InvitationGroupe::class);

    $this->delete(route('espace.groupes.retirer', [$groupe, $inscription]))->assertSessionHas('statut');
    expect(Inscription::count())->toBe(0);
});

test("l'admin voit les groupes et leur avancement", function () {
    $groupe = creerGroupe(Groupe::CENTRALISE);
    ajouterMembre($groupe);

    $this->actingAs(admin(1));
    $this->get(route('admin.groupes.index'))->assertOk()->assertSee('Lycée Jules-Verne')->assertSee('La structure paie');
    $this->get(route('admin.groupes.show', $groupe))->assertOk()->assertSee('Noé Élève')->assertSee('Documents à compléter');
});
