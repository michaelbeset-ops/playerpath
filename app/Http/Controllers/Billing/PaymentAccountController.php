<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Payments\ConnectPaymentAccount;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Support\Payments\MollieAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Online betalen: de school koppelt haar eigen Mollie-rekening.
 *
 * De sleutel gaat er alleen in en komt er nooit meer uit. Het wachtwoord wordt
 * gevraagd omdat hier wordt bepaald waar het geld heen gaat.
 */
class PaymentAccountController extends Controller
{
    public function __construct(
        protected MollieAccount $mollie,
        protected ConnectPaymentAccount $koppelen,
    ) {}

    public function edit(Request $request): Response
    {
        abort_unless($request->user()->isEigenaar(), 403);

        $school = $request->user()->school;

        return Inertia::render('billing/PaymentAccount', [
            'account' => $school->payment_connected_at === null ? null : [
                'name' => $school->payment_profile_name,
                'live' => $school->payment_live,
                'since' => $school->payment_connected_at->format('d-m-Y'),
            ],
            // Wie automatisch laat afschrijven moet na een andere rekening
            // opnieuw toestemming geven. Dat hoor je te weten vóór je wisselt.
            'directDebits' => Subscription::active()->where('payment_method', PaymentMethod::DirectDebit->value)->count(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isEigenaar(), 403);

        $request->merge(['key' => trim((string) $request->input('key'))]);
        $data = $request->validate([
            'key' => ['required', 'string', 'regex:'.MollieAccount::VORM],
            'password' => ['required', 'current_password'],
        ], [
            'key.required' => 'Plak hier je API-sleutel uit Mollie.',
            'key.regex' => 'Dit lijkt niet op een Mollie-sleutel. Hij begint met live_ en is ruim dertig tekens lang.',
            'password.required' => 'Vul je wachtwoord in.',
            'password.current_password' => 'Dit wachtwoord klopt niet.',
        ]);

        try {
            $rekening = $this->mollie->describe($data['key']);
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['key' => 'Mollie geeft nu geen antwoord. Probeer het over een paar minuten nog eens.']);
        }

        if ($rekening === null) {
            throw ValidationException::withMessages(['key' => 'Mollie kent deze sleutel niet. Kopieer hem opnieuw, zonder spaties.']);
        }

        $this->koppelen->connect($request->user()->school, $request->user(), $data['key'], $rekening);

        $melding = $rekening['live']
            ? "Gekoppeld met {$rekening['name']}. Klanten kunnen nu online betalen."
            : "Gekoppeld met {$rekening['name']} in de testmodus. Er komt nog geen echt geld binnen.";

        if (! in_array('ideal', $rekening['methods'], true)) {
            $melding .= ' Let op: iDEAL staat nog niet aan in Mollie.';
        }

        return back()->with('status', $melding);
    }

    public function destroy(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isEigenaar(), 403);

        $request->validate(['password' => ['required', 'current_password']], [
            'password.required' => 'Vul je wachtwoord in.',
            'password.current_password' => 'Dit wachtwoord klopt niet.',
        ]);

        $this->koppelen->disconnect($request->user()->school, $request->user());

        return back()->with('status', 'De koppeling is weg. Klanten betalen nu contant of via een overboeking.');
    }
}
