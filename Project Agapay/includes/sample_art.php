<?php
declare(strict_types=1);

/**
 * AGAPAY — deterministic sample incident scene generator.
 *
 * XAMPP builds do not always ship the GD extension, so these believable
 * sample incident frames are rendered pixel-by-pixel and encoded as PNG
 * using nothing but core PHP (zlib). Used only by database/install.php to
 * seed the demo gallery.
 */

function agapay_png_chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/**
 * @param array<int,int> $buffer packed 0xRRGGBB pixels, row-major
 */
function agapay_png_from_buffer(array $buffer, int $w, int $h): string
{
    $raw = '';
    for ($y = 0; $y < $h; $y++) {
        $raw .= "\x00";
        $offset = $y * $w;
        for ($x = 0; $x < $w; $x++) {
            $v = $buffer[$offset + $x];
            $raw .= chr(($v >> 16) & 0xFF) . chr(($v >> 8) & 0xFF) . chr($v & 0xFF);
        }
    }
    return "\x89PNG\r\n\x1a\n"
        . agapay_png_chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0))
        . agapay_png_chunk('IDAT', gzcompress($raw, 6))
        . agapay_png_chunk('IEND', '');
}

/**
 * Render a wide incident scene for the given assistance category.
 */
function agapay_scene_png(string $category, int $variant = 0): string
{
    $w = 640;
    $h = 400;

    // Palette per category -------------------------------------------------
    [$skyTop, $skyBottom] = match ($category) {
        'Police Assistance'  => [[7, 17, 42], [37, 52, 92]],
        'Medical Assistance' => [[150, 191, 226], [226, 240, 252]],
        'Fire Assistance'    => [[24, 9, 8], [128, 44, 12]],
        default              => [[20, 24, 38], [70, 80, 110]],
    };
    $accent = match ($category) {
        'Police Assistance'  => [59, 130, 246],
        'Medical Assistance' => [16, 185, 129],
        'Fire Assistance'    => [239, 68, 68],
        default              => [56, 189, 248],
    };
    $night = in_array($category, ['Police Assistance', 'Fire Assistance'], true);

    $buffer = array_fill(0, $w * $h, 0);

    $blend = static function (int $x, int $y, array $c, float $a = 1.0) use (&$buffer, $w, $h): void {
        if ($x < 0 || $y < 0 || $x >= $w || $y >= $h || $a <= 0.0) {
            return;
        }
        if ($a > 1.0) {
            $a = 1.0;
        }
        $i = $y * $w + $x;
        $old = $buffer[$i];
        $or = ($old >> 16) & 0xFF;
        $og = ($old >> 8) & 0xFF;
        $ob = $old & 0xFF;
        $nr = (int) round($or * (1 - $a) + $c[0] * $a);
        $ng = (int) round($og * (1 - $a) + $c[1] * $a);
        $nb = (int) round($ob * (1 - $a) + $c[2] * $a);
        $buffer[$i] = (($nr & 0xFF) << 16) | (($ng & 0xFF) << 8) | ($nb & 0xFF);
    };

    $rect = static function (int $x0, int $y0, int $x1, int $y1, array $c, float $a = 1.0) use ($blend): void {
        for ($y = $y0; $y <= $y1; $y++) {
            for ($x = $x0; $x <= $x1; $x++) {
                $blend($x, $y, $c, $a);
            }
        }
    };

    $circle = static function (int $cx, int $cy, int $r, array $c, float $a = 1.0, bool $outline = false) use ($blend): void {
        $r2 = $r * $r;
        $inner = ($r - 2) * ($r - 2);
        for ($y = $cy - $r; $y <= $cy + $r; $y++) {
            for ($x = $cx - $r; $x <= $cx + $r; $x++) {
                $d = ($x - $cx) * ($x - $cx) + ($y - $cy) * ($y - $cy);
                if ($d <= $r2 && (!$outline || $d >= $inner)) {
                    $blend($x, $y, $c, $a);
                }
            }
        }
    };

    $glow = static function (int $cx, int $cy, int $r, array $c, float $strength) use ($blend, $w, $h): void {
        for ($y = max(0, $cy - $r); $y <= min($h - 1, $cy + $r); $y++) {
            for ($x = max(0, $cx - $r); $x <= min($w - 1, $cx + $r); $x++) {
                $dx = $x - $cx;
                $dy = $y - $cy;
                $d = sqrt($dx * $dx + $dy * $dy);
                if ($d > $r) {
                    continue;
                }
                $a = (1 - $d / $r) ** 2 * $strength;
                $blend($x, $y, $c, $a);
            }
        }
    };

    // Sky ------------------------------------------------------------------
    for ($y = 0; $y < $h; $y++) {
        $t = $y / ($h - 1);
        for ($x = 0; $x < $w; $x++) {
            $noise = (($x * 7 + $y * 13) % 5) * 0.6;
            $r = (int) ($skyTop[0] + ($skyBottom[0] - $skyTop[0]) * $t + $noise);
            $g = (int) ($skyTop[1] + ($skyBottom[1] - $skyTop[1]) * $t + $noise);
            $b = (int) ($skyTop[2] + ($skyBottom[2] - $skyTop[2]) * $t + $noise);
            $buffer[$y * $w + $x] = ((max(0, min(255, $r)) << 16) | (max(0, min(255, $g)) << 8) | max(0, min(255, $b)));
        }
    }

    // Celestial body -------------------------------------------------------
    if ($night) {
        $glow(520, 78, 95, $accent, 0.22);
        $circle(520, 78, 26, [226, 234, 250], 0.92);
        $circle(512, 72, 22, $skyTop, 0.45);
    } else {
        $glow(520, 80, 120, [255, 240, 200], 0.35);
        $circle(520, 80, 34, [255, 248, 224], 0.95);
    }

    // Distant skyline ------------------------------------------------------
    $seed = ($variant * 7919) + crc32($category);
    mt_srand($seed);
    $cityBase = (int) ($h * 0.62);
    $x = -20;
    while ($x < $w + 40) {
        $bw = mt_rand(34, 96);
        $bh = mt_rand(40, 150);
        $shade = $night ? mt_rand(12, 26) : mt_rand(96, 130);
        $tint = $night ? [ $shade, $shade + 6, $shade + 22 ] : [$shade - 6, $shade, $shade + 12];
        $top = $cityBase - $bh;
        $rect($x, $top, $x + $bw, $cityBase, $tint, 0.96);

        // window grid
        for ($wy = $top + 14; $wy < $cityBase - 10; $wy += 18) {
            for ($wx = $x + 9; $wx < $x + $bw - 8; $wx += 15) {
                $lit = mt_rand(0, 100);
                if ($lit > ($night ? 58 : 88)) {
                    $wc = $night ? [250, 214, 137] : [255, 255, 255];
                    $rect($wx, $wy, $wx + 6, $wy + 8, $wc, $night ? 0.75 : 0.4);
                }
            }
        }
        $x += $bw + mt_rand(6, 22);
    }

    // Ground / roadway -----------------------------------------------------
    $roadTop = (int) ($h * 0.78);
    $rect(0, $roadTop, $w, $h, $night ? [16, 18, 24] : [58, 62, 70]);
    $rect(0, $roadTop, $w, $roadTop + 5, $night ? [44, 48, 58] : [120, 124, 132]);
    // curb accents
    for ($dx = -40; $dx < $w; $dx += 64) {
        $rect($dx, $roadTop + 34, $dx + 34, $roadTop + 39, [236, 220, 96], 0.55);
    }

    // Category foreground subject -----------------------------------------
    switch ($category) {
        case 'Police Assistance':
            // patrol car
            $bodyY = $roadTop - 42;
            $rect(150, $bodyY, 480, $bodyY + 62, [22, 34, 62], 1.0);
            $rect(150, $bodyY, 480, $bodyY + 14, [236, 240, 248], 1.0);
            $rect(210, $bodyY - 40, 410, $bodyY + 2, [30, 44, 78], 1.0);
            $rect(224, $bodyY - 32, 322, $bodyY - 2, [120, 162, 210], 0.55);
            $rect(338, $bodyY - 32, 396, $bodyY - 2, [120, 162, 210], 0.55);
            // light bar
            $rect(258, $bodyY - 62, 314, $bodyY - 40, [220, 38, 38], 1.0);
            $rect(318, $bodyY - 62, 374, $bodyY - 40, [37, 99, 235], 1.0);
            $glow(286, $bodyY - 52, 120, [255, 80, 80], 0.30);
            $glow(346, $bodyY - 52, 120, [70, 130, 255], 0.30);
            // wheels
            $circle(214, $bodyY + 62, 28, [12, 14, 20], 1.0);
            $circle(214, $bodyY + 62, 12, [140, 148, 162], 1.0);
            $circle(418, $bodyY + 62, 28, [12, 14, 20], 1.0);
            $circle(418, $bodyY + 62, 12, [140, 148, 162], 1.0);
            // "POLICE" style side stripes
            $rect(170, $bodyY + 26, 300, $bodyY + 36, [59, 130, 246], 0.9);
            $rect(320, $bodyY + 26, 460, $bodyY + 36, [220, 38, 38], 0.9);
            $glow(320, $h - 20, 240, $accent, 0.10);
            break;

        case 'Medical Assistance':
            // ambulance van
            $bodyY = $roadTop - 46;
            $rect(150, $bodyY, 488, $bodyY + 64, [244, 247, 250], 1.0);
            $rect(150, $bodyY, 488, $bodyY + 10, [220, 38, 38], 1.0);
            $rect(218, $bodyY - 44, 404, $bodyY + 4, [240, 244, 248], 1.0);
            $rect(232, $bodyY - 34, 330, $bodyY - 4, [92, 140, 178], 0.6);
            $rect(342, $bodyY - 34, 394, $bodyY - 4, [92, 140, 178], 0.6);
            // green cross
            $rect(286, $bodyY + 14, 326, $bodyY + 54, [16, 185, 129], 1.0);
            $rect(272, $bodyY + 26, 340, $bodyY + 42, [16, 185, 129], 1.0);
            // stripe
            $rect(160, $bodyY + 60, 478, $bodyY + 66, [220, 38, 38], 0.85);
            // wheels
            $circle(214, $bodyY + 64, 26, [30, 32, 40], 1.0);
            $circle(214, $bodyY + 64, 11, [170, 176, 188], 1.0);
            $circle(424, $bodyY + 64, 26, [30, 32, 40], 1.0);
            $circle(424, $bodyY + 64, 11, [170, 176, 188], 1.0);
            $glow(340, $h - 30, 260, [16, 185, 129], 0.10);
            break;

        case 'Fire Assistance':
            // burning structure
            $rect(96, $roadTop - 170, 292, $roadTop + 4, [38, 26, 26], 1.0);
            for ($wy = $roadTop - 156; $wy < $roadTop - 20; $wy += 30) {
                for ($wx = 112; $wx < 280; $wx += 34) {
                    $lit = mt_rand(0, 10) > 6;
                    $rect($wx, $wy, $wx + 16, $wy + 16, $lit ? [255, 186, 92] : [18, 14, 14], $lit ? 0.85 : 1.0);
                }
            }
            // flames (stacked columns)
            for ($i = 0; $i < 9; $i++) {
                $fx = 340 + $i * 24;
                $fh = 60 + (int) (46 * sin(($i + $variant) * 0.9));
                $fw = 16;
                for ($col = -$fw; $col <= $fw; $col++) {
                    $taper = 1 - (abs($col) / $fw) * 0.55;
                    $fhc = (int) ($fh * $taper);
                    for ($row = 0; $row < $fhc; $row++) {
                        $yy = $roadTop - $row;
                        $t = $row / max(1, $fhc);
                        if ($t > 0.55) {
                            $c = [252, 232, 122];
                        } elseif ($t > 0.25) {
                            $c = [247, 148, 40];
                        } else {
                            $c = [214, 48, 20];
                        }
                        $blend($fx + $col, $yy, $c, 0.92);
                    }
                }
            }
            $glow(430, $roadTop, 250, [255, 120, 40], 0.28);
            $glow(430, $roadTop - 120, 210, [120, 120, 130], 0.10);
            // smoke
            $smokeRng = mt_rand(1, 6);
            for ($s = 0; $s < 7; $s++) {
                $sx = 180 + $s * 34 + $smokeRng;
                $sy = 60 + (int) (28 * sin($s * 1.7 + $variant));
                $circle($sx, $sy, 34 + ($s % 3) * 8, [110, 110, 122], 0.10);
            }
            break;
    }

    // Steering-wheel watermark circle (subtle instrumentation motif) ------
    // Vignette -------------------------------------------------------------
    $cx = $w / 2;
    $cy = $h / 2;
    $maxD = sqrt($cx * $cx + $cy * $cy);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $dx = $x - $cx;
            $dy = $y - $cy;
            $d = sqrt($dx * $dx + $dy * $dy) / $maxD;
            if ($d > 0.55) {
                $factor = 1 - ($d - 0.55) * 0.55;
                $i = $y * $w + $x;
                $value = $buffer[$i];
                $r = (int) round((($value >> 16) & 0xFF) * $factor);
                $g = (int) round((($value >> 8) & 0xFF) * $factor);
                $b = (int) round(($value & 0xFF) * $factor);
                $buffer[$i] = (($r & 0xFF) << 16) | (($g & 0xFF) << 8) | ($b & 0xFF);
            }
        }
    }

    return agapay_png_from_buffer($buffer, $w, $h);
}
