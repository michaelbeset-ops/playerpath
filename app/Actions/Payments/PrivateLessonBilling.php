<?php

namespace App\Actions\Payments;

use App\Actions\Enrollments\ConfirmEnrollment;
use App\Enums\EnrollmentStatus;
use App\Enums\Feature;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\School;
use App\Models\Slot;
use App\Models\Training;
use App\Notifications\Betaalverzoek;
use App\Support\Enrollment\EnrollmentSettings;
use App\Support\Features\Features;
use App\Support\Invoices\InvoiceBook;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Een privétraining betalen na afloop.
 *
 * De rekening ontstaat bij het inplannen, zodat de school hem ziet staan, maar
 * de klant hoort er pas van als de training geweest is (`requested_at`). Tot
 * dat moment volgt hij de agenda: verzet je de training, dan schuift de
 * vervaldag mee; zeg je hem af, dan vervalt hij. Is er eenmaal om betaling
 * gevraagd, dan gebeurt er niets meer vanzelf: dan is het een gesprek tussen
 * de school en de klant.
 */
class PrivateLessonBilling
{
    /** Hoeveel dagen een klant krijgt na de training. */
    public const BETAALTERMIJN = 7;

    public function __construct(protected InvoiceBook $facturen) {}

    /** Betaalt een klant bij deze school pas na de training? */
    public static function paysAfter(School $school): bool
    {
        return EnrollmentSettings::for($school)->privateLessons('pay_after')
            && Features::enabledFor($school, Feature::Betalingen);
    }

    /** Hangt deze order alleen aan privétrainingen die achteraf betaald worden? */
    public static function defersOrder(Order $order): bool
    {
        $inschrijvingen = $order->enrollments()->with('product')->get();

        return $inschrijvingen->isNotEmpty()
            && $inschrijvingen->every(fn (Enrollment $e) => $e->isPrivateRequest())
            && self::paysAfter($order->school);
    }

    public static function dueOn(CarbonInterface $training): string
    {
        return $training->copy()->addDays(self::BETAALTERMIJN)->toDateString();
    }

    /** Deze rekening pas na de training vragen. */
    public function defer(Payment $payment, CarbonInterface $training): void
    {
        $payment->forceFill(['pay_after' => true, 'due_on' => self::dueOn($training)])->save();
    }

    /**
     * De training is verzet, afgezegd, teruggezet of verwijderd: de rekening
     * die nog niet gevraagd is gaat mee.
     */
    public function follow(Training $training): void
    {
        $slot = $training->slot;

        if ($slot === null) {
            return;
        }

        $rekeningen = $this->paymentsFor($slot)->where('pay_after', true)->whereNull('requested_at')->get();

        foreach ($rekeningen->where('status', PaymentStatus::Open) as $rekening) {
            $laatste = $rekening->privateTrainings()->last();

            if ($laatste !== null) {
                $rekening->forceFill(['due_on' => self::dueOn($laatste->starts_at)])->save();
            } elseif (! $this->wachtNogOpPlanning($rekening)) {
                $rekening->transitionTo(PaymentStatus::Cancelled);
            }
        }

        if ($training->exists && ! $training->isCancelled()) {
            $this->restore($slot);
        }
    }

    /**
     * De rekening die verviel toen de training werd afgezegd weer terughalen,
     * omdat hij toch doorgaat of opnieuw is ingepland.
     */
    public function restore(Slot $slot): void
    {
        $order = $slot->enrollment_id === null ? null : Enrollment::find($slot->enrollment_id)?->order;

        if ($order !== null) {
            $loopt = $order->payments()->where('status', '!=', PaymentStatus::Cancelled->value)->exists();

            if ($order->status === OrderStatus::Open && $order->total_cents > 0 && ! $loopt && self::defersOrder($order)) {
                app(ConfirmEnrollment::class)->maakRekeningen($order);
            }

            return;
        }

        $this->paymentsFor($slot)
            ->where('pay_after', true)
            ->whereNull('requested_at')
            ->where('status', PaymentStatus::Cancelled->value)
            ->get()
            ->each(fn (Payment $p) => $p->transitionTo(PaymentStatus::Open));
    }

    /**
     * De rekeningen waarvan de training geweest is en waar nog niet om gevraagd is.
     *
     * @return Collection<int, Payment>
     */
    public function ready(): Collection
    {
        return Payment::query()
            ->where('status', PaymentStatus::Open->value)
            ->where('pay_after', true)
            ->whereNull('requested_at')
            ->get()
            ->filter(function (Payment $rekening) {
                $trainingen = $rekening->privateTrainings();

                return $trainingen->isNotEmpty()
                    && $trainingen->every(fn (Training $t) => $t->ends_at->isPast())
                    && ! $this->wachtNogOpPlanning($rekening);
            })
            ->values();
    }

    /**
     * De klant vragen om te betalen: factuur opmaken en het betaalverzoek sturen.
     *
     * @return bool of er echt iets verstuurd is
     */
    public function request(Payment $payment): bool
    {
        $vers = DB::transaction(function () use ($payment) {
            // Op slot: de geplande taak en de knop van de school kunnen samenvallen.
            $vers = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $vers->awaitsTraining()) {
                return null;
            }

            $vers->forceFill([
                'requested_at' => now(),
                'due_on' => now()->addDays(self::BETAALTERMIJN)->toDateString(),
            ])->save();

            $this->facturen->issue($vers);

            return $vers;
        });

        if ($vers === null) {
            return false;
        }

        $vers->payer()?->notify(new Betaalverzoek($vers));

        return true;
    }

    /** @return Builder<Payment> */
    protected function paymentsFor(Slot $slot): Builder
    {
        $order = $slot->enrollment_id === null ? null : Enrollment::whereKey($slot->enrollment_id)->value('order_id');

        return Payment::query()->where(fn (Builder $q) => $order !== null
            ? $q->where('order_id', $order)
            : $q->whereNotNull('purchase_id')->where('purchase_id', $slot->purchase_id ?? 0));
    }

    /** Eén order, twee kinderen: het tweede staat misschien nog niet in de agenda. */
    protected function wachtNogOpPlanning(Payment $rekening): bool
    {
        return $rekening->order_id !== null
            && Enrollment::where('order_id', $rekening->order_id)->where('status', EnrollmentStatus::AwaitingApproval->value)->exists();
    }
}
