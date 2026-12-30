<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Check Generator PDF: one remotely created check (demand draft) on
 * blank check stock, plus a calibration sheet.
 *
 * The routing/account numbers are parameters of renderDraft() only.
 * They are drawn into the returned PDF bytes and nowhere else: not
 * stored, not logged, not put in the filename. The caller streams the
 * bytes with no-store headers and discards them.
 *
 * MICR line: digits are placed in the standard clear band at the bottom
 * of the check with E-13B style transit/on-us symbols drawn as vectors.
 * Magnetic readability still depends on MICR toner/ribbon and blank
 * stock - confirm acceptance with the deposit bank (see Help tab).
 *
 * @license GNU General Public License v2.0
 */
class ZenxRemoteCheckPdf
{
    private static function newPdf()
    {
        // admin/includes/classes/fpdf relative to this catalog class:
        // catalog/includes/classes -> plugin root is 3 levels up.
        $bundled = dirname(__DIR__, 3) . '/admin/includes/classes/fpdf/fpdf.php';
        if (!class_exists('FPDF', false)) {
            if (is_file($bundled)) {
                require_once $bundled;
            } else {
                throw new RuntimeException('Bundled FPDF library is missing from the zenX Check Generator package.');
            }
        }
        $pdf = new FPDF('P', 'in', 'Letter');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);
        return $pdf;
    }

    private static function checkTop(string $style): float
    {
        switch ($style) {
            case 'voucher_middle':
                return 3.65;
            case 'voucher_bottom':
                return 7.05;
            default:
                return 0.0; // voucher_top, three_per_page (first check)
        }
    }

    private static function txt(string $s): string
    {
        // FPDF core fonts are latin-1; drop anything outside it.
        $s = preg_replace('/[^\x20-\x7E]/', '', $s);
        return trim((string)$s);
    }

    private static function fit($pdf, string $s, float $width): string
    {
        $s = self::txt($s);
        while ($s !== '' && $pdf->GetStringWidth($s) > $width) {
            $s = rtrim(substr($s, 0, -1));
        }
        return $s;
    }

    /**
     * Draw an E-13B style symbol at ($x, $y) sized $h inches tall.
     * 'transit' and 'onus' approximations in vector strokes.
     */
    private static function micrSymbol($pdf, string $kind, float $x, float $y, float $h): float
    {
        $w = $h * 0.72;
        $pdf->SetLineWidth(0.022);
        if ($kind === 'transit') {
            // two vertical bars joined top and bottom
            $pdf->Line($x + $w * 0.18, $y, $x + $w * 0.18, $y + $h);
            $pdf->Line($x + $w * 0.82, $y, $x + $w * 0.82, $y + $h);
            $pdf->Line($x + $w * 0.18, $y + $h * 0.16, $x + $w * 0.82, $y + $h * 0.16);
            $pdf->Line($x + $w * 0.18, $y + $h * 0.84, $x + $w * 0.82, $y + $h * 0.84);
        } else { // on-us
            $pdf->Line($x + $w * 0.5, $y, $x + $w * 0.5, $y + $h);
            $pdf->Line($x + $w * 0.08, $y + $h * 0.5, $x + $w * 0.92, $y + $h * 0.5);
            $pdf->Line($x + $w * 0.08, $y + $h * 0.08, $x + $w * 0.08, $y + $h * 0.92);
            $pdf->Line($x + $w * 0.92, $y + $h * 0.08, $x + $w * 0.92, $y + $h * 0.92);
        }
        $pdf->SetLineWidth(0.01);
        return $w;
    }

    /** MICR clear-band line: on-us draft# on-us, transit routing transit, account on-us. */
    private static function micrLine($pdf, float $top, float $ox, float $oy, array $s,
        string $routing, string $account, string $draftNumber): void
    {
        $size = max(8, min(16, (int)($s['micr_font_size'] ?? 12)));
        $mx = ((int)($s['micr_align_x'] ?? 0)) / 100;
        $my = ((int)($s['micr_align_y'] ?? 0)) / 100;
        // Check face is 3.5in tall; MICR band sits ~0.25in above its bottom edge.
        $y = $top + 3.08 + $oy + $my;
        $x = 0.55 + $ox + $mx;
        $h = $size / 72 * 0.92;
        $pdf->SetFont('Courier', 'B', $size);
        $gap = 0.09;
        $draw = static function (string $digits) use ($pdf, &$x, $y, $h): void {
            $pdf->SetXY($x, $y - 0.015);
            $pdf->Cell($pdf->GetStringWidth($digits) + 0.02, $h, $digits);
            $x += $pdf->GetStringWidth($digits) + 0.02;
        };
        $x += self::micrSymbol($pdf, 'onus', $x, $y, $h) + $gap;
        $draw($draftNumber);
        $x += $gap + self::micrSymbol($pdf, 'onus', $x, $y, $h) + $gap * 2;
        $x += self::micrSymbol($pdf, 'transit', $x, $y, $h) + $gap;
        $draw($routing);
        $x += $gap + self::micrSymbol($pdf, 'transit', $x, $y, $h) + $gap * 2;
        $draw($account);
        $x += $gap + self::micrSymbol($pdf, 'onus', $x, $y, $h);
    }

    /**
     * Render one draft. $d: draft_number, customer_name, address_lines[],
     * payee_name, amount (float), memo, date (m/d/Y), check_number
     * (optional customer check number, printed top right and used as
     * the MICR serial), fraction (optional fractional ABA number,
     * printed top-right under the check number). $preview watermarks
     * VOID and must only ever be called with fake bank numbers.
     */
    public static function renderDraft(array $d, string $routing, string $account,
        string $bankName, array $s, bool $preview = false): string
    {
        $style = (string)($s['check_style'] ?? 'voucher_top');
        $top = self::checkTop($style);
        $ox = ((int)($s['align_x'] ?? 0)) / 100;
        $oy = ((int)($s['align_y'] ?? 0)) / 100;
        $pdf = self::newPdf();
        $pdf->AddPage();
        $pdf->SetTextColor(0, 0, 0);

        // Customer (account holder) block, top left.
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->SetXY(0.55 + $ox, $top + 0.30 + $oy);
        $pdf->Cell(4.6, 0.24, self::fit($pdf, (string)$d['customer_name'], 4.6));
        if ((string)($s['print_customer_address'] ?? '1') === '1') {
            $pdf->SetFont('Helvetica', '', 10);
            $y = $top + 0.55 + $oy;
            foreach (array_slice((array)($d['address_lines'] ?? []), 0, 3) as $line) {
                if (trim((string)$line) === '') continue;
                $pdf->SetXY(0.55 + $ox, $y);
                $pdf->Cell(4.6, 0.22, self::fit($pdf, (string)$line, 4.6));
                $y += 0.22;
            }
        }

        // Customer check number (top right, like a regular check);
        // falls back to the internal draft number when not entered.
        // The same number is the MICR serial below so they match.
        $checkNumber = self::txt((string)($d['check_number'] ?? ''));
        $serial = $checkNumber !== '' ? $checkNumber : (string)$d['draft_number'];
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->SetXY(6.7 + $ox, $top + 0.30 + $oy);
        $pdf->Cell(1.25, 0.26, $serial, 0, 0, 'R');
        // Fractional ABA number, top right under the check number,
        // where it sits on a regular check.
        $fraction = self::txt((string)($d['fraction'] ?? ''));
        if ($fraction !== '') {
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetXY(6.2 + $ox, $top + 0.52 + $oy);
            $pdf->Cell(1.75, 0.2, $fraction, 0, 0, 'R');
        }
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->SetXY(5.55 + $ox, $top + 0.72 + $oy);
        $pdf->Cell(0.65, 0.24, 'Date');
        $pdf->SetXY(6.2 + $ox, $top + 0.72 + $oy);
        $pdf->Cell(1.75, 0.24, (string)$d['date'], 0, 0, 'R');
        $pdf->Line(6.2 + $ox, $top + 0.97 + $oy, 7.95 + $ox, $top + 0.97 + $oy);

        // Payee + numeric amount.
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->SetXY(0.55 + $ox, $top + 1.28 + $oy);
        $pdf->Cell(1.35, 0.26, 'Pay to the');
        $pdf->SetXY(0.55 + $ox, $top + 1.50 + $oy);
        $pdf->Cell(1.35, 0.26, 'order of');
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->SetXY(1.95 + $ox, $top + 1.36 + $oy);
        $pdf->Cell(4.05, 0.3, self::fit($pdf, (string)$d['payee_name'], 4.05));
        $pdf->SetLineWidth(0.012);
        $pdf->Line(1.95 + $ox, $top + 1.68 + $oy, 6.05 + $ox, $top + 1.68 + $oy);
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->SetXY(6.15 + $ox, $top + 1.36 + $oy);
        $pdf->Cell(0.3, 0.3, '$');
        $pdf->Rect(6.45 + $ox, $top + 1.30 + $oy, 1.5, 0.42);
        $pdf->SetFont('Helvetica', 'B', 13);
        $pdf->SetXY(6.5 + $ox, $top + 1.36 + $oy);
        $pdf->Cell(1.4, 0.3, number_format((float)$d['amount'], 2), 0, 0, 'R');

        // Amount in words.
        $cents = (int)round(((float)$d['amount']) * 100);
        $words = ZenxRemoteCheckManager::amountWords($cents) . ' Dollars';
        $pdf->SetFont('Helvetica', '', 11);
        $pdf->SetXY(0.55 + $ox, $top + 1.86 + $oy);
        $pdf->Cell(7.4, 0.28, self::fit($pdf, $words, 7.4));
        $pdf->Line(0.55 + $ox, $top + 2.16 + $oy, 7.95 + $ox, $top + 2.16 + $oy);

        // Bank name + address/city/state/zip/phone (one small line).
        if ((string)($s['print_bank_name'] ?? '1') === '1' && trim($bankName) !== '') {
            $pdf->SetFont('Helvetica', 'B', 11);
            $pdf->SetXY(0.55 + $ox, $top + 2.28 + $oy);
            $pdf->Cell(4.4, 0.26, self::fit($pdf, $bankName, 4.4));
            $bankLine = trim(implode(', ', array_filter([
                trim((string)($d['bank_address'] ?? '')),
                trim(trim((string)($d['bank_city'] ?? '')) . ' '
                    . trim((string)($d['bank_state'] ?? '')) . ' '
                    . trim((string)($d['bank_postcode'] ?? ''))),
                trim((string)($d['bank_phone'] ?? '')),
            ])));
            if ($bankLine !== '') {
                $pdf->SetFont('Helvetica', '', 8.5);
                $pdf->SetXY(0.55 + $ox, $top + 2.50 + $oy);
                $pdf->Cell(4.4, 0.18, self::fit($pdf, $bankLine, 4.4));
            }
        }

        // Memo.
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->SetXY(0.55 + $ox, $top + 2.72 + $oy);
        $pdf->Cell(0.7, 0.24, 'Memo');
        $pdf->SetXY(1.25 + $ox, $top + 2.72 + $oy);
        $pdf->Cell(3.3, 0.24, self::fit($pdf, (string)($d['memo'] ?? ''), 3.3));
        $pdf->Line(1.25 + $ox, $top + 2.97 + $oy, 4.55 + $ox, $top + 2.97 + $oy);

        // Authorization / indemnification in the signature area.
        $sig = self::txt((string)(($d['signature_text'] ?? '') !== ''
            ? $d['signature_text'] : ($s['signature_text'] ?? '')));
        $ind = self::txt((string)(($d['indemnification_text'] ?? '') !== ''
            ? $d['indemnification_text'] : ($s['indemnification_text'] ?? '')));
        $pdf->SetFont('Helvetica', 'I', 9);
        $pdf->SetXY(4.85 + $ox, $top + 2.42 + $oy);
        $pdf->MultiCell(3.1, 0.18, self::fit($pdf, $sig, 3.1), 0, 'L');
        $pdf->SetFont('Helvetica', '', 7.5);
        $pdf->SetXY(4.85 + $ox, $top + 2.62 + $oy);
        $pdf->MultiCell(3.1, 0.15, $ind, 0, 'L');
        $pdf->Line(4.85 + $ox, $top + 2.97 + $oy, 7.95 + $ox, $top + 2.97 + $oy);

        self::micrLine($pdf, $top, $ox, $oy, $s, $routing, $account, $serial);

        if ($preview) {
            $pdf->SetTextColor(200, 0, 0);
            $pdf->SetFont('Helvetica', 'B', 40);
            $pdf->SetXY(0.5, $top + 1.15);
            $pdf->Cell(7.5, 0.8, 'VOID - PREVIEW', 0, 0, 'C');
            $pdf->SetFont('Helvetica', 'B', 13);
            $pdf->SetXY(0.5, $top + 0.05);
            $pdf->Cell(7.5, 0.3, 'PREVIEW ONLY - SAMPLE BANK NUMBERS - DO NOT DEPOSIT', 0, 0, 'C');
            $pdf->SetTextColor(0, 0, 0);
        }
        return $pdf->Output('S');
    }

    /** Calibration sheet: rulers + outlined check face + sample MICR band. */
    public static function renderCalibration(array $s): string
    {
        $style = (string)($s['check_style'] ?? 'voucher_top');
        $top = self::checkTop($style);
        $ox = ((int)($s['align_x'] ?? 0)) / 100;
        $oy = ((int)($s['align_y'] ?? 0)) / 100;
        $pdf = self::newPdf();
        $pdf->AddPage();
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->SetXY(0.55, 0.35);
        $pdf->Cell(7.4, 0.3, 'zenX Check Generator - CALIBRATION SHEET');
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->SetXY(0.55, 0.68);
        $pdf->MultiCell(7.4, 0.2,
            'Print at 100% / Actual size (never Fit). Lay this sheet over a blank check from '
            . 'your stock: the outlined face and the MICR band must line up with the stock. '
            . 'Adjust Align X/Y (whole face) and MICR X/Y (MICR line only) in Settings, '
            . 'in hundredths of an inch, then reprint. Current style: ' . $style
            . ', align X ' . (int)($s['align_x'] ?? 0) . ', Y ' . (int)($s['align_y'] ?? 0)
            . ', MICR X ' . (int)($s['micr_align_x'] ?? 0) . ', Y ' . (int)($s['micr_align_y'] ?? 0) . '.');

        // Inch rulers across the top and down the left.
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->SetLineWidth(0.008);
        for ($i = 0; $i <= 34; $i++) {
            $x = 0.25 + $i * 0.25;
            if ($x > 8.25) break;
            $len = ($i % 4 === 0) ? 0.22 : 0.12;
            $pdf->Line($x, 1.55, $x, 1.55 + $len);
            if ($i % 4 === 0) {
                $pdf->SetXY($x - 0.12, 1.36);
                $pdf->Cell(0.24, 0.14, (string)($i / 4), 0, 0, 'C');
            }
        }
        for ($i = 0; $i <= 36; $i++) {
            $y = 1.9 + $i * 0.25;
            if ($y > 10.75) break;
            $len = ($i % 4 === 0) ? 0.22 : 0.12;
            $pdf->Line(0.25, $y, 0.25 + $len, $y);
            if ($i % 4 === 0) {
                $pdf->SetXY(0.02, $y - 0.07);
                $pdf->Cell(0.22, 0.14, (string)($i / 4), 0, 0, 'R');
            }
        }

        // Outlined check face at the configured position.
        $faceTop = max($top, 1.9);
        $pdf->SetLineWidth(0.02);
        $pdf->Rect(0.25 + $ox, $faceTop + $oy, 8.0, 3.5);
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetXY(0.4 + $ox, $faceTop + 0.12 + $oy);
        $pdf->Cell(5, 0.2, 'Check face outline (8.0 x 3.5 in) - style ' . $style);
        // MICR clear band.
        $pdf->SetFillColor(235, 235, 235);
        $pdf->Rect(0.25 + $ox, $faceTop + 2.95 + $oy, 8.0, 0.55, 'F');
        $pdf->Rect(0.25 + $ox, $faceTop + 2.95 + $oy, 8.0, 0.55);
        $pdf->SetXY(0.4 + $ox, $faceTop + 2.98 + $oy);
        $pdf->Cell(5, 0.18, 'MICR clear band - keep blank except the MICR line');
        // Sample MICR line with all-zero sample numbers.
        $sample = $s;
        self::micrLine($pdf, $faceTop, $ox - 0.25, $oy, $sample, '000000000', '0000000000', '0000');
        $pdf->SetFont('Helvetica', 'B', 22);
        $pdf->SetTextColor(200, 0, 0);
        $pdf->SetXY(0.5, $faceTop + 1.35 + $oy);
        $pdf->Cell(7.5, 0.5, 'CALIBRATION - VOID', 0, 0, 'C');
        $pdf->SetTextColor(0, 0, 0);
        return $pdf->Output('S');
    }
}
