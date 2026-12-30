<?php

namespace App\Support\Invoices;

use App\Models\Invoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Een factuur als PDF.
 *
 * Wordt bij het openen getekend uit de vastgelegde regel en niet als bestand
 * bewaard: de gegevens zijn de factuur, het papier is de weergave. Er wordt
 * niets van buiten opgehaald; het logo gaat als data mee.
 */
class InvoicePdf
{
    public function render(Invoice $invoice): string
    {
        $map = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($map);

        $opties = new Options;
        $opties->setIsRemoteEnabled(false);
        $opties->setIsPhpEnabled(false);
        $opties->setIsJavascriptEnabled(false);
        $opties->setDefaultFont('DejaVu Sans');
        $opties->setFontDir($map);
        $opties->setFontCache($map);
        $opties->setTempDir($map);

        $pdf = new Dompdf($opties);
        $pdf->loadHtml(view('invoices.pdf', ['invoice' => $invoice, 'logo' => $this->logo($invoice)])->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }

    protected function logo(Invoice $invoice): ?string
    {
        $pad = $invoice->school?->logo_path;

        if ($pad === null || ! Storage::disk('public')->exists($pad)) {
            return null;
        }

        $soort = Storage::disk('public')->mimeType($pad);

        // Dompdf leest deze twee zonder extra bibliotheken; anders staat de naam er.
        return in_array($soort, ['image/png', 'image/jpeg'], strict: true)
            ? "data:{$soort};base64,".base64_encode((string) Storage::disk('public')->get($pad))
            : null;
    }
}
