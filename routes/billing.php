<?php

use App\Http\Controllers\Billing\CheckoutController;
use App\Http\Controllers\Billing\DemoCheckoutController;
use App\Http\Controllers\Billing\InvoiceController;
use App\Http\Controllers\Billing\MyBillingController;
use App\Http\Controllers\Billing\PaymentAccountController;
use App\Http\Controllers\Billing\PaymentController;
use App\Http\Controllers\Billing\ProductController;
use App\Http\Controllers\Billing\PublicCheckoutController;
use App\Http\Controllers\Billing\PurchaseController;
use App\Http\Controllers\Billing\ShopController;
use App\Http\Controllers\Billing\SubscriptionController;
use App\Http\Controllers\Billing\WebhookController;
use App\Http\Controllers\Media\ProductImageController;
use App\Http\Controllers\Offerings\ParticipantController;
use App\Http\Controllers\Offerings\SlotController;
use App\Http\Controllers\PrivateLessons\PrivateLessonController;
use Illuminate\Support\Facades\Route;

// De hele financiële kant hangt aan één feature: staat betalingen uit, dan
// bestaan tarieven, abonnementen, facturen en de betaalpagina van de ouder
// simpelweg niet voor die school.
Route::middleware(['auth', 'verified', 'feature:betalingen'])->group(function () {
    // Het aanbod van de school. Beheer: alleen de eigenaar, zie de policies.
    // De routenamen blijven products.*: in code heet dit Product, in de taal van
    // de school heet het Aanbod (CLAUDE.md 3.3).
    Route::resource('aanbod', ProductController::class)
        ->parameters(['aanbod' => 'product'])
        ->names('products')
        ->except(['show']);

    // Dat adres stond in bladwijzers voordat dit Aanbod heette.
    Route::get('products', fn () => redirect()->route('products.index'));

    // Wie er meedoet en wie er wacht. De school beslist zelf wie er doorschuift.
    // De afbeelding bij een aanbod, voor in de shop. Optioneel.
    Route::post('aanbod/{product}/foto', [ProductImageController::class, 'store'])->name('products.image.store');
    Route::delete('aanbod/{product}/foto', [ProductImageController::class, 'destroy'])->name('products.image.destroy');

    Route::get('aanbod/{product}/deelnemers', [ParticipantController::class, 'index'])->name('offerings.participants');
    Route::post('aanbod/{product}/deelnemers/{participation}/plek', [ParticipantController::class, 'promote'])->name('offerings.promote');
    Route::delete('aanbod/{product}/deelnemers/{participation}', [ParticipantController::class, 'cancel'])->name('offerings.cancel');

    // Beschikbare momenten bij een privétraining: de school zet ze neer, een
    // ouder boekt er een in de shop.
    Route::get('aanbod/{product}/momenten', [SlotController::class, 'index'])->name('offerings.slots');
    Route::post('aanbod/{product}/momenten', [SlotController::class, 'store'])->name('offerings.slots.store');
    Route::delete('aanbod/{product}/momenten/{slot}', [SlotController::class, 'destroy'])->name('offerings.slots.destroy');

    // Een product toekennen aan een speler. Staat op de pagina van die speler,
    // want daar zit je als een ouder om een rittenkaart vraagt.
    Route::post('players/{player}/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::delete('players/{player}/purchases/{purchase}', [PurchaseController::class, 'destroy'])->name('purchases.destroy');

    Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::post('subscriptions', [SubscriptionController::class, 'store'])->name('subscriptions.store');
    Route::patch('subscriptions/{subscription}', [SubscriptionController::class, 'update'])->name('subscriptions.update');

    Route::get('payments', [PaymentController::class, 'index'])->name('payments.index');
    Route::patch('payments/{payment}', [PaymentController::class, 'update'])->name('payments.update');

    // Voor ouder en speler: het eigen abonnement.
    // Facturen. De instellingen staan vóór {invoice}, anders leest de router dat als id.
    Route::get('facturen', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('instellingen/online-betalen', [PaymentAccountController::class, 'edit'])->name('payment-account.edit');
    Route::put('instellingen/online-betalen', [PaymentAccountController::class, 'update'])->middleware('throttle:10,1')->name('payment-account.update');
    Route::delete('instellingen/online-betalen', [PaymentAccountController::class, 'destroy'])->middleware('throttle:10,1')->name('payment-account.destroy');

    Route::get('facturen/instellingen', [InvoiceController::class, 'settings'])->name('invoices.settings');
    Route::post('facturen/instellingen', [InvoiceController::class, 'saveSettings'])->name('invoices.settings.save');
    Route::get('facturen/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->name('invoices.show');
    Route::post('payments/{payment}/factuur', [InvoiceController::class, 'store'])->name('invoices.store');
    Route::post('payments/{payment}/betaalverzoek', [InvoiceController::class, 'request'])->name('payments.request');

    // De eigenaar zet zelf een privétraining in de agenda, met een klant erbij.
    Route::get('privetraining/inplannen', [PrivateLessonController::class, 'create'])->name('private-lessons.create');
    Route::post('privetraining/inplannen', [PrivateLessonController::class, 'store'])->name('private-lessons.store');

    Route::get('billing', [MyBillingController::class, 'index'])->name('billing.index');

    // De shop: wat een ouder zelf kan afnemen. Dezelfde prijslijst als bij
    // Producten, min de abonnementen.
    Route::get('shop', [ShopController::class, 'index'])->name('shop.index');
    Route::post('shop/{product}', [ShopController::class, 'store'])->name('shop.store');

    // Fase 9: zelf betalen. De uitkomst komt via de webhook binnen, niet hier.
    Route::post('billing/payments/{payment}/betalen', [CheckoutController::class, 'pay'])->name('billing.pay');
    Route::get('billing/payments/{payment}/terug', [CheckoutController::class, 'return'])->name('billing.return');
});

/*
 * Afrekenen zonder inlog, via een ondertekende link uit een e-mail. Bedoeld
 * voor het gezin dat net is ingeschreven en nog geen wachtwoord heeft gekozen.
 * De handtekening is hier het slot; zie Support\Payments\PaymentLink.
 */
// Ook begrensd: elke keer 'betalen' is een aanroep bij de betaalprovider.
Route::middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('betalen/{payment}', [PublicCheckoutController::class, 'show'])->name('public-pay.show');
    Route::post('betalen/{payment}', [PublicCheckoutController::class, 'pay'])->name('public-pay.pay');
    Route::get('betalen/{payment}/terug', [PublicCheckoutController::class, 'return'])->name('public-pay.return');

    // Het nagebootste betaalscherm van de demo-provider (DemoGateway). Zonder
    // demo een 404; de link is ondertekend en komt alleen van de gateway.
    Route::get('betalen/demo/{payment}', [DemoCheckoutController::class, 'show'])->name('demo-pay.show');
    Route::post('betalen/demo/{payment}', [DemoCheckoutController::class, 'complete'])->name('demo-pay.complete');
});

/*
 * De webhook van de betaalprovider. Geen auth en geen sessie: dit is
 * server-naar-server. Zie WebhookController voor waarom hij altijd 200 geeft.
 */
// Begrensd per adres: elke melding is een aanroep bij Mollie, en die telt
// mee voor de limiet van de school. Mollie zelf komt hier nooit bij in de buurt.
Route::post('webhooks/mollie', WebhookController::class)->middleware('throttle:300,1')->name('webhooks.mollie');
