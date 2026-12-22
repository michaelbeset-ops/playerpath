<?php

namespace App\Rules;

use App\Enums\Role;
use App\Models\User;
use App\Support\Tenancy\Tenancy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Een trainer die je aan een training, aanbod of moment hangt: iemand van
 * deze school, nog actief, met de rol trainer of eigenaar.
 *
 * Alleen "van deze school" liet ook een ouder of een kind-account toe. Die
 * zag de training daarna als trainer: met de presentielijst, de namen en de
 * telefoonnummers van alle ouders erbij.
 */
class TrainerOfSchool implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $geldig = filter_var($value, FILTER_VALIDATE_INT) !== false && User::query()
            ->whereKey((int) $value)
            ->where('school_id', app(Tenancy::class)->id())
            ->whereNull('deactivated_at')
            ->role([Role::Trainer->value, Role::Eigenaar->value])
            ->exists();

        if (! $geldig) {
            $fail('Een van de gekozen trainers is geen trainer van deze school.');
        }
    }
}
