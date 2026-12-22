<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Weigert een afbeelding met onredelijk veel pixels.
 *
 * Een bestand van een paar honderd kilobyte kan uitgepakt gigabytes zijn; de
 * server loopt dan vol op één upload. De bestandsgrootte zegt daar niets over,
 * de afmetingen wel, en die staan in de kop van het bestand.
 */
class ReasonableImageSize implements ValidationRule
{
    /** Ruim boven wat een gewone telefoonfoto is (12 tot 24 miljoen). */
    public const MAX_PIXELS = 40_000_000;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $maat = @getimagesize($value->getRealPath());

        if ($maat !== false && $maat[0] * $maat[1] > self::MAX_PIXELS) {
            $fail('Deze afbeelding is te groot. Kies een kleinere versie.');
        }
    }
}
