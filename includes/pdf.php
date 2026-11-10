<?php
require_once __DIR__ . '/../lib/fpdf/fpdf.php';

/**
 * FPDF (core fonts) usa Windows-1252, non UTF-8: ogni stringa passata a
 * Cell/MultiCell va convertita, altrimenti lettere accentate e simbolo
 * euro escono corrotti nel PDF.
 */
function pdf_text(?string $value): string
{
    $value = $value ?? '';
    $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $value);
    return $converted !== false ? $converted : $value;
}

/**
 * FPDF con il conteggio delle righe di una MultiCell (dallo script "Table with
 * MultiCells" di fpdf.org): serve a conoscere l'altezza di una riga della
 * tabella prima di disegnarla, per centrare il testo accanto alla miniatura.
 */
class OrderPdf extends FPDF
{
    public function NbLines(float $w, string $txt): int
    {
        $cw = $this->CurrentFont['cw'];
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] === "\n") {
            $nb--;
        }
        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;
        $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c === "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
                continue;
            }
            if ($c === ' ') {
                $sep = $i;
            }
            $l += $cw[$c] ?? 0;
            if ($l > $wmax) {
                if ($sep === -1) {
                    if ($i === $j) {
                        $i++;
                    }
                } else {
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }
        return $nl;
    }
}

/**
 * Foto del prodotto pronta per FPDF: [percorso, tipo] oppure null se manca o
 * non è leggibile. Con GD si crea una miniatura JPEG (PDF leggero, e funziona
 * anche con le foto .webp che FPDF non sa leggere); senza GD si usa
 * l'originale, solo se è JPEG o PNG.
 *
 * @param string[] $tempFiles miniature create, da cancellare dopo il PDF
 * @return array{0:string,1:string}|null
 */
function pdf_product_image(?string $imagePath, array &$tempFiles): ?array
{
    if ($imagePath === null || $imagePath === '' || preg_match('#^[a-z]+://#i', $imagePath)) {
        return null;
    }
    $imagesRoot = realpath(dirname(__DIR__) . '/assets/images');
    $source = realpath(dirname(__DIR__) . '/' . ltrim($imagePath, '/'));
    if ($imagesRoot === false || $source === false || !str_starts_with($source, $imagesRoot . DIRECTORY_SEPARATOR)) {
        return null;
    }

    if (function_exists('imagecreatefromstring')) {
        $data = @file_get_contents($source);
        $image = $data !== false ? @imagecreatefromstring($data) : false;
        if ($image !== false) {
            $width = imagesx($image);
            $height = imagesy($image);
            $scale = min(1, 240 / max($width, $height));
            $thumbWidth = max(1, (int) round($width * $scale));
            $thumbHeight = max(1, (int) round($height * $scale));
            $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
            // Fondo bianco: le parti trasparenti dei PNG/WebP non diventano nere.
            imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
            imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);
            $tempFile = tempnam(sys_get_temp_dir(), 'bd-thumb-');
            if ($tempFile !== false && imagejpeg($thumb, $tempFile, 85)) {
                $tempFiles[] = $tempFile;
                return [$tempFile, 'JPG'];
            }
        }
    }

    $info = @getimagesize($source);
    if ($info === false) {
        return null;
    }
    return match ($info[2]) {
        IMAGETYPE_JPEG => [$source, 'JPG'],
        IMAGETYPE_PNG => [$source, 'PNG'],
        default => null,
    };
}

/**
 * Disegna la foto centrata in un riquadro quadrato di lato $box, senza
 * deformarla. Se la foto manca (o FPDF non la sa leggere) resta un riquadro
 * color nude, così le righe restano allineate.
 */
function pdf_draw_product_image(FPDF $pdf, ?array $image, float $x, float $y, float $box): void
{
    if ($image !== null) {
        $info = @getimagesize($image[0]);
        if ($info !== false && $info[0] > 0 && $info[1] > 0) {
            $ratio = $info[0] / $info[1];
            $w = $ratio >= 1 ? $box : $box * $ratio;
            $h = $ratio >= 1 ? $box / $ratio : $box;
            try {
                $pdf->Image($image[0], $x + ($box - $w) / 2, $y + ($box - $h) / 2, $w, $h, $image[1]);
                return;
            } catch (Throwable $e) {
                // es. PNG interlacciato: si ripiega sul riquadro vuoto
            }
        }
    }
    $pdf->SetFillColor(245, 238, 230);
    $pdf->Rect($x, $y, $box, $box, 'F');
}

