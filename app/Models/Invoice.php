<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Een factuur (of creditfactuur) van de school aan een klant.
 *
 * Alles wat erop staat is overgenomen op het moment van opmaken: de klant, de
 * omschrijving, het bedrag en de gegevens van de school. Een factuur van vorig
 * jaar verandert dus niet als de school verhuist of een klant van naam wisselt.
 * Wijzigen of verwijderen bestaat niet; een vergissing herstel je met een
 * creditfactuur. Opmaken gaat alleen via Support\Invoices\InvoiceBook.
 */
class Invoice extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'number', 'year', 'sequence', 'payment_id', 'player_id', 'credit_of_id',
        'customer_name', 'customer_email', 'player_name', 'description', 'service_date',
        'amount_cents', 'vat_rate', 'seller', 'issued_on',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'sequence' => 'integer',
            'service_date' => 'date',
            'amount_cents' => 'integer',
            'vat_rate' => 'integer',
            'seller' => 'array',
            'issued_on' => 'date',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    /** De factuur die hiermee wordt teruggedraaid. */
    public function creditOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'credit_of_id');
    }

    public function credit(): HasOne
    {
        return $this->hasOne(self::class, 'credit_of_id');
    }

    public function isCredit(): bool
    {
        return $this->amount_cents < 0;
    }

    /** Zelfde afronding als het financiële overzicht: per regel, vanaf inclusief. */
    public function amountExclVatCents(): int
    {
        return (int) round($this->amount_cents / (1 + $this->vat_rate / 100));
    }

    public function vatCents(): int
    {
        return $this->amount_cents - $this->amountExclVatCents();
    }

    public function filename(): string
    {
        return ($this->isCredit() ? 'creditfactuur-' : 'factuur-').preg_replace('/[^A-Za-z0-9-]+/', '-', $this->number).'.pdf';
    }
}
