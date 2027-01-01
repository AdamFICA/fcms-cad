<?php
/**
 * Gridfinity Bin Generator (/cad/bin).
 *
 * Parametric SolidCraft JSON builder for Gridfinity bins with compartments.
 * Standard Gridfinity feet, 42 mm pitch and 0.5 mm clearance.
 * Height is in Gridfinity units of 7 mm (default 5U = 35 mm, without a stacking lip).
 * An optional standard stacking lip adds 4.4 mm.
 *
 * Compartments: uniform grid, quick splits (halves, quarters, corner-to-corner
 * diagonals) or custom divider lists. Optional inside bottom fillet (floor to
 * wall and floor to divider), vertical inside corner radius, label tabs, finger
 * scoops and foot magnet holes.
 */

function cad_bin_defaults(): array {
    return [
        'grid_x' => 4, 'grid_y' => 4,
        'height_mode' => 'u', 'height_u' => 5.0, 'height_mm' => 35.0,
        'lip' => true,
        'wall' => 1.6, 'floor' => 2.25, 'divider' => 1.6,
        'layout' => 'grid', 'cols' => 2, 'rows' => 2,
        'vdivs' => '', 'hdivs' => '', 'diag' => 'none',
        'divider_height' => 0.0,
        'fillet' => 3.5, 'corner_r' => 0.0,
        'label_tab' => false, 'scoop' => false,
        'magnets' => 'none',
    ];
}

function cad_bin_num(mixed $v, float $default): float {
    if (is_string($v)) {
        $v = trim($v);
    }
    if ($v === null || $v === '' || is_array($v) || !is_numeric($v)) {
        return $default;
    }
    return (float)$v;
}

function cad_bin_bool(array $in, string $key, bool $default): bool {
    if (!array_key_exists($key, $in)) {
        return $default;
    }
    $v = $in[$key];
    if (is_array($v)) {
        $v = end($v);
    }
    return !in_array((string)$v, ['0', '', 'false', 'off'], true);
}

function cad_bin_mm(float $v): string {
    $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    if ($s === '' || $s === '-0') {
        $s = '0';
    }
    return $s . ' mm';
}

function cad_bin_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

function cad_bin_str(array $in, string $key, string $default): string {
    $v = $in[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/** Parse "0.5, 25mm, 75%" into positions. Fractions/percent are of the inner span. */
function cad_bin_parse_positions(string $text, float $lo, float $hi, string $label, array &$errors): array {
    $out = [];
    $text = trim($text);
    if ($text === '') {
        return $out;
    }
    foreach (preg_split('/[;\s]+|,/', $text) ?: [] as $tok) {
        $tok = trim($tok);
        if ($tok === '') {
            continue;
        }
        $span = $hi - $lo;
        if (preg_match('/^(-?[0-9]*\.?[0-9]+)\s*%$/', $tok, $m)) {
            $p = $lo + $span * ((float)$m[1] / 100.0);
        } elseif (preg_match('/^(-?[0-9]*\.?[0-9]+)\s*mm$/i', $tok, $m)) {
            $p = $lo + (float)$m[1];
        } elseif (is_numeric($tok)) {
            $v = (float)$tok;
            $p = ($v > 0.0 && $v < 1.0) ? $lo + $span * $v : $lo + $v;
        } else {
            $errors[] = $label . ': could not read "' . $tok . '". Use mm from the inside wall, a fraction (0.5) or a percent (50%).';
            continue;
        }
        $out[] = $p;
    }
    sort($out);
    return $out;
}

function cad_bin_area(array $poly): float {
    $a = 0.0;
    $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        [$x1, $y1] = $poly[$i];
        [$x2, $y2] = $poly[($i + 1) % $n];
        $a += $x1 * $y2 - $x2 * $y1;
    }
    return $a / 2.0;
}

function cad_bin_ccw(array $poly): array {
    return cad_bin_area($poly) < 0 ? array_reverse($poly) : $poly;
}

/** Sutherland-Hodgman clip: keep points where f(p) >= 0. */
function cad_bin_clip(array $poly, callable $f): array {
    $out = [];
    $n = count($poly);
    if ($n === 0) {
        return $out;
    }
    for ($i = 0; $i < $n; $i++) {
        $a = $poly[$i];
        $b = $poly[($i + 1) % $n];
        $fa = $f($a);
        $fb = $f($b);
        if ($fa >= -1e-9) {
            $out[] = $a;
        }
        if (($fa > 1e-9 && $fb < -1e-9) || ($fa < -1e-9 && $fb > 1e-9)) {
            $t = $fa / ($fa - $fb);
            $out[] = [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t];
        }
    }
    // drop duplicates
    $clean = [];
    foreach ($out as $p) {
        $last = end($clean);
        if ($last !== false && abs($last[0] - $p[0]) < 1e-7 && abs($last[1] - $p[1]) < 1e-7) {
            continue;
        }
        $clean[] = $p;
    }
    if (count($clean) > 1) {
        $a = $clean[0];
        $b = $clean[count($clean) - 1];
        if (abs($a[0] - $b[0]) < 1e-7 && abs($a[1] - $b[1]) < 1e-7) {
            array_pop($clean);
        }
    }
    return $clean;
}

function cad_bin_clip_rect(array $poly, float $x0, float $y0, float $x1, float $y1): array {
    $poly = cad_bin_clip($poly, fn($p) => $p[0] - $x0);
    $poly = cad_bin_clip($poly, fn($p) => $x1 - $p[0]);
    $poly = cad_bin_clip($poly, fn($p) => $p[1] - $y0);
    $poly = cad_bin_clip($poly, fn($p) => $y1 - $p[1]);
    return $poly;
}

/** Inward offset of a convex CCW polygon by d (edges moved inward, corners intersected). */
function cad_bin_offset(array $poly, float $d): ?array {
    $n = count($poly);
    if ($n < 3) {
        return null;
    }
    $lines = [];
    for ($i = 0; $i < $n; $i++) {
        [$x1, $y1] = $poly[$i];
        [$x2, $y2] = $poly[($i + 1) % $n];
        $dx = $x2 - $x1;
        $dy = $y2 - $y1;
        $len = hypot($dx, $dy);
        if ($len < 1e-9) {
            continue;
        }
        $nx = -$dy / $len; // inward for CCW
        $ny = $dx / $len;
        $lines[] = [$x1 + $nx * $d, $y1 + $ny * $d, $dx / $len, $dy / $len];
    }
    $m = count($lines);
    $out = [];
    for ($i = 0; $i < $m; $i++) {
        $a = $lines[($i - 1 + $m) % $m];
        $b = $lines[$i];
        $den = $a[2] * $b[3] - $a[3] * $b[2];
        if (abs($den) < 1e-9) {
            $out[] = [$b[0], $b[1]];
            continue;
        }
        $t = (($b[0] - $a[0]) * $b[3] - ($b[1] - $a[1]) * $b[2]) / $den;
        $out[] = [$a[0] + $a[2] * $t, $a[1] + $a[3] * $t];
    }
    if (cad_bin_area($out) <= 1.0) {
        return null;
    }
    // offset must stay inside: check orientation preserved and area smaller
    if (cad_bin_area($out) >= cad_bin_area($poly)) {
        return null;
    }
    return $out;
}

function cad_bin_point_in(array $poly, float $x, float $y): bool {
    $inside = false;
    $n = count($poly);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$xi, $yi] = $poly[$i];
        [$xj, $yj] = $poly[$j];
        if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
            $inside = !$inside;
        }
    }
    return $inside;
}

function cad_bin_centroid(array $poly): array {
    $a = 0.0; $cx = 0.0; $cy = 0.0;
    $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        [$x1, $y1] = $poly[$i];
        [$x2, $y2] = $poly[($i + 1) % $n];
        $c = $x1 * $y2 - $x2 * $y1;
        $a += $c;
        $cx += ($x1 + $x2) * $c;
        $cy += ($y1 + $y2) * $c;
    }
    if (abs($a) < 1e-9) {
        return [$poly[0][0], $poly[0][1]];
    }
    return [$cx / (3 * $a), $cy / (3 * $a)];
}

/** Largest distance from any edge line to... minimum width proxy: twice the inradius estimate via offset bisection. */
function cad_bin_min_width(array $poly): float {
    $lo = 0.0;
    $hi = 300.0;
    for ($k = 0; $k < 40; $k++) {
        $mid = ($lo + $hi) / 2;
        if (cad_bin_offset($poly, $mid) === null) {
            $hi = $mid;
        } else {
            $lo = $mid;
        }
    }
    return 2 * $lo;
}

/** Optional edge overhangs, measured outward from the standard bin body. */
function cad_bin_overhang_label(array $o): string {
    $parts = [];
    foreach (['front', 'back', 'left', 'right'] as $side) {
        $parts[] = $side . ' ' . cad_bin_fmt((float)($o[$side] ?? 0.0)) . ' mm';
    }
    return implode(', ', $parts);
}

function cad_bin_overhang_enabled(array $in): bool {
    $v = $in['overhang_enabled'] ?? false;
    if (is_array($v)) {
        $v = end($v);
    }
    return in_array($v, [true, 1, '1', 'true', 'on'], true);
}

/**
 * @return array{ok:bool, errors:list<string>, warnings:list<string>, spec:array}
 */
