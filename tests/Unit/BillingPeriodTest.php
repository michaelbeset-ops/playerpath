<?php

namespace Tests\Unit;

use App\Enums\BillingInterval;
use App\Models\Subscription;
use App\Support\Payments\BillingPeriod;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BillingPeriodTest extends TestCase
{
    private function abonnement(string $start, BillingInterval $interval = BillingInterval::Monthly): Subscription
    {
        $abonnement = new Subscription;
        $abonnement->setRawAttributes(['starts_on' => $start, 'ends_on' => null, 'interval' => $interval->value]);

        return $abonnement;
    }

    /** @return array<string, array{string, string, string}> */
    public static function maandEinde(): array
    {
        // Op de peildatum => [begin, einde] van de lopende periode.
        return [
            'eerste dag' => ['2027-01-31', '2027-01-31', '2027-02-27'],
            'eind februari' => ['2027-02-28', '2027-02-28', '2027-03-30'],
            '1 maart is nog februari' => ['2027-03-01', '2027-02-28', '2027-03-30'],
            '31 maart' => ['2027-03-31', '2027-03-31', '2027-04-29'],
            'eind april' => ['2027-04-30', '2027-04-30', '2027-05-30'],
        ];
    }

    /**
     * Een abonnement van 31 januari. Met gewone addMonths werd de tweede
     * periode 3 maart, en op 1 maart kwam er een rekening voor een periode die
     * nog moest beginnen.
     */
    #[DataProvider('maandEinde')]
    public function test_een_abonnement_aan_het_eind_van_de_maand_schuift_niet_op(string $op, string $begin, string $einde): void
    {
        $periode = BillingPeriod::forSubscription($this->abonnement('2027-01-31'), CarbonImmutable::parse($op));

        $this->assertSame($begin, $periode->start->toDateString());
        $this->assertSame($einde, $periode->end->toDateString());
        $this->assertTrue($periode->start->lte(CarbonImmutable::parse($op)));
    }

    public function test_een_gewone_maand_blijft_hetzelfde(): void
    {
        $periode = BillingPeriod::forSubscription($this->abonnement('2027-01-15'), CarbonImmutable::parse('2027-03-20'));

        $this->assertSame('2027-03-15', $periode->start->toDateString());
        $this->assertSame('2027-04-14', $periode->end->toDateString());
    }

    public function test_per_kwartaal(): void
    {
        $periode = BillingPeriod::forSubscription($this->abonnement('2027-01-01', BillingInterval::Quarterly), CarbonImmutable::parse('2027-07-02'));

        $this->assertSame('2027-07-01', $periode->start->toDateString());
        $this->assertSame('2027-09-30', $periode->end->toDateString());
    }
}
