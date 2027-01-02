<?php
/**
 * Gridfinity Baseplate Generator (/cad/gridfinity-plate).
 *
 * Builds a standard thin Gridfinity baseplate (open-bottom 4.65 mm socket
 * profile, 42 mm pitch) for a size in units or a space in mm, with optional
 * edge padding, and splits it into balanced tiles that fit the chosen printer.
 * Cuts fall on grid-cell boundaries; padding stays on the outer edges.
 *
 * Printer bed sizes (usable area for the main/left nozzle), from Bambu Lab:
 * - X2D: 256 x 256 mm, main nozzle. https://bambulab.com/en/x2d/specs
 *   ("Main Nozzle Printing: 256mm*256mm*260mm").
 * - H2D: 325 x 320 mm, left nozzle. Bambu Lab Wiki, "Maximum Printable/Processing
 *   Area of H2 Series Printers": https://wiki.bambulab.com/en/h2/manual/max-printable-area
 * - H2S: 340 x 320 mm. Same Bambu Lab Wiki page.
 * - H2C: 325 x 320 mm, left nozzle (full area 330 x 320 needs both nozzles).
 *   https://bambulab.com/en/h2c/specs and the same Wiki page.
 * - H3C: 330 x 320 mm. https://bambulab.com/en/h3c/specs ("330*320*325 mm").
 *   As of 2027-01-02 the H3C is the only H3-series model (no H3D/H3S released).
 *
 * Baseplate socket profile as in designs/packout-4drawer/generate_packout.py:
 * 0.7 mm bottom chamfer, 1.8 mm straight, 2.15 mm top chamfer (4.65 mm).
 *
 * Usage: php generate_gridfinity_plate.php generator-params.json output-dir [basename]
 *   writes <basename>.json (master), <basename>-tile-<label>.json for each tile,
 *   and tiles.json (tile layout, quantities).
 */
function cad_gp_dep(string $file, string $check): void {
    if (function_exists($check)) return;
    foreach ([__DIR__ . '/' . $file, '/var/www/html/config/' . $file, dirname(__DIR__, 2) . '/public/config/' . $file] as $p) {
        if (is_file($p)) {
            require_once $p;
            if (function_exists($check)) return;
        }
    }
    throw new RuntimeException('Required generator file ' . $file . ' was not found.');
}
cad_gp_dep('size_labels.php', 'cad_label_commands');

const CAD_GP_PITCH = 42.0;
const CAD_GP_SOCKET_H = 4.65;
const CAD_GP_FLOOR = 2.4;       // solid floor for magnet baseplates (2 mm magnet + 0.4 mm)
const CAD_GP_MAG_D = 6.0;
const CAD_GP_MAG_DEPTH = 2.0;
const CAD_GP_MAG_OFF = 13.0;
const CAD_GP_SCREW_D = 3.0;
const CAD_GP_CORNER_R = 4.0;
const CAD_GP_TAB_LEN = 4.0;      // dovetail protrusion past the seam
const CAD_GP_TAB_NECK = 6.0;
const CAD_GP_TAB_HEAD = 10.0;
const CAD_GP_MAX_UNITS = 40;

