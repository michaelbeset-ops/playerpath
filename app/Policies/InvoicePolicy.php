<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

/**
 * De facturen zijn van de eigenaar; een ouder ziet die van zijn eigen kind.
 * Een kind met een eigen inlog niet: rekeningen zijn van de ouder.
 */
class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isEigenaar();
    }

    public function view(User $user, Invoice $invoice): bool
    {
        if (! $user->belongsToSameSchool($invoice)) {
            return false;
        }

        return $user->isEigenaar()
            || ($user->isOuder() && $invoice->player_id !== null && in_array($invoice->player_id, $user->visiblePlayerIds(), strict: true));
    }
}
