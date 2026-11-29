<?php

use App\Models\Course;
use App\Models\Evenement;
use App\Models\Participant;
use App\Models\User;
use App\Notifications\CommandeConfirmee;
use App\Services\Admin\DupliquerEvenement;
use App\Services\Inscriptions\Eligibilite;
use App\Support\Billet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

/*
 * Retours de l'association (novembre 2026), lot A : parcours en PDF par course, dates
 * d'inscription propres à chaque course, retrait des bracelets et t-shirts, règlement lu.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->seed();
    $this->course = Course::where('nom', 'Course 10 km')->first();
    $this->evenement = $this->course->evenement;
    $this->champs = fn (array $plus = []) => [
        'nom' => $this->course->nom, 'couleur' => '#006B61', 'heure_depart' => '10:00', 'age_min' => '16',
        'quota' => '150', 'dossard_debut' => '1000', 'dossard_fin' => '1999', ...$plus,
    ];
});

test('un admin dépose le PDF du parcours, visible sur la page événement et dans le tunnel', function () {
    $this->actingAs(admin(3));

    $this->put("/admin/courses/{$this->course->id_course}", ($this->champs)(['parcours' => UploadedFile::fake()->create('plan.docx', 10)]))
        ->assertSessionHasErrors('parcours');

    $this->put("/admin/courses/{$this->course->id_course}", ($this->champs)(['parcours' => UploadedFile::fake()->create('plan.pdf', 200, 'application/pdf')]))
        ->assertSessionHasNoErrors();

    $course = $this->course->fresh();
    expect($course->aUnParcours())->toBeTrue();
    Storage::disk('local')->assertExists($course->parcours_pdf);

    auth()->logout();
    $this->get(route('parcours.show', $course))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get('/')->assertSee(route('parcours.show', $course))->assertSee('Voir le parcours (PDF)');

    $this->actingAs(User::factory()->create());
    Volt::test('inscription.tunnel')
        ->call('choisirParticipant', 'moi')
        ->set('prenom', 'Lou')
        ->set('dateNaissance', '1990-05-01')
        ->call('participantSuivant')
        ->assertSet('etape', 'epreuve')
        ->assertSee(route('parcours.show', $course));
});

test('remplacer le PDF efface l\'ancien ; on peut aussi le retirer', function () {
    $this->actingAs(admin(3));
    $url = "/admin/courses/{$this->course->id_course}";

    $this->put($url, ($this->champs)(['parcours' => UploadedFile::fake()->create('v1.pdf', 50, 'application/pdf')]));
    $premier = $this->course->fresh()->parcours_pdf;

    $this->put($url, ($this->champs)(['parcours' => UploadedFile::fake()->create('v2.pdf', 50, 'application/pdf')]));
    $second = $this->course->fresh()->parcours_pdf;
    expect($second)->not->toBe($premier);
    Storage::disk('local')->assertMissing($premier);
    Storage::disk('local')->assertExists($second);

    $this->put($url, ($this->champs)(['retirer_parcours' => '1']))->assertSessionHasNoErrors();
    expect($this->course->fresh()->parcours_pdf)->toBeNull();
    Storage::disk('local')->assertMissing($second);
    $this->get(route('parcours.show', $this->course))->assertNotFound();
});

test("le parcours d'un événement en brouillon reste invisible du public", function () {
    $chemin = Course::cheminParcours($this->course);
    Storage::disk('local')->put($chemin, '%PDF-1.4');
    $this->course->update(['parcours_pdf' => $chemin]);
    $this->evenement->update(['statut' => Evenement::BROUILLON]);

    $this->get(route('parcours.show', $this->course))->assertNotFound();
});

test("les dates d'une course restent dans la période de l'événement", function () {
    $this->actingAs(admin(3));
    $url = "/admin/courses/{$this->course->id_course}";
    $avant = $this->evenement->ouverture->copy()->subDay()->format('Y-m-d\TH:i');
    $apres = $this->evenement->fermeture->copy()->addDay()->format('Y-m-d\TH:i');

    $this->put($url, ($this->champs)(['ouverture' => $avant]))->assertSessionHasErrors('ouverture');
    $this->put($url, ($this->champs)(['fermeture' => $apres]))->assertSessionHasErrors('fermeture');
    $this->put($url, ($this->champs)(['ouverture' => now()->addDays(10)->format('Y-m-d\TH:i'), 'fermeture' => now()->addDays(5)->format('Y-m-d\TH:i')]))
        ->assertSessionHasErrors('fermeture');

    $this->put($url, ($this->champs)(['ouverture' => now()->addDays(5)->format('Y-m-d\TH:i'), 'fermeture' => now()->addDays(10)->format('Y-m-d\TH:i')]))
        ->assertSessionHasNoErrors();
    expect($this->course->fresh()->ouverture->isFuture())->toBeTrue();

    // Vider les champs : la course suit de nouveau l'événement.
    $this->put($url, ($this->champs)(['ouverture' => '', 'fermeture' => '']))->assertSessionHasNoErrors();
    expect($this->course->fresh()->ouverture)->toBeNull();
});

test("une course pas encore ouverte, ou déjà close, ne se choisit pas alors que l'événement est ouvert", function () {
    $user = User::factory()->create(['prenom' => 'Lou']);
    $participant = Participant::create(['id_user' => $user->id_user, 'date_naissance' => '1990-05-01']);
    $eligibilite = app(Eligibilite::class);

    expect($eligibilite->erreur($participant, $this->course, $this->evenement))->toBeNull();

    $this->course->update(['ouverture' => now()->addDays(3)]);
    expect($eligibilite->erreur($participant, $this->course->fresh(), $this->evenement))->toContain('ouvrent le');
    $this->get('/')->assertSee('Ouvre le');

    $this->course->update(['ouverture' => now()->subDays(3), 'fermeture' => now()->subDay()]);
    expect($eligibilite->erreur($participant, $this->course->fresh(), $this->evenement))->toContain('closes');
    $this->get('/')->assertSee('Inscriptions closes');

    $this->actingAs($participant->user);
    Volt::test('inscription.tunnel')
        ->call('choisirCourse', $this->course->id_course)
        ->call('epreuveSuivant')
        ->call('choisirParticipant', 'moi')
        ->set(coordonnees())
        ->set('prenom', $participant->user->prenom)
        ->set('dateNaissance', '1990-05-01')
        ->call('participantSuivant')
        ->assertHasErrors('courseId')
        ->assertSet('etape', 'epreuve');
});

test("le retrait des bracelets et t-shirts se règle sur l'événement et s'écrit en clair", function () {
    $this->actingAs(admin(3));
    $champs = [
        'nom' => $this->evenement->nom,
        'date_evenement' => $this->evenement->date_evenement->toDateString(),
        'ouverture' => $this->evenement->ouverture->format('Y-m-d\TH:i'),
        'fermeture' => $this->evenement->fermeture->format('Y-m-d\TH:i'),
        'statut' => $this->evenement->statut,
    ];

    $this->put("/admin/evenements/{$this->evenement->id_evenement}", [...$champs, 'retrait_lieu' => 'Au village'])
        ->assertSessionHasErrors('retrait_debut');
    $this->put("/admin/evenements/{$this->evenement->id_evenement}", [...$champs, 'retrait_debut' => '2027-04-02T14:00', 'retrait_fin' => '2027-04-02T13:00'])
        ->assertSessionHasErrors('retrait_fin');
    $this->put("/admin/evenements/{$this->evenement->id_evenement}", [...$champs, 'retrait_debut' => '2027-04-05T14:00'])
        ->assertSessionHasErrors('retrait_debut');

    $this->put("/admin/evenements/{$this->evenement->id_evenement}", [...$champs, 'retrait_debut' => '2027-04-02T14:00', 'retrait_fin' => '2027-04-02T19:30', 'retrait_lieu' => 'au village'])
        ->assertSessionHasNoErrors();

    expect($this->evenement->fresh()->retraitEnClair())->toBe('Le vendredi 2 avril de 14h à 19h30, au village');

    $this->evenement->fresh()->update(['retrait_fin' => '2027-04-03 09:00', 'retrait_lieu' => null]);
    expect($this->evenement->fresh()->retraitEnClair())->toBe('Du vendredi 2 avril 14h au samedi 3 avril 9h');

    $this->evenement->fresh()->update(['retrait_debut' => null, 'retrait_fin' => null]);
    expect($this->evenement->fresh()->retraitEnClair())->toBeNull();
});

test('le retrait figure dans la confirmation, l\'email et le billet', function () {
    $this->evenement->update(['retrait_debut' => '2027-04-02 14:00', 'retrait_fin' => '2027-04-02 19:00', 'retrait_lieu' => 'au village']);
    $user = User::factory()->create(['prenom' => 'Lou']);
    $inscription = inscriptionPayee($user, $this->course);
    $commande = $inscription->commande;

    $mail = (new CommandeConfirmee($commande))->toMail($user);
    expect(implode("\n", $mail->introLines))->toContain('Retrait des bracelets et t-shirts : Le vendredi 2 avril de 14h à 19h, au village.');

    $this->actingAs($user)->get(route('inscription.confirmation', $commande))->assertSee('Retrait des bracelets et t-shirts');
    $this->get(Billet::url($inscription))->assertSee('Le vendredi 2 avril de 14h à 19h, au village');
});

test('le règlement doit être lu jusqu\'en bas avant de pouvoir être accepté', function () {
    $this->actingAs(User::factory()->create());

    Volt::test('inscription.tunnel')
        ->call('choisirCourse', $this->course->id_course)
        ->call('epreuveSuivant')
        ->call('choisirParticipant', 'moi')
        ->set(coordonnees())
        ->set('prenom', 'Lou')
        ->set('dateNaissance', '1990-05-01')
        ->call('participantSuivant')
        ->set(documentsRemplis())
        ->call('dechargeSuivant')
        ->assertSet('volet', 'conditions')
        ->assertSee('Fais défiler jusqu')
        ->set(['reglementLu' => false, 'accepteReglement' => true, 'accepteRgpd' => true])
        ->call('conditionsSuivant')
        ->assertHasErrors('reglementLu')
        ->assertSet('volet', 'conditions');
});

test("dupliquer l'événement reprend le retrait, les dates des courses et leur parcours", function () {
    $chemin = Course::cheminParcours($this->course);
    Storage::disk('local')->put($chemin, '%PDF-1.4');
    $this->course->update(['parcours_pdf' => $chemin, 'ouverture' => '2026-10-01 00:00:00']);
    $this->evenement->update(['retrait_debut' => '2027-04-02 14:00', 'retrait_lieu' => 'au village']);

    $copie = app(DupliquerEvenement::class)($this->evenement->fresh());
    $nouvelle = $copie->courses()->where('nom', 'Course 10 km')->first();

    expect($copie->retrait_debut->toDateTimeString())->toBe('2028-04-02 14:00:00')
        ->and($copie->retrait_lieu)->toBe('au village')
        ->and($nouvelle->ouverture->toDateString())->toBe('2027-10-01')
        ->and($nouvelle->parcours_pdf)->not->toBe($chemin)
        ->and($nouvelle->aUnParcours())->toBeTrue();
});
