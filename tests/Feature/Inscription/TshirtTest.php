<?php

use App\Models\Commande;
use App\Models\Course;
use App\Models\Declinaison;
use App\Models\Inscription;
use App\Models\InscriptionDeclinaison;
use App\Models\OptionEvenement;
use App\Models\Paiement;
use App\Models\User;
use App\Services\Paiement\EnregistrerPaiement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

/*
 * Lot C (retours de l'association, novembre 2026) : le t-shirt dans le tunnel, inclus par
 * défaut (épreuve à 10 € t-shirt inclus, 5 € sans), taille au choix, visuel et retrait.
 */

beforeEach(function () {
    Notification::fake();
    $this->seed();
    config(['rfl.options' => true, 'paiement.passerelle' => 'simulation']);

    $this->tshirt = OptionEvenement::where('libelle', 'T-shirt')->first();
    $this->tshirt->update(['prix' => 5, 'incluse_par_defaut' => true]);
    $this->taille = fn (string $libelle) => $this->tshirt->declinaisons()->where('libelle', $libelle)->first();

    $this->marche = Course::where('nom', 'Marche 5 km')->first();
    $this->marche->tarifs()->update(['montant' => 5]);

    $this->parent = User::factory()->create(['prenom' => 'Sam', 'nom' => 'Leroy']);
});

/** Épreuve, infos et documents : arrive au t-shirt. */
function jusquAuTshirt($tunnel, string $choix, string $prenom, string $naissance, int $courseId)
{
    return $tunnel->call('choisirCourse', $courseId)
        ->call('epreuveSuivant')
        ->call('choisirParticipant', $choix)
        ->set(coordonnees())
        ->set(['prenom' => $prenom, 'dateNaissance' => $naissance])
        ->call('participantSuivant')
        ->assertHasNoErrors()
        ->remplirDocuments()
        ->assertHasNoErrors()
        ->assertSet('etape', 'tshirt');
}

test('le t-shirt est inclus par défaut : taille obligatoire, ajouté au prix et payé avec l\'inscription', function () {
    $this->actingAs($this->parent);

    $tunnel = Volt::test('inscription.tunnel')
        ->assertSee('10 € t-shirt inclus')
        ->assertSee('Étape 1 sur 7');

    jusquAuTshirt($tunnel, 'moi', 'Sam', '1985-06-01', $this->marche->id_course)
        ->assertSet('tshirtPris', true)
        ->assertSee('Ton t-shirt')
        ->assertSee('À récupérer avec le bracelet')
        ->call('tshirtSuivant')
        ->assertHasErrors('tshirtTaille')
        ->call('choisirTaille', ($this->taille)('M')->id_declinaison)
        ->call('tshirtSuivant')
        ->assertHasNoErrors()
        ->assertSet('etape', 'don')
        ->call('donPasser')
        ->assertSee('T-shirt taille M')
        ->assertSet('totalPanier', 10.0)
        ->call('payer')
        ->assertHasNoErrors();

    $commande = Commande::sole();
    expect((float) $commande->montant_total)->toBe(10.0);

    $choix = InscriptionDeclinaison::sole();
    expect($choix->id_declinaison)->toBe(($this->taille)('M')->id_declinaison)
        ->and((float) $choix->prix_unitaire)->toBe(5.0);

    app(EnregistrerPaiement::class)->reussi(Paiement::sole()->reference, 10.0);
    expect(Inscription::sole()->statut)->toBe(Inscription::VALIDEE)
        ->and(($this->taille)('M')->restantes())->toBe(19);
});

test('on peut retirer le t-shirt : l\'inscription passe à 5 €', function () {
    $this->actingAs($this->parent);

    jusquAuTshirt(Volt::test('inscription.tunnel'), 'moi', 'Sam', '1985-06-01', $this->marche->id_course)
        ->call('choisirTaille', ($this->taille)('S')->id_declinaison)
        ->set('tshirtPris', false)
        ->call('tshirtSuivant')
        ->assertHasNoErrors()
        ->call('donPasser')
        ->assertSee('Sans t-shirt')
        ->assertSet('totalPanier', 5.0)
        ->call('payer');

    expect((float) Commande::sole()->montant_total)->toBe(5.0)
        ->and(InscriptionDeclinaison::count())->toBe(0);
});

test('modifier le t-shirt depuis le récapitulatif', function () {
    $this->actingAs($this->parent);

    $tunnel = jusquAuTshirt(Volt::test('inscription.tunnel'), 'moi', 'Sam', '1985-06-01', $this->marche->id_course)
        ->call('choisirTaille', ($this->taille)('S')->id_declinaison)
        ->call('tshirtSuivant')
        ->call('donPasser');

    $tunnel->call('modifier', $tunnel->get('inscriptionId'), 'tshirt')
        ->assertSet('etape', 'tshirt')
        ->assertSet('tshirtTaille', ($this->taille)('S')->id_declinaison)
        ->call('choisirTaille', ($this->taille)('L')->id_declinaison)
        ->call('tshirtSuivant')
        ->assertSet('etape', 'recap')
        ->assertSee('T-shirt taille L');

    expect(InscriptionDeclinaison::sole()->id_declinaison)->toBe(($this->taille)('L')->id_declinaison);
});

