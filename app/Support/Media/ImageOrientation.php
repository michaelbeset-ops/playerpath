<?php

namespace App\Support\Media;

use GdImage;

/**
 * Een telefoonfoto rechtop zetten.
 *
 * Een telefoon slaat een staande foto vaak liggend op, met in de EXIF-gegevens
 * "draai mij". Die gegevens gaan bij het verkleinen weg (bewust: daar staat ook
 * de GPS-locatie in), dus zonder deze stap stond elke tweede foto op zijn kant.
 */
final class ImageOrientation
{
    public static function upright(GdImage $bron, string $pad): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $bron;
        }

        $exif = @exif_read_data($pad);
        $hoek = match ((int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($hoek === 0) {
            return $bron;
        }

        $gedraaid = imagerotate($bron, $hoek, 0);

        if ($gedraaid === false) {
            return $bron;
        }

        imagedestroy($bron);

        return $gedraaid;
    }
}
