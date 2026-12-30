<?php

namespace App\Http\Controllers\Platform;

use App\Enums\SchoolType;
use App\Http\Controllers\Controller;
use App\Models\Report;
use App\Models\School;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Platform\PlatformAudit;
use App\Support\Rating\CategoryNames;
use App\Support\Schools\SchoolTailoring;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Op maat: één scherm waarop de platformbeheerder een school inricht.
 *
 * Kies een type of neem een andere school over, pas aan wat anders is, lees wat
 * er verandert en sla op. De vragen en het opslaan staan in SchoolTailoring;
 * hier staat alleen wat binnenkomt en wat het logboek krijgt.
 */
class TailorSchoolController extends Controller
{
    public function __construct(
        protected SchoolTailoring $tailoring,
        protected PlatformAudit $audit,
    ) {}

    public function edit(Request $request, School $school): Response
    {
        $this->authorize('platform.manageSchools');

        $klaar = EnrollmentSettings::for($school)->get('completed_at');

        return Inertia::render('platform/schools/Tailor', [
            'school' => ['id' => $school->id, 'name' => $school->name],
            'type' => $this->tailoring->type($school)?->value,
            'types' => $this->tailoring->types(),
            'questions' => $this->tailoring->questions($school),
            'values' => $this->tailoring->values($school),
            'categoryNames' => CategoryNames::describe($school),
            'categoryMax' => CategoryNames::MAX,
            // Voor de waarschuwing bij hernoemen: hoeveel cijfers er al onder
            // de huidige namen staan.
            'reportCount' => Report::withoutSchoolScope()->where('school_id', $school->id)->where('is_demo', false)->count(),
            // Heeft de eigenaar alles al doorlopen, dan verander je iets wat in
            // gebruik is. Dat hoor je te zien voordat je opslaat.
            'completedOn' => $klaar === null ? null : CarbonImmutable::parse($klaar)->format('d-m-Y'),
            'others' => School::query()->whereKeyNot($school->id)->orderBy('name')->get(['id', 'name']),
            // Pas opgehaald als je een school kiest om over te nemen.
            'copy' => Inertia::optional(function () use ($request) {
                $bron = School::findOrFail($request->integer('van'));

                return [
                    'id' => $bron->id,
                    'name' => $bron->name,
                    'type' => $this->tailoring->type($bron)?->value,
                    'answers' => $this->tailoring->valuesToCopy($bron),
                    'category_names' => $bron->rating_settings['category_names'] ?? [],
                ];
            }),
        ]);
    }

    public function update(Request $request, School $school): RedirectResponse
    {
        $this->authorize('platform.manageSchools');

        $data = $request->validate([
            'type' => ['nullable', Rule::in(SchoolType::values())],
            ...$this->tailoring->rules($school),
            ...CategoryNames::rules(),
        ], [...$this->tailoring->messages(), ...CategoryNames::messages()]);

        $namen = $data['category_names'] ?? null;

        if ($namen !== null && ($fouten = CategoryNames::duplicates($namen)) !== []) {
            throw ValidationException::withMessages($fouten);
        }

        $type = SchoolType::tryFrom((string) ($data['type'] ?? ''));
        $gewijzigd = $this->tailoring->apply($school, $data['answers'] ?? [], $type);

        if ($namen !== null && $this->namenGewijzigd($school, $namen)) {
            $gewijzigd[] = 'Namen van rapportonderdelen aangepast';
        }

        // Een opslag zonder wijziging logt niets.
        if ($gewijzigd !== []) {
            $this->audit->log('school.tailored', Str::limit('Op maat: '.implode('; ', $gewijzigd), 250), $school, [
                'type' => $type?->value,
                'wijzigingen' => $gewijzigd,
            ]);
        }

        return redirect()->route('platform.schools.show', $school)->with('status', match (count($gewijzigd)) {
            0 => 'Er was niets te wijzigen.',
            1 => "{$school->name} is aangepast.",
            default => "{$school->name} is aangepast: ".count($gewijzigd).' wijzigingen.',
        });
    }

    /** @param array<string, string|null> $namen */
    protected function namenGewijzigd(School $school, array $namen): bool
    {
        $voor = $school->rating_settings['category_names'] ?? [];
        CategoryNames::save($school, $namen);

        return $voor != ($school->rating_settings['category_names'] ?? []);
    }
}
