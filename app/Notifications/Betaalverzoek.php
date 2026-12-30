<?php

namespace App\Notifications;

use App\Models\Invoice;
use App\Models\Payment;
use App\Notifications\Concerns\SendsFromSchool;
use App\Support\Invoices\InvoiceBook;
use App\Support\Invoices\InvoicePdf;
use App\Support\Money\Money;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\PaymentLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Na de training: het betaalverzoek, met de factuur als bijlage.
 *
 * Kun je bij deze school online betalen, dan staat er een knop die zonder
 * inloggen werkt. Anders staat er het rekeningnummer van de school, als ze dat
 * bij haar facturen heeft ingevuld.
 */
class Betaalverzoek extends Notification implements ShouldQueue
{
    use Queueable, SendsFromSchool;

    public function __construct(public Payment $payment) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        // Gaat altijd uit: zonder dit bericht weet niemand dat er betaald moet worden.
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $bedrag = Money::format($this->payment->amount_cents);
        $factuur = app(InvoiceBook::class)->current($this->payment);
        $datum = $this->payment->privateTrainings()->last()?->starts_at->translatedFormat('l j F');
        $voor = $this->payment->player?->first_name;

        $bericht = $this->schoolMail($notifiable)
            ->subject("Betaalverzoek: {$bedrag}")
            ->greeting('Betaalverzoek voor de training')
            ->line('Bedankt voor de training'.($voor === null ? '' : " met {$voor}").($datum === null ? '' : " op {$datum}").". Het gaat om **{$bedrag}** voor {$this->payment->description}.")
            ->line("Graag betalen voor {$this->payment->due_on->translatedFormat('j F Y')}.");

        if (app(PaymentGateway::class)->isConnected()) {
            $bericht->action('Nu betalen', app(PaymentLink::class)->for($this->payment))
                ->line('De betaallink is '.PaymentLink::DAGEN_GELDIG.' dagen geldig en werkt zonder in te loggen.');
        } else {
            $bericht->line($this->overboeken($factuur));
        }

        if ($factuur !== null) {
            $bericht->line("Factuur {$factuur->number} zit als bijlage bij deze mail.")
                ->attachData(app(InvoicePdf::class)->render($factuur), $factuur->filename(), ['mime' => 'application/pdf']);
        }

        return $bericht->salutation($this->schoolSalutation($notifiable));
    }

    protected function overboeken(?Invoice $factuur): string
    {
        return filled($factuur?->seller['iban'] ?? null)
            ? "Je kunt het overmaken naar **{$factuur->seller['iban']}** op naam van {$factuur->seller['name']}, met factuurnummer {$factuur->number} erbij."
            : 'Je rekent af bij de school.';
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'betaalverzoek',
            'payment_id' => $this->payment->id,
            'title' => 'Betaalverzoek van '.Money::format($this->payment->amount_cents),
            'url' => '/billing',
        ];
    }
}