function cad_bin_resolve(array $in): array {
    $d = cad_bin_defaults();
    $errors = [];
    $warnings = [];
    $s = [];
    $gx = (int)round(cad_bin_num($in['grid_x'] ?? null, $d['grid_x']));
    $gy = (int)round(cad_bin_num($in['grid_y'] ?? null, $d['grid_y']));
    if ($gx < 1 || $gx > 6 || $gy < 1 || $gy > 6) {
        $errors[] = 'Grid width and depth must be 1 to 6 units.';
        $gx = max(1, min(6, $gx));
        $gy = max(1, min(6, $gy));
    }
    $s['grid_x'] = $gx;
    $s['grid_y'] = $gy;
    $mode = cad_bin_str($in, 'height_mode', 'u');
    if (!in_array($mode, ['u', 'mm'], true)) {
        $mode = 'u';
    }
    $hu = cad_bin_num($in['height_u'] ?? null, 5.0);
    $hmm = cad_bin_num($in['height_mm'] ?? null, 35.0);
    $H = $mode === 'mm' ? $hmm : $hu * 7.0;
    if ($H < 14.0 || $H > 210.0) {
        $errors[] = 'Height must be between 14 mm (2U) and 210 mm (30U).';
        $H = max(14.0, min(210.0, $H));
    }
    $s['height_mode'] = $mode;
    $s['height_u'] = $H / 7.0;
    $s['height_mm'] = $H;
    $s['H'] = $H;
    $s['lip'] = cad_bin_bool($in, 'lip', true);
    $wall = cad_bin_num($in['wall'] ?? null, 1.6);
    $floor = cad_bin_num($in['floor'] ?? null, 2.25);
    $div = cad_bin_num($in['divider'] ?? null, $wall);
    if ($wall < 0.8 || $wall > 6.0) {
        $errors[] = 'Wall thickness must be 0.8 to 6 mm.';
        $wall = max(0.8, min(6.0, $wall));
    }
    if ($floor < 0.8 || $floor > 10.0) {
        $errors[] = 'Floor thickness (above the feet) must be 0.8 to 10 mm.';
        $floor = max(0.8, min(10.0, $floor));
    }
    if ($div < 0.8 || $div > 6.0) {
        $errors[] = 'Divider thickness must be 0.8 to 6 mm.';
        $div = max(0.8, min(6.0, $div));
    }
    $s['wall'] = $wall;
    $s['floor'] = $floor;
    $s['divider'] = $div;
    $s['foot'] = 4.75;
    $s['floor_z'] = 4.75 + $floor;
    $s['lip_h'] = $s['lip'] ? 4.4 : 0.0;
    $s['top'] = $H + $s['lip_h'];
    $W = $gx * 42.0 - 0.5;
    $D = $gy * 42.0 - 0.5;
    $s['W'] = $W;
    $s['D'] = $D;
    $ix0 = -$W / 2 + $wall;
    $ix1 = $W / 2 - $wall;
    $iy0 = -$D / 2 + $wall;
    $iy1 = $D / 2 - $wall;
    $s['inner'] = [$ix0, $iy0, $ix1, $iy1];
    $ov = null;
    if (cad_bin_overhang_enabled($in)) {
        $s['overhang_enabled'] = true;
        $ov = [];
        foreach (['front', 'back', 'left', 'right'] as $side) {
            $key = 'overhang_' . $side;
            $v = $in[$key] ?? null;
            if (is_string($v)) {
                $v = trim($v);
            }
            if ($v === null || $v === '') {
                $v = 0.0;
            }
            if ((!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) || !is_finite((float)$v)) {
                $errors[] = ucfirst($side) . ' overhang must be a number from 0 to 30 mm.';
                $v = 0.0;
            }
            $v = (float)$v;
            if ($v < 0.0 || $v > 30.0) {
                $limited = max(0.0, min(30.0, $v));
                $warnings[] = ucfirst($side) . ' overhang was limited to ' . cad_bin_fmt($limited) . ' mm (allowed range 0 to 30 mm).';
                $v = $limited;
            }
            $v = round($v, 2);
            if ($v > 0.0 && $v < 0.1) {
                $warnings[] = ucfirst($side) . ' overhang is smaller than 0.1 mm and was set to 0.';
                $v = 0.0;
            }
            $ov[$side] = $v;
            $s[$key] = $v;
        }
        $ovMax = max($ov);
        if ($ovMax > 0.0) {
            $s['overhang'] = $ov;
            $ix0 -= $ov['left'];
            $ix1 += $ov['right'];
            $iy0 -= $ov['front'];
            $iy1 += $ov['back'];
            $s['inner'] = [$ix0, $iy0, $ix1, $iy1];
            $s['overhang_end'] = 4.75 + $ovMax;
            $s['overhang_initial'] = min(1.0, $floor / $ovMax);
            $f0 = $s['overhang_initial'];
            $s['overhang_floor_inner'] = [
                -$W / 2 + $wall - $ov['left'] * $f0,
                -$D / 2 + $wall - $ov['front'] * $f0,
                $W / 2 - $wall + $ov['right'] * $f0,
                $D / 2 - $wall + $ov['back'] * $f0,
            ];
            $ovRequired = 4.75 + $ovMax + ($s['lip'] ? 2.6 : 0.0);
            if ($ovRequired > $H + 1e-9) {
                $errors[] = 'An overhang of ' . cad_bin_fmt($ovMax) . ' mm needs a bin height of at least ' . cad_bin_fmt($ovRequired) . ' mm (' . cad_bin_fmt(ceil($ovRequired / 7.0 * 2) / 2) . 'U) for its underside to print without supports. Increase the height or reduce the overhang.';
            }
            $ow = $W + $ov['left'] + $ov['right'];
            $od = $D + $ov['front'] + $ov['back'];
            if ($ow > 256.0 || $od > 256.0) {
                $errors[] = 'With this overhang the bin is ' . cad_bin_fmt($ow, 1) . ' × ' . cad_bin_fmt($od, 1) . ' mm, which does not fit the 256 × 256 mm X2D bed.';
            } elseif (min($ow, $od) > 235.5) {
                $warnings[] = 'With this overhang the bin fits the 256 mm main-nozzle area but not the 235.5 mm dual-nozzle width.';
            }
        } else {
            $ov = null;
        }
    }

    $layout = cad_bin_str($in, 'layout', 'grid');
    if (!in_array($layout, ['none', 'grid', 'half_v', 'half_h', 'quarters', 'diag', 'diag_other', 'custom'], true)) {
        $layout = 'grid';
    }
    $s['layout'] = $layout;
    $cols = (int)round(cad_bin_num($in['cols'] ?? null, 2));
    $rows = (int)round(cad_bin_num($in['rows'] ?? null, 2));
    $cols = max(1, min(12, $cols));
    $rows = max(1, min(12, $rows));
    $s['cols'] = $cols;
    $s['rows'] = $rows;
    $s['vdivs'] = cad_bin_str($in, 'vdivs', '');
    $s['hdivs'] = cad_bin_str($in, 'hdivs', '');
    $diag = cad_bin_str($in, 'diag', 'none');
    if (!in_array($diag, ['none', 'rising', 'falling', 'both'], true)) {
        $diag = 'none';
    }
    $s['diag'] = $diag;

    $vs = [];
    $hs = [];
    $diags = [];
    if ($layout === 'grid') {
        for ($i = 1; $i < $cols; $i++) {
            $vs[] = $ix0 + ($ix1 - $ix0) * $i / $cols;
        }
        for ($j = 1; $j < $rows; $j++) {
            $hs[] = $iy0 + ($iy1 - $iy0) * $j / $rows;
        }
    } elseif ($layout === 'half_v') {
        $vs[] = ($ix0 + $ix1) / 2;
    } elseif ($layout === 'half_h') {
        $hs[] = ($iy0 + $iy1) / 2;
    } elseif ($layout === 'quarters') {
        $vs[] = ($ix0 + $ix1) / 2;
        $hs[] = ($iy0 + $iy1) / 2;
    } elseif ($layout === 'diag') {
        $diags[] = 'rising';
    } elseif ($layout === 'diag_other') {
        $diags[] = 'falling';
    } elseif ($layout === 'custom') {
        $vs = cad_bin_parse_positions($s['vdivs'], $ix0, $ix1, 'Vertical dividers', $errors);
        $hs = cad_bin_parse_positions($s['hdivs'], $iy0, $iy1, 'Horizontal dividers', $errors);
        if ($diag === 'rising' || $diag === 'both') {
            $diags[] = 'rising';
        }
        if ($diag === 'falling' || $diag === 'both') {
            $diags[] = 'falling';
        }
    }
    // validate positions
    $check = function (array $ps, float $lo, float $hi, string $label) use (&$errors, $div): array {
        $ok = [];
        foreach ($ps as $p) {
            if ($p - $div / 2 < $lo + 3.0 || $p + $div / 2 > $hi - 3.0) {
                $errors[] = $label . ' at ' . cad_bin_fmt($p - $lo, 1) . ' mm from the inside wall is too close to a wall (leave at least 3 mm).';
                continue;
            }
            if ($ok && $p - end($ok) < $div + 3.0) {
                $errors[] = $label . ': two dividers are closer than ' . cad_bin_fmt($div + 3.0) . ' mm.';
                continue;
            }
            $ok[] = $p;
        }
        return $ok;
    };
    $vs = $check($vs, $ix0, $ix1, 'Vertical divider');
    $hs = $check($hs, $iy0, $iy1, 'Horizontal divider');
    if (count($vs) + count($hs) + count($diags) > 30) {
        $errors[] = 'Use at most 30 dividers.';
    }
    $s['v'] = $vs;
    $s['h'] = $hs;
    $s['diags'] = $diags;

    // Divider bands as polygons (extended into the walls by 0.3 mm).
    $bands = [];
    $ex = 0.3;
    foreach ($vs as $p) {
        $bands[] = ['kind' => 'v', 'poly' => [[$p - $div / 2, $iy0 - $ex], [$p + $div / 2, $iy0 - $ex], [$p + $div / 2, $iy1 + $ex], [$p - $div / 2, $iy1 + $ex]]];
    }
    foreach ($hs as $p) {
        $bands[] = ['kind' => 'h', 'poly' => [[$ix0 - $ex, $p - $div / 2], [$ix1 + $ex, $p - $div / 2], [$ix1 + $ex, $p + $div / 2], [$ix0 - $ex, $p + $div / 2]]];
    }
    foreach ($diags as $kind) {
        // rising: from front-left (ix0,iy0) to back-right (ix1,iy1); falling: back-left to front-right
        if ($kind === 'rising') {
            $ax = $ix0; $ay = $iy0; $bx = $ix1; $by = $iy1;
        } else {
            $ax = $ix0; $ay = $iy1; $bx = $ix1; $by = $iy0;
        }
        $dx = $bx - $ax; $dy = $by - $ay;
        $len = hypot($dx, $dy);
        $ux = $dx / $len; $uy = $dy / $len;
        $nx = -$uy; $ny = $ux;
        $t = $div / 2;
        $L = $len + 20;
        $bands[] = ['kind' => $kind, 'poly' => [
            [$ax - $ux * $L + $nx * $t, $ay - $uy * $L + $ny * $t],
            [$bx + $ux * $L + $nx * $t, $by + $uy * $L + $ny * $t],
            [$bx + $ux * $L - $nx * $t, $by + $uy * $L - $ny * $t],
            [$ax - $ux * $L - $nx * $t, $ay - $uy * $L - $ny * $t],
        ], 'line' => [$ax, $ay, $nx, $ny]];
    }
    foreach ($bands as &$b) {
        $b['poly'] = cad_bin_ccw(cad_bin_clip_rect($b['poly'], $ix0 - $ex, $iy0 - $ex, $ix1 + $ex, $iy1 + $ex));
    }
    unset($b);
    $s['bands'] = $bands;

    // Compartments: split the inner rectangle by each divider band.
    $comps = [[[$ix0, $iy0], [$ix1, $iy0], [$ix1, $iy1], [$ix0, $iy1]]];
    $splitters = [];
    foreach ($vs as $p) {
        $splitters[] = [fn($q) => ($p - $div / 2) - $q[0], fn($q) => $q[0] - ($p + $div / 2)];
    }
    foreach ($hs as $p) {
        $splitters[] = [fn($q) => ($p - $div / 2) - $q[1], fn($q) => $q[1] - ($p + $div / 2)];
    }
    foreach ($bands as $b) {
        if (!isset($b['line'])) {
            continue;
        }
        [$ax, $ay, $nx, $ny] = $b['line'];
        $t = $div / 2;
        $splitters[] = [
            fn($q) => -(($q[0] - $ax) * $nx + ($q[1] - $ay) * $ny) - $t,
            fn($q) => (($q[0] - $ax) * $nx + ($q[1] - $ay) * $ny) - $t,
        ];
    }
    foreach ($splitters as [$fa, $fb]) {
        $next = [];
        foreach ($comps as $c) {
            foreach ([$fa, $fb] as $f) {
                $piece = cad_bin_clip($c, $f);
                if (count($piece) >= 3 && abs(cad_bin_area($piece)) > 1.0) {
                    $next[] = cad_bin_ccw($piece);
                }
            }
        }
        $comps = $next;
    }
    $s['compartments'] = $comps;
    if ($ov !== null) {
        [$fx0, $fy0, $fx1, $fy1] = $s['overhang_floor_inner'];
        $floorComps = [[[$fx0, $fy0], [$fx1, $fy0], [$fx1, $fy1], [$fx0, $fy1]]];
        $floorSplitters = [];
        foreach ($vs as $pos) {
            $fp = $fx0 + ($pos - $ix0) / ($ix1 - $ix0) * ($fx1 - $fx0);
            $floorSplitters[] = [fn($q) => ($fp - $div / 2) - $q[0], fn($q) => $q[0] - ($fp + $div / 2)];
        }
        foreach ($hs as $pos) {
            $fp = $fy0 + ($pos - $iy0) / ($iy1 - $iy0) * ($fy1 - $fy0);
            $floorSplitters[] = [fn($q) => ($fp - $div / 2) - $q[1], fn($q) => $q[1] - ($fp + $div / 2)];
        }
        if ($diags) {
            foreach ($diags as $kind) {
                if ($kind === 'rising') {
                    $ax = $fx0; $ay = $fy0; $bx = $fx1; $by = $fy1;
                } else {
                    $ax = $fx0; $ay = $fy1; $bx = $fx1; $by = $fy0;
                }
                $len = hypot($bx - $ax, $by - $ay);
                $nx = -($by - $ay) / $len;
                $ny = ($bx - $ax) / $len;
                $t = $div / 2;
                $floorSplitters[] = [
                    fn($q) => -(($q[0] - $ax) * $nx + ($q[1] - $ay) * $ny) - $t,
                    fn($q) => (($q[0] - $ax) * $nx + ($q[1] - $ay) * $ny) - $t,
                ];
            }
        }
        foreach ($floorSplitters as [$fa, $fb]) {
            $next = [];
            foreach ($floorComps as $c) {
                foreach ([$fa, $fb] as $f) {
                    $piece = cad_bin_clip($c, $f);
                    if (count($piece) >= 3 && abs(cad_bin_area($piece)) > 1.0) {
                        $next[] = cad_bin_ccw($piece);
                    }
                }
            }
            $floorComps = $next;
        }
        $s['overhang_floor_compartments'] = $floorComps;
    }
    $s['count'] = count($comps);

    $dh = cad_bin_num($in['divider_height'] ?? null, 0.0);
    $innerH = $H - $s['floor_z'];
    if ($dh < 0) {
        $dh = 0;
    }
    if ($dh > 0 && $dh < 2.0) {
        $errors[] = 'Divider height must be 0 (full height) or at least 2 mm.';
    }
    if ($dh > $innerH) {
        $warnings[] = 'Divider height was limited to the inside height, ' . cad_bin_fmt($innerH) . ' mm.';
        $dh = 0.0;
    }
    $s['divider_height'] = $dh;
    $divTop = $dh > 0 ? $s['floor_z'] + $dh : $H;
    $s['div_top'] = $divTop;
    $s['inner_h'] = $innerH;

    $fillet = cad_bin_num($in['fillet'] ?? null, 3.5);
    if ($fillet < 0) {
        $fillet = 0;
    }
    $minW = 1e9;
    foreach ($comps as $c) {
        $minW = min($minW, cad_bin_min_width($c));
    }
    $s['min_width'] = $minW;
    if ($ov !== null && isset($s['overhang_floor_compartments'])) {
        foreach ($s['overhang_floor_compartments'] as $c) {
            $minW = min($minW, cad_bin_min_width($c));
        }
    }
    $maxF = min($minW / 2 - 0.4, $innerH - 1.0, ($divTop - $s['floor_z']) - 0.6, $floor + 4.75 - 1.0 + 10);
    $maxF = max(0.0, $maxF);
    if ($fillet > $maxF) {
        $warnings[] = 'Inside bottom fillet reduced from ' . cad_bin_fmt($fillet) . ' to ' . cad_bin_fmt($maxF) . ' mm to fit the smallest compartment and the wall height.';
        $fillet = $maxF;
    }
    if ($fillet > 0 && $fillet < 0.5) {
        $fillet = 0.0;
    }
    $s['fillet'] = $fillet;
    $s['fillet_max'] = $maxF;
    $corner = cad_bin_num($in['corner_r'] ?? null, 0.0);
    if ($corner < 0) {
        $corner = 0;
    }
    $maxC = max(0.0, min($minW / 2 - 0.4, 15.0));
    if ($corner > $maxC) {
        $warnings[] = 'Vertical corner radius reduced to ' . cad_bin_fmt($maxC) . ' mm to fit the smallest compartment.';
        $corner = $maxC;
    }
    if ($corner > 0 && $corner < 0.4) {
        $corner = 0.0;
    }
    if ($corner > 0 && $diags) {
        $warnings[] = 'Vertical inside corner rounding is skipped when diagonal dividers are used, because the rounds are not reliable at the sharp corners where a diagonal meets a wall or another divider.';
        $corner = 0.0;
    }
    $s['corner_r'] = $corner;
    $s['corner_max'] = $maxC;

    $s['label_tab'] = cad_bin_bool($in, 'label_tab', false);
    $s['scoop'] = cad_bin_bool($in, 'scoop', false);
    $mag = cad_bin_str($in, 'magnets', 'none');
    if (!in_array($mag, ['none', 'four', 'corners'], true)) {
        $mag = 'none';
    }
    $s['magnets'] = $mag;
    $s['magnet_count'] = $mag === 'four' ? 4 * $gx * $gy : ($mag === 'corners' ? 4 : 0);

    // compartment sizes
    $sizes = [];
    $vol = 0.0;
    foreach ($comps as $c) {
        $xs = array_column($c, 0);
        $ys = array_column($c, 1);
        $cw = max($xs) - min($xs);
        $cd = max($ys) - min($ys);
        $area = abs(cad_bin_area($c));
        $cVolMl = ($area * $innerH) / 1000.0;
        $rectArea = $cw * $cd;
        $verts = count($c);
        if ($verts === 4 && $rectArea > 0.0 && abs($area - $rectArea) <= max(0.5, $rectArea * 0.01)) {
            $shape = 'rect';
        } elseif ($verts === 3) {
            $shape = 'triangle';
        } else {
            $shape = 'polygon';
        }
        $sizes[] = [
            'w' => $cw,
            'd' => $cd,
            'area' => $area,
            'volume_ml' => $cVolMl,
            'shape' => $shape,
            'vertices' => $verts,
        ];
        $vol += $area * $innerH;
    }
    if ($ov !== null) {
        $limit = $H - ($s['lip'] ? 2.6 : 0.0);
        $ovEnd = (float)$s['overhang_end'];
        $f = (float)$s['fillet'];
        if ($f > 0 && (float)$s['overhang_initial'] < 1.0) {
            $available = $limit - $s['floor_z'] - 0.2;
            if ($f > $available) {
                $reduced = $available >= 0.5 ? floor(max(0.0, $available) * 10) / 10 : 0.0;
                $warnings[] = 'Inside bottom fillet reduced to ' . cad_bin_fmt($reduced) . ' mm to make room for the overhang. Increase the height to keep the larger fillet.';
                $f = $reduced;
                $s['fillet'] = $f;
            }
        }
        $straight = $s['floor_z'] + ($f > 0 ? $f + 0.2 : 0.0);
        $s['overhang_straight'] = (float)$s['overhang_initial'] >= 1.0 ? $s['floor_z'] : $straight;
        $remaining = max($ov) * (1.0 - (float)$s['overhang_initial']);
        $s['overhang_inner_end'] = max($straight, $ovEnd, min($limit, $straight + $remaining));
    }

    $s['sizes'] = $sizes;
    $s['volume_ml'] = $vol / 1000.0;

    cad_bin_lift_resolve($in, $s, $errors, $warnings);
    return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $warnings, 'spec' => $s];
}


/** Lift options: center handle and finger notches. Both off by default. */
function cad_bin_lift_enabled(array $in, string $key): bool {
    $v = $in[$key] ?? false;
    if (is_array($v)) {
        $v = end($v);
    }
    return in_array($v, [true, 1, '1', 'true', 'on'], true);
}

function cad_bin_lift_num(array $in, string $key, float $default, float $lo, float $hi, string $label, array &$errors): float {
    $v = $in[$key] ?? null;
    if (is_string($v)) {
        $v = trim($v);
    }
    if ($v === null || $v === '') {
        return $default;
    }
    if (is_array($v) || !is_numeric($v) || !is_finite((float)$v)) {
        $errors[] = $label . ' must be a number.';
        return $default;
    }
    $v = (float)$v;
    if ($v < $lo || $v > $hi) {
        $errors[] = $label . ' must be from ' . cad_bin_fmt($lo) . ' to ' . cad_bin_fmt($hi) . ' mm.';
        $v = max($lo, min($hi, $v));
    }
    return round($v, 2);
}

function cad_bin_lift_axis(array $in, string $key): string {
    $axis = cad_bin_str($in, $key, 'auto');
    return in_array($axis, ['auto', 'x', 'y'], true) ? $axis : 'auto';
}