function cad_gp_mm(float $v): string { return cad_label_mm($v); }
function cad_gp_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    if (str_contains($s, '.')) $s = rtrim(rtrim($s, '0'), '.');
    return ($s === '-0' || $s === '') ? '0' : $s;
}
function cad_gp_bool(array $in, string $key, bool $default): bool {
    if (!array_key_exists($key, $in)) return $default;
    $v = $in[$key];
    if (is_array($v)) $v = end($v);
    if (is_bool($v)) return $v;
    return !in_array((string)$v, ['0', '', 'false', 'off'], true);
}
function cad_gp_num(mixed $v, float $default): float {
    if (is_string($v)) $v = trim(str_replace(',', '.', $v));
    if ($v === null || $v === '' || is_array($v) || !is_numeric($v)) return $default;
    return (float)$v;
}
function cad_gp_str(array $in, string $key, string $default): string {
    $v = $in[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/** Printers: usable bed X x Y in mm. Sources in the file header. */
function cad_gp_printers(): array {
    return [
        'x2d' => ['label' => 'Bambu Lab X2D (256 × 256 mm, main nozzle)', 'x' => 256.0, 'y' => 256.0],
        'h2d' => ['label' => 'Bambu Lab H2D (325 × 320 mm)', 'x' => 325.0, 'y' => 320.0],
        'h2s' => ['label' => 'Bambu Lab H2S (340 × 320 mm)', 'x' => 340.0, 'y' => 320.0],
        'h2c' => ['label' => 'Bambu Lab H2C (325 × 320 mm, left nozzle)', 'x' => 325.0, 'y' => 320.0],
        'h3c' => ['label' => 'Bambu Lab H3C (330 × 320 mm)', 'x' => 330.0, 'y' => 320.0],
        'custom' => ['label' => 'Custom bed size', 'x' => 256.0, 'y' => 256.0],
    ];
}

function cad_gp_defaults(): array {
    return [
        'size_mode' => 'units', 'grid_x' => 10, 'grid_y' => 8, 'space_x' => 420.0, 'space_y' => 336.0,
        'pad_mode' => 'none', 'pad_left' => 0.0, 'pad_right' => 0.0, 'pad_front' => 0.0, 'pad_back' => 0.0,
        'center' => true,
        'style' => 'thin', 'magnets' => false, 'screws' => false,
        'printer' => 'x2d', 'bed_x' => 256.0, 'bed_y' => 256.0, 'margin' => 5.0,
        'joints' => 'none', 'joint_clearance' => 0.2,
        'tile_labels' => true,
    ];
}

function cad_gp_col_letter(int $i): string {
    $s = '';
    $i++;
    while ($i > 0) { $i--; $s = chr(65 + $i % 26) . $s; $i = intdiv($i, 26); }
    return $s;
}

/** Balanced split of $n cells into $k parts (sizes differ by at most 1, larger parts toward the middle). */
function cad_gp_balanced(int $n, int $k): array {
    $base = intdiv($n, $k);
    $rem = $n % $k;
    $parts = array_fill(0, $k, $base);
    // Place the larger parts in the middle first.
    $order = [];
    for ($i = 0; $i < $k; $i++) $order[] = $i;
    $mid = ($k - 1) / 2;
    usort($order, fn($a, $b) => (abs($a - $mid) <=> abs($b - $mid)) ?: ($a <=> $b));
    for ($i = 0; $i < $rem; $i++) $parts[$order[$i]]++;
    return $parts;
}

/**
 * Split one axis. Returns ['parts' => cell counts, 'k' => count] or null.
 * $extraMale: dovetail protrusion added on each internal seam side (male side only grows, but
 * the neighbouring female tile keeps its seam edge, so only male tiles grow; use the max).
 */
function cad_gp_split_axis(int $n, float $padLo, float $padHi, float $usable, float $tabExtra): ?array {
    for ($k = 1; $k <= $n; $k++) {
        $parts = cad_gp_balanced($n, $k);
        $ok = true;
        foreach ($parts as $i => $c) {
            if ($c < 1) { $ok = false; break; }
            $size = $c * CAD_GP_PITCH;
            if ($i === 0) $size += $padLo;
            if ($i === $k - 1) $size += $padHi;
            if ($i > 0) $size += $tabExtra;
            if ($i < $k - 1) $size += $tabExtra;
            if ($size > $usable + 1e-6) { $ok = false; break; }
        }
        if ($ok) return ['parts' => $parts, 'k' => $k];
    }
    return null;
}

function cad_gp_resolve(array $in): array {
    $d = cad_gp_defaults();
    $errors = [];
    $warnings = [];
    $s = [];
    $mode = cad_gp_str($in, 'size_mode', $d['size_mode']);
    if (!in_array($mode, ['units', 'space'], true)) $mode = 'units';
    $s['size_mode'] = $mode;
    $padMode = cad_gp_str($in, 'pad_mode', $d['pad_mode']);
    if (!in_array($padMode, ['none', 'fill', 'manual'], true)) $padMode = 'none';
    $center = cad_gp_bool($in, 'center', $d['center']);
    $s['center'] = $center;
    $pads = [];
    foreach (['pad_left', 'pad_right', 'pad_front', 'pad_back'] as $k) {
        $v = cad_gp_num($in[$k] ?? null, 0.0);
        if ($v < 0 || $v > 200) { $errors[] = 'Padding must be between 0 and 200 mm.'; $v = max(0.0, min(200.0, $v)); }
        $pads[$k] = $v;
    }
    $spaceX = cad_gp_num($in['space_x'] ?? null, $d['space_x']);
    $spaceY = cad_gp_num($in['space_y'] ?? null, $d['space_y']);
    $s['space_x'] = $spaceX;
    $s['space_y'] = $spaceY;

    if ($mode === 'units') {
        $gx = (int)round(cad_gp_num($in['grid_x'] ?? null, $d['grid_x']));
        $gy = (int)round(cad_gp_num($in['grid_y'] ?? null, $d['grid_y']));
        if ($gx < 1 || $gy < 1 || $gx > CAD_GP_MAX_UNITS || $gy > CAD_GP_MAX_UNITS) {
            $errors[] = 'Grid width and depth must be 1 to ' . CAD_GP_MAX_UNITS . ' units.';
            $gx = max(1, min(CAD_GP_MAX_UNITS, $gx));
            $gy = max(1, min(CAD_GP_MAX_UNITS, $gy));
        }
        if ($padMode === 'fill') $padMode = 'manual';
    } else {
        if ($spaceX < 42 || $spaceY < 42 || $spaceX > 3000 || $spaceY > 3000) {
            $errors[] = 'The space size must be 42 to 3000 mm on each side.';
            $spaceX = max(42.0, min(3000.0, $spaceX));
            $spaceY = max(42.0, min(3000.0, $spaceY));
        }
        if ($padMode === 'none') $padMode = 'fill';
        $availX = $spaceX - ($padMode === 'manual' ? $pads['pad_left'] + $pads['pad_right'] : 0.0);
        $availY = $spaceY - ($padMode === 'manual' ? $pads['pad_front'] + $pads['pad_back'] : 0.0);
        $gx = (int)floor($availX / CAD_GP_PITCH + 1e-9);
        $gy = (int)floor($availY / CAD_GP_PITCH + 1e-9);
        if ($gx < 1 || $gy < 1) {
            $errors[] = 'The space is too small for one 42 mm Gridfinity cell after padding.';
            $gx = max(1, $gx); $gy = max(1, $gy);
        }
        if ($gx > CAD_GP_MAX_UNITS || $gy > CAD_GP_MAX_UNITS) {
            $errors[] = 'The largest grid is ' . CAD_GP_MAX_UNITS . ' units per side.';
            $gx = min($gx, CAD_GP_MAX_UNITS); $gy = min($gy, CAD_GP_MAX_UNITS);
        }
    }
    $s['grid_x'] = $gx;
    $s['grid_y'] = $gy;
    $s['pad_mode'] = $padMode;

    if ($padMode === 'none') {
        $pads = ['pad_left' => 0.0, 'pad_right' => 0.0, 'pad_front' => 0.0, 'pad_back' => 0.0];
    } elseif ($padMode === 'fill') {
        // Fill the space: the leftover is padding.
        $ex = max(0.0, $spaceX - $gx * CAD_GP_PITCH);
        $ey = max(0.0, $spaceY - $gy * CAD_GP_PITCH);
        if ($center) {
            $pads = ['pad_left' => $ex / 2, 'pad_right' => $ex / 2, 'pad_front' => $ey / 2, 'pad_back' => $ey / 2];
        } else {
            $pads = ['pad_left' => 0.0, 'pad_right' => $ex, 'pad_front' => 0.0, 'pad_back' => $ey];
        }
    } elseif ($mode === 'space') {
        // Manual padding inside the space; leftover goes to the opposite side or is split when centred.
        $ex = $spaceX - $gx * CAD_GP_PITCH - $pads['pad_left'] - $pads['pad_right'];
        $ey = $spaceY - $gy * CAD_GP_PITCH - $pads['pad_front'] - $pads['pad_back'];
        if ($ex < -1e-6 || $ey < -1e-6) {
            $errors[] = 'The padding plus the grid is larger than the space.';
        } else {
            if ($center) {
                $pads['pad_left'] += $ex / 2; $pads['pad_right'] += $ex / 2;
                $pads['pad_front'] += $ey / 2; $pads['pad_back'] += $ey / 2;
            } else {
                $pads['pad_right'] += max(0.0, $ex);
                $pads['pad_back'] += max(0.0, $ey);
            }
        }
    } else {
        // Units with manual padding; centring evens out opposite sides.
        if ($center && ($pads['pad_left'] + $pads['pad_right']) > 0) {
            $t = ($pads['pad_left'] + $pads['pad_right']) / 2;
            $pads['pad_left'] = $pads['pad_right'] = $t;
        }
        if ($center && ($pads['pad_front'] + $pads['pad_back']) > 0) {
            $t = ($pads['pad_front'] + $pads['pad_back']) / 2;
            $pads['pad_front'] = $pads['pad_back'] = $t;
        }
    }
    foreach ($pads as $k => $v) $s[$k] = round($v, 3);
    $s['W'] = round($gx * CAD_GP_PITCH + $s['pad_left'] + $s['pad_right'], 3);
    $s['D'] = round($gy * CAD_GP_PITCH + $s['pad_front'] + $s['pad_back'], 3);

    $style = cad_gp_str($in, 'style', 'thin');
    if (!in_array($style, ['thin', 'magnet'], true)) $style = 'thin';
    $s['magnets'] = cad_gp_bool($in, 'magnets', false);
    $s['screws'] = cad_gp_bool($in, 'screws', false);
    if (($s['magnets'] || $s['screws']) && $style === 'thin') {
        $style = 'magnet';
        $warnings[] = 'Magnet or screw holes need a solid floor, so the magnet baseplate style (2.4 mm floor) is used.';
    }
    $s['style'] = $style;
    $s['floor'] = $style === 'magnet' ? CAD_GP_FLOOR : 0.0;
    $s['H'] = CAD_GP_SOCKET_H + $s['floor'];

    $printers = cad_gp_printers();
    $printer = cad_gp_str($in, 'printer', 'x2d');
    if (!isset($printers[$printer])) $printer = 'x2d';
    $s['printer'] = $printer;
    if ($printer === 'custom') {
        $bx = cad_gp_num($in['bed_x'] ?? null, 256.0);
        $by = cad_gp_num($in['bed_y'] ?? null, 256.0);
        if ($bx < 60 || $by < 60 || $bx > 1000 || $by > 1000) {
            $errors[] = 'Custom bed size must be 60 to 1000 mm on each side.';
            $bx = max(60.0, min(1000.0, $bx)); $by = max(60.0, min(1000.0, $by));
        }
        $s['bed_x'] = $bx; $s['bed_y'] = $by;
    } else {
        $s['bed_x'] = $printers[$printer]['x'];
        $s['bed_y'] = $printers[$printer]['y'];
    }
    $s['printer_label'] = $printers[$printer]['label'];
    $margin = cad_gp_num($in['margin'] ?? null, 5.0);
    if ($margin < 0 || $margin > 40) { $errors[] = 'The bed safety margin must be 0 to 40 mm.'; $margin = max(0.0, min(40.0, $margin)); }
    $s['margin'] = $margin;
    $joints = cad_gp_str($in, 'joints', 'none');
    if (!in_array($joints, ['none', 'dovetail'], true)) $joints = 'none';
    $s['joints'] = $joints;
    $jc = cad_gp_num($in['joint_clearance'] ?? null, 0.2);
    if ($jc < 0 || $jc > 0.6) { $errors[] = 'The dovetail clearance must be 0 to 0.6 mm per side.'; $jc = max(0.0, min(0.6, $jc)); }
    $s['joint_clearance'] = $jc;
    $s['tile_labels'] = cad_gp_bool($in, 'tile_labels', true);

    // Usable bed: bed minus the safety margin. Try both bed orientations.
    $tab = $joints === 'dovetail' ? CAD_GP_TAB_LEN + $jc : 0.0;
    $best = null;
    foreach ([[$s['bed_x'], $s['bed_y'], false], [$s['bed_y'], $s['bed_x'], true]] as [$bx, $by, $rot]) {
        $ux = $bx - $margin;
        $uy = $by - $margin;
        $sx = cad_gp_split_axis($gx, $s['pad_left'], $s['pad_right'], $ux, $tab);
        $sy = cad_gp_split_axis($gy, $s['pad_front'], $s['pad_back'], $uy, $tab);
        if ($sx === null || $sy === null) continue;
        $count = $sx['k'] * $sy['k'];
        if ($best === null || $count < $best['count']) {
            $best = ['count' => $count, 'cols' => $sx['parts'], 'rows' => $sy['parts'], 'rot' => $rot, 'ux' => $ux, 'uy' => $uy];
        }
    }
    $s['fits'] = $best !== null;
    if ($best === null) {
        $errors[] = 'Even a single cell with its padding does not fit the usable bed (' . cad_gp_fmt($s['bed_x'] - $margin, 1) . ' × ' . cad_gp_fmt($s['bed_y'] - $margin, 1) . ' mm). Reduce the padding or the margin, or pick a larger printer.';
        $best = ['count' => $gx * $gy, 'cols' => array_fill(0, $gx, 1), 'rows' => array_fill(0, $gy, 1), 'rot' => false, 'ux' => $s['bed_x'] - $margin, 'uy' => $s['bed_y'] - $margin];
    }
    $s['bed_rotated'] = $best['rot'];
    $s['usable_x'] = $best['ux'];
    $s['usable_y'] = $best['uy'];
    $s['cols'] = $best['cols'];
    $s['rows'] = $best['rows'];   // front to back

    // Tile geometry in plate coordinates: origin at the plate centre, +Y toward the back.
    $x0 = -$s['W'] / 2;
    $y0 = -$s['D'] / 2;
    $tiles = [];
    $cy0 = 0;
    $yStart = $y0 + $s['pad_front'];
    $rowY = [];
    $acc = 0;
    foreach ($s['rows'] as $r) { $rowY[] = $acc; $acc += $r; }
    $colX = [];
    $acc = 0;
    foreach ($s['cols'] as $c) { $colX[] = $acc; $acc += $c; }
    $nCols = count($s['cols']);
    $nRows = count($s['rows']);
    foreach ($s['rows'] as $ri => $rc) {
        foreach ($s['cols'] as $ci => $cc) {
            $gxStart = $colX[$ci];
            $gyStart = $rowY[$ri];
            $left = $ci === 0;
            $right = $ci === $nCols - 1;
            $front = $ri === 0;
            $back = $ri === $nRows - 1;
            $tx0 = $x0 + $s['pad_left'] + $gxStart * CAD_GP_PITCH - ($left ? $s['pad_left'] : 0.0);
            $tx1 = $x0 + $s['pad_left'] + ($gxStart + $cc) * CAD_GP_PITCH + ($right ? $s['pad_right'] : 0.0);
            $ty0 = $y0 + $s['pad_front'] + $gyStart * CAD_GP_PITCH - ($front ? $s['pad_front'] : 0.0);
            $ty1 = $y0 + $s['pad_front'] + ($gyStart + $rc) * CAD_GP_PITCH + ($back ? $s['pad_back'] : 0.0);
            // Male dovetails on the right and back seams (they protrude past the seam).
            $maleR = $joints === 'dovetail' && !$right;
            $maleB = $joints === 'dovetail' && !$back;
            $w = $tx1 - $tx0 + ($maleR ? $tab : 0.0);
            $h = $ty1 - $ty0 + ($maleB ? $tab : 0.0);
            $label = cad_gp_col_letter($ci) . ($ri + 1);
            $tiles[] = [
                'label' => $label, 'col' => $ci, 'row' => $ri,
                'cx' => $cc, 'cy' => $rc, 'gx0' => $gxStart, 'gy0' => $gyStart,
                'x0' => $tx0, 'x1' => $tx1, 'y0' => $ty0, 'y1' => $ty1,
                'left' => $left, 'right' => $right, 'front' => $front, 'back' => $back,
                'male_right' => $maleR, 'male_back' => $maleB,
                'female_left' => $joints === 'dovetail' && !$left,
                'female_front' => $joints === 'dovetail' && !$front,
                'w' => round($w, 3), 'h' => round($h, 3),
                'fit' => ($w <= $best['ux'] + 1e-6 && $h <= $best['uy'] + 1e-6) || ($h <= $best['ux'] + 1e-6 && $w <= $best['uy'] + 1e-6),
            ];
        }
    }
    // Deduplicate tiles with the same shape, allowing a 180° turn in the plane
    // (a turned tile prints the same). Mirroring would turn the socket profile
    // upside down, so mirrored tiles stay separate. Underside label text is ignored:
    // each printed tile carries its group name (the first tile in the group).
    $desc = function (array $t, bool $turn) use ($s): string {
        $L = $t['left']; $R = $t['right']; $F = $t['front']; $B = $t['back'];
        $pl = (float)$s['pad_left']; $pr = (float)$s['pad_right']; $pf = (float)$s['pad_front']; $pb = (float)$s['pad_back'];
        $mr = $t['male_right']; $mb = $t['male_back']; $fl = $t['female_left']; $ff = $t['female_front'];
        if ($turn) {
            [$L, $R, $F, $B] = [$R, $L, $B, $F];
            [$pl, $pr, $pf, $pb] = [$pr, $pl, $pb, $pf];
            // After a 180° turn the male right tab is on the left edge, which no unturned tile has.
            [$mr, $mb, $fl, $ff] = [$fl, $ff, $mr, $mb];
            // handled below by comparing joint roles per edge
        }
        return '';
    };
    $sig = function (array $t, bool $turn) use ($s): string {
        $e = [
            'L' => [$t['left'], (float)$s['pad_left'], $t['female_left'] ? 'F' : '-'],
            'R' => [$t['right'], (float)$s['pad_right'], $t['male_right'] ? 'M' : '-'],
            'F' => [$t['front'], (float)$s['pad_front'], $t['female_front'] ? 'F' : '-'],
            'B' => [$t['back'], (float)$s['pad_back'], $t['male_back'] ? 'M' : '-'],
        ];
        if ($turn) {
            $e = ['L' => $e['R'], 'R' => $e['L'], 'F' => $e['B'], 'B' => $e['F']];
        }
        $parts = [$t['cx'] . 'x' . $t['cy']];
        foreach (['L', 'R', 'F', 'B'] as $k) {
            $parts[] = $k . ($e[$k][0] ? 'o' . cad_gp_fmt($e[$k][1], 3) : 'i') . $e[$k][2];
        }
        return implode('|', $parts);
    };
    $groups = [];   // key => group
    $keyOf = [];
    foreach ($tiles as $i => $t) {
        $k0 = $sig($t, false);
        $k1 = $sig($t, true);
        $found = null;
        foreach ($groups as $gk => $g) {
            if ($gk === $k0 || $gk === $k1 || $g['alt'] === $k0 || $g['alt'] === $k1) { $found = $gk; break; }
        }
        if ($found === null) {
            $groups[$k0] = ['name' => $t['label'], 'members' => [], 'first' => $i, 'alt' => $k1];
            $found = $k0;
        }
        $groups[$found]['members'][] = $t['label'];
        $tiles[$i]['group'] = $groups[$found]['name'];
        $tiles[$i]['turned'] = $sig($t, false) !== $found;
    }
    $s['tiles'] = $tiles;
    $s['groups'] = array_values($groups);
    $s['tile_count'] = count($tiles);
    $s['unique_count'] = count($groups);
    $s['all_fit'] = $s['fits'] && !in_array(false, array_column($tiles, 'fit'), true);
    if (count($groups) > 36) $errors[] = 'The split makes more than 36 different tiles, which is more than a Bambu Studio project can hold.';
    return ['ok' => !$errors, 'errors' => $errors, 'warnings' => $warnings, 'spec' => $s];
}

/** Dovetail tab positions along a seam, in plate coordinates, for the shared cells of two tiles. */
function cad_gp_tab_centers(array $s, array $t, string $edge): array {
    $out = [];
    if ($edge === 'right' || $edge === 'left') {
        for ($j = 0; $j < $t['cy']; $j++) {
            $cell = $t['gy0'] + $j;
            $out[] = -$s['D'] / 2 + $s['pad_front'] + ($cell + 0.5) * CAD_GP_PITCH;
        }
    } else {
        for ($i = 0; $i < $t['cx']; $i++) {
            $cell = $t['gx0'] + $i;
            $out[] = -$s['W'] / 2 + $s['pad_left'] + ($cell + 0.5) * CAD_GP_PITCH;
        }
    }
    return $out;
}

/**
 * Tile outline polygon, CCW, starting at the front-left corner.
 * Male dovetails protrude out of the tile on the right and back seams; female sockets cut in on the left and front seams.
 */
function cad_gp_tile_outline(array $s, array $t): array {
    $jc = (float)$s['joint_clearance'];
    $L = CAD_GP_TAB_LEN;
    $pts = [];
    $x0 = $t['x0']; $x1 = $t['x1']; $y0 = $t['y0']; $y1 = $t['y1'];
    // Front edge, left to right.
    $pts[] = [$x0, $y0];
    if ($t['female_front']) {
        foreach (cad_gp_tab_centers($s, $t, 'front') as $c) {
            $n = CAD_GP_TAB_NECK + 2 * $jc; $h = CAD_GP_TAB_HEAD + 2 * $jc; $l = $L + $jc;
            $pts[] = [$c - $n / 2, $y0];
            $pts[] = [$c - $h / 2, $y0 + $l];
            $pts[] = [$c + $h / 2, $y0 + $l];
            $pts[] = [$c + $n / 2, $y0];
        }
    }
    $pts[] = [$x1, $y0];
    // Right edge, front to back.
    if ($t['male_right']) {
        foreach (cad_gp_tab_centers($s, $t, 'right') as $c) {
            $n = CAD_GP_TAB_NECK; $h = CAD_GP_TAB_HEAD;
            $pts[] = [$x1, $c - $n / 2];
            $pts[] = [$x1 + $L, $c - $h / 2];
            $pts[] = [$x1 + $L, $c + $h / 2];
            $pts[] = [$x1, $c + $n / 2];
        }
    }
    $pts[] = [$x1, $y1];
    // Back edge, right to left.
    if ($t['male_back']) {
        foreach (array_reverse(cad_gp_tab_centers($s, $t, 'back')) as $c) {
            $n = CAD_GP_TAB_NECK; $h = CAD_GP_TAB_HEAD;
            $pts[] = [$c + $n / 2, $y1];
            $pts[] = [$c + $h / 2, $y1 + $L];
            $pts[] = [$c - $h / 2, $y1 + $L];
            $pts[] = [$c - $n / 2, $y1];
        }
    }
    $pts[] = [$x0, $y1];
    // Left edge, back to front.
    if ($t['female_left']) {
        foreach (array_reverse(cad_gp_tab_centers($s, $t, 'left')) as $c) {
            $n = CAD_GP_TAB_NECK + 2 * $jc; $h = CAD_GP_TAB_HEAD + 2 * $jc; $l = $L + $jc;
            $pts[] = [$x0, $c + $n / 2];
            $pts[] = [$x0 + $l, $c + $h / 2];
            $pts[] = [$x0 + $l, $c - $h / 2];
            $pts[] = [$x0, $c - $n / 2];
        }
    }
    return $pts;
}

/** Master plate commands (full plate). $tile null = master; otherwise cut to that tile and label it. */
function cad_gp_script(array $s, ?array $tile = null): array {
    $cmds = [];
    $add = function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_gp_mm';
    $W = (float)$s['W']; $D = (float)$s['D'];
    $gx = (int)$s['grid_x']; $gy = (int)$s['grid_y'];
    $floor = (float)$s['floor'];
    $H = (float)$s['H'];
    $body = 'Baseplate';
    $r = CAD_GP_CORNER_R;

    foreach ([
        'grid_x' => (string)$gx, 'grid_y' => (string)$gy,
        'plate_width' => $mm($W), 'plate_depth' => $mm($D), 'plate_height' => $mm($H),
        'pad_left' => $mm((float)$s['pad_left']), 'pad_right' => $mm((float)$s['pad_right']),
        'pad_front' => $mm((float)$s['pad_front']), 'pad_back' => $mm((float)$s['pad_back']),
    ] as $k => $v) {
        $add('parameters.add', ['name' => $k, 'expression' => $v, 'unit' => str_contains($v, 'mm') ? 'mm' : '']);
    }

    $add('sketch.create', ['plane' => 'XY', 'name' => 'Outer']);
    $add('sketch.rectangle.rounded', ['p0' => [$mm(-$W / 2), $mm(-$D / 2)], 'p1' => [$mm($W / 2), $mm($D / 2)], 'radius' => $mm($r)]);
    $add('sketch.finish', new stdClass());
    $add('solid.extrude', ['distance' => $mm($H), 'name' => 'Plate', 'body_name' => $body]);

    // Standard Gridfinity baseplate socket profile (open bottom for the thin style).
    $cx = -$W / 2 + (float)$s['pad_left'] + CAD_GP_PITCH / 2;
    $cy = -$D / 2 + (float)$s['pad_front'] + CAD_GP_PITCH / 2;
    $rr = function (string $name, float $z, float $size, float $rad) use ($add, $mm, $cx, $cy): void {
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
        $add('sketch.rectangle.rounded', [
            'p0' => [$mm($cx - $size / 2), $mm($cy - $size / 2)],
            'p1' => [$mm($cx + $size / 2), $mm($cy + $size / 2)],
            'radius' => $mm(max(0.2, $rad)),
        ]);
        $add('sketch.finish', new stdClass());
    };
    $bottomOpen = CAD_GP_PITCH - 2 * (0.7 + 2.15);   // 36.3
    $middleOpen = CAD_GP_PITCH - 2 * 2.15;           // 37.7
    $topOpen = CAD_GP_PITCH - 0.04;                  // 41.96
    $rBottom = $r - (0.7 + 2.15);                    // 1.15
    $rMiddle = $rBottom + 0.7;                       // 1.85
    $z0 = $floor;
    $secs = [
        ['sock0', $z0 - 0.2 > -0.2 && $floor > 0 ? $z0 - 0.2 : -0.2, $bottomOpen, $rBottom],
        ['sock1', $z0, $bottomOpen, $rBottom],
        ['sock2', $z0 + 0.7, $middleOpen, $rMiddle],
        ['sock3', $z0 + 0.7 + 1.8, $middleOpen, $rMiddle],
        ['sock4', $H, $topOpen, $r],
        ['sock5', $H + 0.3, $topOpen, $r],
    ];
    if ($floor <= 0.0) {
        // Open bottom: the straight drop is already cut; start the loft at the bottom.
        $secs[0][1] = -0.2;
    }
    foreach ($secs as [$n, $z, $size, $rad]) $rr($n, (float)$z, (float)$size, (float)$rad);
    $add('solid.loft', ['sections' => array_map(fn($x) => ['sketch' => $x[0]], $secs), 'operation' => 'cut', 'targets' => [$body], 'name' => 'SocketCut']);
    if ($gx * $gy > 1) {
        $add('solid.pattern.rectangular', ['features' => ['SocketCut'], 'dir1' => [1, 0, 0], 'count1' => $gx, 'spacing1' => '42 mm', 'dir2' => [0, 1, 0], 'count2' => $gy, 'spacing2' => '42 mm', 'name' => 'SocketPattern']);
    }

    if (($s['magnets'] || $s['screws']) && $floor > 0) {
        // Four holes per cell at +/-13 mm from the cell centre (Gridfinity standard).
        // The four holes of the first cell are cut once, then patterned across the grid.
        $fx = -$W / 2 + (float)$s['pad_left'] + 0.5 * CAD_GP_PITCH;
        $fy = -$D / 2 + (float)$s['pad_front'] + 0.5 * CAD_GP_PITCH;
        $corners = [[-1, -1], [-1, 1], [1, -1], [1, 1]];
        $holeSet = function (string $prefix, float $dia, float $depth) use ($add, $mm, $fx, $fy, $corners, $gx, $gy, $body): void {
            $names = [];
            foreach ($corners as $i => [$sx, $sy]) {
                $n = $prefix . ($i + 1);
                $names[] = $n;
                $add('solid.cylinder', ['diameter' => $mm($dia), 'height' => $mm($depth), 'base' => [$mm($fx + $sx * CAD_GP_MAG_OFF), $mm($fy + $sy * CAD_GP_MAG_OFF), $mm(-0.01)], 'operation' => 'cut', 'targets' => [$body], 'name' => $n]);
            }
            if ($gx * $gy > 1) {
                $add('solid.pattern.rectangular', ['features' => $names, 'dir1' => [1, 0, 0], 'count1' => $gx, 'spacing1' => '42 mm', 'dir2' => [0, 1, 0], 'count2' => $gy, 'spacing2' => '42 mm', 'name' => $prefix . 'Pattern']);
            }
        };
        if ($s['magnets']) $holeSet('Magnet', CAD_GP_MAG_D, CAD_GP_MAG_DEPTH + 0.01);
        if ($s['screws']) $holeSet('Screw', CAD_GP_SCREW_D, $floor + 0.02);
    }

    if ($tile !== null) {
        $pts = cad_gp_tile_outline($s, $tile);
        $add('sketch.create', ['plane' => 'XY', 'name' => 'TileKeep', 'offset' => '-1 mm']);
        $add('sketch.line', ['points' => array_map(fn($p) => [$mm($p[0]), $mm($p[1])], $pts), 'closed' => true]);
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($H + 2.0), 'operation' => 'intersect', 'targets' => [$body], 'name' => 'TileCut']);

        if ($s['tile_labels']) {
            foreach (cad_gp_label_commands($s, $tile, $body) as $c) $cmds[] = $c;
        }
    }

    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => [
        'generator' => 'gridfinity-plate',
        'grid' => [$gx, $gy],
        'plate_mm' => [$W, $D, $H],
        'padding_mm' => ['left' => $s['pad_left'], 'right' => $s['pad_right'], 'front' => $s['pad_front'], 'back' => $s['pad_back']],
        'style' => $s['style'],
        'printer' => $s['printer_label'],
        'tile' => $tile === null ? 'master' : $tile['label'],
        'tile_group' => $tile === null ? null : $tile['group'],
    ]]);
    return $cmds;
}