test('une taille épuisée est grisée et refusée', function () {
    $xs = ($this->taille)('XS');
    $xs->update(['stock' => 1]);
    $autre = inscriptionPayee(User::factory()->create(), $this->marche);
    InscriptionDeclinaison::create(['id_inscription' => $autre->id_inscription, 'id_declinaison' => $xs->id_declinaison, 'quantite' => 1, 'prix_unitaire' => 5]);

    expect($xs->fresh()->epuisee())->toBeTrue();
    $this->actingAs($this->parent);

    jusquAuTshirt(Volt::test('inscription.tunnel'), 'moi', 'Sam', '1985-06-01', $this->marche->id_course)
        ->call('choisirTaille', $xs->id_declinaison)
        ->call('tshirtSuivant')
        ->assertHasErrors('tshirtTaille')
        ->assertSet('etape', 'tshirt');
});

test('deux personnes du panier sur la dernière pièce d\'une taille : la commande est refusée', function () {
    $s = ($this->taille)('S');
    $s->update(['stock' => 1]);
    $this->actingAs($this->parent);

    $tunnel = jusquAuTshirt(Volt::test('inscription.tunnel'), 'moi', 'Sam', '1985-06-01', $this->marche->id_course)
        ->call('choisirTaille', $s->id_declinaison)
        ->call('tshirtSuivant')
        ->call('donPasser')
        ->call('ajouterParticipant');

    jusquAuTshirt($tunnel, 'nouveau', 'Lou', '2015-02-10', $this->marche->id_course)
        ->call('choisirTaille', $s->id_declinaison)
        ->call('tshirtSuivant')
        ->assertSet('etape', 'recap')
        ->call('payer')
        ->assertHasErrors('commande');

    expect(Commande::count())->toBe(0);
});

test("options désactivées : pas d'étape t-shirt, prix sans t-shirt", function () {
    config(['rfl.options' => false]);
    $this->actingAs($this->parent);

    Volt::test('inscription.tunnel')
        ->assertDontSee('t-shirt inclus')
        ->assertSee('Étape 1 sur 6')
        ->call('choisirCourse', $this->marche->id_course)
        ->call('epreuveSuivant')
        ->call('choisirParticipant', 'moi')
        ->set(coordonnees())
        ->set('dateNaissance', '1985-06-01')
        ->call('participantSuivant')
        ->remplirDocuments()
        ->assertSet('etape', 'don');
});

test("l'admin règle le visuel et l'inclusion par défaut ; la page de l'événement affiche « t-shirt inclus »", function () {
    Storage::fake('local');
    $this->actingAs(admin(3));
    $url = "/admin/options/{$this->tshirt->id_option}";

    $this->put($url, ['libelle' => 'T-shirt', 'prix' => '5', 'incluse_par_defaut' => '1', 'visuel_fichier' => UploadedFile::fake()->create('t.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors('visuel_fichier');
    $this->put($url, ['libelle' => 'T-shirt', 'prix' => '5', 'incluse_par_defaut' => '1', 'visuel_fichier' => UploadedFile::fake()->image('tshirt.png', 400, 400)])
        ->assertSessionHasNoErrors();

    $option = $this->tshirt->fresh();
    expect($option->incluse_par_defaut)->toBeTrue()->and($option->aUnVisuel())->toBeTrue();

    auth()->logout();
    $this->get(route('options.visuel', $option))->assertOk();
    $this->get('/')->assertSee('t-shirt inclus');

    $this->actingAs(admin(3));
    $this->put($url, ['libelle' => 'T-shirt', 'prix' => '5', 'incluse_par_defaut' => '0', 'retirer_visuel' => '1'])->assertSessionHasNoErrors();
    expect($this->tshirt->fresh()->incluse_par_defaut)->toBeFalse()
        ->and($this->tshirt->fresh()->visuel)->toBeNull();
});

test('une taille choisie seulement dans un brouillon se supprime ; une fois commandée, non', function () {
    $this->actingAs($this->parent);
    jusquAuTshirt(Volt::test('inscription.tunnel'), 'moi', 'Sam', '1985-06-01', $this->marche->id_course)
        ->call('choisirTaille', ($this->taille)('XL')->id_declinaison)
        ->call('tshirtSuivant');

    $xl = ($this->taille)('XL');
    $this->actingAs(admin(3))->delete(route('admin.declinaisons.destroy', $xl))->assertSessionHasNoErrors();
    expect(Declinaison::find($xl->id_declinaison))->toBeNull()
        ->and(InscriptionDeclinaison::count())->toBe(0);

    $l = ($this->taille)('L');
    $payee = inscriptionPayee(User::factory()->create(), $this->marche);
    InscriptionDeclinaison::create(['id_inscription' => $payee->id_inscription, 'id_declinaison' => $l->id_declinaison, 'quantite' => 1, 'prix_unitaire' => 5]);
    $this->delete(route('admin.declinaisons.destroy', $l))->assertSessionHas('erreur');
    expect(Declinaison::find($l->id_declinaison))->not->toBeNull();
});

test('la taille du t-shirt figure au poste de retrait', function () {
    $inscription = inscriptionPayee($this->parent, $this->marche);
    $inscription->update(['dossard' => 3001]);
    InscriptionDeclinaison::create(['id_inscription' => $inscription->id_inscription, 'id_declinaison' => ($this->taille)('M')->id_declinaison, 'quantite' => 1, 'prix_unitaire' => 5]);

    $this->actingAs(admin(3))->get('/admin/retrait?q=3001')->assertSee('T-shirt M');
});
