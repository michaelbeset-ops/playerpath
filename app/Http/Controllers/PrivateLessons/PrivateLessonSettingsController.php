<?php

namespace App\Http\Controllers\PrivateLessons;

use App\Enums\Feature;
use App\Http\Controllers\Controller;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\Invoices\InvoiceBook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Hoe deze school privétraining regelt: wie plant in, hoe ver vooruit en wanneer er betaald wordt. */
class PrivateLessonSettingsController extends Controller
{
    public function edit(Request $request, InvoiceBook $facturen): Response
    {
        abort_unless($request->user()->isEigenaar(), 403);

        $school = $request->user()->school;

        return Inertia::render('schools/PrivateLessons', [
            'settings' => EnrollmentSettings::for($school)->get('private_lessons'),
            'phone' => $school->contact_phone,
            'hasPayments' => Features::enabledFor($school, Feature::Betalingen),
            'invoicesReady' => $facturen->isReady($school),
            'enrollUrl' => Features::enabledFor($school, Feature::Inschrijvingen) ? route('enroll.show', $school) : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isEigenaar(), 403);

        $school = $request->user()->school;

        $validated = $request->validate([
            'pay_after' => ['required', 'boolean'],
            'self_booking' => ['required', 'boolean'],
            'guest_requests' => ['required', 'boolean'],
            'weeks_regular' => ['nullable', 'integer', 'between:1,26'],
            'weeks_new' => ['nullable', 'integer', 'between:1,26'],
            'show_phone' => ['required', 'boolean'],
            'trajectories' => ['sometimes', 'boolean'],
            'media_months' => ['sometimes', 'integer', 'in:3,6,12'],
        ], [
            '*.between' => 'Kies tussen 1 en 26 weken, of laat het leeg.',
        ], ['weeks_regular' => 'Het aantal weken', 'weeks_new' => 'Het aantal weken']);

        if ($validated['show_phone'] && blank($school->contact_phone)) {
            return back()->withErrors(['show_phone' => 'Vul eerst je telefoonnummer in bij Inschrijven en betalen, stap Je school.']);
        }

        EnrollmentSettings::save($school, ['private_lessons' => $validated]);

        return back()->with('status', 'De instellingen voor privétraining zijn opgeslagen.');
    }
}