/** Resolve the Lift options into $s['lift']. Nothing is added when both are off. */
function cad_bin_lift_resolve(array $in, array &$s, array &$errors, array &$warnings): void {
    $handle = cad_bin_lift_enabled($in, 'lift_handle');
    $notch = cad_bin_lift_enabled($in, 'lift_notch');
    if (!$handle && !$notch) {
        return;
    }
    [$ix0, $iy0, $ix1, $iy1] = $s['inner'];
    $H = (float)$s['H'];
    $floorZ = (float)$s['floor_z'];
    $div = (float)$s['divider'];
    $lift = [];

    if ($handle) {
        $axisIn = cad_bin_lift_axis($in, 'lift_handle_axis');
        $t = cad_bin_lift_num($in, 'lift_handle_thickness', 6.0, 3.0, 16.0, 'Handle thickness', $errors);
        $below = cad_bin_lift_num($in, 'lift_handle_below_rim', 0.0, 0.0, 10.0, 'Handle top below the rim', $errors);
        $gap = cad_bin_lift_num($in, 'lift_handle_gap', 25.0, 10.0, 60.0, 'Handle finger gap', $errors);
        $cx = ($ix0 + $ix1) / 2;
        $cy = ($iy0 + $iy1) / 2;
        // A divider along the middle line is merged with the handle.
        $near = function (array $ps, float $c) use ($t, $div): ?float {
            $best = null;
            foreach ($ps as $p) {
                if (abs($p - $c) <= $t / 2 + $div / 2 + 0.5 && ($best === null || abs($p - $c) < abs($best - $c))) {
                    $best = (float)$p;
                }
            }
            return $best;
        };
        $mv = $near($s['v'], $cx); // vertical divider, runs along Y
        $mh = $near($s['h'], $cy); // horizontal divider, runs along X
        $axis = $axisIn;
        if ($axis === 'auto') {
            if ($mv !== null && $mh === null) {
                $axis = 'y';
            } elseif ($mh !== null && $mv === null) {
                $axis = 'x';
            } else {
                // Along the longer inside side; X when square, which keeps the handle off the front scoop and back label tabs.
                $axis = ($ix1 - $ix0) >= ($iy1 - $iy0) - 1e-6 ? 'x' : 'y';
            }
        }
        $m = $axis === 'x' ? $mh : $mv;
        $pos = $m !== null ? $m : ($axis === 'x' ? $cy : $cx);
        $merged = $m !== null;
        $width = $merged ? max($t, $div) : $t;
        $top = $H - $below;
        $under = $top - $t;
        $divTop = (float)$s['div_top'];
        // Supports: the two outer walls, plus crossing dividers that reach the underside of the bar.
        $lo = $axis === 'x' ? $ix0 : $iy0;
        $hi = $axis === 'x' ? $ix1 : $iy1;
        $cross = [];
        if ($divTop >= $under - 0.01) {
            foreach (($axis === 'x' ? $s['v'] : $s['h']) as $p) {
                $cross[] = [(float)$p - $div / 2, (float)$p + $div / 2];
            }
        }
        usort($cross, fn($a, $b) => $a[0] <=> $b[0]);
        $spans = [];
        $cursor = $lo;
        foreach ($cross as [$a, $b]) {
            if ($a - $cursor >= 6.0) {
                $spans[] = [$cursor, $a];
            }
            $cursor = max($cursor, $b);
        }
        if ($hi - $cursor >= 6.0) {
            $spans[] = [$cursor, $hi];
        }
        if (!$spans) {
            $spans[] = [$lo, $hi];
        }
        // Circular arch with a 45° tangent at each support: rise = 0.2071 × span.
        $riseMax = max(0.0, $under - ($floorZ + 1.5));
        $arch = [];
        $shallow = false;
        foreach ($spans as [$a, $b]) {
            $rise = 0.2071 * ($b - $a);
            if ($rise > $riseMax) {
                $rise = $riseMax;
                $shallow = true;
            }
            $window = null;
            if ($merged && $divTop > $under - $gap + 0.5) {
                $ww = min(80.0, ($b - $a) - 8.0);
                if ($ww >= 8.0) {
                    $window = [($a + $b) / 2 - $ww / 2, ($a + $b) / 2 + $ww / 2];
                }
            }
            $arch[] = ['a' => $a, 'b' => $b, 'rise' => $rise, 'window' => $window];
        }
        if ($under - $floorZ < 15.0) {
            $warnings[] = 'The bin is too short for a ' . cad_bin_fmt($gap) . ' mm finger gap under the handle: only ' . cad_bin_fmt(max(0.0, $under - $floorZ)) . ' mm is available between the handle underside and the floor. Increase the height or reduce the finger gap or handle thickness.';
        }
        if ($shallow) {
            $warnings[] = 'The arched underside of the handle was flattened because the bin is short; the handle may need support or bridging when printed.';
        }
        if ($s['diags']) {
            $warnings[] = 'The center handle crosses the diagonal dividers, so the finger space under the handle is interrupted where they meet it.';
        }
        if ($merged) {
            $warnings[] = 'The center handle is merged with the divider along the same line; a finger opening is cut through that divider under the handle.';
        }
        $lift['handle'] = [
            'axis' => $axis, 'pos' => $pos, 'thickness' => $t, 'width' => $width, 'below' => $below, 'gap' => $gap,
            'top' => $top, 'under' => $under, 'merged' => $merged, 'spans' => $arch,
            'gap_bottom' => max($under - $gap, $floorZ + 1.0),
        ];
        $s['lift_handle_axis'] = $axisIn;
        $s['lift_handle_thickness'] = $t;
        $s['lift_handle_below_rim'] = $below;
        $s['lift_handle_gap'] = $gap;
    }

    if ($notch) {
        $axisIn = cad_bin_lift_axis($in, 'lift_notch_axis');
        $axis = $axisIn;
        if ($axis === 'auto') {
            // Short sides: left/right walls when the bin is deeper than wide, otherwise front/back.
            $axis = ($iy1 - $iy0) > ($ix1 - $ix0) + 1e-6 ? 'x' : 'y';
        }
        $w = cad_bin_lift_num($in, 'lift_notch_width', 20.0, 8.0, 80.0, 'Notch width', $errors);
        $depth = cad_bin_lift_num($in, 'lift_notch_depth', 15.0, 4.0, 60.0, 'Notch depth', $errors);
        $c = $axis === 'x' ? ($iy0 + $iy1) / 2 : ($ix0 + $ix1) / 2;
        $coord = $axis === 'x' ? 1 : 0;
        $limit = $w / 2;
        $blocked = false;
        // Compartment walls that meet the notched outer walls: keep the notch inside the compartment at the centre.
        $walls = $axis === 'x' ? [[$ix0, $c], [$ix1, $c]] : [[$c, $iy0], [$c, $iy1]];
        foreach ($walls as [$px, $py]) {
            $found = false;
            foreach ($s['compartments'] as $comp) {
                if (!cad_bin_point_in($comp, $px + ($px === $ix0 ? 0.05 : ($px === $ix1 ? -0.05 : 0.0)), $py + ($py === $iy0 ? 0.05 : ($py === $iy1 ? -0.05 : 0.0)))) {
                    continue;
                }
                $found = true;
                $vals = [];
                foreach ($comp as $pt) {
                    $onWall = $axis === 'x' ? (abs($pt[0] - $ix0) < 0.01 || abs($pt[0] - $ix1) < 0.01) : (abs($pt[1] - $iy0) < 0.01 || abs($pt[1] - $iy1) < 0.01);
                    if ($onWall) {
                        $vals[] = $pt[$coord];
                    }
                }
                if (count($vals) >= 2) {
                    $limit = min($limit, $c - min($vals) - 1.0, max($vals) - $c - 1.0);
                }
                break;
            }
            if (!$found) {
                $blocked = true;
            }
        }
        if ($blocked || $limit < 4.0) {
            $errors[] = 'A divider meets the wall at the centre of the finger notches, so a notch there would open into the next compartment. Move the divider or choose the other notch sides.';
        } elseif ($limit < $w / 2 - 1e-6) {
            $warnings[] = 'Finger notch width reduced from ' . cad_bin_fmt($w) . ' to ' . cad_bin_fmt(2 * $limit) . ' mm so each notch stays inside one compartment.';
            $w = round(2 * $limit, 2);
        }
        $bottom = $H - $depth;
        $minBottom = $floorZ + 1.5;
        if ($bottom < $minBottom) {
            $warnings[] = 'Finger notch depth reduced from ' . cad_bin_fmt($depth) . ' to ' . cad_bin_fmt(max(0.0, $H - $minBottom)) . ' mm so the notches stay above the floor.';
            $bottom = $minBottom;
            $depth = $H - $bottom;
        }
        if ($depth < 3.0) {
            $errors[] = 'The bin is too short for finger notches above the floor.';
        }
        $lift['notch'] = ['axis' => $axis, 'width' => $w, 'depth' => $depth, 'bottom' => $bottom, 'center' => $c];
        $s['lift_notch_axis'] = $axisIn;
        $s['lift_notch_width'] = $w;
        $s['lift_notch_depth'] = $depth;
    }
    $s['lift'] = $lift;
    $s['lift_handle'] = $handle;
    $s['lift_notch'] = $notch;
}

