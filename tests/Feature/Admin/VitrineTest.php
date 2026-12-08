<?php

use App\Models\Evenement;
use App\Models\Partenaire;
use App\Models\PhotoVitrine;
use App\Services\Admin\DupliquerEvenement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/* Lot E (retours de l'association, novembre 2026) : textes, photos et partenaires de la page vitrine. */

beforeEach(function () {
    Storage::fake('local');
    $this->seed();
    $this->evenement = Evenement::courant();
    $this->onglet = route('admin.evenements.show', [$this->evenement, 'onglet' => 'vitrine']);
});

test('les textes de la page se changent dans l\'admin ; vides, le texte par défaut revient', function () {
    $this->get('/')->assertSee(Evenement::VITRINE_DEFAUTS['accroche'])->assertSee('23 000 € collectés');

    $this->actingAs(admin(3))->get($this->onglet)->assertOk()->assertSee('Page vitrine')->assertSee('Textes');
    $this->put(route('admin.vitrine.textes', $this->evenement), [
        'accroche' => 'On court pour eux',
        'presentation' => 'Trois parcours, une même cause.',
        'texte_cause' => 'Notre engagement.',
        'lieu' => 'Rezé',
        'chiffre_cle' => '30 000 € collectés',
    ])->assertRedirect($this->onglet);

    $this->get('/')->assertSee('On court pour eux')->assertSee('Trois parcours, une même cause.')->assertSee('Notre engagement.')
        ->assertSee('à Rezé')->assertSee('30 000 € collectés')->assertDontSee(Evenement::VITRINE_DEFAUTS['accroche']);

    $this->put(route('admin.vitrine.textes', $this->evenement), ['accroche' => ''])->assertSessionHasNoErrors();
    $this->get('/')->assertSee(Evenement::VITRINE_DEFAUTS['accroche']);
});

test('photos : la première dans le cercle, les suivantes dans la galerie ; légende obligatoire', function () {
    $this->actingAs(admin(3));
    $url = route('admin.vitrine.photos.store', $this->evenement);

    $this->post($url, ['photo' => UploadedFile::fake()->image('a.jpg')])->assertSessionHasErrors('legende', null, 'photo');
    $this->post($url, ['photo' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), 'legende' => 'x'])->assertSessionHasErrors('photo', null, 'photo');
    $this->post($url, ['photo' => UploadedFile::fake()->image('a.jpg'), 'legende' => 'Le départ'])->assertSessionHasNoErrors();

    $this->get('/')->assertSee('alt="Le départ"', false)->assertDontSee('En images')->assertDontSee("Photo de l'édition précédente", false);

    $this->post($url, ['photo' => UploadedFile::fake()->image('b.jpg'), 'legende' => "L'arrivée"])->assertSessionHasNoErrors();
    $this->get('/')->assertSee('En images');

    $photo = PhotoVitrine::where('legende', 'Le départ')->sole();
    auth()->logout();
    $this->get(route('vitrine.photo', $photo))->assertOk();

    $this->actingAs(admin(3))->delete(route('admin.vitrine.photos.destroy', $photo))->assertRedirect($this->onglet);
    Storage::disk('local')->assertMissing($photo->fichier);
});

test('partenaires : logo et lien sur la page, lien vérifié', function () {
    $this->actingAs(admin(3));
    $url = route('admin.vitrine.partenaires.store', $this->evenement);

    $this->post($url, ['nom' => 'Ville', 'logo' => UploadedFile::fake()->image('l.png'), 'lien' => 'pas un lien'])->assertSessionHasErrors('lien', null, 'partenaire');
    $this->post($url, ['nom' => 'Ville de Nantes', 'logo' => UploadedFile::fake()->image('l.png'), 'lien' => 'https://metropole.nantes.fr'])->assertSessionHasNoErrors();

    $partenaire = Partenaire::sole();
    $this->get('/')->assertSee('Ils nous soutiennent')->assertSee('https://metropole.nantes.fr')->assertSee('alt="Ville de Nantes"', false);

    $this->put(route('admin.vitrine.partenaires.update', $partenaire), ['nom' => 'Nantes Métropole', 'lien' => '', 'ordre' => 2])->assertSessionHasNoErrors();
    expect($partenaire->fresh()->nom)->toBe('Nantes Métropole')->and($partenaire->fresh()->lien)->toBeNull();

    $this->delete(route('admin.vitrine.partenaires.destroy', $partenaire))->assertRedirect($this->onglet);
    $this->get('/')->assertDontSee('Ils nous soutiennent');
});

test('la vitrine se modifie au niveau 3 ; en dessous, lecture seule ; brouillon invisible du public', function () {
    $this->actingAs(admin(2));
    $this->get($this->onglet)->assertOk()->assertDontSee('Ajouter la photo');
    $this->put(route('admin.vitrine.textes', $this->evenement), ['accroche' => 'X'])->assertForbidden();

    $this->actingAs(admin(3))->post(route('admin.vitrine.photos.store', $this->evenement), ['photo' => UploadedFile::fake()->image('a.jpg'), 'legende' => 'A']);
    $photo = PhotoVitrine::sole();
    $this->evenement->update(['statut' => Evenement::BROUILLON]);
    auth('admin')->logout();
    auth()->logout();
    $this->get(route('vitrine.photo', $photo))->assertNotFound();
});

test("dupliquer l'événement reprend les textes et les partenaires, pas les photos", function () {
    $this->evenement->update(['accroche' => 'On court pour eux']);
    $this->actingAs(admin(3))->post(route('admin.vitrine.partenaires.store', $this->evenement), ['nom' => 'Club', 'logo' => UploadedFile::fake()->image('l.png')]);
    $this->post(route('admin.vitrine.photos.store', $this->evenement), ['photo' => UploadedFile::fake()->image('a.jpg'), 'legende' => 'A']);

    $copie = app(DupliquerEvenement::class)($this->evenement->fresh());

    expect($copie->accroche)->toBe('On court pour eux')
        ->and($copie->partenaires()->count())->toBe(1)
        ->and($copie->partenaires()->first()->logoPresent())->toBeTrue()
        ->and($copie->photosVitrine()->count())->toBe(0);
});
