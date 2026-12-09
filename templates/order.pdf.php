<?php

kart()->validateSignatureOrGo();

snippet('kart/kart', slots: true);
// COPY and modify the code below this line --------
// TODO: composer require mpdf/mpdf

use Kirby\Cache\FileCache;
use Kirby\Filesystem\F;
use Kirby\Uuid\PageUuid;
use Mpdf\Mpdf;

$filename = F::safeName($page->slug().'.pdf');
$cache = kirby()->cache('bnomei.kart.order-pdfs');
// Store PDF bytes under the cache root because FileCache::set() serializes values to JSON.
$file = $cache instanceof FileCache && $cache->enabled()
    ? $cache->root().'/'.hash('sha256', PageUuid::retrieveId($page) ?: $page->id()).'.pdf'
    : null;
$pdf = $file !== null ? F::read($file) : false;

// Keep repeat downloads identical to the first copy the customer received.
// Order edits do not trigger a re-render; clearing the cached file does.
if (! $pdf) {
    $mpdf = new Mpdf;
    $mpdf->WriteHTML(snippet('kart/order.pdf', ['order' => $page], return: true));
    $pdf = $mpdf->Output('', 'S');

    if ($file !== null && ($temporary = @tempnam(dirname($file), '.pdf-')) !== false) {
        try {
            // Publish the complete file without replacing a copy from a concurrent request.
            if (@file_put_contents($temporary, $pdf) === strlen($pdf) && ! @link($temporary, $file)) {
                $pdf = F::read($file) ?: $pdf;
            }
        } finally {
            @unlink($temporary);
        }
    }
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('Cache-Control: private, no-store');
echo $pdf;
exit();
