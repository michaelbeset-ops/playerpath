<?php

namespace App\Actions\Offerings;

use App\Enums\BillingType;
use App\Enums\OfferingStatus;
use App\Enums\ProductType;
use App\Models\Product;
use App\Models\School;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Tenancy\Tenancy;

/**
 * De proefles gelijkzetten met de instellingen.
 *
 * De proefles is een aanbod dat de school niet zelf hoeft aan te maken: staat
 * hij aan, dan bestaat hij, met de prijs uit de instellingen. Uit, dan wordt
 * hij onzichtbaar; wat er al is afgenomen blijft staan.
 *
 * Draait ook vanuit het platformbeheer, waar de scope openstaat. Daarom staat
 * de school hier zelf in de vraag.
 */
class SyncTrialOffering
{
    public function __construct(protected Tenancy $tenancy) {}

    public function handle(School $school): void
    {
        $instellingen = EnrollmentSettings::for($school);

        $this->tenancy->forSchool($school, function () use ($school, $instellingen) {
            $product = Product::query()
                ->where('school_id', $school->id)
                ->where('type', ProductType::Proefles->value)
                ->first();

            if (! $instellingen->trialEnabled()) {
                $product?->update(['is_active' => false]);

                return;
            }

            $product ??= Product::create([
                'name' => 'Proefles',
                'description' => 'Eén keer meetrainen om te kijken of het bevalt.',
                'type' => ProductType::Proefles,
                'billing_type' => BillingType::Eenmalig,
                'amount_cents' => 0,
                'vat_rate' => 9,
                'status' => OfferingStatus::Open,
            ]);

            $product->update(['is_active' => true]);
            $product->syncPaymentOptions([['type' => 'eenmalig', 'amount_cents' => $instellingen->trialAmountCents()]]);
        });
    }
}