/**
 * Genera il PDF del preventivo e lo salva in ORDERS_DIR.
 *
 * @param array $order {id, access_token, customer_first_name, customer_last_name,
 *                       customer_email, subtotal, discount_total, total,
 *                       has_price_on_request, created_at}
 * @param array $items  righe {brand, name, variant, quantity, unit_price,
 *                       discount_percent, line_total, image_path}
 * @return string percorso del file (relativo, per il DB/URL)
 */
function generate_order_pdf(array $order, array $items): string
{
    $pdf = new OrderPdf('P', 'mm', 'A4');
    $pdf->SetMargins(16, 16, 16);
    $pdf->AddPage();
    $pdf->SetAutoPageBreak(true, 20);

    $logoPath = __DIR__ . '/../assets/images/beautydrops-logo.png';
    if (is_file($logoPath)) {
        try {
            $pdf->Image($logoPath, 16, 14, 32);
        } catch (Throwable $e) {
            // se il logo non è leggibile da FPDF, si prosegue senza bloccare il PDF
        }
    }

    $pdf->SetXY(16, 34);
    $pdf->SetFont('Helvetica', 'B', 16);
    $pdf->Cell(0, 8, pdf_text('Preventivo ordine'), 0, 1);

    $pdf->SetFont('Helvetica', '', 10);
    $pdf->SetTextColor(110, 100, 100);
    $pdf->Cell(0, 6, pdf_text('BeautyDrops — Ordine #' . $order['id'] . ' · ' . date('d/m/Y', strtotime($order['created_at']))), 0, 1);
    $pdf->Ln(6);

    $pdf->SetTextColor(30, 24, 24);
    $pdf->SetFont('Helvetica', 'B', 11);
    $pdf->Cell(0, 6, pdf_text('Cliente'), 0, 1);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(0, 6, pdf_text($order['customer_first_name'] . ' ' . $order['customer_last_name']), 0, 1);
    $pdf->Cell(0, 6, pdf_text($order['customer_email']), 0, 1);
    $pdf->Ln(6);

    $colImage = 16;
    $colProduct = 68;
    $colQty = 14;
    $colPrice = 26;
    $colDiscount = 22;
    $colTotal = 32;
    $tableWidth = $colImage + $colProduct + $colQty + $colPrice + $colDiscount + $colTotal;
    $imageBox = 12;
    $rowPadding = 2;
    $lineHeight = 4.5;
    $pageBottom = $pdf->GetPageHeight() - 20;

    $drawTableHeader = static function () use ($pdf, $colImage, $colProduct, $colQty, $colPrice, $colDiscount, $colTotal): void {
        $pdf->SetFillColor(245, 238, 230);
        $pdf->SetTextColor(30, 24, 24);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell($colImage + $colProduct, 8, pdf_text('Prodotto'), 0, 0, 'L', true);
        $pdf->Cell($colQty, 8, pdf_text('Qta'), 0, 0, 'C', true);
        $pdf->Cell($colPrice, 8, pdf_text('Prezzo'), 0, 0, 'R', true);
        $pdf->Cell($colDiscount, 8, pdf_text('Sconto'), 0, 0, 'C', true);
        $pdf->Cell($colTotal, 8, pdf_text('Totale'), 0, 1, 'R', true);
    };
    $drawTableHeader();

    $tempFiles = [];
    $imagesByPath = [];
    try {
        foreach ($items as $item) {
            $brand = pdf_text($item['brand']);
            $name = pdf_text($item['name']);
            $variant = !empty($item['variant']) ? pdf_text($item['variant']) : null;

            // Altezza della riga calcolata prima di disegnarla: il testo va
            // centrato accanto alla miniatura e la riga non va spezzata tra
            // due pagine.
            $pdf->SetFont('Helvetica', '', 9);
            $nameLines = $pdf->NbLines($colProduct, $name);
            $pdf->SetFont('Helvetica', 'I', 8);
            $variantLines = $variant !== null ? $pdf->NbLines($colProduct, $variant) : 0;
            $textHeight = (1 + $nameLines + $variantLines) * $lineHeight;
            $rowHeight = max($textHeight, $imageBox) + 2 * $rowPadding;

            if ($pdf->GetY() + $rowHeight > $pageBottom) {
                $pdf->AddPage();
                $drawTableHeader();
            }

            $x = $pdf->GetX();
            $y = $pdf->GetY();

            $imagePath = (string) ($item['image_path'] ?? '');
            if (!array_key_exists($imagePath, $imagesByPath)) {
                $imagesByPath[$imagePath] = pdf_product_image($imagePath, $tempFiles);
            }
            pdf_draw_product_image($pdf, $imagesByPath[$imagePath], $x, $y + ($rowHeight - $imageBox) / 2, $imageBox);

            $textX = $x + $colImage;
            $pdf->SetXY($textX, $y + ($rowHeight - $textHeight) / 2);
            $pdf->SetFont('Helvetica', 'B', 8);
            $pdf->SetTextColor(150, 120, 70);
            $pdf->Cell($colProduct, $lineHeight, $brand, 0, 2, 'L');
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetTextColor(30, 24, 24);
            $pdf->MultiCell($colProduct, $lineHeight, $name, 0, 'L');
            if ($variant !== null) {
                $pdf->SetX($textX);
                $pdf->SetFont('Helvetica', 'I', 8);
                $pdf->SetTextColor(110, 100, 100);
                $pdf->MultiCell($colProduct, $lineHeight, $variant, 0, 'L');
            }

            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetTextColor(30, 24, 24);
            $pdf->SetXY($textX + $colProduct, $y);
            $pdf->Cell($colQty, $rowHeight, (string) $item['quantity'], 0, 0, 'C');

            if ($item['unit_price'] === null) {
                $pdf->Cell($colPrice, $rowHeight, pdf_text('su richiesta'), 0, 0, 'R');
                $pdf->Cell($colDiscount, $rowHeight, '-', 0, 0, 'C');
                $pdf->Cell($colTotal, $rowHeight, '-', 0, 0, 'R');
            } else {
                $pdf->Cell($colPrice, $rowHeight, pdf_text(format_price_pdf((float) $item['unit_price'])), 0, 0, 'R');
                $pdf->Cell($colDiscount, $rowHeight, $item['discount_percent'] > 0 ? '-' . $item['discount_percent'] . '%' : '-', 0, 0, 'C');
                $pdf->Cell($colTotal, $rowHeight, pdf_text(format_price_pdf((float) $item['line_total'])), 0, 0, 'R');
            }

            $pdf->SetXY($x, $y + $rowHeight);
            $pdf->SetDrawColor(230, 222, 214);
            $pdf->Line($x, $pdf->GetY(), $x + $tableWidth, $pdf->GetY());
        }
    } finally {
        // FPDF legge le immagini quando le disegna: a tabella finita le
        // miniature temporanee non servono più.
        foreach ($tempFiles as $tempFile) {
            @unlink($tempFile);
        }
    }

    $pdf->Ln(5);
    $totalsX = $colImage + $colProduct + $colQty;

    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell($totalsX, 6, '', 0, 0);
    $pdf->Cell($colPrice + $colDiscount, 6, pdf_text('Subtotale'), 0, 0, 'R');
    $pdf->Cell($colTotal, 6, pdf_text(format_price_pdf((float) $order['subtotal'])), 0, 1, 'R');

    $pdf->Cell($totalsX, 6, '', 0, 0);
    $pdf->Cell($colPrice + $colDiscount, 6, pdf_text('Sconto quantità'), 0, 0, 'R');
    $pdf->Cell($colTotal, 6, pdf_text('-' . format_price_pdf((float) $order['discount_total'])), 0, 1, 'R');

    $pdf->SetFont('Helvetica', 'B', 12);
    $pdf->Cell($totalsX, 9, '', 0, 0);
    $pdf->Cell($colPrice + $colDiscount, 9, pdf_text('TOTALE'), 0, 0, 'R');
    $pdf->Cell($colTotal, 9, pdf_text(format_price_pdf((float) $order['total'])), 0, 1, 'R');

    if (!empty($order['has_price_on_request'])) {
        $pdf->Ln(4);
        $pdf->SetFont('Helvetica', 'I', 9);
        $pdf->SetTextColor(150, 90, 40);
        $pdf->MultiCell(0, 5, pdf_text('Alcuni articoli hanno prezzo "su richiesta": non sono inclusi nel totale sopra e verranno confermati direttamente da BeautyDrops.'));
    }

    $pdf->Ln(10);
    $pdf->SetTextColor(120, 110, 110);
    $pdf->SetFont('Helvetica', 'I', 8);
    $pdf->MultiCell(0, 5, pdf_text('Questo documento è un preventivo non vincolante, non una fattura: non è previsto alcun pagamento online. Per confermare l\'ordine, invia questo PDF a BeautyDrops (' . SHOP_CONTACT_EMAIL . '): pagamento e consegna verranno concordati privatamente.'));

    if (!is_dir(ORDERS_DIR)) {
        mkdir(ORDERS_DIR, 0755, true);
    }
    $filename = 'ordine-' . $order['id'] . '-' . substr($order['access_token'], 0, 16) . '.pdf';
    $fullPath = ORDERS_DIR . $filename;
    $pdf->Output('F', $fullPath);

    return ORDERS_URL_PATH . $filename;
}

function format_price_pdf(float $value): string
{
    return 'EUR ' . number_format($value, 2, ',', '.');
}
