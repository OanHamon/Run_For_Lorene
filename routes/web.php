<?php

use App\Http\Controllers\AccueilController;
use App\Http\Controllers\ActivationController;
use App\Http\Controllers\BenevolesController;
use App\Http\Controllers\BilletController;
use App\Http\Controllers\CandidatureFichierController;
use App\Http\Controllers\Dev\QrController as DevQrController;
use App\Http\Controllers\EspaceController;
use App\Http\Controllers\GroupeController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaiementController;
use App\Http\Controllers\ParcoursController;
use App\Http\Controllers\PosteRetraitController;
use App\Http\Controllers\RejoindreGroupeController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TexteLegalController;
use App\Http\Controllers\VisuelOptionController;
use App\Http\Controllers\VitrineImageController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::get('/', AccueilController::class)->name('home');
Route::get('textes/{type}', TexteLegalController::class)->name('textes.show');
Route::get('infos/{page}', PageController::class)->name('pages.show');
Route::get('parcours/{course}', ParcoursController::class)->whereNumber('course')->middleware('throttle:60,1')->name('parcours.show');
Route::get('vitrine/photos/{photo}', [VitrineImageController::class, 'photo'])->whereNumber('photo')->middleware('throttle:240,1')->name('vitrine.photo');
Route::get('vitrine/partenaires/{partenaire}', [VitrineImageController::class, 'logo'])->whereNumber('partenaire')->middleware('throttle:240,1')->name('partenaires.logo');
Route::get('options/{option}/visuel', VisuelOptionController::class)->whereNumber('option')->middleware('throttle:120,1')->name('options.visuel');

// Compte créé par l'association : la personne choisit son mot de passe depuis le lien reçu par email.
Route::get('activation/{user}', [ActivationController::class, 'show'])->middleware('throttle:30,1')->name('compte.activation');
Route::post('activation/{user}', [ActivationController::class, 'store'])->middleware('throttle:10,1');

Volt::route('inscription', 'inscription.tunnel')->name('inscription.tunnel');

// Groupes (lot D) : entrée publique (connexion puis espace du responsable), et lien de l'email
// qui invite un participant du groupe à compléter son inscription.
Route::redirect('groupes', '/espace/groupes')->name('groupes');
Route::get('groupe/inscription/{inscription}', RejoindreGroupeController::class)->whereNumber('inscription')->middleware(['signed', 'throttle:30,1'])->name('groupe.rejoindre');

// Bénévoles (brief complémentaire) : page publique, puis candidature avec le compte.
Route::get('benevoles', BenevolesController::class)->name('benevoles');

// Billet QR en plein écran (lien signé de l'email et de l'espace, sans connexion).
Route::get('billet/{inscription}', BilletController::class)->middleware(['signed', 'throttle:60,1'])->name('billet');
// Le même billet en PDF, à imprimer (aussi joint aux emails qui donnent le dossard).
Route::get('billet/{inscription}/pdf', [BilletController::class, 'pdf'])->middleware(['signed', 'throttle:20,1'])->name('billet.pdf');

// TRACK (empreinte en particules) : page de mise au point, uniquement en local.
Route::get('dev/track', fn () => app()->isLocal() ? view('dev.track') : abort(404))->name('dev.track');

// Banc d'essai des QR codes des billets : vrais billets, codes piégés et lecteur, en local uniquement.
Route::get('dev/qr', [DevQrController::class, 'index'])->name('dev.qr');
Route::post('dev/qr/verifier', [DevQrController::class, 'verifier'])->middleware('throttle:60,1')->name('dev.qr.verifier');