function cad_bin_script(array $s): array {
    $cmds = [];
    $add = function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_bin_mm';
    $W = $s['W'];
    $D = $s['D'];
    $H = $s['H'];
    $wall = $s['wall'];
    $floorZ = $s['floor_z'];
    $body = 'Bin';
    $gx = $s['grid_x'];
    $gy = $s['grid_y'];
    $rr = fn(float $inset): float => max(0.4, 3.75 - $inset);
    $rect = function (string $name, float $z, float $inset) use ($add, $mm, $W, $D, $rr): void {
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
        $add('sketch.rectangle.rounded', [
            'p0' => [$mm(-$W / 2 + $inset), $mm(-$D / 2 + $inset)],
            'p1' => [$mm($W / 2 - $inset), $mm($D / 2 - $inset)],
            'radius' => $mm($rr($inset)),
        ]);
        $add('sketch.finish', new stdClass());
    };
    $ov = $s['overhang'] ?? null;
    $orect = function (string $name, float $z, float $inset, float $fraction = 1.0) use ($add, $mm, $W, $D, $rr, $ov): void {
        $o = $ov ?? ['front' => 0.0, 'back' => 0.0, 'left' => 0.0, 'right' => 0.0];
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
        $add('sketch.rectangle.rounded', [
            'p0' => [$mm(-$W / 2 + $inset - $o['left'] * $fraction), $mm(-$D / 2 + $inset - $o['front'] * $fraction)],
            'p1' => [$mm($W / 2 - $inset + $o['right'] * $fraction), $mm($D / 2 - $inset + $o['back'] * $fraction)],
            'radius' => $mm($rr($inset)),
        ]);
        $add('sketch.finish', new stdClass());
    };
    $poly = function (string $name, float $z, array $pts) use ($add, $mm): void {
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
        $add('sketch.line', ['points' => array_map(fn($p) => [$mm($p[0]), $mm($p[1])], $pts), 'closed' => true]);
        $add('sketch.finish', new stdClass());
    };

    foreach ([
        'grid_x' => (string)$gx, 'grid_y' => (string)$gy,
        'bin_height' => $mm($H), 'wall_thickness' => $mm($wall), 'floor_thickness' => $mm($s['floor']),
        'divider_thickness' => $mm($s['divider']),
    ] as $k => $v) {
        $add('parameters.add', ['name' => $k, 'expression' => $v, 'unit' => str_contains($v, 'mm') ? 'mm' : '']);
    }

    // Body from the top of the feet to the rim.
    if ($ov !== null) {
        foreach (['front', 'back', 'left', 'right'] as $side) {
            $add('parameters.add', ['name' => 'overhang_' . $side, 'expression' => $mm((float)$ov[$side]), 'unit' => 'mm']);
        }
        $ovEnd = (float)$s['overhang_end'];
        $rect('Body', 4.75, 0.0);
        $orect('BodyOverhangTop', $ovEnd, 0.0);
        $add('solid.loft', ['sections' => [['sketch' => 'Body'], ['sketch' => 'BodyOverhangTop']], 'name' => 'Body', 'body_name' => $body]);
        if ($H - $ovEnd > 1e-6) {
            $orect('BodyOverhangUpper', $ovEnd, 0.0);
            $add('solid.extrude', ['distance' => $mm($H - $ovEnd), 'operation' => 'join', 'targets' => [$body], 'name' => 'BodyOverhangUpper']);
        }
    } else {
        $rect('Body', 4.75, 0.0);
        $add('solid.extrude', ['distance' => $mm($H - 4.75), 'name' => 'Body', 'body_name' => $body]);
    }

    // Standard Gridfinity feet.
    $cx0 = -$gx * 42 / 2 + 21;
    $cy0 = -$gy * 42 / 2 + 21;
    $frect = function (string $name, float $z, float $size, float $r) use ($add, $mm, $cx0, $cy0): void {
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
        $add('sketch.rectangle.rounded', ['p0' => [$mm($cx0 - $size / 2), $mm($cy0 - $size / 2)], 'p1' => [$mm($cx0 + $size / 2), $mm($cy0 + $size / 2)], 'radius' => $mm($r)]);
        $add('sketch.finish', new stdClass());
    };
    $frect('ft_top0', 2.6, 37.2, 1.6);
    $frect('ft_top1', 4.75, 41.5, 3.75);
    $add('solid.loft', ['sections' => [['sketch' => 'ft_top0'], ['sketch' => 'ft_top1']], 'operation' => 'join', 'targets' => [$body], 'name' => 'GridFootTop']);
    $frect('ft_mid', 0.8, 37.2, 1.6);
    $add('solid.extrude', ['distance' => '1.8 mm', 'operation' => 'join', 'targets' => [$body], 'name' => 'GridFootMid']);
    $frect('ft_bot0', 0.0, 35.6, 0.8);
    $frect('ft_bot1', 0.8, 37.2, 1.6);
    $add('solid.loft', ['sections' => [['sketch' => 'ft_bot0'], ['sketch' => 'ft_bot1']], 'operation' => 'join', 'targets' => [$body], 'name' => 'GridFootBot']);
    if ($gx * $gy > 1) {
        $add('solid.pattern.rectangular', ['features' => ['GridFootTop', 'GridFootMid', 'GridFootBot'], 'dir1' => [1, 0, 0], 'count1' => $gx, 'spacing1' => '42 mm', 'dir2' => [0, 1, 0], 'count2' => $gy, 'spacing2' => '42 mm', 'name' => 'GridFootPattern']);
    }

    if ($s['magnets'] !== 'none') {
        $holes = [];
        for ($ix = 0; $ix < $gx; $ix++) {
            for ($iy = 0; $iy < $gy; $iy++) {
                $fx = -$gx * 42 / 2 + 21 + $ix * 42;
                $fy = -$gy * 42 / 2 + 21 + $iy * 42;
                foreach ([[-1, -1], [-1, 1], [1, -1], [1, 1]] as [$sx, $sy]) {
                    if ($s['magnets'] === 'corners') {
                        $outerX = ($sx < 0 && $ix === 0) || ($sx > 0 && $ix === $gx - 1);
                        $outerY = ($sy < 0 && $iy === 0) || ($sy > 0 && $iy === $gy - 1);
                        if (!$outerX || !$outerY) {
                            continue;
                        }
                    }
                    $holes[] = [$fx + $sx * 13.0, $fy + $sy * 13.0];
                }
            }
        }
        $k = 0;
        foreach ($holes as [$mx, $my]) {
            $add('solid.cylinder', ['diameter' => '6 mm', 'height' => '2 mm', 'base' => [$mm($mx), $mm($my), '0 mm'], 'operation' => 'cut', 'targets' => [$body], 'name' => 'FootMagnet' . (++$k)]);
        }
    }

    // Interior cavity, open through the top.
    if ($ov !== null) {
        $ovEnd = (float)$s['overhang_end'];
        $innerStart = (float)$s['overhang_straight'];
        if ((float)$s['overhang_initial'] < 1.0) {
            // Open the upper cavity first, then cut downward.
            if ((float)$s['overhang_inner_end'] > $innerStart + 1e-6) {
                $innerEnd = (float)$s['overhang_inner_end'];
                $orect('CavityOverhangUpper', $innerEnd, $wall);
                $add('solid.extrude', ['distance' => $mm($s['top'] - $innerEnd + 1.0), 'operation' => 'cut', 'targets' => [$body], 'name' => 'CavityOverhangUpper']);
                $orect('CavityOverhangBottom', $innerStart, $wall, (float)$s['overhang_initial']);
                $orect('CavityOverhangTop', $innerEnd, $wall);
                $add('solid.loft', ['sections' => [['sketch' => 'CavityOverhangBottom'], ['sketch' => 'CavityOverhangTop']], 'operation' => 'cut', 'targets' => [$body], 'name' => 'CavityOverhang']);
            } else {
                $orect('CavityOverhangUpper', $innerStart, $wall);
                $add('solid.extrude', ['distance' => $mm($s['top'] - $innerStart + 1.0), 'operation' => 'cut', 'targets' => [$body], 'name' => 'CavityOverhangUpper']);
            }
            // Straight walls at the bottom let the inside bottom fillet be applied normally.
            if ($innerStart - $floorZ > 1e-6) {
                $orect('Cavity', $floorZ, $wall, (float)$s['overhang_initial']);
                $add('solid.extrude', ['distance' => $mm($innerStart - $floorZ), 'operation' => 'cut', 'targets' => [$body], 'name' => 'Cavity']);
            }
        } else {
            $orect('Cavity', $floorZ, $wall);
            $add('solid.extrude', ['distance' => $mm($s['top'] - $floorZ + 1.0), 'operation' => 'cut', 'targets' => [$body], 'name' => 'Cavity']);
        }
    } else {
        $rect('Cavity', $floorZ, $wall);
        $add('solid.extrude', ['distance' => $mm($s['top'] - $floorZ + 1.0), 'operation' => 'cut', 'targets' => [$body], 'name' => 'Cavity']);
    }

    if ($s['lip']) {
        // Standard Gridfinity stacking lip, 4.4 mm above the rim.
        if ($ov !== null) {
            $orect('LipBlock', $H, 0.0);
        } else {
            $rect('LipBlock', $H, 0.0);
        }
        $add('solid.extrude', ['distance' => '4.4 mm', 'operation' => 'join', 'targets' => [$body], 'name' => 'StackingLip']);
        $secs = [[$H, 2.6], [$H + 0.7, 1.9], [$H + 2.5, 1.9], [$H + 4.4, 0.0]];
        if ($wall > 2.6 + 1e-6) {
            array_unshift($secs, [$H - 2.6, $wall]);
        }
        foreach ($secs as $i => [$z, $ins]) {
            if ($ov !== null) {
                $orect('Lip' . $i, $z, $ins);
            } else {
                $rect('Lip' . $i, $z, $ins);
            }
        }
        for ($i = 0; $i < count($secs) - 1; $i++) {
            $add('solid.loft', ['sections' => [['sketch' => 'Lip' . $i], ['sketch' => 'Lip' . ($i + 1)]], 'operation' => 'cut', 'targets' => [$body], 'name' => 'LipProfile' . $i]);
        }
    }

    // Dividers: all bands in one sketch, one join.
    $bands = $s['bands'];
    if ($ov !== null && $s['bands']) {
        // Overhang bins: dividers follow the expanding interior in proportion,
        // keeping the same placement at the floor and at the rim.
        $bands = [];
        $t = (float)$s['divider'] / 2;
        $items = [];
        foreach ($s['v'] as $pos) {
            $items[] = ['v', ($pos - $s['inner'][0]) / ($s['inner'][2] - $s['inner'][0])];
        }
        foreach ($s['h'] as $pos) {
            $items[] = ['h', ($pos - $s['inner'][1]) / ($s['inner'][3] - $s['inner'][1])];
        }
        foreach ($s['diags'] as $kind) {
            $items[] = [$kind, 0.0];
        }
        $shape = function (array $b, array $item) use ($t): array {
            [$x0, $y0, $x1, $y1] = $b;
            [$kind, $frac] = $item;
            $e = 0.3;
            if ($kind === 'v') {
                $x = $x0 + ($x1 - $x0) * $frac;
                return [[$x - $t, $y0 - $e], [$x + $t, $y0 - $e], [$x + $t, $y1 + $e], [$x - $t, $y1 + $e]];
            }
            if ($kind === 'h') {
                $y = $y0 + ($y1 - $y0) * $frac;
                return [[$x0 - $e, $y - $t], [$x1 + $e, $y - $t], [$x1 + $e, $y + $t], [$x0 - $e, $y + $t]];
            }
            if ($kind === 'rising') {
                $ax = $x0; $ay = $y0; $bx = $x1; $by = $y1;
            } else {
                $ax = $x0; $ay = $y1; $bx = $x1; $by = $y0;
            }
            $len = hypot($bx - $ax, $by - $ay);
            $ux = ($bx - $ax) / $len; $uy = ($by - $ay) / $len;
            $nx = -$uy; $ny = $ux;
            $e = 0.3 / max(0.1, min(abs($ux), abs($uy)));
            return cad_bin_ccw([
                [$ax - $ux * $e + $nx * $t, $ay - $uy * $e + $ny * $t],
                [$bx + $ux * $e + $nx * $t, $by + $uy * $e + $ny * $t],
                [$bx + $ux * $e - $nx * $t, $by + $uy * $e - $ny * $t],
                [$ax - $ux * $e - $nx * $t, $ay - $uy * $e - $ny * $t],
            ]);
        };
        $zA = (float)$s['overhang_straight'];
        $zB = (float)$s['overhang_inner_end'];
        $lower = $s['overhang_floor_inner'];
        $upper = $s['inner'];
        $topD = (float)$s['div_top'];
        $at = function (float $z) use ($zA, $zB, $lower, $upper): array {
            if ($z <= $zA + 1e-9) {
                return $lower;
            }
            if ($z >= $zB - 1e-9) {
                return $upper;
            }
            $t = ($z - $zA) / ($zB - $zA);
            return array_map(fn($a, $b) => $a + ($b - $a) * $t, $lower, $upper);
        };
        $levels = array_map(fn($z) => min((float)$z, $topD), [$floorZ - 0.2, $zA, $zB, $topD]);
        sort($levels);
        $clean = [];
        foreach ($levels as $z) {
            if (!$clean || $z - end($clean) > 1e-6) {
                $clean[] = $z;
            }
        }
        for ($j = 0; $j < count($clean) - 1; $j++) {
            $za = $clean[$j]; $zb = $clean[$j + 1];
            $ba = $at($za); $bb = $at($zb);
            $nm = 'OverhangDividers' . $j;
            if ($ba == $bb) {
                $add('sketch.create', ['plane' => 'XY', 'name' => $nm, 'offset' => $mm($za)]);
                foreach ($items as $item) {
                    $add('sketch.line', ['points' => array_map(fn($pt) => [$mm($pt[0]), $mm($pt[1])], $shape($ba, $item)), 'closed' => true]);
                }
                $add('sketch.finish', new stdClass());
                $add('solid.extrude', ['distance' => $mm($zb - $za), 'operation' => 'join', 'targets' => [$body], 'name' => $nm]);
            } else {
                foreach ($items as $di => $item) {
                    $n = $nm . '_' . $di;
                    $poly($n . '_a', $za, $shape($ba, $item));
                    $poly($n . '_b', $zb, $shape($bb, $item));
                    $add('solid.loft', ['sections' => [['sketch' => $n . '_a'], ['sketch' => $n . '_b']], 'operation' => 'join', 'targets' => [$body], 'name' => $n]);
                }
            }
        }
    }
    if ($bands) {
        $add('sketch.create', ['plane' => 'XY', 'name' => 'Dividers', 'offset' => $mm($floorZ - 0.2)]);
        foreach ($bands as $b) {
            $add('sketch.line', ['points' => array_map(fn($p) => [$mm($p[0]), $mm($p[1])], $b['poly']), 'closed' => true]);
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($s['div_top'] - $floorZ + 0.2), 'operation' => 'join', 'targets' => [$body], 'name' => 'Dividers']);
        if ($s['divider_height'] > 0 && $s['div_top'] < $H - 0.01) {
            // lower dividers: nothing else
        }
    }

    // Inside bottom fillet on every floor edge of every compartment.
    // Orthogonal layouts: one solid.fillet on the floor edges (tangent chain).
    // Diagonal layouts: the kernel cannot roll that fillet into the sharp corners
    // where a diagonal meets a wall, so each compartment is cut with a loft that
    // follows a quarter-round profile from the floor up.
    if ($s['fillet'] > 0 && !$s['diags']) {
        $picks = [];
        foreach (($s['overhang_floor_compartments'] ?? $s['compartments']) as $c) {
            $n = count($c);
            for ($i = 0; $i < $n; $i++) {
                $a = $c[$i];
                $b = $c[($i + 1) % $n];
                if (hypot($b[0] - $a[0], $b[1] - $a[1]) < 1.0) {
                    continue;
                }
                $picks[] = [round(($a[0] + $b[0]) / 2, 4), round(($a[1] + $b[1]) / 2, 4), round($floorZ, 4)];
            }
        }
        if ($picks) {
            $add('solid.fillet', ['edges' => $picks, 'radius' => $mm($s['fillet']), 'tangent_chain' => true, 'name' => 'BottomFillet']);
        }
    } elseif ($s['fillet'] > 0) {
        $r = $s['fillet'];
        $steps = 6;
        foreach (($s['overhang_floor_compartments'] ?? $s['compartments']) as $ci => $c) {
            $names = [];
            for ($k = 0; $k <= $steps; $k++) {
                $th = $k / $steps * M_PI / 2;
                $ins = $r - $r * sin($th);
                $z = $floorZ + $r - $r * cos($th);
                $pts = $ins < 1e-6 ? $c : cad_bin_offset($c, $ins);
                if ($pts === null) {
                    $pts = $c;
                }
                $nm = 'BF' . $ci . '_' . $k;
                $poly($nm, $z, $pts);
                $names[] = ['sketch' => $nm];
            }
            // The compartment is already open, so first fill its bottom back in,
            // then cut the rounded profile out of that fill. What remains is the
            // quarter-round bead along the floor edges.
            $poly('BFill' . $ci, $floorZ, $c);
            $add('solid.extrude', ['distance' => $mm($r), 'operation' => 'join', 'targets' => [$body], 'name' => 'BottomFill' . $ci]);
            $add('solid.loft', ['sections' => $names, 'operation' => 'cut', 'targets' => [$body], 'name' => 'BottomFillet' . $ci]);
        }
    }

    // Vertical inside corner rounds: add a concave quarter-round fill at each
    // inside vertical corner. Kernel fillets fail where a divider meets a wall
    // (limited to about 1 mm), so the rounds are built as joined profiles.
    if ($s['corner_r'] > 0 && !$s['diags']) {
        $fills = [];
        $seen = [];
        $rad = $s['corner_r'];
        foreach ($s['compartments'] as $c) {
            $n = count($c);
            for ($i = 0; $i < $n; $i++) {
                $P = $c[($i - 1 + $n) % $n];
                $C = $c[$i];
                $N = $c[($i + 1) % $n];
                $key = round($C[0], 2) . ',' . round($C[1], 2);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $ux = $P[0] - $C[0]; $uy = $P[1] - $C[1];
                $vx = $N[0] - $C[0]; $vy = $N[1] - $C[1];
                $lu = hypot($ux, $uy); $lv = hypot($vx, $vy);
                if ($lu < 1e-6 || $lv < 1e-6) {
                    continue;
                }
                $ux /= $lu; $uy /= $lu; $vx /= $lv; $vy /= $lv;
                $th = acos(max(-1.0, min(1.0, $ux * $vx + $uy * $vy)));
                if ($th > M_PI - 0.05 || $th < 0.05) {
                    continue;
                }
                $t = $rad / tan($th / 2);
                if ($t > $lu - 0.2 || $t > $lv - 0.2) {
                    continue;
                }
                $A = [$C[0] + $ux * $t, $C[1] + $uy * $t];
                $B = [$C[0] + $vx * $t, $C[1] + $vy * $t];
                $bx = $ux + $vx; $by = $uy + $vy;
                $lb = hypot($bx, $by);
                if ($lb < 1e-9) {
                    continue;
                }
                $bx /= $lb; $by /= $lb;
                $O = [$C[0] + $bx * $rad / sin($th / 2), $C[1] + $by * $rad / sin($th / 2)];
                $a1 = atan2($A[1] - $O[1], $A[0] - $O[0]);
                $a2 = atan2($B[1] - $O[1], $B[0] - $O[0]);
                $da = $a2 - $a1;
                while ($da <= -M_PI) { $da += 2 * M_PI; }
                while ($da > M_PI) { $da -= 2 * M_PI; }
                $pts = [$A];
                for ($k = 1; $k < 8; $k++) {
                    $ang = $a1 + $da * $k / 8;
                    $pts[] = [$O[0] + $rad * cos($ang), $O[1] + $rad * sin($ang)];
                }
                $pts[] = $B;
                $pts[] = $C;
                $fills[] = $pts;
            }
        }
        if ($fills) {
            $add('sketch.create', ['plane' => 'XY', 'name' => 'CornerFills', 'offset' => $mm($floorZ)]);
            foreach ($fills as $pts) {
                $add('sketch.line', ['points' => array_map(fn($p) => [$mm($p[0]), $mm($p[1])], $pts), 'closed' => true]);
            }
            $add('sketch.finish', new stdClass());
            $add('solid.extrude', ['distance' => $mm(min($s['div_top'], $H) - $floorZ), 'operation' => 'join', 'targets' => [$body], 'name' => 'CornerFills']);
        }
    }

    // Label tabs on the back (+Y) edge of compartments that touch the back wall.
    [$ix0, $iy0, $ix1, $iy1] = $s['inner'];
    if ($s['label_tab']) {
        $tabD = 12.0;
        $tabH = 9.0;
        $zTop = min($H, $s['top']) - ($s['lip'] ? 0.0 : 0.0);
        $zTop = $H - 0.6;
        $k = 0;
        foreach ($s['compartments'] as $c) {
            $ys = array_column($c, 1);
            if (abs(max($ys) - $iy1) > 0.01) {
                continue;
            }
            // x-range of the back edge
            $xs = [];
            $n = count($c);
            for ($i = 0; $i < $n; $i++) {
                if (abs($c[$i][1] - $iy1) < 0.01) {
                    $xs[] = $c[$i][0];
                }
            }
            if (count($xs) < 2) {
                continue;
            }
            $xa = min($xs) + 0.2;
            $xb = max($xs) - 0.2;
            if ($xb - $xa < 6) {
                continue;
            }
            $depth = min($tabD, (max($ys) - min($ys)) * 0.45);
            $hh = min($tabH, $depth);
            // wedge in YZ extruded along X: sketch on YZ plane
            $add('sketch.create', ['plane' => 'YZ', 'name' => 'Tab' . $k, 'offset' => $mm($xa)]);
            $add('sketch.line', ['points' => [
                [$mm($iy1 + 0.3), $mm($zTop - $hh - 0.01)],
                [$mm($iy1 + 0.3), $mm($zTop)],
                [$mm($iy1 - $depth), $mm($zTop)],
            ], 'closed' => true]);
            $add('sketch.finish', new stdClass());
            $add('solid.extrude', ['distance' => $mm($xb - $xa), 'operation' => 'join', 'targets' => [$body], 'name' => 'LabelTab' . $k]);
            $k++;
        }
    }

    // Finger scoops: rounded notch down from the rim in the front wall of each front compartment.
    if ($s['scoop']) {
        $k = 0;
        foreach ($s['compartments'] as $c) {
            $ys = array_column($c, 1);
            if (abs(min($ys) - $iy0) > 0.01) {
                continue;
            }
            $xs = [];
            foreach ($c as $p) {
                if (abs($p[1] - $iy0) < 0.01) {
                    $xs[] = $p[0];
                }
            }
            if (count($xs) < 2) {
                continue;
            }
            $xa = min($xs);
            $xb = max($xs);
            $w = $xb - $xa;
            if ($w < 10) {
                continue;
            }
            $sw = min(30.0, $w * 0.6);
            $depth = min(12.0, ($H - $floorZ) * 0.45);
            $cx = ($xa + $xb) / 2;
            // Cut a notch down from the top through the front wall and a little into the compartment.
            $add('sketch.create', ['plane' => 'XY', 'name' => 'Scoop' . $k, 'offset' => $mm($H - $depth)]);
            $add('sketch.rectangle.rounded', ['p0' => [$mm($cx - $sw / 2), $mm(-$D / 2 - 1.0 - (float)($ov['front'] ?? 0.0))], 'p1' => [$mm($cx + $sw / 2), $mm($iy0 + min(4.0, $wall + 2.0))], 'radius' => $mm(min(3.0, $sw / 4))]);
            $add('sketch.finish', new stdClass());
            $add('solid.extrude', ['distance' => $mm($s['top'] - ($H - $depth) + 1.0), 'operation' => 'cut', 'targets' => [$body], 'name' => 'Scoop' . $k]);
            $k++;
        }
    }

    if ($ov !== null) {
        // Remove divider, fillet and corner material that extends past the sloped underside.
        // These cuts stay at or above the top of the feet.
        $ovEnd = (float)$s['overhang_end'];
        $farX = $W / 2 + 40.0;
        $farY = $D / 2 + 40.0;
        $trimOverhang = $s['bands'] || $s['corner_r'] > 0;
        foreach ($trimOverhang ? ['front', 'back', 'left', 'right'] : [] as $side) {
            $amount = (float)$ov[$side];
            if ($amount <= 0.0) {
                continue;
            }
            $names = [];
            foreach ([0, 1] as $j) {
                $a = $j === 0 ? 0.0 : $amount;
                $nm = 'OverhangTrim_' . $side . '_' . $j;
                if ($side === 'left') {
                    $a0 = -$farX; $b0 = -$farY; $a1 = -$W / 2 - $a; $b1 = $farY;
                } elseif ($side === 'right') {
                    $a0 = $W / 2 + $a; $b0 = -$farY; $a1 = $farX; $b1 = $farY;
                } elseif ($side === 'front') {
                    $a0 = -$farX; $b0 = -$farY; $a1 = $farX; $b1 = -$D / 2 - $a;
                } else {
                    $a0 = -$farX; $b0 = $D / 2 + $a; $a1 = $farX; $b1 = $farY;
                }
                $poly($nm, $j === 0 ? 4.75 : $ovEnd, [[$a0, $b0], [$a1, $b0], [$a1, $b1], [$a0, $b1]]);
                $names[] = ['sketch' => $nm];
            }
            $add('solid.loft', ['sections' => $names, 'operation' => 'cut', 'targets' => [$body], 'name' => 'OverhangTrim_' . $side]);
        }
    }


    // Lift options: center handle and finger notches (both off by default).
    if (!empty($s['lift']['handle'])) {
        $hd = $s['lift']['handle'];
        $alongX = $hd['axis'] === 'x';
        $pos = (float)$hd['pos'];
        $bw = (float)$hd['width'];
        $hTop = (float)$hd['top'];
        $under = (float)$hd['under'];
        $low = $under;
        foreach ($hd['spans'] as $sp) {
            $low = min($low, $under - (float)$sp['rise']);
        }
        $first = $hd['spans'][0];
        $last = $hd['spans'][count($hd['spans']) - 1];
        $a0 = (float)$first['a'] - 0.6;
        $b0 = (float)$last['b'] + 0.6;
        // Side profile of the bar in the vertical plane along its span.
        $prof = function (string $name, float $off, array $pts) use ($add, $mm, $alongX): void {
            $add('sketch.create', ['plane' => $alongX ? 'XZ' : 'YZ', 'name' => $name, 'offset' => $mm($off)]);
            $add('sketch.line', ['points' => array_map(fn($p) => $alongX ? [$mm($p[0]), $mm(-$p[1])] : [$mm($p[0]), $mm($p[1])], $pts), 'closed' => true]);
            $add('sketch.finish', new stdClass());
        };
        $prof('LiftHandle', $pos, [[$a0, $low], [$b0, $low], [$b0, $hTop], [$a0, $hTop]]);
        $add('solid.extrude', ['distance' => $mm($bw), 'direction' => 'symmetric', 'operation' => 'join', 'targets' => [$body], 'name' => 'LiftHandle']);
        // Arch sampler: circular arc, highest (under) in the middle of the span.
        $arcZ = function (array $sp, float $u) use ($under): float {
            $a = (float)$sp['a']; $b = (float)$sp['b']; $rise = (float)$sp['rise'];
            if ($rise < 0.05) {
                return $under;
            }
            $half = ($b - $a) / 2;
            $R = ($half * $half + $rise * $rise) / (2 * $rise);
            $zc = $under - $R;
            $d = $u - ($a + $b) / 2;
            return $zc + sqrt(max(0.0, $R * $R - $d * $d));
        };
        $k = 0;
        foreach ($hd['spans'] as $sp) {
            $k++;
            if ($hd['merged']) {
                if ($sp['window'] === null) {
                    continue;
                }
                [$wa, $wb] = $sp['window'];
                $zb = (float)$hd['gap_bottom'];
            } else {
                $wa = (float)$sp['a'] - 0.01;
                $wb = (float)$sp['b'] + 0.01;
                $zb = $low - 1.0;
            }
            $pts = [[$wa, $zb]];
            $n = 24;
            for ($i = 0; $i <= $n; $i++) {
                $u = $wa + ($wb - $wa) * $i / $n;
                $pts[] = [$u, $arcZ($sp, $u)];
            }
            $pts[] = [$wb, $zb];
            $prof('LiftHandleGap' . $k, $pos, $pts);
            $add('solid.extrude', ['distance' => $mm($bw + 0.6), 'direction' => 'symmetric', 'operation' => 'cut', 'targets' => [$body], 'name' => 'LiftHandleGap' . $k]);
        }
        // Rounded top edges of the bar.
        $fr = min(1.6, (float)$hd['thickness'] / 3);
        $mid = ((float)$first['a'] + (float)$first['b']) / 2;
        if ($alongX) {
            $picks = [[$mid, $pos - $bw / 2, $hTop], [$mid, $pos + $bw / 2, $hTop]];
        } else {
            $picks = [[$pos - $bw / 2, $mid, $hTop], [$pos + $bw / 2, $mid, $hTop]];
        }
        $add('solid.fillet', ['edges' => array_map(fn($p) => array_map(fn($v) => round($v, 4), $p), $picks), 'radius' => $mm($fr), 'tangent_chain' => true, 'name' => 'LiftHandleRound']);
    }

    if (!empty($s['lift']['notch'])) {
        $nd = $s['lift']['notch'];
        $sidesX = $nd['axis'] === 'x';
        $nw = (float)$nd['width'];
        $nb = (float)$nd['bottom'];
        $nc = (float)$nd['center'];
        $r = min($nw / 2, $H - $nb);
        $ztop = (float)$s['top'] + 1.0;
        $ovn = $s['overhang'] ?? ['front' => 0.0, 'back' => 0.0, 'left' => 0.0, 'right' => 0.0];
        // How far past the outer face the cut must reach. The stacking lip leans inward to a
        // 2.6 mm inset from the outer face, past the inner wall when the wall is thinner than
        // that, so stopping just past the inner wall left a lip ledge across the notch.
        $reach = (float)$wall + 0.4;
        if (!empty($s['lip'])) {
            $reach = max($reach, 2.6 + 0.5);
        }
        // A label tab on the back wall hangs inward from the wall above the notch bottom;
        // the back notch has to pass through it as well.
        $tabReach = 0.0;
        if (!empty($s['label_tab']) && !$sidesX) {
            [$tx0, $ty0, $tx1, $ty1] = $s['inner'];
            foreach ($s['compartments'] as $comp) {
                $ys = array_column($comp, 1);
                if (abs(max($ys) - $ty1) > 0.01) {
                    continue;
                }
                $xs = [];
                $n = count($comp);
                for ($i = 0; $i < $n; $i++) {
                    if (abs($comp[$i][1] - $ty1) < 0.01) {
                        $xs[] = $comp[$i][0];
                    }
                }
                if (count($xs) < 2 || $nc < min($xs) - 0.01 || $nc > max($xs) + 0.01) {
                    continue;
                }
                $tabReach = (float)$wall + min(12.0, (max($ys) - min($ys)) * 0.45) + 0.5;
                break;
            }
        }
        $uShape = function (string $name, string $plane, float $off) use ($add, $mm, $nw, $nb, $nc, $r, $ztop, $sidesX, $H): void {
            $add('sketch.create', ['plane' => $plane, 'name' => $name, 'offset' => $mm($off)]);
            // U shape: straight sides, rounded bottom corners (radius r), flat between them when r < width / 2.
            $rc = min($nw / 2, max(2.0, ($H - $nb) * 0.6));
            $pts = [[$nc - $nw / 2, $ztop], [$nc - $nw / 2, $nb + $rc]];
            $steps = 8;
            for ($i = 1; $i <= $steps; $i++) {
                $ang = M_PI + (M_PI / 2) * $i / $steps;
                $pts[] = [$nc - $nw / 2 + $rc + $rc * cos($ang), $nb + $rc + $rc * sin($ang)];
            }
            for ($i = 0; $i <= $steps; $i++) {
                $ang = 1.5 * M_PI + (M_PI / 2) * $i / $steps;
                $pts[] = [$nc + $nw / 2 - $rc + $rc * cos($ang), $nb + $rc + $rc * sin($ang)];
            }
            $pts[] = [$nc + $nw / 2, $ztop];
            $clean = [];
            foreach ($pts as $pt) {
                if (!$clean || hypot($pt[0] - $clean[count($clean) - 1][0], $pt[1] - $clean[count($clean) - 1][1]) > 1e-4) {
                    $clean[] = $pt;
                }
            }
            $pts = $clean;
            // XZ sketch y is -Z.
            $add('sketch.line', ['points' => array_map(fn($p) => $plane === 'XZ' ? [$mm($p[0]), $mm(-$p[1])] : [$mm($p[0]), $mm($p[1])], $pts), 'closed' => true]);
            $add('sketch.finish', new stdClass());
        };
        if ($sidesX) {
            $xL = -$W / 2 - (float)$ovn['left'] - 1.0;
            $xR = $W / 2 + (float)$ovn['right'] + 1.0;
            $inL = -$W / 2 - (float)$ovn['left'] + $reach;
            $inR = $W / 2 + (float)$ovn['right'] - $reach;
            $uShape('LiftNotchLeft', 'YZ', $xL);
            $add('solid.extrude', ['distance' => $mm($inL - $xL), 'operation' => 'cut', 'targets' => [$body], 'name' => 'LiftNotchLeft']);
            $uShape('LiftNotchRight', 'YZ', $xR);
            $add('solid.extrude', ['distance' => $mm($xR - $inR), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => 'LiftNotchRight']);
        } else {
            // XZ normal is +Y.
            $yF = -$D / 2 - (float)$ovn['front'] - 1.0;
            $yB = $D / 2 + (float)$ovn['back'] + 1.0;
            $inF = -$D / 2 - (float)$ovn['front'] + $reach;
            $inB = $D / 2 + (float)$ovn['back'] - max($reach, $tabReach);
            $uShape('LiftNotchFront', 'XZ', $yF);
            $add('solid.extrude', ['distance' => $mm($inF - $yF), 'operation' => 'cut', 'targets' => [$body], 'name' => 'LiftNotchFront']);
            $uShape('LiftNotchBack', 'XZ', $yB);
            $add('solid.extrude', ['distance' => $mm($yB - $inB), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => 'LiftNotchBack']);
        }
    }

    $metadata = [
        'generator' => 'gridfinity-bin',
        'grid' => [$gx, $gy],
        'height_mm' => $H,
        'height_units' => $s['height_u'],
        'stacking_lip' => $s['lip'],
        'layout' => $s['layout'],
        'compartments' => $s['count'],
        'bottom_fillet_mm' => $s['fillet'],
    ];
    if ($ov !== null) {
        $metadata['overhang_mm'] = $ov;
    }
    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => $metadata]);
    return $cmds;
}