function cad_gp_json(array $s, ?array $tile = null): string {
    return json_encode(cad_gp_script($s, $tile), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/**
 * Tile label. Magnet style (solid floor): debossed on the underside, in the middle of the
 * tile's front-left cell, mirrored so it reads when the tile is turned over.
 * Thin open-bottom style: there is no floor, so the label is debossed into the underside of
 * a cell-wall crossing inside the tile (walls are about 5.7 mm wide there), 2.4 mm text.
 */
function cad_gp_label_commands(array $s, array $tile, string $body): array {
    $mm = 'cad_gp_mm';
    $text = (string)$tile['group'];
    $W = (float)$s['W']; $D = (float)$s['D'];
    $floor = (float)$s['floor'];
    $cmds = [];
    if ($floor > 0.0) {
        $lx = -$W / 2 + (float)$s['pad_left'] + ($tile['gx0'] + 0.5) * CAD_GP_PITCH;
        $ly = -$D / 2 + (float)$s['pad_front'] + ($tile['gy0'] + 0.5) * CAD_GP_PITCH;
        return cad_label_commands([[
            'text' => $text, 'center' => [$lx, $ly, 0.0],
            'x_dir' => [1, 0, 0], 'y_dir' => [0, -1, 0],
        ]], ['height' => 6.0, 'depth' => 0.5, 'style' => 'recessed', 'target' => $body, 'prefix' => 'TileLabel']);
    }
    // Pick a crossing of interior grid lines inside the tile; fall back to the seam side.
    $ix = $tile['cx'] >= 2 ? $tile['gx0'] + 1 : $tile['gx0'] + 1;
    $iy = $tile['cy'] >= 2 ? $tile['gy0'] + 1 : $tile['gy0'] + 1;
    $lx = -$W / 2 + (float)$s['pad_left'] + $ix * CAD_GP_PITCH;
    $ly = -$D / 2 + (float)$s['pad_front'] + $iy * CAD_GP_PITCH;
    // Keep the text inside the tile if the crossing is on the tile edge: shift inward by 0.
    $h = 2.4;
    $cmds[] = ['command' => 'sketch.create', 'params' => ['plane' => [
        'origin' => [$mm($lx), $mm($ly), '0 mm'],
        'x_dir' => [1, 0, 0], 'y_dir' => [0, -1, 0],
    ], 'name' => 'TileLabel']];
    $cmds[] = ['command' => 'sketch.text', 'params' => [
        'text' => $text, 'at' => [0, 0], 'height' => $mm($h), 'bold' => true,
        'align' => 'center', 'vertical_align' => 'middle',
    ]];
    $cmds[] = ['command' => 'sketch.finish', 'params' => new stdClass()];
    // No target: a dovetail intersection can rename the remaining body (Baseplate (1));
    // a tile has only one body.
    $cmds[] = ['command' => 'solid.extrude', 'params' => [
        'distance' => '0.4 mm', 'direction' => 'negative', 'operation' => 'cut', 'name' => 'TileLabelCut',
    ]];
    return $cmds;
}

function cad_gp_params(array $s): array {
    $out = [];
    foreach (array_keys(cad_gp_defaults()) as $k) $out[$k] = $s[$k];
    return $out;
}

function cad_gp_names(array $s): array {
    $grid = $s['grid_x'] . 'x' . $s['grid_y'];
    $printer = strtoupper($s['printer'] === 'custom' ? 'custom bed' : $s['printer']);
    $title = 'Gridfinity baseplate ' . $grid . ' – ' . $s['tile_count'] . ' tile' . ($s['tile_count'] === 1 ? '' : 's') . ' for ' . $printer;
    $slug = 'gridfinity-baseplate-' . $grid . '-' . strtolower(str_replace(' ', '-', $printer));
    return ['title' => $title, 'slug' => $slug, 'message' => 'Generate ' . $title];
}

function cad_gp_printer_short(array $s): string {
    return $s['printer'] === 'custom'
        ? 'custom bed ' . cad_gp_fmt((float)$s['bed_x'], 1) . ' × ' . cad_gp_fmt((float)$s['bed_y'], 1) . ' mm'
        : 'Bambu Lab ' . strtoupper($s['printer']);
}

function cad_gp_tile_rows(array $s): array {
    $rows = [];
    foreach ($s['groups'] as $g) {
        $t = $s['tiles'][$g['first']];
        $rows[] = [
            'name' => $g['name'],
            'qty' => count($g['members']),
            'positions' => implode(', ', $g['members']),
            'cells' => $t['cx'] . ' × ' . $t['cy'],
            'size' => cad_gp_fmt((float)$t['w'], 1) . ' × ' . cad_gp_fmt((float)$t['h'], 1) . ' mm',
            'fit' => $t['fit'],
        ];
    }
    return $rows;
}

function cad_gp_description(array $s): string {
    return 'Gridfinity baseplate ' . $s['grid_x'] . ' × ' . $s['grid_y'] . ' units (' . cad_gp_fmt((float)$s['W'], 1) . ' × ' . cad_gp_fmt((float)$s['D'], 1) . ' × ' . cad_gp_fmt((float)$s['H'], 2) . ' mm), '
        . ($s['style'] === 'magnet' ? 'magnet baseplate with a 2.4 mm floor' : 'standard thin open-bottom baseplate')
        . ', split into ' . $s['tile_count'] . ' tile' . ($s['tile_count'] === 1 ? '' : 's') . ' (' . $s['unique_count'] . ' unique) for ' . cad_gp_printer_short($s) . '.';
}

function cad_gp_rows(array $s): array {
    $rows = [];
    $rows[] = ['Grid', $s['grid_x'] . ' × ' . $s['grid_y'] . ' units (' . ($s['grid_x'] * $s['grid_y']) . ' cells)'];
    $rows[] = ['Plate size', cad_gp_fmt((float)$s['W'], 1) . ' × ' . cad_gp_fmt((float)$s['D'], 1) . ' × ' . cad_gp_fmt((float)$s['H'], 2) . ' mm'];
    $rows[] = ['Edge padding', 'left ' . cad_gp_fmt((float)$s['pad_left'], 1) . ', right ' . cad_gp_fmt((float)$s['pad_right'], 1) . ', front ' . cad_gp_fmt((float)$s['pad_front'], 1) . ', back ' . cad_gp_fmt((float)$s['pad_back'], 1) . ' mm'];
    $rows[] = ['Style', $s['style'] === 'magnet' ? 'Magnet baseplate (2.4 mm floor)' : 'Standard thin baseplate (open bottom, 4.65 mm)'];
    $rows[] = ['Magnet holes', $s['magnets'] ? '6 × 2 mm, four per cell' : 'None'];
    $rows[] = ['Screw holes', $s['screws'] ? '3 mm through the floor, four per cell' : 'None'];
    $rows[] = ['Printer', cad_gp_printer_short($s) . ', bed ' . cad_gp_fmt((float)$s['bed_x'], 1) . ' × ' . cad_gp_fmt((float)$s['bed_y'], 1) . ' mm'];
    $rows[] = ['Usable bed', cad_gp_fmt((float)$s['usable_x'], 1) . ' × ' . cad_gp_fmt((float)$s['usable_y'], 1) . ' mm (bed minus ' . cad_gp_fmt((float)$s['margin'], 1) . ' mm margin)' . ($s['bed_rotated'] ? ', bed turned 90°' : '')];
    $rows[] = ['Split', count($s['cols']) . ' × ' . count($s['rows']) . ' tiles: columns ' . implode(' + ', $s['cols']) . ', rows front to back ' . implode(' + ', $s['rows'])];
    $rows[] = ['Tiles', $s['tile_count'] . ' tiles, ' . $s['unique_count'] . ' unique shape' . ($s['unique_count'] === 1 ? '' : 's')];
    $rows[] = ['Joining', $s['joints'] === 'dovetail' ? 'Dovetail tabs, ' . cad_gp_fmt((float)$s['joint_clearance'], 2) . ' mm clearance per side' : 'Flush seams'];
    $rows[] = ['Bed-fit check', $s['all_fit'] ? 'All tiles fit the usable bed' : 'Some tiles do not fit the usable bed'];
    return $rows;
}

/** Top view SVG of the full plate with tile boundaries. */
function cad_gp_svg(array $s): string {
    $W = (float)$s['W']; $D = (float)$s['D'];
    $scale = 640 / max($W, $D, 1);
    $m = 46;
    $pw = $W * $scale; $ph = $D * $scale;
    $svgW = $pw + 2 * $m; $svgH = $ph + 2 * $m + 10;
    $X = fn(float $x): float => $m + ($x + $W / 2) * $scale;
    $Y = fn(float $y): float => $m + ($D / 2 - $y) * $scale;
    $f = fn(float $v): string => number_format($v, 2, '.', '');
    $o = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $f($svgW) . ' ' . $f($svgH) . '" width="100%" style="max-width:900px;background:#fff" role="img" aria-label="Top view of the baseplate with tile boundaries">';
    $o .= '<rect x="' . $f($X(-$W / 2)) . '" y="' . $f($Y($D / 2)) . '" width="' . $f($pw) . '" height="' . $f($ph) . '" fill="#eef2f7" stroke="#334155" stroke-width="1.5"/>';
    $gx0 = -$W / 2 + (float)$s['pad_left'];
    $gy0 = -$D / 2 + (float)$s['pad_front'];
    for ($i = 0; $i < $s['grid_x']; $i++) {
        for ($j = 0; $j < $s['grid_y']; $j++) {
            $x = $gx0 + $i * 42; $y = $gy0 + $j * 42;
            $o .= '<rect x="' . $f($X($x + 2.2)) . '" y="' . $f($Y($y + 39.8)) . '" width="' . $f(37.6 * $scale) . '" height="' . $f(37.6 * $scale) . '" rx="' . $f(3.5 * $scale) . '" fill="#ffffff" stroke="#94a3b8" stroke-width="0.8"/>';
        }
    }
    $palette = ['#dbeafe', '#dcfce7', '#fef3c7', '#fae8ff', '#ffe4e6', '#e0f2fe'];
    $gi = [];
    foreach ($s['groups'] as $n => $g) $gi[$g['name']] = $n;
    foreach ($s['tiles'] as $t) {
        $col = $palette[$gi[$t['group']] % count($palette)];
        $o .= '<rect x="' . $f($X($t['x0'])) . '" y="' . $f($Y($t['y1'])) . '" width="' . $f(($t['x1'] - $t['x0']) * $scale) . '" height="' . $f(($t['y1'] - $t['y0']) * $scale) . '" fill="' . $col . '" fill-opacity="0.35" stroke="#dc2626" stroke-width="2" stroke-dasharray="7 4"/>';
        if ($s['joints'] === 'dovetail') {
            $pts = array_map(fn($p) => $f($X($p[0])) . ',' . $f($Y($p[1])), cad_gp_tile_outline($s, $t));
            $o .= '<polygon points="' . implode(' ', $pts) . '" fill="none" stroke="#7c3aed" stroke-width="1.2"/>';
        }
    }
    foreach ($s['tiles'] as $t) {
        $cx = ($t['x0'] + $t['x1']) / 2; $cy = ($t['y0'] + $t['y1']) / 2;
        $o .= '<text x="' . $f($X($cx)) . '" y="' . $f($Y($cy) - 4) . '" text-anchor="middle" font-family="sans-serif" font-size="20" font-weight="700" fill="#0f172a">' . htmlspecialchars($t['label']) . '</text>';
        $sub = $t['cx'] . '×' . $t['cy'] . ' · ' . cad_gp_fmt((float)$t['w'], 1) . '×' . cad_gp_fmt((float)$t['h'], 1) . ' mm' . ($t['group'] !== $t['label'] ? ' · = ' . $t['group'] : '');
        $o .= '<text x="' . $f($X($cx)) . '" y="' . $f($Y($cy) + 16) . '" text-anchor="middle" font-family="sans-serif" font-size="12" fill="#1e293b">' . htmlspecialchars($sub) . '</text>';
    }
    $o .= '<text x="' . $f($X(0)) . '" y="' . $f($m - 14) . '" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#334155">' . cad_gp_fmt($W, 1) . ' mm</text>';
    $o .= '<text transform="translate(' . $f($m - 14) . ' ' . $f($Y(0)) . ') rotate(-90)" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#334155">' . cad_gp_fmt($D, 1) . ' mm</text>';
    $o .= '<text x="' . $f($X(0)) . '" y="' . $f($svgH - 8) . '" text-anchor="middle" font-family="sans-serif" font-size="12" fill="#64748b">Front</text>';
    return $o . '</svg>';
}

function cad_gp_payload(array $r): array {
    $s = $r['spec'];
    $rows = '';
    foreach (cad_gp_rows($s) as $row) $rows .= '<tr><th>' . htmlspecialchars($row[0]) . '</th><td>' . htmlspecialchars($row[1]) . '</td></tr>';
    $tiles = '';
    foreach (cad_gp_tile_rows($s) as $t) {
        $tiles .= '<tr><td>' . htmlspecialchars($t['name']) . '</td><td>' . (int)$t['qty'] . '</td><td>' . htmlspecialchars($t['positions']) . '</td><td>' . htmlspecialchars($t['cells']) . '</td><td>' . htmlspecialchars($t['size']) . '</td><td>' . ($t['fit'] ? 'Fits' : 'Too big') . '</td></tr>';
    }
    return [
        'ok' => $r['ok'], 'errors' => $r['errors'], 'warnings' => $r['warnings'],
        'svg' => cad_gp_svg($s), 'rows' => $rows, 'tiles' => $tiles,
        'grid_x' => $s['grid_x'], 'grid_y' => $s['grid_y'],
        'pads' => ['pad_left' => $s['pad_left'], 'pad_right' => $s['pad_right'], 'pad_front' => $s['pad_front'], 'pad_back' => $s['pad_back']],
    ];
}

function cad_gp_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['gplate'] = null;
    if (!preg_match('/^\.gplate-gen-[a-f0-9]{10}$/', $id)) return;
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

function cad_gp_build(string $json, string $stl, ?string $sc = null): array {
    $dir = dirname($stl);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) return ['ok' => false, 'error' => 'Could not create the export folder.'];
    $argv = [CAD_CLI, 'run', $json, '--out', $stl];
    if ($sc !== null) array_push($argv, '--save', $sc);
    array_push($argv, '--validation', 'off');
    $run = cad_proc($argv, dirname($json), CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($stl) || filesize($stl) <= 84 || ($sc !== null && (!is_file($sc) || filesize($sc) < 16))) {
        if (!empty($run['timed_out'])) return ['ok' => false, 'error' => cad_job_timeout_message('gridfinity-plate')];
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        return ['ok' => false, 'error' => 'SolidCraft could not build ' . basename($json) . '.' . ($msg !== '' ? ' ' . cad_format_cli_error($msg) : '')];
    }
    return ['ok' => true];
}

function cad_gp_tile_base(string $base, array $g): string {
    return $base . '-tile-' . strtolower($g['name']);
}

function cad_gp_tiles_manifest(array $s, string $base): array {
    $groups = [];
    foreach ($s['groups'] as $g) {
        $t = $s['tiles'][$g['first']];
        $groups[] = [
            'tile' => $g['name'], 'file' => cad_gp_tile_base($base, $g) . '.json',
            'quantity' => count($g['members']), 'positions' => $g['members'],
            'cells' => [$t['cx'], $t['cy']], 'size_mm' => [$t['w'], $t['h']],
        ];
    }
    return [
        'generator' => 'gridfinity-plate',
        'grid' => [$s['grid_x'], $s['grid_y']],
        'plate_mm' => [$s['W'], $s['D'], $s['H']],
        'columns' => $s['cols'], 'rows_front_to_back' => $s['rows'],
        'tiles' => array_map(fn($t) => ['label' => $t['label'], 'group' => $t['group'], 'cells' => [$t['cx'], $t['cy']], 'size_mm' => [$t['w'], $t['h']],
            'x_mm' => [round($t['x0'], 3), round($t['x1'], 3)], 'y_mm' => [round($t['y0'], 3), round($t['y1'], 3)]], $s['tiles']),
        'unique_tiles' => $groups,
    ];
}

function cad_gp_write_designs(array $s, string $dir, string $base): array {
    file_put_contents($dir . '/' . $base . '.json', cad_gp_json($s));
    $tiles = [];
    foreach ($s['groups'] as $g) {
        $tb = cad_gp_tile_base($base, $g);
        $json = $dir . '/' . $tb . '.json';
        file_put_contents($json, cad_gp_json($s, $s['tiles'][$g['first']]));
        $tiles[] = ['group' => $g, 'json' => $json, 'base' => $tb];
    }
    file_put_contents($dir . '/tiles.json', json_encode(cad_gp_tiles_manifest($s, $base), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    return ['master' => $dir . '/' . $base . '.json', 'tiles' => $tiles];
}

function cad_gp_readme(array $s, string $base, string $presetId, bool $brim): string {
    $q = chr(96);
    $r = '# ' . cad_gp_names($s)['title'] . "\n\n" . cad_gp_description($s) . "\n\n## Layout\n\n";
    foreach (cad_gp_rows($s) as $row) $r .= '- **' . $row[0] . ':** ' . $row[1] . "\n";
    $r .= "\n## Tiles\n\nColumns are lettered left to right, rows numbered front to back. Tiles with the same shape (including a 180° turn) share one file; the underside label shows the tile group name.\n\n";
    $r .= "| Tile | Quantity | Positions | Cells | Size |\n|---|---|---|---|---|\n";
    foreach (cad_gp_tile_rows($s) as $t) $r .= '| ' . $t['name'] . ' | ' . $t['qty'] . ' | ' . $t['positions'] . ' | ' . $t['cells'] . ' | ' . $t['size'] . " |\n";
    $r .= "\n## Files\n\n- " . $q . $base . ".json" . $q . " / " . $q . ".sc" . $q . ": master, the full unsplit plate.\n- " . $q . $base . "-tile-<name>.json" . $q . ": one file per unique tile.\n- " . $q . "tiles.json" . $q . ": tile positions and quantities.\n- " . $q . "generate_gridfinity_plate.php" . $q . " with " . $q . "size_labels.php" . $q . " and " . $q . "generator-params.json" . $q . ": the shared parametric generator; all master and tile dimensions live there.\n\n";
    $r .= "## Printing and regenerating\n\nPrint preset: " . $presetId . '. ' . ($brim ? 'Brim enabled.' : 'No brim (Gridfinity baseplate).') . " Fuzzy skin off. Each unique tile is on its own plate in the .3mf; print it as many times as its quantity.\n\n"
        . "Regenerate inside the CAD Repo container with:\n\n    php generate_gridfinity_plate.php generator-params.json . " . $base . "\n\n    solidcraft-cli run " . $base . ".json --out " . $base . ".stl --save " . $base . ".sc\n";
    return $r;
}

function cad_gp_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) return 'The form expired. Reload the page and try again.';
    require_once __DIR__ . '/autoname.php';
    $r = cad_gp_resolve($_POST);
    if (!$r['ok']) return implode(' ', $r['errors']);
    $s = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['3mf', 'stl', 'sc', 'save', 'render'], true)) return 'Unknown action.';
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : cad_print_generator_default_preset($_POST);
    if (!isset($presets[$presetId])) $presetId = cad_print_generator_default_preset($_POST);
    $presetId = cad_print_generator_preset($_POST, $presetId);

    $names = null; $visibility = null;
    if ($action === 'save') {
        $names = cad_autoname_for_save(cad_gp_names($s), $_POST);
        if (!$names['ok']) return $names['error'];
        if (file_exists(CAD_DESIGNS . '/' . $names['slug'])) {
            if (!cad_can_view_project($names['slug'], $user)) return 'That project name is not available. Choose another project name.';
            return 'A project named ' . $names['slug'] . ' already exists. Choose another project name.';
        }
        $visibility = cad_requested_visibility($_POST);
        if ($visibility === null) return 'Visibility must be public or private.';
    }

    $base = cad_gp_names($s)['slug'];
    $id = '.gplate-gen-' . bin2hex(random_bytes(5));
    $tmp = CAD_DESIGNS . '/' . $id;
    if (!mkdir($tmp, 0775, true) && !is_dir($tmp)) return 'Could not create a temporary folder.';
    $GLOBALS['cad_staged_ids']['gplate'] = $id;
    register_shutdown_function(static function () use ($id): void { cad_gp_unstage($id); });
    try {
        cad_job_stage_safe('Generating design', 5);
        $files = cad_gp_write_designs($s, $tmp, $base);
        $brim = cad_3mf_gridfinity_brim_enabled($_POST);
        $exp = CAD_EXPORTS . '/' . $id;
        $needSc = $action === 'save' || $action === 'sc';
        $n = count($files['tiles']);
        $masterStl = $exp . '/' . $base . '/' . $base . '.stl';
        $sc = $tmp . '/' . $base . '.sc';
        cad_job_stage_safe('Building master plate with solidcraft-cli', 10);
        $b = cad_gp_build($files['master'], $masterStl, $needSc ? $sc : null);
        if (!$b['ok']) return (string)$b['error'];

        if ($action === 'sc') { cad_job_deliver($sc, $base . '.sc', 'application/octet-stream'); return ''; }
        if ($action === 'render') {
            cad_job_stage_safe('Rendering preview', 75, ['build']);
            $png = $tmp . '/' . $base . '.png';
            $shot = cad_thumb_render($masterStl, $png);
            if (!$shot['ok']) return $shot['error'];
            $jobId = cad_job_current();
            if ($jobId === null) {
                header('Content-Type: image/png'); header('Cache-Control: no-store');
                readfile($png); cad_gp_unstage($id); exit;
            }
            if (!@copy($png, cad_job_dir($jobId) . '/preview.png')) return 'Could not store the preview image.';
            cad_job_update($jobId, ['state' => 'done', 'stage' => 'Preview ready', 'percent' => 100, 'preview' => true, 'finished' => microtime(true)]);
            return '';
        }

        $tileStls = [];
        foreach ($files['tiles'] as $i => $t) {
            cad_job_stage_safe('Building tile ' . $t['group']['name'] . ' (' . ($i + 1) . ' of ' . $n . ')', 15 + (int)(50 * $i / max(1, $n)));
            $stl = $exp . '/' . $t['base'] . '/' . $t['base'] . '.stl';
            $b = cad_gp_build($t['json'], $stl, $needSc ? $tmp . '/' . $t['base'] . '.sc' : null);
            if (!$b['ok']) return (string)$b['error'];
            $tileStls[$t['base']] = $stl;
        }
        clearstatcache();

        if ($action === 'stl') {
            cad_job_stage_safe('Packing STL files', 80);
            $entries = [$base . '-master.stl' => ['file' => $masterStl]];
            foreach ($files['tiles'] as $t) {
                $q = count($t['group']['members']);
                $entries[$t['base'] . '-qty' . $q . '.stl'] = ['file' => $tileStls[$t['base']]];
            }
            $entries['tiles.json'] = json_encode(cad_gp_tiles_manifest($s, $base), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            $zip = $tmp . '/' . $base . '-stl.zip';
            cad_zip_write($zip, $entries);
            cad_job_deliver($zip, $base . '-stl.zip', 'application/zip');
            return '';
        }

        cad_job_stage_safe('Building the .3mf', 72);
        $designs = [];
        foreach ($files['tiles'] as $t) {
            $q = count($t['group']['members']);
            $designs[] = ['rel' => $id . '/' . $t['base'] . '.json', 'name' => 'Tile ' . $t['group']['name'] . ' x' . $q . ' (' . implode(', ', $t['group']['members']) . ')', 'gridfinity_base' => true];
        }
        $dest = $tmp . '/' . $base . '.3mf';
        $built = cad_build_multiplate_3mf($id, $designs, $dest, ['preset' => $presetId, 'brim' => $brim, 'fuzzy_skin' => cad_fuzzy_skin_enabled($_POST)]);
        if (!$built['ok'] || !is_file($dest)) return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        if ($action === '3mf') { cad_job_deliver($dest, cad_print_material_filename($base, $presetId), 'model/3mf'); return ''; }

        $slug = $names['slug']; $dir = CAD_DESIGNS . '/' . $slug;
        if (file_exists($dir) || !mkdir($dir, 0775)) return 'Could not create the project folder.';
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($dir . '/print-files', 0775, true)) {
            cad_rmdir_tree($dir); return 'Could not create the project folder.';
        }
        cad_job_stage_safe('Saving project', 85);
        $params = cad_fuzzy_skin_params(cad_gp_params($s), $_POST);
        $params['print_brim'] = $brim;
        $saved = cad_gp_write_designs($s, $dir, $slug);
        $ok = copy($dest, $dir . '/print-files/' . $slug . '.3mf')
          && copy($sc, $dir . '/' . $slug . '.sc')
          && copy(__FILE__, $dir . '/generate_gridfinity_plate.php')
          && copy(__DIR__ . '/size_labels.php', $dir . '/size_labels.php')
          && file_put_contents($dir . '/generator-params.json', json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") !== false;
        foreach ($files['tiles'] as $i => $t) {
            $tb = $saved['tiles'][$i]['base'];
            $ok = $ok && copy($tmp . '/' . $t['base'] . '.sc', $dir . '/' . $tb . '.sc');
        }
        if (!$ok) { cad_rmdir_tree($dir); return 'Could not write the project files.'; }
        file_put_contents($dir . '/README.md', cad_gp_readme($s, $slug, $presetId, $brim));
        $petg = cad_print_preset_is_petg($presetId);
        $meta = cad_project_meta($slug);
        $meta['title'] = $names['title'];
        $meta['status'] = 'Draft';
        $meta['printer'] = cad_gp_printer_short($s);
        $meta['material'] = $petg ? 'PETG' : 'ASA';
        $meta['description'] = cad_gp_description($s);
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', ['gridfinity', 'baseplate', 'gridfinity-baseplate', 'multi-tile', $petg ? 'petg' : 'asa', $s['printer'] === 'custom' ? 'custom-bed' : 'bambu-' . $s['printer']]))));
        $meta['notes'] = "Generated by the CAD Repo Gridfinity Baseplate Generator.\nGenerator: generate_gridfinity_plate.php with size_labels.php and generator-params.json.\nPrint preset: " . (string)($presets[$presetId]['label'] ?? $presetId) . '.';
        $fs = [];
        foreach (array_merge([$slug], array_map(fn($t) => $t['base'], $saved['tiles'])) as $fb) {
            foreach (cad_3mf_gridfinity_file_settings($dir, $fb, $brim) as $k => $v) $fs[$k] = $v;
        }
        $meta['file_settings'] = $fs;
        $meta['generator'] = ['name' => 'gridfinity-plate', 'script' => 'generate_gridfinity_plate.php', 'print_preset' => $presetId, 'nozzle' => cad_nozzle_generator_request($_POST['nozzle'] ?? null), 'parameters' => $params];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_print_material_save($slug, $dir, $slug, $presetId);
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);

        $projectExport = CAD_EXPORTS . '/' . $slug . '/' . $slug;
        if (is_dir($projectExport) || mkdir($projectExport, 0775, true)) {
            @copy($masterStl, $projectExport . '/' . $slug . '.stl');
            @touch($projectExport . '/' . $slug . '.stl');
        }
        if (function_exists('cad_thumb_update')) {
            cad_job_stage_safe('Rendering thumbnail', 92);
            $thumbSource = cad_thumb_source($slug);
            $fresh = $thumbSource !== null ? ['_path_' . $thumbSource['path'] => $masterStl] : [];
            cad_thumb_update($slug, 'auto', $fresh);
        }
        $c = cad_git_commit_paths([$slug], mb_substr($names['message'], 0, 200), $user);
        if (function_exists('cad_revision_auto_initial')) cad_revision_auto_initial($slug, $user);
        cad_gp_unstage($id);
        [$msg, $kind] = cad_commit_note($c, 'Saved ' . $slug . ' to CAD Repo and committed it.');
        cad_flash($msg, $kind);
        cad_job_finish_redirect(cad_gensave_redirect('/project/' . rawurlencode($slug)), 'Saved ' . $slug . ' to CAD Repo.');
    } finally {
        cad_gp_unstage($id);
    }
    return '';
}