// Paiement et confirmation : ouverts sans compte (inscription sans compte, novembre 2026). Le
// contrôleur vérifie que la commande appartient au compte connecté ou à la personne de la visite.
Route::middleware('throttle:60,1')->group(function () {
    Route::post('inscription/commande/{commande}/paiement', [PaiementController::class, 'payer'])
        ->middleware('throttle:10,1')
        ->name('inscription.payer');
    Route::get('inscription/commande/{commande}/confirmation', [PaiementController::class, 'confirmation'])->name('inscription.confirmation');
    Route::get('inscription/commande/{commande}/paiement-non-abouti', [PaiementController::class, 'echec'])->name('inscription.echec');
    Route::post('inscription/commande/{commande}/modifier', [PaiementController::class, 'modifier'])->name('inscription.modifier');

    Route::get('paiement/simulation/{paiement}', [PaiementController::class, 'simulation'])->name('paiement.simulation');
    Route::post('paiement/simulation/{paiement}/{issue}', [PaiementController::class, 'simuler'])
        ->whereIn('issue', ['reussi', 'echec', 'abandon'])
        ->name('paiement.simuler');
});

Route::middleware(['auth', 'verified'])->group(function () {

    Route::get('espace', EspaceController::class)->name('espace');
    Volt::route('espace/inscriptions/{inscription}', 'espace.inscription')->name('espace.inscription');
    Volt::route('espace/compte', 'espace.compte')->name('espace.compte');

    Volt::route('benevoles/candidature', 'benevoles.candidature')->name('benevoles.candidature');
    Volt::route('espace/benevole', 'espace.benevole')->name('espace.benevole');

    // Groupes (lot D) : le responsable crée son groupe, ajoute ses participants, suit et règle.
    Route::get('espace/groupes', [GroupeController::class, 'index'])->name('espace.groupes');
    Route::post('espace/groupes', [GroupeController::class, 'store'])->middleware('throttle:10,1')->name('espace.groupes.store');
    Route::get('espace/groupes/{groupe}', [GroupeController::class, 'show'])->whereNumber('groupe')->name('espace.groupes.show');
    Route::put('espace/groupes/{groupe}', [GroupeController::class, 'update'])->whereNumber('groupe')->name('espace.groupes.update');
    Route::get('espace/groupes/{groupe}/logo', [GroupeController::class, 'logo'])->whereNumber('groupe')->name('espace.groupes.logo');
    Route::post('espace/groupes/{groupe}/participants', [GroupeController::class, 'ajouter'])->whereNumber('groupe')->middleware('throttle:30,1')->name('espace.groupes.ajouter');
    Route::post('espace/groupes/{groupe}/participants/{inscription}/relance', [GroupeController::class, 'relancer'])->whereNumber(['groupe', 'inscription'])->name('espace.groupes.relancer');
    Route::delete('espace/groupes/{groupe}/participants/{inscription}', [GroupeController::class, 'retirer'])->whereNumber(['groupe', 'inscription'])->name('espace.groupes.retirer');
    Route::post('espace/groupes/{groupe}/paiement', [GroupeController::class, 'payer'])->whereNumber('groupe')->middleware('throttle:10,1')->name('espace.groupes.payer');
    Route::get('espace/benevole/{fichier}', [CandidatureFichierController::class, 'moi'])
        ->whereIn('fichier', ['photo', 'autorisation'])
        ->name('espace.benevole.fichier');
});

// Poste de retrait des dossards (bénévoles, sans compte) : lien secret créé dans l'admin.
Route::middleware('throttle:120,1')->prefix('retrait/{jeton}')->where(['jeton' => '[A-Za-z0-9]{40}'])->group(function () {
    Route::get('/', [PosteRetraitController::class, 'show'])->name('retrait.poste');
    Route::post('benevole', [PosteRetraitController::class, 'identifier'])->name('retrait.benevole');
    Route::post('scan', [PosteRetraitController::class, 'scan'])->name('retrait.scan');
    Route::post('{inscription}/remettre', [PosteRetraitController::class, 'remettre'])->whereNumber('inscription')->name('retrait.remettre');
    Route::post('{inscription}/annuler', [PosteRetraitController::class, 'annuler'])->whereNumber('inscription')->name('retrait.annuler');
});

Route::post('stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');

Route::redirect('dashboard', 'espace')->name('dashboard');

// Anciennes pages « settings » du starter kit : tout se règle dans « Mon compte ».
Route::redirect('settings/{page?}', '/espace/compte');

require __DIR__.'/auth.php';
