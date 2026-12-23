<?php

namespace Tests\Unit;

use App\Support\Media\ImageOrientation;
use PHPUnit\Framework\TestCase;

/**
 * Een telefoonfoto met "draai mij" in de EXIF komt rechtop te staan.
 */
class ImageOrientationTest extends TestCase
{
    /** Een jpg van 40×20 met de opgegeven EXIF-stand. */
    private function jpgMetStand(int $stand): string
    {
        $beeld = imagecreatetruecolor(40, 20);
        ob_start();
        imagejpeg($beeld);
        $jpg = (string) ob_get_clean();

        // TIFF-kop (big endian), één IFD-regel: Orientation (0x0112), SHORT.
        $tiff = "MM\x00\x2A\x00\x00\x00\x08"
            ."\x00\x01"
            ."\x01\x12\x00\x03\x00\x00\x00\x01".pack('n', $stand)."\x00\x00"
            ."\x00\x00\x00\x00";
        $app1 = "Exif\x00\x00".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

        $pad = tempnam(sys_get_temp_dir(), 'foto');
        file_put_contents($pad, substr($jpg, 0, 2).$segment.substr($jpg, 2));

        return $pad;
    }

    public function test_een_staande_telefoonfoto_wordt_rechtop_gezet(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('Zonder exif-extensie valt er niets te draaien.');
        }

        foreach ([6, 8] as $stand) {
            $pad = $this->jpgMetStand($stand);
            $beeld = ImageOrientation::upright(imagecreatefromstring((string) file_get_contents($pad)), $pad);

            $this->assertSame([20, 40], [imagesx($beeld), imagesy($beeld)], "stand {$stand}");
            unlink($pad);
        }
    }

    public function test_een_foto_zonder_draai_blijft_zoals_hij_is(): void
    {
        $pad = $this->jpgMetStand(1);
        $beeld = ImageOrientation::upright(imagecreatefromstring((string) file_get_contents($pad)), $pad);

        $this->assertSame([40, 20], [imagesx($beeld), imagesy($beeld)]);
        unlink($pad);
    }
}