function cad_gp_page(array $user): void {
    require_once __DIR__ . '/autoname.php';
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $action = $method === 'POST' ? (string)($_POST['action'] ?? '') : '';
    if ($action === 'preview' || $action === 'autoname') {
        header('Content-Type: application/json');
        if (!cad_csrf_ok()) {
            cad_session_release(); http_response_code(400);
            echo json_encode(['ok' => false, 'errors' => ['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $r = cad_gp_resolve($_POST);
        if ($action === 'autoname') {
            $auto = cad_gp_names($r['spec']);
            echo json_encode(['autoname' => function_exists('cad_autoname_payload') ? cad_autoname_payload($auto) : $auto], JSON_UNESCAPED_SLASHES);
        } else {
            echo json_encode(cad_gp_payload($r), JSON_UNESCAPED_SLASHES);
        }
        exit;
    }
    cad_gen_sweep();
    $in = $_GET; $error = '';
    if ($method === 'POST') {
        $in = $_POST;
        $error = cad_job_handle_generator_post('gridfinity-plate', $user) ?? '';
    }
    $r = cad_gp_resolve($in); $s = $r['spec'];
    if (!$r['ok'] && $error === '') $error = implode(' ', $r['errors']);
    $printPresets = cad_3mf_presets();
    $printId = is_string($in['print_preset'] ?? null) && isset($printPresets[$in['print_preset']]) ? $in['print_preset'] : cad_print_generator_default_preset($in);
    $printId = cad_print_generator_preset($in, $printId);
    $payload = cad_gp_payload($r);

    $h = '<div class="bracket-page gridfinity-plate-page"><h1>Gridfinity Baseplate Generator</h1>' . cad_gensave_banner($user)
      . '<p class="muted">Builds a Gridfinity baseplate for a size in units or a drawer size in mm, then splits it into balanced tiles that fit your printer. Cuts fall on cell boundaries and padding stays on the outer edges.</p>';
    if ($error !== '') $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    $h .= '<style>
.gp-wide{grid-column:1/-1}
.gp-tiles{width:100%;border-collapse:collapse}
.gp-tiles th,.gp-tiles td{padding:4px 6px;font-size:13px;text-align:left;border-bottom:1px solid #e5e7eb}
@media(min-width:900px){.gridfinity-plate-page .bracket-layout{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}}
</style>';
    $h .= '<form method="post" action="' . cad_h(cad_url('/gridfinity-plate')) . '" id="gridfinity-plate-form">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $select = static function (string $key, string $label, array $opts, string $hint = '') use ($s): string {
        $o = '<label>' . cad_h($label) . '<select name="' . cad_h($key) . '">';
        foreach ($opts as $k => $v) $o .= '<option value="' . cad_h((string)$k) . '"' . ((string)$k === (string)$s[$key] ? ' selected' : '') . '>' . cad_h($v) . '</option>';
        return $o . '</select>' . ($hint !== '' ? '<span class="small muted">' . cad_h($hint) . '</span>' : '') . '</label>';
    };
    $number = static function (string $key, string $label, float $min, float $max, string $step, string $hint = '') use ($s): string {
        return '<label>' . cad_h($label) . '<input type="number" name="' . $key . '" min="' . $min . '" max="' . $max . '" step="' . $step . '" value="' . cad_h(cad_gp_fmt((float)$s[$key], 2)) . '">'
          . ($hint !== '' ? '<span class="small muted">' . cad_h($hint) . '</span>' : '') . '</label>';
    };
    $check = static function (string $key, string $label) use ($s): string {
        return '<label class="check"><input type="hidden" name="' . $key . '" value="0"><input type="checkbox" name="' . $key . '" value="1"' . ($s[$key] ? ' checked' : '') . '> ' . cad_h($label) . '</label>';
    };

    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';
    $h .= '<section class="panel"><h2>1. Size</h2><div class="bracket-fields">';
    $h .= $select('size_mode', 'Size by', ['units' => 'Grid units (X × Y)', 'space' => 'Space size in mm (largest grid automatically)']);
    $h .= $number('grid_x', 'Grid width (units)', 1, 40, '1', 'Used when sizing by units. 42 mm per unit.');
    $h .= $number('grid_y', 'Grid depth (units)', 1, 40, '1');
    $h .= $number('space_x', 'Space width (mm)', 42, 3000, '0.1', 'Used when sizing by space.');
    $h .= $number('space_y', 'Space depth (mm)', 42, 3000, '0.1');
    $h .= '<p class="small muted gp-wide" id="gp-grid-note">Grid: ' . (int)$s['grid_x'] . ' × ' . (int)$s['grid_y'] . ' units.</p>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>2. Options</h2><div class="bracket-fields">';
    $h .= $select('pad_mode', 'Edge padding', ['none' => 'None (plate = grid × 42 mm)', 'fill' => 'Fill the space size', 'manual' => 'Manual padding per side']);
    $h .= $number('pad_left', 'Padding left (mm)', 0, 200, '0.1');
    $h .= $number('pad_right', 'Padding right (mm)', 0, 200, '0.1');
    $h .= $number('pad_front', 'Padding front (mm)', 0, 200, '0.1');
    $h .= $number('pad_back', 'Padding back (mm)', 0, 200, '0.1');
    $h .= '<div class="gp-wide">' . $check('center', 'Center the grid (split extra space evenly on opposite sides)') . '</div>';
    $h .= $select('style', 'Plate style', ['thin' => 'Standard thin baseplate (open bottom, 4.65 mm)', 'magnet' => 'Magnet baseplate (2.4 mm floor, 7.05 mm)']);
    $h .= '<div class="gp-wide">' . $check('magnets', 'Magnet holes (6 × 2 mm, four per cell)') . '<br>' . $check('screws', 'Screw holes (3 mm, four per cell)') . '<br>' . $check('tile_labels', 'Tile labels (tiny, debossed on the underside)') . '</div>';
    $h .= '</div></section>';

    $printers = [];
    foreach (cad_gp_printers() as $k => $p) $printers[$k] = $p['label'];
    $h .= '<section class="panel"><h2>3. Printer / Split</h2><div class="bracket-fields">';
    $h .= $select('printer', 'Printer', $printers);
    $h .= $number('bed_x', 'Custom bed X (mm)', 60, 1000, '0.1');
    $h .= $number('bed_y', 'Custom bed Y (mm)', 60, 1000, '0.1');
    $h .= $number('margin', 'Bed safety margin (mm)', 0, 40, '0.5', 'Taken off the bed size.');
    $h .= $select('joints', 'Tile joining', ['none' => 'Flush seams', 'dovetail' => 'Dovetail tabs']);
    $h .= $number('joint_clearance', 'Dovetail clearance (mm per side)', 0, 0.6, '0.05');
    $h .= '</div></section></div>';

    $h .= '<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><h3>Isometric of the full plate</h3><div id="gp-render"><p class="small muted" id="gp-render-hint">Click Preview to build and render the full plate.</p>'
      . '<img id="gp-render-img" alt="Isometric preview of the baseplate" hidden style="max-width:100%;height:auto;border:1px solid #ddd;background:#fff">'
      . '<p id="gp-render-stale" class="flash warn" hidden>Stale: the options changed after this preview. Click Preview again.</p></div>'
      . '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>'
      . '<h3>Top view with tile boundaries</h3><div id="gp-svg">' . $payload['svg'] . '</div><div id="gp-live-notes"></div></section>'
      . '<section class="panel"><h2>Summary</h2><table class="spec-table" id="gp-spec"><tbody>' . $payload['rows'] . '</tbody></table>'
      . '<h3>Tiles</h3><table class="gp-tiles"><thead><tr><th>Tile</th><th>Qty</th><th>Positions</th><th>Cells</th><th>Size</th><th>Bed fit</th></tr></thead><tbody id="gp-tiles">' . $payload['tiles'] . '</tbody></table></section></div>';

    $h .= '<section class="panel gen-print-panel" id="gen-print-settings"><h2>4. Print settings</h2><div class="bracket-fields">';
    $h .= cad_print_material_field($in, $printId);
    $pp = '<label>Print preset<select name="print_preset">';
    foreach ($printPresets as $k => $p) $pp .= '<option value="' . cad_h((string)$k) . '"' . ((string)$k === $printId ? ' selected' : '') . '>' . cad_h((string)$p['label']) . '</option>';
    $pp .= '</select></label>';
    $h .= $pp;
    $h .= cad_3mf_gridfinity_brim_field($in);
    $h .= cad_fuzzy_skin_field($in);
    $h .= cad_nozzle_generator_field($in);
    $h .= '<p class="small muted gp-wide">Each unique tile is on its own plate in the .3mf. Print flat, no supports. Brim stays off because the bottom is a Gridfinity baseplate.</p></div></section>';

    $h .= '<section class="panel gen-final-panel"><h2>5. Generate / Save</h2>';
    $h .= '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h .= '<div class="actions"><button class="btn" type="submit" name="action" value="3mf">Download .3MF</button><button class="btn secondary" type="submit" name="action" value="stl">Download STL zip</button><button class="btn secondary" type="submit" name="action" value="sc">Download SolidCraft .sc (master)</button></div>';
    if (function_exists('cad_autoname_fields')) $h .= cad_autoname_fields(cad_autoname_payload(cad_gp_names($s)), $in);
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : 'private'));
    $h .= cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user);
    $h .= '<p class="small muted">Saving creates a project with the master plate, every unique tile, a Bambu Studio .3mf, the generator script and its parameters, a thumbnail, and Rev A.</p></section></div></form></div>';
    $h .= cad_gp_page_js();
    if (function_exists('cad_autoname_js')) $h .= cad_autoname_js();
    $h .= cad_job_progress_js();
    cad_layout('Gridfinity Baseplate Generator', $h, $user, '/gridfinity-plate');
}

function cad_gp_page_js(): string {
return <<<'JS'
<script>
(function(){
  var form=document.getElementById('gridfinity-plate-form');
  if(!form)return;
  var timer=null,seq=0,rendered=false;
  function el(id){return document.getElementById(id);}
  function notes(errors,warnings){
    var n=el('gp-live-notes');n.replaceChildren();
    [['err',errors],['warn',warnings]].forEach(function(pair){(pair[1]||[]).forEach(function(m){var p=document.createElement('p');p.className='flash '+pair[0];p.textContent=m;n.appendChild(p);});});
  }
  function show(p){
    notes(p.errors,p.warnings);
    if(p.svg)el('gp-svg').innerHTML=p.svg;
    if(p.rows!==undefined)document.querySelector('#gp-spec tbody').innerHTML=p.rows;
    if(p.tiles!==undefined)el('gp-tiles').innerHTML=p.tiles;
    if(p.grid_x)el('gp-grid-note').textContent='Grid: '+p.grid_x+' × '+p.grid_y+' units.';
  }
  function refresh(){
    var mine=++seq,fd=new FormData(form);
    fd.set('action','preview');
    fetch(form.getAttribute('action')||window.location.pathname,{method:'POST',body:fd,headers:{'Accept':'application/json','X-Requested-With':'fetch'},credentials:'same-origin'})
      .then(function(r){return r.json();})
      .then(function(p){if(mine===seq&&p)show(p);})
      .catch(function(){if(mine===seq)notes(['Could not update the preview. Try again.'],[]);});
  }
  function changed(){
    if(rendered){el('gp-render-img').style.opacity='.45';el('gp-render-stale').hidden=false;}
    clearTimeout(timer);timer=setTimeout(refresh,250);
  }
  window.addEventListener('cad-bin-preview',function(e){
    if(!e.detail||!e.detail.preview)return;
    var img=el('gp-render-img');img.hidden=false;img.style.opacity='1';
    img.src=e.detail.preview+(e.detail.preview.indexOf('?')>=0?'&':'?')+'t='+Date.now();
    el('gp-render-stale').hidden=true;el('gp-render-hint').hidden=true;rendered=true;
  });
  ['input','change'].forEach(function(type){
    form.addEventListener(type,function(e){
      var n=e.target&&e.target.name;
      if(!n||['project_slug','commit_message','visibility','revision_summary'].indexOf(n)>=0)return;
      changed();
    });
  });
})();
<\/script>
JS;
}

// Standalone regeneration of a saved project.
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (($argc ?? 0) < 3) {
        fwrite(STDERR, "Usage: php generate_gridfinity_plate.php generator-params.json output-dir [basename]\n");
        exit(1);
    }
    $input = json_decode((string)file_get_contents($argv[1]), true);
    if (!is_array($input)) { fwrite(STDERR, "Could not read parameters.\n"); exit(1); }
    $result = cad_gp_resolve($input);
    if (!$result['ok']) { fwrite(STDERR, implode("\n", $result['errors']) . "\n"); exit(1); }
    $dir = rtrim($argv[2], '/');
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) { fwrite(STDERR, "Could not create output dir.\n"); exit(1); }
    $base = $argv[3] ?? cad_gp_names($result['spec'])['slug'];
    cad_gp_write_designs($result['spec'], $dir, $base);
    echo cad_gp_description($result['spec']), "\n";
}