function cad_bin_json(array $s): string {
    return json_encode(cad_bin_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function cad_bin_basename(array $s): string {
    $name = 'gridfinity-bin-' . $s['grid_x'] . 'x' . $s['grid_y'] . '-' . cad_bin_fmt($s['height_u'], 1) . 'u-' . $s['count'] . 'comp';
    if (!empty($s['overhang'])) {
        $name .= '-overhang';
        foreach (['front' => 'f', 'back' => 'b', 'left' => 'l', 'right' => 'r'] as $side => $short) {
            if ($s['overhang'][$side] > 0) {
                $name .= '-' . $short . str_replace('.', 'p', cad_bin_fmt((float)$s['overhang'][$side]));
            }
        }
    }
    if (!empty($s['lift_handle'])) {
        $name .= '-handle';
    }
    if (!empty($s['lift_notch'])) {
        $name .= '-notch';
    }
    return $name;
}

function cad_bin_stage(array $spec, string $base): array {
    $id = '.bin-gen-' . bin2hex(random_bytes(5));
    $dir = CAD_DESIGNS . '/' . $id;
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create a temporary folder.'];
    }
    $json = $dir . '/' . $base . '.json';
    if (file_put_contents($json, cad_bin_json($spec)) === false) {
        cad_rmdir_tree($dir);
        return ['ok' => false, 'error' => 'Could not write the generated design.'];
    }
    return ['ok' => true, 'id' => $id, 'dir' => $dir, 'json' => $json, 'rel' => $id . '/' . $base . '.json'];
}

function cad_bin_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['bin'] = null;
    if (!preg_match('/^\.bin-gen-[a-f0-9]{10}$/', $id)) {
        return;
    }
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

function cad_format_cli_error(string $msg, int $max = 2000): string {
    $lines = array_values(array_filter(array_map('trim', preg_split('/
?
/', trim($msg)) ?: []), static fn($l) => $l !== ''));
    if (!$lines) return '';
    $errors = []; $other = [];
    foreach ($lines as $l) {
        if (preg_match('/\berror:/i', $l)) $errors[] = $l;
        else $other[] = $l;
    }
    $ordered = array_merge($errors, $other);
    $out = implode("
", $ordered);
    return mb_strlen($out) > $max ? mb_substr($out, 0, $max) . '...' : $out;
}

function cad_bin_build(string $json, string $out, bool $sc = false, string $gen = 'bin'): array {
    $argv = $sc ? [CAD_CLI, 'run', $json, '--save', $out, '--validation', 'off'] : [CAD_CLI, 'run', $json, '--out', $out, '--validation', 'off'];
    $t0 = microtime(true);
    $run = cad_proc($argv, dirname($json), CAD_BUILD_TIMEOUT);
    $elapsed = microtime(true) - $t0;
    if ($run['code'] !== 0 || !is_file($out) || filesize($out) < 16) {
        if (!empty($run['timed_out'])) {
            return ['ok' => false, 'error' => cad_job_timeout_message($gen, $elapsed)];
        }
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        return ['ok' => false, 'error' => 'SolidCraft could not build the bin.' . ($msg !== '' ? ' ' . cad_format_cli_error($msg) : '')];
    }
    return ['ok' => true];
}

function cad_bin_layout_label(array $s): string {
    return match ($s['layout']) {
        'none' => 'no dividers',
        'grid' => $s['cols'] . ' × ' . $s['rows'] . ' uniform grid',
        'half_v' => 'split in half vertically',
        'half_h' => 'split in half horizontally',
        'quarters' => 'split into quarters',
        'diag' => 'diagonal corner to corner (rising)',
        'diag_other' => 'diagonal corner to corner (falling)',
        'custom' => 'custom dividers',
        default => $s['layout'],
    };
}

function cad_bin_description(array $s): string {
    $t = 'Parametric ' . $s['grid_x'] . ' × ' . $s['grid_y'] . ' Gridfinity bin generated by the CAD Repo Gridfinity Bin Generator. '
        . 'Footprint ' . cad_bin_fmt($s['W']) . ' × ' . cad_bin_fmt($s['D']) . ' mm. Height ' . cad_bin_fmt($s['H']) . ' mm (' . cad_bin_fmt($s['height_u'], 2) . 'U at 7 mm per unit)'
        . ($s['lip'] ? ', plus a 4.4 mm stacking lip (' . cad_bin_fmt($s['top']) . ' mm overall). ' : ', no stacking lip. ')
        . 'Walls ' . cad_bin_fmt($s['wall']) . ' mm, floor ' . cad_bin_fmt($s['floor']) . ' mm above the 4.75 mm feet. '
        . $s['count'] . ' compartment' . ($s['count'] === 1 ? '' : 's') . ' (' . cad_bin_layout_label($s) . '), dividers ' . cad_bin_fmt($s['divider']) . ' mm thick'
        . ($s['divider_height'] > 0 ? ', ' . cad_bin_fmt($s['divider_height']) . ' mm tall' : ', full height') . '. ';
    $t .= $s['fillet'] > 0 ? 'Inside bottom fillet ' . cad_bin_fmt($s['fillet']) . ' mm. ' : 'No inside bottom fillet. ';
    if ($s['corner_r'] > 0) {
        $t .= 'Vertical inside corner radius ' . cad_bin_fmt($s['corner_r']) . ' mm. ';
    }
    if ($s['label_tab']) {
        $t .= 'Label tabs on the back compartments. ';
    }
    if ($s['scoop']) {
        $t .= 'Finger scoops on the front compartments. ';
    }
    if (!empty($s['overhang'])) {
        $o = $s['overhang'];
        $t .= 'Overhang above the standard Gridfinity feet: ' . cad_bin_overhang_label($o) . '. Upper body '
            . cad_bin_fmt($s['W'] + $o['left'] + $o['right']) . ' × ' . cad_bin_fmt($s['D'] + $o['front'] + $o['back']) . ' mm. ';
    }
    if (!empty($s['lift']['handle'])) {
        $hd = $s['lift']['handle'];
        $t .= 'Center handle along ' . strtoupper($hd['axis']) . ', ' . cad_bin_fmt((float)$hd['thickness']) . ' mm thick, top '
            . ((float)$hd['below'] > 0 ? cad_bin_fmt((float)$hd['below']) . ' mm below the rim' : 'flush with the rim')
            . ', ' . cad_bin_fmt((float)$hd['gap']) . ' mm finger gap under an arched underside. ';
    }
    if (!empty($s['lift']['notch'])) {
        $nd = $s['lift']['notch'];
        $t .= 'Finger notches ' . cad_bin_fmt((float)$nd['width']) . ' mm wide × ' . cad_bin_fmt((float)$nd['depth']) . ' mm deep on the '
            . ($nd['axis'] === 'x' ? 'left and right' : 'front and back') . ' walls' . ($s['lip'] ? ' (cut through the stacking lip)' : '') . '. ';
    }
    if ($s['magnets'] !== 'none') {
        $t .= $s['magnet_count'] . ' foot magnet holes, 6 × 2 mm (' . ($s['magnets'] === 'four' ? '4 per unit' : 'bin corners only') . ').';
    }
    return trim($t);
}

function cad_bin_bom(array $s): array {
    if ($s['magnets'] === 'none') {
        return [];
    }
    return [[
        'qty' => (int)$s['magnet_count'],
        'name' => 'Neodymium disc magnet, 6 mm diameter × 2 mm thick',
        'spec' => 'Gridfinity base magnet, 6 × 2 mm.',
        'usage' => $s['magnets'] === 'four' ? 'Four per Gridfinity unit, pressed into the foot holes' : 'One at each corner of the bin',
        'links' => [
            ['label' => 'Amazon', 'url' => 'https://www.amazon.com/s?k=6x2mm+neodymium+disc+magnets'],
            ['label' => 'McMaster-Carr', 'url' => 'https://www.mcmaster.com/neodymium-disc-magnets/'],
        ],
    ]];
}

function cad_bin_params(array $s): array {
    return array_intersect_key($s, array_flip([
        'grid_x', 'grid_y', 'height_mode', 'height_u', 'height_mm', 'lip', 'wall', 'floor', 'divider',
        'layout', 'cols', 'rows', 'vdivs', 'hdivs', 'diag', 'divider_height', 'fillet', 'corner_r',
        'label_tab', 'scoop', 'magnets', 'count',
        'overhang_enabled', 'overhang_front', 'overhang_back', 'overhang_left', 'overhang_right',
        'lift_handle', 'lift_handle_axis', 'lift_handle_thickness', 'lift_handle_below_rim', 'lift_handle_gap',
        'lift_notch', 'lift_notch_axis', 'lift_notch_width', 'lift_notch_depth',
    ]));
}


function cad_bin_cache_dir(array $user): string {
    return CAD_EXPORTS . '/.bin-preview-cache/' . cad_job_user_key($user);
}

function cad_bin_cache_key(array $spec): string {
    return hash('sha256', json_encode(cad_bin_params($spec), JSON_UNESCAPED_SLASHES));
}

function cad_bin_cache_stl(array $user, array $spec): ?string {
    $p = cad_bin_cache_dir($user) . '/' . cad_bin_cache_key($spec) . '.stl';
    if (is_file($p) && filesize($p) > 84 && time() - (int)filemtime($p) < 3600) {
        return $p;
    }
    return null;
}

function cad_bin_cache_store(array $user, array $spec, string $stl): void {
    $dir = cad_bin_cache_dir($user);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return;
    }
    @copy($stl, $dir . '/' . cad_bin_cache_key($spec) . '.stl');
}

function cad_bin_cache_sweep(int $maxAge = 3600): void {
    $root = CAD_EXPORTS . '/.bin-preview-cache';
    if (!is_dir($root)) {
        return;
    }
    $now = time();
    foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        foreach (glob($d . '/*.stl') ?: [] as $f) {
            $m = @filemtime($f);
            if ($m !== false && $now - $m > $maxAge) {
                @unlink($f);
            }
        }
        $left = glob($d . '/*') ?: [];
        if (!$left) {
            @rmdir($d);
        }
    }
}

function cad_bin_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) {
        return 'The form expired. Reload the page and try again.';
    }
    $r = cad_bin_resolve($_POST);
    if (!$r['ok']) {
        return implode(' ', $r['errors']);
    }
    $spec = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['3mf', 'stl', 'save', 'render'], true)) {
        return 'Unknown action.';
    }
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : cad_print_generator_default_preset($_POST);
    if (!isset($presets[$presetId])) {
        $presetId = cad_print_generator_default_preset($_POST);
    }
    $presetId = cad_print_generator_preset($_POST, $presetId);
    $base = cad_bin_basename($spec);
    $stage = cad_bin_stage($spec, $base);
    if (!$stage['ok']) {
        return $stage['error'];
    }
    $id = $stage['id'];
    $GLOBALS['cad_staged_ids']['bin'] = $id;
    cad_job_stage_safe('Generating design', 5);
    register_shutdown_function(static function () use ($id): void {
        cad_bin_unstage($id);
    });
    try {
        $cached = cad_bin_cache_stl($user, $spec);
        if ($action === 'render') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $stl = $stage['dir'] . '/' . $base . '.stl';
            if ($cached !== null) {
                if (!@copy($cached, $stl)) {
                    return 'Could not reuse the preview model.';
                }
                cad_job_stage_safe('Reusing the model from the last preview', 55, ['build']);
            } else {
                $b = cad_bin_build($stage['json'], $stl);
                if (!$b['ok']) {
                    return $b['error'];
                }
                cad_bin_cache_store($user, $spec, $stl);
            }
            cad_job_stage_safe('Rendering preview', 75, ['build']);
            $png = $stage['dir'] . '/' . $base . '.png';
            $shot = cad_thumb_render($stl, $png);
            if (!$shot['ok']) {
                return $shot['error'];
            }
            $jobId = cad_job_current();
            if ($jobId === null) {
                header('Content-Type: image/png');
                header('Cache-Control: no-store');
                readfile($png);
                cad_bin_unstage($id);
                exit;
            }
            if (!@copy($png, cad_job_dir($jobId) . '/preview.png')) {
                return 'Could not store the preview image.';
            }
            cad_job_update($jobId, [
                'state' => 'done', 'stage' => 'Preview ready', 'percent' => 100,
                'preview' => true, 'finished' => microtime(true),
            ]);
            cad_bin_unstage($id);
            exit;
        }
        if ($action === 'stl') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $stl = $stage['dir'] . '/' . $base . '.stl';
            if ($cached !== null && @copy($cached, $stl)) {
                cad_job_stage_safe('Reusing the model from the last preview', 70, ['build']);
            } else {
                $b = cad_bin_build($stage['json'], $stl);
                if (!$b['ok']) {
                    return $b['error'];
                }
                cad_bin_cache_store($user, $spec, $stl);
            }
            cad_job_deliver($stl, $base . '.stl', 'model/stl');
            cad_bin_unstage($id);
            exit;
        }
        cad_job_stage_safe('Building with solidcraft-cli', 10, ($action === '3mf' ? ['build', 'pack'] : ['build', 'pack', 'save']));
        $dest = $stage['dir'] . '/' . $base . '.3mf';
        if ($cached !== null) {
            $exp = CAD_EXPORTS . '/' . $id . '/' . $base;
            if (!is_dir($exp)) {
                @mkdir($exp, 0775, true);
            }
            $placed = $exp . '/' . $base . '.stl';
            if (@copy($cached, $placed)) {
                @touch($placed, time() + 2);
                cad_job_stage_safe('Reusing the model from the last preview', 40, ['build', 'pack']);
            }
        }
        $built = cad_build_multiplate_3mf($id, [['rel' => $stage['rel'], 'name' => 'Gridfinity bin', 'gridfinity_base' => true]], $dest, ['preset' => $presetId, 'brim' => cad_3mf_gridfinity_brim_enabled($_POST), 'fuzzy_skin' => cad_fuzzy_skin_enabled($_POST)]);
        if (!$built['ok'] || !is_file($dest)) {
            return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        }
        cad_job_stage_safe('Packing .3mf', 85, ['pack']);
        if ($action === '3mf') {
            cad_job_deliver($dest, cad_print_material_filename($base, $presetId), 'model/3mf');
            cad_bin_unstage($id);
            exit;
        }

        $naming = cad_autoname_for_save(cad_bin_autoname($spec), $_POST);
        if (!$naming['ok']) {
            return $naming['error'];
        }
        $slug = $naming['slug'];
        $dir = CAD_DESIGNS . '/' . $slug;
        if (file_exists($dir)) {
            if (!cad_can_view_project($slug, $user)) {
                return 'That project name is not available. Choose another project name.';
            }
            return 'A project named ' . $slug . ' already exists. Choose another project name.';
        }
        $visibility = cad_requested_visibility($_POST);
        if ($visibility === null) {
            return 'Visibility must be public or private.';
        }
        if (!mkdir($dir, 0775)) {
            return 'Could not create the project folder.';
        }
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($dir . '/print-files', 0775, true)) {
            cad_rmdir_tree($dir);
            return 'Could not create the project folder.';
        }
        $sc = $stage['dir'] . '/' . $base . '.sc';
        $b = cad_bin_build($stage['json'], $sc, true);
        $ok = copy($stage['json'], $dir . '/' . $base . '.json')
            && copy($dest, $dir . '/print-files/' . $base . '.3mf')
            && (!$b['ok'] || copy($sc, $dir . '/' . $base . '.sc'));
        // Shared parametric generator script, checked into the project folder.
        $genSrc = __DIR__ . '/bins.php';
        if (is_file($genSrc)) {
            $ok = $ok && copy($genSrc, $dir . '/generate_gridfinity_bin.php');
        }
        $ok = $ok && file_put_contents($dir . '/generator-params.json', json_encode(cad_fuzzy_skin_params(cad_bin_params($spec), $_POST), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false;
        if (!$ok) {
            cad_rmdir_tree($dir);
            return 'Could not write the project files.';
        }
        file_put_contents($dir . '/README.md', "# " . 'Gridfinity Bin ' . $spec['grid_x'] . '×' . $spec['grid_y'] . "\n\n" . cad_bin_description($spec) . "\n\n"
            . "Regenerate: `generate_gridfinity_bin.php` is the parametric generator used by CAD Repo (/cad/bin). `generator-params.json` holds the parameters. The design JSON is the SolidCraft command script produced from them.\n");
        $meta = cad_project_meta($slug);
        $meta['title'] = $naming['title'];
        $meta['status'] = 'Draft';
        $meta['printer'] = 'Bambu Lab X2D';
        $meta['material'] = 'ASA';
        $meta['description'] = cad_bin_description($spec);
        $meta['tags'] = ['gridfinity', 'bin', 'bin-generator', 'asa', 'bambu-x2d'];
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', $meta['tags']))));
        $meta['notes'] = 'Generated by the CAD Repo Gridfinity Bin Generator.' . "\n"
            . 'Standard Gridfinity feet (0.8 + 1.8 + 2.15 mm, 4.75 mm tall).' . "\n"
            . 'Print preset: ' . (string)($presets[$presetId]['label'] ?? $presetId) . '.';
        $bom = cad_bin_bom($spec);
        if ($bom) {
            $meta['bom'] = $bom;
        }
        $meta['file_settings'] = cad_3mf_gridfinity_file_settings($dir, $base, cad_3mf_gridfinity_brim_enabled($_POST));
        $meta['generator'] = [
            'name' => 'gridfinity-bin',
            'print_preset' => $presetId,
            'nozzle' => cad_nozzle_generator_request($_POST['nozzle'] ?? null),
            'parameters' => cad_fuzzy_skin_params(cad_bin_params($spec), $_POST),
        ];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_print_material_save($slug, $dir, $base, $presetId);
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);
        $message = $naming['message'];
        if (function_exists('cad_thumb_auto')) {
            cad_job_stage_safe('Rendering thumbnail', 92);
            cad_thumb_auto($slug);
        }
        $c = cad_git_commit_paths([$slug], mb_substr($message, 0, 200), $user);
        if (function_exists('cad_revision_auto_initial')) {
            cad_revision_auto_initial($slug, $user);
        }
        cad_bin_unstage($id);
        [$msg, $kind] = cad_commit_note($c, 'Saved ' . $slug . ' to CAD Repo and committed it.');
        cad_flash($msg, $kind);
        cad_job_finish_redirect('/project/' . rawurlencode($slug), 'Saved ' . $slug . ' to CAD Repo.');
    } finally {
        cad_bin_unstage($id);
    }
    return '';
}

