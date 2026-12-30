<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Payments\PrivateLessonBilling;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Invoices\InvoiceBook;
use App\Support\Invoices\InvoicePdf;
use App\Support\Money\Money;
use App\Support\Pagination\LoadMore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/** De facturen van de school: het overzicht, de PDF, en wat erop staat. */
class InvoiceController extends Controller
{
    public const PER_PAGINA = 50;

    public function __construct(protected InvoiceBook $facturen) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Invoice::class);

        $zoek = trim((string) $request->string('search'));

        $query = Invoice::query()
            ->with(['payment', 'credit:id,credit_of_id,number'])
            ->when($zoek !== '', function ($q) use ($zoek) {
                // % en _ zijn jokers in LIKE; zie PaymentQuery.
                $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $zoek).'%';

                $q->where(fn ($w) => $w
                    ->whereRaw("number like ? escape '!'", [$term])
                    ->orWhereRaw("customer_name like ? escape '!'", [$term])
                    ->orWhereRaw("player_name like ? escape '!'", [$term]));
            })
            ->orderByDesc('year')
            ->orderByDesc('sequence');

        [$rijen, $pagina] = LoadMore::paginate($query, $request, 'invoices', self::PER_PAGINA, fn (Invoice $f) => [
            'id' => $f->id,
            'number' => $f->number,
            'customer' => $f->customer_name,
            'player' => $f->player_name,
            'player_id' => $f->player_id,
            'description' => $f->description,
            'amount' => Money::format($f->amount_cents),
            'issued_on' => $f->issued_on->format('d-m-Y'),
            'service_date' => $f->service_date?->format('d-m-Y'),
            'is_credit' => $f->isCredit(),
            'credited_by' => $f->credit?->number,
            'status' => $f->isCredit() || $f->credit !== null ? null : $f->payment?->status->value,
            'status_label' => $f->isCredit() || $f->credit !== null ? null : $f->payment?->status->label(),
        ]);

        return Inertia::render('billing/Invoices', [
            'invoices' => $rijen,
            'invoicesPage' => $pagina,
            'search' => $zoek,
            'ready' => $this->facturen->isReady($request->user()->school),
        ]);
    }

    public function show(Invoice $invoice, InvoicePdf $pdf): HttpResponse
    {
        $this->authorize('view', $invoice);

        return response($pdf->render($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoice->filename().'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Met de hand een factuur bij een rekening, bijvoorbeeld van vóór het aanzetten. */
    public function store(Request $request, Payment $payment): RedirectResponse
    {
        $this->authorize('update', $payment);

        if (! $this->facturen->isReady($request->user()->school)) {
            return redirect()->route('invoices.settings')->with('error', 'Vul eerst de gegevens in die op je facturen komen.');
        }

        abort_unless($payment->status->isPayable() || $payment->status->countsAsRevenue(), 422);

        $factuur = $this->facturen->issue($payment);

        return back()->with('status', $factuur === null ? 'Voor een rekening van nul euro is geen factuur nodig.' : "Factuur {$factuur->number} staat klaar.");
    }

    /** Het betaalverzoek nu al sturen, in plaats van na de training. */
    public function request(Payment $payment, PrivateLessonBilling $rekeningen): RedirectResponse
    {
        $this->authorize('update', $payment);

        return back()->with('status', $rekeningen->request($payment)
            ? 'Het betaalverzoek is verstuurd.'
            : 'Voor deze rekening is al om betaling gevraagd.');
    }

    public function settings(Request $request): Response
    {
        $this->authorize('viewAny', Invoice::class);

        $school = $request->user()->school;
        $gegevens = EnrollmentSettings::for($school)->get('invoicing');

        return Inertia::render('billing/InvoiceSettings', [
            'settings' => [
                ...$gegevens,
                'name' => $gegevens['name'] ?? $school->name,
                // Het eerste nummer gold voor het jaar van overstappen; daarna begint elk jaar bij 1.
                'start_number' => (int) $gegevens['start_year'] === now()->year ? $gegevens['start_number'] : 1,
            ],
            'year' => now()->year,
            // Eenmaal begonnen loopt de nummering door; dan valt er niets meer te kiezen.
            'started' => Invoice::where('year', now()->year)->exists(),
        ]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Invoice::class);

        $aan = $request->boolean('enabled');

        // Zoals je het van je bankpas overtypt, met spaties en kleine letters.
        foreach (['iban', 'vat_id', 'kvk'] as $veld) {
            $request->merge([$veld => strtoupper(preg_replace('/\s+/', '', (string) $request->input($veld))) ?: null]);
        }

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'name' => ['required_if:enabled,true', 'nullable', 'string', 'max:120'],
            'address' => ['required_if:enabled,true', 'nullable', 'string', 'max:160'],
            'city' => ['required_if:enabled,true', 'nullable', 'string', 'max:120'],
            'kvk' => ['required_if:enabled,true', 'nullable', 'digits:8'],
            'vat_id' => ['nullable', 'regex:/^NL[0-9]{9}B[0-9]{2}$/'],
            'iban' => ['nullable', 'regex:/^[A-Z]{2}[0-9]{2}[A-Z0-9]{10,30}$/'],
            'vat_note' => [$aan && blank($request->input('vat_id')) ? 'required' : 'nullable', 'nullable', 'string', 'max:200'],
            'prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9-]*$/'],
            'start_number' => ['required', 'integer', 'between:1,99999'],
        ], [
            'required_if' => ':attribute hoort op een factuur; vul dit in.',
            'kvk.digits' => 'Een KvK-nummer heeft acht cijfers.',
            'vat_id.regex' => 'Een btw-id ziet eruit als NL001234567B01.',
            'iban.regex' => 'Vul een geldig rekeningnummer in, zonder spaties.',
            'vat_note.required' => 'Zonder btw-id moet erop staan waarom je geen btw rekent, bijvoorbeeld de kleineondernemersregeling.',
            'prefix.regex' => 'Gebruik alleen letters, cijfers en streepjes.',
        ], [
            'name' => 'De naam', 'address' => 'Het adres', 'city' => 'De postcode en plaats', 'kvk' => 'Het KvK-nummer',
            'vat_id' => 'Het btw-id', 'iban' => 'Het rekeningnummer', 'vat_note' => 'De toelichting',
            'prefix' => 'Het voorvoegsel', 'start_number' => 'Het eerste nummer',
        ]);

        EnrollmentSettings::save($request->user()->school, ['invoicing' => [
            ...$validated,
            'prefix' => $validated['prefix'] ?? '',
            'start_year' => now()->year,
        ]]);

        return redirect()->route('invoices.index')->with('status', $aan
            ? 'Je facturen staan aan. Bij elke betaling komt er vanzelf een.'
            : 'Je facturen staan uit. Wat er al is blijft bewaard.');
    }
}