function cad_bin_page(array $user): void {
    $error = '';
    $in = $_GET;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['action'] ?? '') === 'autoname') {
        header('Content-Type: application/json');
        if (!cad_csrf_ok()) {
            cad_session_release();
            http_response_code(400);
            echo json_encode(['ok' => false]);
            exit;
        }
        cad_session_release();
        echo json_encode(['ok' => true, 'autoname' => cad_autoname_payload(cad_bin_autoname(cad_bin_resolve($_POST)['spec']))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['action'] ?? '') === 'preview') {
        header('Content-Type: application/json');
        if (!cad_csrf_ok()) {
            cad_session_release();
            http_response_code(400);
            echo json_encode(['ok' => false, 'errors' => ['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $pr = cad_bin_resolve($_POST);
        echo json_encode(cad_bin_preview_payload($pr), JSON_UNESCAPED_SLASHES);
        exit;
    }
    cad_gen_sweep();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $in = $_POST;
        $err = cad_job_handle_generator_post('bin', $user);
        $error = $err ?? '';
    }
    $r = cad_bin_resolve($in);
    $spec = $r['spec'];
    if (!$r['ok'] && $error === '') {
        $error = implode(' ', $r['errors']);
    }
    $printPresets = cad_3mf_presets();
    $printId = is_string($in['print_preset'] ?? null) && isset($printPresets[$in['print_preset']]) ? $in['print_preset'] : cad_print_generator_default_preset($in);
    $printId = cad_print_generator_preset($in, $printId);
    $f = static fn(string $k, int $d = 2): string => cad_h(cad_bin_fmt((float)$spec[$k], $d));
    $sel = static fn(string $a, string $b): string => $a === $b ? ' selected' : '';
    $chk = static fn(bool $b): string => $b ? ' checked' : '';

    $h = '<div class="bracket-page bin-page">';
    $h .= '<h1>Gridfinity Bin Generator</h1>' . cad_gensave_banner($user) . '';
    $h .= '<p class="muted">Parametric Gridfinity bins with the compartments you want. The bins use standard Gridfinity feet and also fit PACKOUT baseplates. Default height is 5U = 35 mm.</p>';
    if ($error !== '') {
        $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    }
    foreach ($r['warnings'] as $w) {
        $h .= '<p class="flash warn">' . cad_h($w) . '</p>';
    }
    $h .= '<form method="post" action="' . cad_h(cad_url('/bin')) . '" id="bin-form">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';

    $h .= '<section class="panel"><h2>1. Size</h2><div class="bracket-fields">';
    $h .= '<label>Grid width (units)<input type="number" step="1" min="1" max="6" name="grid_x" value="' . (int)$spec['grid_x'] . '"><span class="small muted">42 mm pitch. 6 units = 251.5 mm, fits the X2D bed.</span></label>';
    $h .= '<label>Grid depth (units)<input type="number" step="1" min="1" max="6" name="grid_y" value="' . (int)$spec['grid_y'] . '"></label>';
    $h .= '<label>Height entered in<select name="height_mode"><option value="u"' . $sel('u', $spec['height_mode']) . '>Units (U, 7 mm)</option><option value="mm"' . $sel('mm', $spec['height_mode']) . '>Millimetres</option></select></label>';
    $h .= '<label>Height (U)<input type="number" step="0.5" min="2" max="30" name="height_u" value="' . $f('height_u') . '"><span class="small muted">Gridfinity height: 7 mm per unit. Default 5U = 35 mm (no lip).</span></label>';
    $h .= '<label>Height (mm)<input type="number" step="0.5" min="14" max="210" name="height_mm" value="' . $f('height_mm') . '"><span class="small muted">Used when height is entered in millimetres. Measured to the rim.</span></label>';
    $h .= '<label class="check"><input type="hidden" name="lip" value="0"><input type="checkbox" name="lip" value="1"' . $chk($spec['lip']) . '> Stacking lip (+4.4 mm)</label>';
    $h .= '<label>Wall thickness (mm)<input type="number" step="0.1" min="0.8" max="6" name="wall" value="' . $f('wall') . '"><span class="small muted">Default 1.6 mm (two 0.8 mm lines).</span></label>';
    $h .= '<label>Floor thickness (mm)<input type="number" step="0.05" min="0.8" max="10" name="floor" value="' . $f('floor') . '"><span class="small muted">Above the feet. Default 2.25 mm, which puts the top of the floor at 7 mm (1U).</span></label>';
    $h .= '<label>Divider thickness (mm)<input type="number" step="0.1" min="0.8" max="6" name="divider" value="' . $f('divider') . '"></label>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>2. Compartments</h2><div class="bracket-fields">';
    $h .= '<label>Layout<select name="layout" id="bin-layout">';
    foreach ([
        'none' => 'No dividers (one compartment)',
        'grid' => 'Uniform grid',
        'half_v' => 'Split in half vertically (left / right)',
        'half_h' => 'Split in half horizontally (front / back)',
        'quarters' => 'Quarters',
        'diag' => 'Diagonal corner to corner (rising to the right)',
        'diag_other' => 'Diagonal corner to corner (falling to the right)',
        'custom' => 'Custom dividers',
    ] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, $spec['layout']) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Columns (uniform grid)<input type="number" step="1" min="1" max="12" name="cols" value="' . (int)$spec['cols'] . '"></label>';
    $h .= '<label>Rows (uniform grid)<input type="number" step="1" min="1" max="12" name="rows" value="' . (int)$spec['rows'] . '"></label>';
    $h .= '<label>Vertical dividers (custom)<input type="text" name="vdivs" maxlength="200" value="' . cad_h($spec['vdivs']) . '" placeholder="e.g. 30mm, 50%, 0.75"><span class="small muted">Left to right. mm from the inside left wall, a fraction, or a percent.</span></label>';
    $h .= '<label>Horizontal dividers (custom)<input type="text" name="hdivs" maxlength="200" value="' . cad_h($spec['hdivs']) . '" placeholder="e.g. 25%, 60mm"><span class="small muted">Front to back.</span></label>';
    $h .= '<label>Diagonal dividers (custom)<select name="diag">';
    foreach (['none' => 'None', 'rising' => 'Rising to the right', 'falling' => 'Falling to the right', 'both' => 'Both (X)'] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, $spec['diag']) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Divider height (mm, 0 = full)<input type="number" step="0.5" min="0" max="210" name="divider_height" value="' . $f('divider_height') . '"><span class="small muted">Above the inside floor. 0 = up to the rim.</span></label>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>3. Inside edges and extras</h2><div class="bracket-fields">';
    $h .= '<label>Inside bottom fillet radius (mm)<input type="number" step="0.5" min="0" max="20" name="fillet" value="' . $f('fillet') . '"><span class="small muted">0 = off. Default 3.5 mm. Rounds floor-to-wall and floor-to-divider edges in every compartment, including diagonal ones. Limited by compartment size and wall height.</span></label>';
    $h .= '<label>Vertical inside corner radius (mm)<input type="number" step="0.5" min="0" max="15" name="corner_r" value="' . $f('corner_r') . '"><span class="small muted">0 = off. Rounds the upright inside corners. Skipped when diagonal dividers are used, because those rounds are not reliable where a diagonal meets a wall or another divider.</span></label>';
    $h .= '<label class="check"><input type="hidden" name="label_tab" value="0"><input type="checkbox" name="label_tab" value="1"' . $chk($spec['label_tab']) . '> Label tab on the back of each back compartment</label>';
    $h .= '<label class="check"><input type="hidden" name="scoop" value="0"><input type="checkbox" name="scoop" value="1"' . $chk($spec['scoop']) . '> Finger scoop in the front wall of each front compartment</label>';
    $h .= '<label>Foot magnet holes<select name="magnets">';
    foreach (['none' => 'None', 'four' => '4 per unit (6 × 2 mm)', 'corners' => 'Bin corners only (6 × 2 mm)'] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, $spec['magnets']) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '</div></section>';

    $ovOn = !empty($spec['overhang_enabled']);
    $h .= '<details class="panel bin-overhang" id="bin-overhang"' . ($ovOn ? ' open' : '') . '><summary style="cursor:pointer"><strong>Overhang</strong> <span class="small muted">(optional, off by default)</span></summary>';
    $h .= '<p class="small muted">Extend the floor, walls and stacking lip on any side to fill the margin outside a baseplate. The Gridfinity feet stay standard. The underside slopes outward above the feet so it prints without supports.</p>';
    $h .= '<label class="check"><input type="hidden" name="overhang_enabled" value="0"><input type="checkbox" name="overhang_enabled" id="bin-overhang-enabled" value="1"' . $chk($ovOn) . '> Enable overhang</label>';
    $h .= '<div id="bin-overhang-fields" style="margin-top:12px' . ($ovOn ? '' : ';display:none') . '"><div class="bracket-fields">';
    foreach (['front' => 'Front', 'back' => 'Back', 'left' => 'Left', 'right' => 'Right'] as $side => $lab) {
        $h .= '<label>' . $lab . ' overhang (mm)<input type="number" step="any" min="0" max="30" name="overhang_' . $side . '" value="' . cad_h(cad_bin_fmt((float)($spec['overhang_' . $side] ?? 0.0))) . '"' . ($ovOn ? '' : ' disabled') . '></label>';
    }
    $h .= '</div><p class="small muted">0 to 30 mm per side; 0 = no overhang. Each side can be different, for example a corner bin with front 16 mm and left 10 mm. Left and right are as seen with the front at the bottom of the top view.</p></div>';
    $h .= '<p class="small muted">Reference: the Milwaukee PACKOUT 4-drawer has a grid margin of about 18 mm at the front and back and about 11.75 mm on each side, so practical overhangs there are about 16 mm front/back and 10 mm left/right. Place an overhang bin at an edge or corner, facing the margin.</p>';
    $h .= '<p class="small muted">This bin stacks into a standard Gridfinity bin below it. The top stacking lip follows the extended body, so a bin placed on top of this one will have extra room on the extended sides.</p>';
    $h .= '</details>';

    $liftH = !empty($spec['lift_handle']);
    $liftN = !empty($spec['lift_notch']);
    $h .= '<details class="panel bin-lift" id="bin-lift"' . (($liftH || $liftN) ? ' open' : '') . '><summary style="cursor:pointer"><strong>Lift</strong> <span class="small muted">(optional, off by default)</span></summary>';
    $h .= '<p class="small muted">Make a stacked bin easier to lift out of the bin below it.</p>';
    $h .= '<label class="check"><input type="hidden" name="lift_handle" value="0"><input type="checkbox" name="lift_handle" value="1"' . $chk($liftH) . '> Center handle</label>';
    $h .= '<p class="small muted">A bar across the middle of the bin near the rim, with an arched underside so it prints without supports. If a divider runs along the same middle line, the handle is merged with it and a finger opening is cut through that divider.</p>';
    $h .= '<div class="bracket-fields">';
    $h .= '<label>Handle direction<select name="lift_handle_axis">';
    foreach (['auto' => 'Auto (along the longer side)', 'x' => 'Along X (left to right)', 'y' => 'Along Y (front to back)'] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, (string)($spec['lift_handle_axis'] ?? 'auto')) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Handle thickness (mm)<input type="number" step="0.5" min="3" max="16" name="lift_handle_thickness" value="' . cad_h(cad_bin_fmt((float)($spec['lift_handle_thickness'] ?? 6.0))) . '"><span class="small muted">Default 6 mm. The top edges are rounded.</span></label>';
    $h .= '<label>Handle top below the rim (mm)<input type="number" step="0.5" min="0" max="10" name="lift_handle_below_rim" value="' . cad_h(cad_bin_fmt((float)($spec['lift_handle_below_rim'] ?? 0.0))) . '"><span class="small muted">0 = flush with the rim, always below the top of the stacking lip.</span></label>';
    $h .= '<label>Finger gap under the handle (mm)<input type="number" step="1" min="10" max="60" name="lift_handle_gap" value="' . cad_h(cad_bin_fmt((float)($spec['lift_handle_gap'] ?? 25.0))) . '"><span class="small muted">Default 25 mm from the handle underside down.</span></label>';
    $h .= '</div>';
    $h .= '<label class="check"><input type="hidden" name="lift_notch" value="0"><input type="checkbox" name="lift_notch" value="1"' . $chk($liftN) . '> Finger notches</label>';
    $h .= '<p class="small muted">U-shaped cutouts from the top down into two opposite outer walls, centered. Notches remove part of the stacking lip on those sides.</p>';
    $h .= '<div class="bracket-fields">';
    $h .= '<label>Notch sides<select name="lift_notch_axis">';
    foreach (['auto' => 'Auto (short sides)', 'x' => 'Left and right', 'y' => 'Front and back'] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, (string)($spec['lift_notch_axis'] ?? 'auto')) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Notch width (mm)<input type="number" step="1" min="8" max="80" name="lift_notch_width" value="' . cad_h(cad_bin_fmt((float)($spec['lift_notch_width'] ?? 20.0))) . '"></label>';
    $h .= '<label>Notch depth (mm)<input type="number" step="1" min="4" max="60" name="lift_notch_depth" value="' . cad_h(cad_bin_fmt((float)($spec['lift_notch_depth'] ?? 15.0))) . '"><span class="small muted">Below the rim. Default 15 mm.</span></label>';
    $h .= '</div></details>';

    // Final steps are assembled here and rendered after the previews and summary.
    $beforeFinalPanels = $h;
    $h = '<section class="panel gen-print-panel" id="gen-print-settings"><h2>4. Print settings</h2><div class="bracket-fields">';
    $h .= cad_print_material_field($in, $printId);
    $h .= '<label>Print preset<select name="print_preset">';
    foreach ($printPresets as $pid => $pp) {
        $h .= '<option value="' . cad_h($pid) . '"' . ($pid === $printId ? ' selected' : '') . '>' . cad_h((string)$pp['label']) . '</option>';
    }
    $h .= '</select></label>';
    $h .= cad_3mf_gridfinity_brim_field($in);
    $h .= cad_fuzzy_skin_field($in);
    $h .= cad_nozzle_generator_field($in);
    $h .= '</div></section>';
    $h .= '<section class="panel gen-final-panel"><h2>5. Generate</h2>';
    $h .= '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h .= '<p class="small muted">Preview builds the bin from the options above and shows an isometric picture in the preview panel. Nothing is downloaded.</p>';
    $h .= '<div class="actions">';
    $h .= '<button class="btn" type="submit" name="action" value="3mf">Download .3MF</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button>';
    $h .= '</div>';
    $h .= cad_autoname_fields(cad_autoname_payload(cad_bin_autoname($spec)), is_array($in) ? $in : []);
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : CAD_DEFAULT_VISIBILITY));
    $h .= '' . cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h .= '<p class="small muted">Saving creates a project with the SolidCraft design, a Bambu Studio .3mf, the generator script and its parameters, and project info, then commits it.</p>';
    $h .= '</section>';
    $finalPanels = $h;
    $h = $beforeFinalPanels;
    $h .= '</div>';


    $h .= '<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><div id="bin-svg"></div><p class="small muted">Top view of the compartments and dividers, and a side section showing the height, floor, dividers and inside bottom fillet.</p><div id="bin-render"><p class="small muted" id="bin-render-hint">Click Preview to render an isometric picture of the selected options.</p><img id="bin-render-img" alt="Isometric preview of the bin" hidden style="max-width:100%;height:auto;border:1px solid #ddd;background:#fff"><p id="bin-render-stale" class="flash warn" hidden>Stale: the options changed after this preview. Click Preview again.</p></div><div id="bin-live-notes"></div></section>';
    $specRowsHtml = '';
    foreach (cad_bin_spec_rows($r) as $row) {
        $specRowsHtml .= '<tr><th>' . cad_h($row[0]) . '</th><td>' . cad_h($row[1]) . '</td></tr>';
    }
    $h .= '<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="bin-spec"><tbody>' . $specRowsHtml . '</tbody></table></section></div>' . $finalPanels . '</div></form></div>';
    $h .= '<script type="application/json" id="bin-data">' . json_encode(cad_bin_preview_payload($r), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    $h .= cad_bin_page_js();
    $h .= cad_autoname_js();
    $h .= cad_job_progress_js();
    cad_layout('Gridfinity Bin Generator', $h, $user, '/bin');
}

function cad_bin_format_compartment(array $z): string {
    $w = cad_bin_fmt((float)($z['w'] ?? 0.0), 1);
    $d = cad_bin_fmt((float)($z['d'] ?? 0.0), 1);
    $vol = (float)($z['volume_ml'] ?? 0.0);
    $volStr = cad_bin_fmt($vol, $vol < 10.0 ? 1 : 0) . ' ml';
    $shape = (string)($z['shape'] ?? 'rect');
    if ($shape === 'rect') {
        return $w . ' × ' . $d . ' mm (' . $volStr . ')';
    }
    $area = cad_bin_fmt((float)($z['area'] ?? 0.0), 0);
    $label = $shape === 'triangle' ? 'Triangle' : 'Polygon';
    return $label . ', ' . $w . ' × ' . $d . ' mm bounds · ' . $area . ' mm² (' . $volStr . ')';
}

function cad_bin_spec_rows(array $r): array {
    $s = $r['spec'];
    $vol = (float)$s['volume_ml'];
    $rows = [
        ['Grid', $s['grid_x'] . ' × ' . $s['grid_y']],
        ['Outer size', cad_bin_fmt((float)$s['W'], 1) . ' × ' . cad_bin_fmt((float)$s['D'], 1) . ' mm'],
        ['Height to rim', cad_bin_fmt((float)$s['H'], 1) . ' mm (' . cad_bin_fmt((float)$s['height_u'], 2) . 'U)'],
        ['Overall height', cad_bin_fmt((float)$s['top'], 1) . ' mm' . ($s['lip'] ? ' (with 4.4 mm lip)' : '')],
        ['Inside floor', cad_bin_fmt((float)$s['floor_z'], 1) . ' mm above the bottom'],
        ['Inside depth', cad_bin_fmt((float)$s['inner_h'], 1) . ' mm'],
        ['Layout', cad_bin_layout_label($s)],
        ['Compartments', (string)$s['count']],
        ['Inside bottom fillet', $s['fillet'] > 0 ? cad_bin_fmt((float)$s['fillet'], 1) . ' mm' : 'off'],
        ['Vertical corner radius', $s['corner_r'] > 0 ? cad_bin_fmt((float)$s['corner_r'], 1) . ' mm' : 'off'],
        ['Approx. capacity', cad_bin_fmt($vol, $vol < 10.0 ? 1 : 0) . ' ml'],
    ];
    if (!empty($s['lift']['handle'])) {
        $hd = $s['lift']['handle'];
        $rows[] = ['Center handle', 'Along ' . strtoupper($hd['axis']) . ', ' . cad_bin_fmt((float)$hd['thickness']) . ' mm thick, top ' . ((float)$hd['below'] > 0 ? cad_bin_fmt((float)$hd['below']) . ' mm below the rim' : 'flush with the rim') . ', ' . cad_bin_fmt((float)$hd['gap']) . ' mm finger gap' . ($hd['merged'] ? ', merged with divider' : '')];
    }
    if (!empty($s['lift']['notch'])) {
        $nd = $s['lift']['notch'];
        $rows[] = ['Finger notches', cad_bin_fmt((float)$nd['width']) . ' × ' . cad_bin_fmt((float)$nd['depth']) . ' mm on the ' . ($nd['axis'] === 'x' ? 'left and right' : 'front and back') . ' walls'];
    }
    if (!empty($s['overhang'])) {
        $o = $s['overhang'];
        $rows[] = ['Overhang', ucfirst(cad_bin_overhang_label($o))];
        $rows[] = ['Upper size with overhang', cad_bin_fmt($s['W'] + $o['left'] + $o['right'], 1) . ' × ' . cad_bin_fmt($s['D'] + $o['front'] + $o['back'], 1) . ' mm'];
        $rows[] = ['Overhang underside', 'Slopes from 4.75 mm to ' . cad_bin_fmt((float)$s['overhang_end'], 1) . ' mm above the bottom'];
    }
    $sizes = $s['sizes'] ?? [];
    $limit = 12;
    foreach (array_slice($sizes, 0, $limit) as $i => $z) {
        $rows[] = ['Compartment ' . ($i + 1), cad_bin_format_compartment($z)];
    }
    if (count($sizes) > $limit) {
        $rows[] = ['…', (count($sizes) - $limit) . ' more (' . count($sizes) . ' total)'];
    }
    if ($s['magnets'] !== 'none') {
        $rows[] = ['Magnet holes', (string)$s['magnet_count']];
    }
    return $rows;
}

function cad_bin_preview_payload(array $r): array {
    $s = $r['spec'];
    $keep = ['grid_x', 'grid_y', 'W', 'D', 'H', 'top', 'lip', 'lip_h', 'wall', 'floor', 'floor_z', 'inner_h', 'divider', 'div_top', 'divider_height', 'fillet', 'corner_r', 'compartments', 'bands', 'count', 'sizes', 'volume_ml', 'inner', 'layout', 'magnet_count', 'magnets', 'label_tab', 'scoop', 'height_u', 'min_width', 'overhang', 'overhang_end', 'overhang_inner_end', 'overhang_straight'];
    return ['ok' => $r['ok'], 'errors' => $r['errors'], 'warnings' => $r['warnings'], 'spec' => array_intersect_key($s, array_flip($keep)), 'layout_label' => cad_bin_layout_label($s), 'spec_rows' => cad_bin_spec_rows($r), 'autoname' => cad_autoname_payload(cad_bin_autoname($s))];
}

function cad_bin_page_js(): string {
    return <<<'JS'
<script>
(function () {
  var form = document.getElementById('bin-form');
  var dataEl = document.getElementById('bin-data');
  if (!form || !dataEl) return;
  var state = JSON.parse(dataEl.textContent);
  var timer = null;
  function fmt(v, d) { d = d === undefined ? 1 : d; return (Math.round(v * Math.pow(10, d)) / Math.pow(10, d)).toString(); }
  function draw(p) {
    var s = p.spec;
    var svg = document.getElementById('bin-svg');
    if (!svg || !s) return;
    var W = s.W, D = s.D;
    var ov = s.overhang || { front: 0, back: 0, left: 0, right: 0 };
    var OW = W + ov.left + ov.right, OD = D + ov.front + ov.back;
    var k = s.overhang ? Math.min(300 / OW, 300 / OD) : Math.min(300 / W, 300 / D);
    var pad = 16;
    var topW = (s.overhang ? OW : W) * k + pad * 2;
    var secW = 300;
    var width = topW + secW + 20;
    var height = Math.max((s.overhang ? OD : D) * k + pad * 2, 260);
    function TX(x) { return pad + (x + W / 2 + ov.left) * k; }
    function TY(y) { return pad + (D / 2 + ov.back - y) * k; }
    var out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + width + ' ' + height + '" width="100%" style="max-width:' + width + 'px">';
    if (s.overhang) {
      out += '<rect x="' + TX(-W / 2 - ov.left) + '" y="' + TY(D / 2 + ov.back) + '" width="' + OW * k + '" height="' + OD * k + '" rx="' + 3.75 * k + '" fill="#d9dde3" stroke="#333"/>';
    } else {
      out += '<rect x="' + TX(-W / 2) + '" y="' + TY(D / 2) + '" width="' + W * k + '" height="' + D * k + '" rx="' + 3.75 * k + '" fill="#d9dde3" stroke="#333"/>';
    }
    var inner = s.inner;
    (s.compartments || []).forEach(function (c, i) {
      var pts = c.map(function (q) { return TX(q[0]) + ',' + TY(q[1]); }).join(' ');
      out += '<polygon points="' + pts + '" fill="' + (i % 2 ? '#f4f7fb' : '#ffffff') + '" stroke="#8aa" stroke-width="0.6"/>';
    });
    (s.bands || []).forEach(function (b) {
      var pts = b.poly.map(function (q) { return TX(q[0]) + ',' + TY(q[1]); }).join(' ');
      out += '<polygon points="' + pts + '" fill="#6b7280"/>';
    });
    if (s.overhang) {
      out += '<rect x="' + TX(-W / 2) + '" y="' + TY(D / 2) + '" width="' + W * k + '" height="' + D * k + '" rx="' + 3.75 * k + '" fill="none" stroke="#c2410c" stroke-width="1.2" stroke-dasharray="4 3"><title>Standard Gridfinity footprint</title></rect>';
    }
    out += '<text x="' + (topW / 2) + '" y="' + (height - 2) + '" text-anchor="middle" font-size="11" fill="#444">Top view, front at bottom</text>';
    // side section
    var sx = topW + 20;
    var total = s.top;
    var ks = Math.min(260 / (s.overhang ? OW : W), 200 / Math.max(total, 10));
    var base = height - 36;
    function SX(x) { return sx + 16 + (x + W / 2 + ov.left) * ks; }
    function SZ(z) { return base - z * ks; }
    if (s.overhang) {
      var oe = s.overhang_end;
      out += '<polygon points="' + [[-W / 2, 4.75], [W / 2, 4.75], [W / 2 + ov.right, oe], [W / 2 + ov.right, s.H], [-W / 2 - ov.left, s.H], [-W / 2 - ov.left, oe]].map(function (q) { return SX(q[0]) + ',' + SZ(q[1]); }).join(' ') + '" fill="#d9dde3" stroke="#333"/>';
    } else {
      out += '<polygon points="' + SX(-W / 2) + ',' + SZ(4.75) + ' ' + SX(W / 2) + ',' + SZ(4.75) + ' ' + SX(W / 2) + ',' + SZ(s.H) + ' ' + SX(-W / 2) + ',' + SZ(s.H) + '" fill="#d9dde3" stroke="#333"/>';
    }
    out += '<rect x="' + SX(-W / 2 + 3) + '" y="' + SZ(4.75) + '" width="' + (W - 6) * ks + '" height="' + 4.75 * ks + '" fill="#c3c9d2" stroke="#333"/>';
    var iw = s.wall;
    if (s.overhang) {
      var maxOv = Math.max(ov.front, ov.back, ov.left, ov.right);
      var f0 = Math.min(1, (s.floor_z - 4.75) / maxOv);
      var endZ = s.overhang_inner_end;
      var straightZ = s.overhang_straight;
      var cavity = [[-W / 2 + iw - ov.left * f0, s.floor_z], [W / 2 - iw + ov.right * f0, s.floor_z], [W / 2 - iw + ov.right * f0, straightZ], [W / 2 - iw + ov.right, endZ], [W / 2 - iw + ov.right, s.top], [-W / 2 + iw - ov.left, s.top], [-W / 2 + iw - ov.left, endZ], [-W / 2 + iw - ov.left * f0, straightZ]];
      out += '<polygon points="' + cavity.map(function (q) { return SX(q[0]) + ',' + SZ(q[1]); }).join(' ') + '" fill="#fff" stroke="#8aa"/>';
    } else {
      out += '<rect x="' + SX(-W / 2 + iw) + '" y="' + SZ(s.top) + '" width="' + (W - 2 * iw) * ks + '" height="' + (s.top - s.floor_z) * ks + '" fill="#fff" stroke="#8aa"/>';
    }
    if (s.lip) {
      out += '<rect x="' + SX(-W / 2 - ov.left) + '" y="' + SZ(s.top) + '" width="' + iw * ks + '" height="' + 4.4 * ks + '" fill="#b8c0cc" stroke="#333"/>';
      out += '<rect x="' + SX(W / 2 - iw + ov.right) + '" y="' + SZ(s.top) + '" width="' + iw * ks + '" height="' + 4.4 * ks + '" fill="#b8c0cc" stroke="#333"/>';
    }
    // dividers crossed by the section line y = 0, drawn as vertical bars if a vertical divider... show horizontal divider cut: draw bands that cross y=0
    (s.bands || []).forEach(function (b) {
      var xs = [];
      var poly = b.poly;
      for (var i = 0; i < poly.length; i++) {
        var a = poly[i], c = poly[(i + 1) % poly.length];
        if ((a[1] > 0) !== (c[1] > 0)) {
          var t = (0 - a[1]) / (c[1] - a[1]);
          xs.push(a[0] + (c[0] - a[0]) * t);
        }
      }
      if (b.kind === 'h') { xs = [Math.min.apply(null, poly.map(function (q) { return q[0]; })), Math.max.apply(null, poly.map(function (q) { return q[0]; }))]; }
      if (xs.length >= 2) {
        var x0 = Math.min.apply(null, xs), x1 = Math.max.apply(null, xs);
        if (b.kind === 'h') { x0 = -W / 2 + iw - ov.left; x1 = W / 2 - iw + ov.right; }
        out += '<rect x="' + SX(x0) + '" y="' + SZ(s.div_top) + '" width="' + Math.max(1, (x1 - x0) * ks) + '" height="' + (s.div_top - s.floor_z) * ks + '" fill="#6b7280"/>';
      }
    });
    // fillet arcs at floor corners
    if (s.fillet > 0) {
      var r = s.fillet;
      var fz = s.floor_z;
      var xl = -W / 2 + iw, xr = W / 2 - iw;
      if (s.overhang) {
        var ff = Math.min(1, (s.floor_z - 4.75) / Math.max(ov.front, ov.back, ov.left, ov.right));
        xl -= ov.left * ff; xr += ov.right * ff;
      }
      out += '<path d="M ' + SX(xl) + ' ' + SZ(fz + r) + ' Q ' + SX(xl) + ' ' + SZ(fz) + ' ' + SX(xl + r) + ' ' + SZ(fz) + '" fill="none" stroke="#c2410c" stroke-width="2"/>';
      out += '<path d="M ' + SX(xr) + ' ' + SZ(fz + r) + ' Q ' + SX(xr) + ' ' + SZ(fz) + ' ' + SX(xr - r) + ' ' + SZ(fz) + '" fill="none" stroke="#c2410c" stroke-width="2"/>';
    }
    out += '<text x="' + (sx + secW / 2) + '" y="' + (height - 2) + '" text-anchor="middle" font-size="11" fill="#444">Side section: ' + fmt(s.H) + ' mm rim' + (s.lip ? ', ' + fmt(s.top) + ' mm with lip' : '') + '</text>';
    out += '</svg>';
    svg.innerHTML = out;

    function esc(v) {
      return String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }
    function fmtComp(z) {
      var vol = z.volume_ml !== undefined ? z.volume_ml : (z.area * (s.H - s.floor_z)) / 1000;
      var volStr = fmt(vol, vol < 10 ? 1 : 0) + ' ml';
      var shape = z.shape || 'rect';
      if (shape === 'rect') return fmt(z.w) + ' × ' + fmt(z.d) + ' mm (' + volStr + ')';
      var label = shape === 'triangle' ? 'Triangle' : 'Polygon';
      return label + ', ' + fmt(z.w) + ' × ' + fmt(z.d) + ' mm bounds · ' + fmt(z.area, 0) + ' mm² (' + volStr + ')';
    }
    var tb = document.querySelector('#bin-spec tbody');
    if (tb) {
      var rows = Array.isArray(p.spec_rows) ? p.spec_rows : null;
      if (!rows) {
        rows = [
          ['Grid', s.grid_x + ' × ' + s.grid_y],
          ['Outer size', fmt(W) + ' × ' + fmt(D) + ' mm'],
          ['Height to rim', fmt(s.H) + ' mm (' + fmt(s.height_u, 2) + 'U)'],
          ['Overall height', fmt(s.top) + ' mm' + (s.lip ? ' (with 4.4 mm lip)' : '')],
          ['Inside floor', fmt(s.floor_z) + ' mm above the bottom'],
          ['Inside depth', fmt(s.H - s.floor_z) + ' mm'],
          ['Layout', p.layout_label],
          ['Compartments', String(s.count)],
          ['Inside bottom fillet', s.fillet > 0 ? fmt(s.fillet) + ' mm' : 'off'],
          ['Vertical corner radius', s.corner_r > 0 ? fmt(s.corner_r) + ' mm' : 'off'],
          ['Approx. capacity', fmt(s.volume_ml, s.volume_ml < 10 ? 1 : 0) + ' ml']
        ];
        (s.sizes || []).slice(0, 12).forEach(function (z, i) {
          rows.push(['Compartment ' + (i + 1), fmtComp(z)]);
        });
        if ((s.sizes || []).length > 12) rows.push(['…', (s.sizes.length - 12) + ' more (' + s.sizes.length + ' total)']);
        if (s.magnets !== 'none') rows.push(['Magnet holes', String(s.magnet_count)]);
      }
      tb.innerHTML = rows.map(function (r) { return '<tr><th>' + esc(r[0]) + '</th><td>' + esc(r[1]) + '</td></tr>'; }).join('');
    }
    var notes = document.getElementById('bin-live-notes');
    if (notes) {
      var msgs = (p.errors || []).concat(p.warnings || []);
      notes.innerHTML = msgs.map(function (m) { return '<p class="flash warn">' + esc(m) + '</p>'; }).join('');
    }
  }
  var reqSeq = 0;
  function refresh() {
    var seq = ++reqSeq;
    var fd = new FormData(form);
    fd.set('action', 'preview');
    var url = form.getAttribute('action') || window.location.pathname;
    fetch(url, { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (p) { if (seq === reqSeq && p && p.spec) draw(p); })
      .catch(function () {});
  }
  var rendered = false;
  function markStale() {
    if (!rendered) return;
    var img = document.getElementById('bin-render-img');
    var st = document.getElementById('bin-render-stale');
    if (img) img.style.opacity = '0.45';
    if (st) st.hidden = false;
  }
  window.addEventListener('cad-bin-preview', function (e) {
    var img = document.getElementById('bin-render-img');
    var st = document.getElementById('bin-render-stale');
    var hint = document.getElementById('bin-render-hint');
    if (!img || !e.detail || !e.detail.preview) return;
    img.hidden = false;
    img.style.opacity = '1';
    img.src = e.detail.preview + (e.detail.preview.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now();
    if (st) st.hidden = true;
    if (hint) hint.hidden = true;
    rendered = true;
  });
  var ovToggle = document.getElementById('bin-overhang-enabled');
  var ovFields = document.getElementById('bin-overhang-fields');
  function syncOverhang() {
    if (!ovToggle || !ovFields) return;
    ovFields.style.display = ovToggle.checked ? '' : 'none';
    Array.prototype.forEach.call(ovFields.querySelectorAll('input'), function (input) {
      input.disabled = !ovToggle.checked;
    });
  }
  if (ovToggle) ovToggle.addEventListener('change', syncOverhang);
  syncOverhang();

  form.addEventListener('input', function () { markStale(); clearTimeout(timer); timer = setTimeout(refresh, 250); });
  form.addEventListener('change', function () { markStale(); clearTimeout(timer); timer = setTimeout(refresh, 100); });
  draw(state);
})();
</script>
JS;
}
