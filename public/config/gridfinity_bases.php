<?php
/**
 * Gridfinity Base Creator (/cad/gridfinity-base).
 *
 * Builds a plain Gridfinity base blank (feet plus a solid block, or a hollow
 * shell) that can be downloaded as STEP and imported into SolidWorks, where the
 * user designs their own holder on top of the flat top face.
 *
 * Feet, 42 mm pitch and 0.5 mm clearance are the same profile used by the
 * Gridfinity Bin Generator, the Bit Holder and the pliers holder
 * (0.8 + 1.8 + 2.15 mm, 4.75 mm tall, 41.5 mm cell, 3.75 mm corner radius).
 *
 * Origin: XY centred on the footprint, Z = 0 at the bottom of the feet, +Z up.
 */

function cad_gbase_defaults(): array {
    return [
        'grid_x' => 2, 'grid_y' => 4,
        'height_mode' => 'above_mm', 'above_mm' => 3.0, 'above_u' => 1.0, 'full_u' => 3.0,
        'magnets' => false, 'screws' => false, 'lip' => false,
        'edge' => 'none', 'edge_size' => 0.8,
        'shell' => false, 'wall' => 1.6, 'floor' => 2.25,
    ];
}

function cad_gbase_num(mixed $v, float $default): float {
    if (is_string($v)) {
        $v = trim($v);
    }
    if ($v === null || $v === '' || is_array($v) || !is_numeric($v)) {
        return $default;
    }
    return (float)$v;
}

function cad_gbase_bool(array $in, string $key, bool $default): bool {
    if (!array_key_exists($key, $in)) {
        return $default;
    }
    $v = $in[$key];
    if (is_array($v)) {
        $v = end($v);
    }
    return !in_array((string)$v, ['0', '', 'false', 'off'], true);
}

function cad_gbase_str(array $in, string $key, string $default): string {
    $v = $in[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function cad_gbase_mm(float $v): string {
    $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    if ($s === '' || $s === '-0') {
        $s = '0';
    }
    return $s . ' mm';
}

function cad_gbase_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

function cad_gbase_rrect_area(float $w, float $d, float $r): float {
    $r = max(0.0, min($r, $w / 2, $d / 2));
    return $w * $d - (4.0 - M_PI) * $r * $r;
}

function cad_gbase_resolve(array $in): array {
    $d = cad_gbase_defaults();
    $errors = [];
    $warnings = [];
    $s = [];
    $gx = (int)round(cad_gbase_num($in['grid_x'] ?? null, $d['grid_x']));
    $gy = (int)round(cad_gbase_num($in['grid_y'] ?? null, $d['grid_y']));
    if ($gx < 1 || $gx > 8 || $gy < 1 || $gy > 8) {
        $errors[] = 'Grid width and depth must be 1 to 8 units.';
        $gx = max(1, min(8, $gx));
        $gy = max(1, min(8, $gy));
    }
    $s['grid_x'] = $gx;
    $s['grid_y'] = $gy;
    $mode = cad_gbase_str($in, 'height_mode', $d['height_mode']);
    if (!in_array($mode, ['above_mm', 'above_u', 'full_u'], true)) {
        $mode = $d['height_mode'];
    }
    $aboveMm = cad_gbase_num($in['above_mm'] ?? null, $d['above_mm']);
    $aboveU = cad_gbase_num($in['above_u'] ?? null, $d['above_u']);
    $fullU = cad_gbase_num($in['full_u'] ?? null, $d['full_u']);
    $foot = 4.75;
    if ($mode === 'above_mm') {
        $above = $aboveMm;
    } elseif ($mode === 'above_u') {
        $above = $aboveU * 7.0;
    } else {
        $above = $fullU * 7.0 - $foot;
    }
    if ($above < 0.8 - 1e-9) {
        $errors[] = 'The block above the feet must be at least 0.8 mm (a full-block height of at least 0.8U).';
        $above = 0.8;
    }
    if ($above > 200.0) {
        $errors[] = 'The block above the feet must be 200 mm or less.';
        $above = 200.0;
    }
    $s['height_mode'] = $mode;
    $s['above_mm'] = $mode === 'above_mm' ? $above : $aboveMm;
    $s['above_u'] = $mode === 'above_u' ? $above / 7.0 : $aboveU;
    $s['full_u'] = $mode === 'full_u' ? ($above + $foot) / 7.0 : $fullU;
    $s['foot'] = $foot;
    $s['above'] = $above;
    $s['H'] = $foot + $above;          // top of the block (rim), = top face when there is no lip
    $s['lip'] = cad_gbase_bool($in, 'lip', false);
    $s['lip_h'] = $s['lip'] ? 4.4 : 0.0;
    $s['top'] = $s['H'] + $s['lip_h'];  // highest point
    $s['W'] = $gx * 42.0 - 0.5;
    $s['D'] = $gy * 42.0 - 0.5;
    if ($s['W'] > 256.0 || $s['D'] > 256.0) {
        $warnings[] = 'The footprint is larger than the 256 mm X2D bed, so it would need to be split to print in one piece. The STEP file is still fine for SolidWorks.';
    }
    $s['magnets'] = cad_gbase_bool($in, 'magnets', false);
    $s['screws'] = cad_gbase_bool($in, 'screws', false);
    $edge = cad_gbase_str($in, 'edge', 'none');
    if (!in_array($edge, ['none', 'chamfer', 'fillet'], true)) {
        $edge = 'none';
    }
    $edgeSize = cad_gbase_num($in['edge_size'] ?? null, $d['edge_size']);
    if ($edge !== 'none' && ($edgeSize < 0.2 || $edgeSize > 5.0)) {
        $errors[] = 'The top edge chamfer or fillet must be 0.2 to 5 mm.';
        $edgeSize = max(0.2, min(5.0, $edgeSize));
    }
    if ($edge !== 'none' && $edgeSize > $above - 0.2 && !$s['lip']) {
        $errors[] = 'The top edge ' . $edge . ' must be smaller than the block height above the feet.';
        $edgeSize = max(0.2, $above - 0.2);
    }
    $s['edge'] = $edge;
    $s['edge_size'] = $edgeSize;
    $s['shell'] = cad_gbase_bool($in, 'shell', false);
    $wall = cad_gbase_num($in['wall'] ?? null, $d['wall']);
    $floor = cad_gbase_num($in['floor'] ?? null, $d['floor']);
    if ($s['shell']) {
        if ($wall < 0.8 || $wall > 6.0) {
            $errors[] = 'Shell wall thickness must be 0.8 to 6 mm.';
            $wall = max(0.8, min(6.0, $wall));
        }
        if ($floor < 0.8 || $floor > 20.0) {
            $errors[] = 'Shell floor thickness (above the feet) must be 0.8 to 20 mm.';
            $floor = max(0.8, min(20.0, $floor));
        }
        if ($wall * 2 + 2.0 > min($s['W'], $s['D'])) {
            $errors[] = 'The shell walls are too thick for this grid size.';
        }
        if ($floor >= $above + $s['lip_h'] - 0.4) {
            $errors[] = 'The shell floor must leave at least 0.4 mm of cavity below the top.';
            $floor = max(0.8, $above + $s['lip_h'] - 0.4);
        }
    }
    $s['wall'] = $wall;
    $s['floor'] = $floor;
    if ($s['lip'] && $s['H'] < 7.35) {
        $errors[] = 'A stacking lip needs a block top of at least 7.35 mm (the lip profile starts 2.6 mm below the rim, above the 4.75 mm feet).';
    }
    $s['floor_z'] = $foot + $floor;
    // Screw holes: 3 mm diameter, up to 6 mm deep from the bottom, leaving at least 1 mm of material above.
    $limit = $s['shell'] ? $s['floor_z'] : $s['H'];
    $s['screw_depth'] = max(0.0, min(6.0, $limit - 1.0));
    if ($s['screws'] && $s['screw_depth'] < 3.0) {
        $warnings[] = 'The screw holes are only ' . cad_gbase_fmt($s['screw_depth'], 1) . ' mm deep because the material above the feet is thin.';
    }
    if ($s['shell'] && $s['magnets'] && $floor < 2.4) {
        $warnings[] = 'With a shell floor under 2.4 mm the 2 mm magnet holes leave less than 0.4 mm of floor.';
    }
    $cells = $gx * $gy;
    $s['magnet_count'] = $s['magnets'] ? 4 * $cells : 0;
    $s['screw_count'] = $s['screws'] ? 4 * $cells : 0;
    $s['volume_mm3'] = cad_gbase_volume($s);
    return ['ok' => !$errors, 'errors' => $errors, 'warnings' => $warnings, 'spec' => $s];
}

/** Approximate solid volume (mm^3) from the profiles; the built model is exact. */
function cad_gbase_volume(array $s): float {
    $A = fn(float $size, float $r): float => cad_gbase_rrect_area($size, $size, $r);
    $frustum = fn(float $a0, float $a1, float $h): float => $h / 3.0 * ($a0 + $a1 + sqrt($a0 * $a1));
    $foot = $frustum($A(35.6, 0.8), $A(37.2, 1.6), 0.8) + $A(37.2, 1.6) * 1.8 + $frustum($A(37.2, 1.6), $A(41.5, 3.75), 2.15);
    $v = $foot * $s['grid_x'] * $s['grid_y'];
    $body = cad_gbase_rrect_area($s['W'], $s['D'], 3.75);
    $v += $body * $s['above'];
    if ($s['lip']) {
        $v += $body * 4.4;
        // lip profile removed: integrate the ring between outer and inner offsets (approx.)
        $secs = [[-2.6, $s['wall']], [0.0, 2.6], [0.7, 1.9], [2.5, 1.9], [4.4, 0.0], [5.4, 0.0]];
        for ($i = 0; $i < count($secs) - 1; $i++) {
            [$z0, $i0] = $secs[$i];
            [$z1, $i1] = $secs[$i + 1];
            $z0 = max($z0, 0.0);
            if ($z1 <= $z0) {
                continue;
            }
            $r0 = $body - cad_gbase_rrect_area($s['W'] - 2 * $i0, $s['D'] - 2 * $i0, max(0.4, 3.75 - $i0));
            $r1 = $body - cad_gbase_rrect_area($s['W'] - 2 * $i1, $s['D'] - 2 * $i1, max(0.4, 3.75 - $i1));
            $v -= ($z1 - $z0) * ($r0 + $r1) / 2.0;
        }
    }
    if ($s['shell']) {
        $cav = cad_gbase_rrect_area($s['W'] - 2 * $s['wall'], $s['D'] - 2 * $s['wall'], max(0.4, 3.75 - $s['wall']));
        $v -= $cav * ($s['top'] - $s['floor_z']);
    }
    $n = $s['grid_x'] * $s['grid_y'] * 4;
    if ($s['magnets']) {
        $v -= $n * M_PI * 9.0 * 2.0;
    }
    if ($s['screws']) {
        $depth = $s['screws'] && $s['magnets'] ? max(0.0, $s['screw_depth'] - 2.0) : $s['screw_depth'];
        $v -= $n * M_PI * 2.25 * $depth;
    }
    if ($s['edge'] !== 'none' && !$s['shell']) {
        $e = $s['edge_size'];
        $per = 2 * ($s['W'] + $s['D']) - 2 * M_PI * 3.75 + 2 * M_PI * 3.75;
        $cut = $s['edge'] === 'chamfer' ? $e * $e / 2 : $e * $e * (1 - M_PI / 4);
        $v -= $per * $cut;
    }
    return max(0.0, $v);
}

function cad_gbase_script(array $s): array {
    $cmds = [];
    $add = function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_gbase_mm';
    $W = $s['W'];
    $D = $s['D'];
    $gx = $s['grid_x'];
    $gy = $s['grid_y'];
    $H = $s['H'];
    $body = 'GridfinityBase';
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

    foreach ([
        'grid_x' => (string)$gx, 'grid_y' => (string)$gy,
        'block_above_feet' => $mm($s['above']), 'top_face_z' => $mm($H),
    ] as $k => $v) {
        $add('parameters.add', ['name' => $k, 'expression' => $v, 'unit' => str_contains($v, 'mm') ? 'mm' : '']);
    }

    // Solid block from the top of the feet up to the rim.
    $rect('Block', 4.75, 0.0);
    $add('solid.extrude', ['distance' => $mm($s['above']), 'name' => 'Block', 'body_name' => $body]);

    // Gridfinity feet (same profile as the Gridfinity Bin Generator).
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

    $holes = [];
    if ($s['magnets'] || $s['screws']) {
        for ($ix = 0; $ix < $gx; $ix++) {
            for ($iy = 0; $iy < $gy; $iy++) {
                $fx = -$gx * 42 / 2 + 21 + $ix * 42;
                $fy = -$gy * 42 / 2 + 21 + $iy * 42;
                foreach ([[-1, -1], [-1, 1], [1, -1], [1, 1]] as [$sx, $sy]) {
                    $holes[] = [$fx + $sx * 13.0, $fy + $sy * 13.0];
                }
            }
        }
    }
    $k = 0;
    if ($s['magnets']) {
        foreach ($holes as [$mx, $my]) {
            $add('solid.cylinder', ['diameter' => '6 mm', 'height' => '2 mm', 'base' => [$mm($mx), $mm($my), '0 mm'], 'operation' => 'cut', 'targets' => [$body], 'name' => 'FootMagnet' . (++$k)]);
        }
    }
    $k = 0;
    if ($s['screws'] && $s['screw_depth'] > 0.2) {
        foreach ($holes as [$mx, $my]) {
            $add('solid.cylinder', ['diameter' => '3 mm', 'height' => $mm($s['screw_depth']), 'base' => [$mm($mx), $mm($my), '0 mm'], 'operation' => 'cut', 'targets' => [$body], 'name' => 'FootScrew' . (++$k)]);
        }
    }

    if ($s['lip']) {
        // Standard Gridfinity stacking lip, 4.4 mm above the rim (same as the Bin Generator).
        $rect('LipBlock', $H, 0.0);
        $add('solid.extrude', ['distance' => '4.4 mm', 'operation' => 'join', 'targets' => [$body], 'name' => 'StackingLip']);
        $secs = [[$H - 2.6, $s['shell'] ? $s['wall'] : 2.6], [$H, 2.6], [$H + 0.7, 1.9], [$H + 2.5, 1.9], [$H + 4.4, 0.0], [$H + 5.4, 0.0]];
        if (!$s['shell']) {
            // Solid blank with a lip: the lip profile is cut, but the inside stays solid.
            // Cut only the lip ring by leaving the core: use the profile as a ring cut.
            $secs = [[$H - 2.6, 2.6], [$H, 2.6], [$H + 0.7, 1.9], [$H + 2.5, 1.9], [$H + 4.4, 0.0], [$H + 5.4, 0.0]];
        }
        foreach ($secs as $i => [$z, $ins]) {
            $rect('Lip' . $i, $z, $ins);
        }
        for ($i = 0; $i < count($secs) - 1; $i++) {
            $add('solid.loft', ['sections' => [['sketch' => 'Lip' . $i], ['sketch' => 'Lip' . ($i + 1)]], 'operation' => 'cut', 'targets' => [$body], 'name' => 'LipProfile' . $i]);
        }
        if (!$s['shell']) {
            // Refill the core removed by the lip profile cut, up to the rim level H.
            $rect('LipCore', $H - 2.6, 2.6);
            $add('solid.extrude', ['distance' => $mm(2.6), 'operation' => 'join', 'targets' => [$body], 'name' => 'LipCoreFill']);
        }
    }

    if ($s['shell']) {
        $rect('Cavity', $s['floor_z'], $s['wall']);
        $add('solid.extrude', ['distance' => $mm($s['top'] - $s['floor_z'] + 1.0), 'operation' => 'cut', 'targets' => [$body], 'name' => 'ShellCavity']);
    }

    if ($s['edge'] !== 'none') {
        $zt = $s['top'];
        $picks = [[0.0, $D / 2, $zt], [0.0, -$D / 2, $zt], [$W / 2, 0.0, $zt], [-$W / 2, 0.0, $zt]];
        $picks = array_map(fn($p) => [round($p[0], 4), round($p[1], 4), round($p[2], 4)], $picks);
        if ($s['edge'] === 'chamfer') {
            $add('solid.chamfer', ['edges' => $picks, 'distance' => $mm($s['edge_size']), 'name' => 'TopEdgeChamfer']);
        } else {
            $add('solid.fillet', ['edges' => $picks, 'radius' => $mm($s['edge_size']), 'name' => 'TopEdgeFillet']);
        }
        if ($s['shell']) {
            $iw = $s['wall'];
            $ip = [[0.0, $D / 2 - $iw, $zt], [0.0, -$D / 2 + $iw, $zt], [$W / 2 - $iw, 0.0, $zt], [-$W / 2 + $iw, 0.0, $zt]];
            $ip = array_map(fn($p) => [round($p[0], 4), round($p[1], 4), round($p[2], 4)], $ip);
            if ($s['edge'] === 'chamfer') {
                $add('solid.chamfer', ['edges' => $ip, 'distance' => $mm(min($s['edge_size'], $iw - 0.2)), 'name' => 'TopInnerChamfer']);
            } else {
                $add('solid.fillet', ['edges' => $ip, 'radius' => $mm(min($s['edge_size'], $iw - 0.2)), 'name' => 'TopInnerFillet']);
            }
        }
    }

    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => [
        'generator' => 'gridfinity-base',
        'grid' => [$gx, $gy],
        'block_above_feet_mm' => $s['above'],
        'top_face_z_mm' => $H,
        'origin' => 'XY centre of the footprint, Z = 0 at the bottom of the feet',
        'stacking_lip' => $s['lip'],
        'shell' => $s['shell'],
        'magnet_holes' => $s['magnets'],
        'screw_holes' => $s['screws'],
    ]]);
    return $cmds;
}

function cad_gbase_json(array $s): string {
    return json_encode(cad_gbase_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function cad_gbase_height_label(array $s): string {
    if ($s['height_mode'] === 'full_u') {
        return cad_gbase_fmt($s['full_u'], 2) . 'U';
    }
    return cad_gbase_fmt($s['above'], 2) . 'mm';
}

function cad_gbase_basename(array $s): string {
    return 'gridfinity-base-' . $s['grid_x'] . 'x' . $s['grid_y'] . '-' . strtolower(cad_gbase_height_label($s))
        . ($s['shell'] ? '-shell' : '') . ($s['lip'] ? '-lip' : '');
}

function cad_gbase_autoname(array $s): array {
    $grid = $s['grid_x'] . 'x' . $s['grid_y'];
    $hl = cad_gbase_height_label($s);
    $title = 'Gridfinity Base ' . $grid . ' ' . $hl . ($s['shell'] ? ' Shell' : '') . ($s['lip'] ? ' Lip' : '');
    $parts = [
        $grid . ' grid',
        cad_gbase_fmt($s['above'], 2) . ' mm block above the feet (top face at Z = ' . cad_gbase_fmt($s['H'], 2) . ' mm)',
        $s['shell'] ? 'hollow shell, ' . cad_gbase_fmt($s['wall']) . ' mm walls' : 'solid block',
        $s['lip'] ? 'stacking lip' : 'no stacking lip',
    ];
    if ($s['magnets']) {
        $parts[] = 'magnet holes';
    }
    if ($s['screws']) {
        $parts[] = 'screw holes';
    }
    $slug = function_exists('cad_autoname_slugify') ? cad_autoname_slugify($title) : strtolower(str_replace(' ', '-', $title));
    return ['slug' => $slug, 'title' => $title, 'message' => mb_substr('Generate Gridfinity base: ' . implode(', ', $parts), 0, 200)];
}

function cad_gbase_readme(array $s): string {
    $f = fn(float $v, int $d = 2): string => cad_gbase_fmt($v, $d);
    $t = '# Gridfinity Base ' . $s['grid_x'] . 'x' . $s['grid_y'] . ' ' . cad_gbase_height_label($s) . "\n\n";
    $t .= cad_gbase_description($s) . "\n\n";
    $t .= "## Importing into SolidWorks\n\n";
    $t .= "Open the .STEP file (File > Open, file type STEP). It imports as a solid body named GridfinityBase.\n\n";
    $t .= "## Origin and orientation\n\n";
    $t .= "- Origin: centre of the footprint in X and Y.\n";
    $t .= "- Z = 0: the bottom of the Gridfinity feet. +Z points up.\n";
    $t .= "- +X: along the grid width (" . $s['grid_x'] . " units). +Y: along the grid depth (" . $s['grid_y'] . " units).\n";
    $t .= "- Top face (the flat face to sketch your holder on): Z = " . $f($s['H']) . " mm" . ($s['lip'] ? " (the rim; the stacking lip rises to Z = " . $f($s['top']) . " mm)" : '') . ".\n";
    $t .= "- Top of the feet: Z = 4.75 mm. Block above the feet: " . $f($s['above']) . " mm.\n\n";
    $t .= "## Dimensions\n\n";
    $t .= "- Footprint: " . $f($s['W']) . " x " . $f($s['D']) . " mm (" . $s['grid_x'] . " x " . $s['grid_y'] . " units at 42 mm pitch, 0.5 mm clearance).\n";
    $t .= "- Feet: Gridfinity profile 0.8 + 1.8 + 2.15 mm, 4.75 mm tall, 41.5 mm cell, 3.75 mm corner radius. Matches the CAD Repo bins.\n";
    $t .= "- Magnet holes: " . ($s['magnets'] ? $s['magnet_count'] . ' holes, 6 mm diameter x 2 mm deep, 13 mm from each cell centre' : 'none') . ".\n";
    $t .= "- Screw holes: " . ($s['screws'] ? $s['screw_count'] . ' holes, 3 mm diameter x ' . $f($s['screw_depth']) . ' mm deep, concentric with the magnet positions' : 'none') . ".\n";
    $t .= "- Stacking lip: " . ($s['lip'] ? 'yes, 4.4 mm' : 'no') . ".\n";
    $t .= "- Top edge: " . ($s['edge'] === 'none' ? 'sharp' : $s['edge'] . ' ' . $f($s['edge_size']) . ' mm') . ".\n";
    $t .= "- Body: " . ($s['shell'] ? 'hollow shell, ' . $f($s['wall']) . ' mm walls, ' . $f($s['floor']) . ' mm floor above the feet (inside floor at Z = ' . $f($s['floor_z']) . ' mm)' : 'solid block') . ".\n\n";
    $t .= "Generated by the CAD Repo Gridfinity Base Creator (/cad/gridfinity-base). generate_gridfinity_base.php and generator-params.json hold the generator and its parameters.\n";
    return $t;
}

function cad_gbase_description(array $s): string {
    $f = fn(float $v, int $d = 2): string => cad_gbase_fmt($v, $d);
    $t = 'Gridfinity base blank, ' . $s['grid_x'] . ' x ' . $s['grid_y'] . ' units, footprint ' . $f($s['W']) . ' x ' . $f($s['D']) . ' mm. '
        . ($s['shell'] ? 'Hollow shell' : 'Solid block') . ' ' . $f($s['above']) . ' mm above the 4.75 mm feet, flat top face at Z = ' . $f($s['H']) . ' mm. '
        . ($s['lip'] ? 'Stacking lip (+4.4 mm). ' : 'No stacking lip. ')
        . ($s['magnets'] ? $s['magnet_count'] . ' magnet holes (6 x 2 mm). ' : 'No magnet holes. ')
        . ($s['screws'] ? $s['screw_count'] . ' screw holes (3 mm). ' : 'No screw holes. ')
        . ($s['edge'] !== 'none' ? 'Top edge ' . $s['edge'] . ' ' . $f($s['edge_size']) . ' mm. ' : '')
        . 'Origin at the XY centre, Z = 0 at the bottom of the feet.';
    return $t;
}

function cad_gbase_stage(array $spec, string $base): array {
    $id = '.gbase-gen-' . bin2hex(random_bytes(5));
    $dir = CAD_DESIGNS . '/' . $id;
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create a temporary folder.'];
    }
    $json = $dir . '/' . $base . '.json';
    if (file_put_contents($json, cad_gbase_json($spec)) === false) {
        cad_rmdir_tree($dir);
        return ['ok' => false, 'error' => 'Could not write the generated design.'];
    }
    return ['ok' => true, 'id' => $id, 'dir' => $dir, 'json' => $json, 'rel' => $id . '/' . $base . '.json'];
}

function cad_gbase_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['gbase'] = null;
    if (!preg_match('/^\.gbase-gen-[a-f0-9]{10}$/', $id)) {
        return;
    }
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

/** Build outputs with solidcraft-cli. $outs: list of output paths; $sc: optional .sc save path. */
function cad_gbase_build(string $json, array $outs, ?string $sc = null): array {
    $argv = [CAD_CLI, 'run', $json];
    foreach ($outs as $o) {
        array_push($argv, '--out', $o);
    }
    if ($sc !== null) {
        array_push($argv, '--save', $sc);
    }
    $argv[] = '--validation';
    $argv[] = 'off';
    $run = cad_proc($argv, dirname($json), CAD_BUILD_TIMEOUT);
    $bad = $run['code'] !== 0;
    foreach ($outs as $o) {
        if (!is_file($o) || filesize($o) < 16) {
            $bad = true;
        }
    }
    if ($sc !== null && (!is_file($sc) || filesize($sc) < 16)) {
        $bad = true;
    }
    if ($bad) {
        if (!empty($run['timed_out'])) {
            return ['ok' => false, 'error' => cad_job_timeout_message('gridfinity-base')];
        }
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        return ['ok' => false, 'error' => 'SolidCraft could not build the base.' . ($msg !== '' ? ' ' . mb_substr($msg, 0, 400) : '')];
    }
    return ['ok' => true];
}

function cad_gbase_params(array $s): array {
    return array_intersect_key($s, array_flip([
        'grid_x', 'grid_y', 'height_mode', 'above_mm', 'above_u', 'full_u', 'above', 'H',
        'magnets', 'screws', 'lip', 'edge', 'edge_size', 'shell', 'wall', 'floor',
    ]));
}

function cad_gbase_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) {
        return 'The form expired. Reload the page and try again.';
    }
    $r = cad_gbase_resolve($_POST);
    if (!$r['ok']) {
        return implode(' ', $r['errors']);
    }
    $spec = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['step', 'stl', '3mf', 'json', 'sc', 'zip', 'save', 'render'], true)) {
        return 'Unknown action.';
    }
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : cad_print_generator_default_preset($_POST);
    if (!isset($presets[$presetId])) {
        $presetId = cad_print_generator_default_preset($_POST);
    }
    $presetId = cad_print_generator_preset($_POST, $presetId);
    $base = cad_gbase_basename($spec);
    $stage = cad_gbase_stage($spec, $base);
    if (!$stage['ok']) {
        return $stage['error'];
    }
    $id = $stage['id'];
    $GLOBALS['cad_staged_ids']['gbase'] = $id;
    cad_job_stage_safe('Generating design', 5);
    register_shutdown_function(static function () use ($id): void {
        cad_gbase_unstage($id);
    });
    try {
        $dir = $stage['dir'];
        if ($action === 'json') {
            cad_job_deliver($stage['json'], $base . '.json', 'application/json');
            cad_gbase_unstage($id);
            exit;
        }
        if ($action === 'render') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $stl = $dir . '/' . $base . '.stl';
            $b = cad_gbase_build($stage['json'], [$stl]);
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_stage_safe('Rendering preview', 75, ['build']);
            $png = $dir . '/' . $base . '.png';
            $shot = cad_thumb_render($stl, $png);
            if (!$shot['ok']) {
                return $shot['error'];
            }
            $jobId = cad_job_current();
            if ($jobId === null) {
                header('Content-Type: image/png');
                header('Cache-Control: no-store');
                readfile($png);
                cad_gbase_unstage($id);
                exit;
            }
            if (!@copy($png, cad_job_dir($jobId) . '/preview.png')) {
                return 'Could not store the preview image.';
            }
            cad_job_update($jobId, [
                'state' => 'done', 'stage' => 'Preview ready', 'percent' => 100,
                'preview' => true, 'finished' => microtime(true),
            ]);
            cad_gbase_unstage($id);
            exit;
        }
        if (in_array($action, ['step', 'stl', 'sc'], true)) {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            if ($action === 'sc') {
                $out = $dir . '/' . $base . '.sc';
                $b = cad_gbase_build($stage['json'], [], $out);
                $type = 'application/octet-stream';
            } else {
                $out = $dir . '/' . $base . '.' . $action;
                $b = cad_gbase_build($stage['json'], [$out]);
                $type = $action === 'step' ? 'application/step' : 'model/stl';
            }
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_deliver($out, basename($out), $type);
            cad_gbase_unstage($id);
            exit;
        }
        if ($action === 'zip') {
            cad_job_stage_safe('Building STEP and STL with solidcraft-cli', 10, ['build']);
            $step = $dir . '/' . $base . '.step';
            $stl = $dir . '/' . $base . '.stl';
            $b = cad_gbase_build($stage['json'], [$step, $stl]);
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_stage_safe('Packing ZIP', 85, ['pack']);
            $zip = $dir . '/' . $base . '.zip';
            try {
                cad_zip_write($zip, [
                    $base . '.step' => ['file' => $step],
                    $base . '.stl' => ['file' => $stl],
                    $base . '.json' => ['file' => $stage['json']],
                    'README.md' => cad_gbase_readme($spec),
                ]);
            } catch (Throwable $e) {
                return 'Could not build the ZIP: ' . $e->getMessage();
            }
            cad_job_deliver($zip, $base . '.zip', 'application/zip');
            cad_gbase_unstage($id);
            exit;
        }

        // 3mf, or save (which also stores the 3mf).
        cad_job_stage_safe('Building with solidcraft-cli', 10, ($action === '3mf' ? ['build', 'pack'] : ['build', 'pack', 'save']));
        $dest = $dir . '/' . $base . '.3mf';
        $built = cad_build_multiplate_3mf($id, [['rel' => $stage['rel'], 'name' => 'Gridfinity base', 'gridfinity_base' => true]], $dest, ['preset' => $presetId, 'brim' => cad_3mf_gridfinity_brim_enabled($_POST), 'fuzzy_skin' => cad_fuzzy_skin_enabled($_POST)]);
        if (!$built['ok'] || !is_file($dest)) {
            return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        }
        cad_job_stage_safe('Packing .3mf', 85, ['pack']);
        if ($action === '3mf') {
            cad_job_deliver($dest, cad_print_material_filename($base, $presetId), 'model/3mf');
            cad_gbase_unstage($id);
            exit;
        }

        $auto = cad_gbase_autoname($spec);
        $title = $auto['title'];
        if (function_exists('cad_autoname_for_save')) {
            $nm = cad_autoname_for_save($auto, $_POST);
            if (!$nm['ok']) {
                return $nm['error'];
            }
            $slug = $nm['slug'];
            $title = $nm['title'];
            $message = $nm['message'];
        } else {
            $slug = strtolower(trim((string)($_POST['project_slug'] ?? '')));
            if ($slug === '') {
                $slug = $auto['slug'];
            }
            $message = trim((string)($_POST['commit_message'] ?? ''));
            if ($message === '') {
                $message = $auto['message'];
            }
        }
        if (!cad_slug_ok($slug)) {
            return 'Project name must be lowercase letters, numbers, dash or underscore.';
        }
        $pdir = CAD_DESIGNS . '/' . $slug;
        if (file_exists($pdir)) {
            if (!cad_can_view_project($slug, $user)) {
                return 'That project name is not available. Choose another project name.';
            }
            return 'A project named ' . $slug . ' already exists. Choose another project name.';
        }
        $visibility = cad_requested_visibility($_POST);
        if ($visibility === null) {
            return 'Visibility must be public or private.';
        }
        if (!mkdir($pdir, 0775)) {
            return 'Could not create the project folder.';
        }
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($pdir . '/print-files', 0775, true)) {
            cad_rmdir_tree($pdir);
            return 'Could not create the project folder.';
        }
        $sc = $dir . '/' . $base . '.sc';
        $step = $dir . '/' . $base . '.step';
        $stl = $dir . '/' . $base . '.stl';
        $b = cad_gbase_build($stage['json'], [$step, $stl], $sc);
        $ok = copy($stage['json'], $pdir . '/' . $base . '.json')
            && copy($dest, $pdir . '/print-files/' . $base . '.3mf');
        if ($b['ok']) {
            $ok = $ok && copy($sc, $pdir . '/' . $base . '.sc') && copy($step, $pdir . '/' . $base . '.step') && copy($stl, $pdir . '/' . $base . '.stl');
        }
        $genSrc = __DIR__ . '/gridfinity_bases.php';
        if (is_file($genSrc)) {
            $ok = $ok && copy($genSrc, $pdir . '/generate_gridfinity_base.php');
        }
        $ok = $ok && file_put_contents($pdir . '/generator-params.json', json_encode(cad_fuzzy_skin_params(cad_gbase_params($spec), $_POST), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false;
        $ok = $ok && file_put_contents($pdir . '/README.md', cad_gbase_readme($spec)) !== false;
        if (!$ok) {
            cad_rmdir_tree($pdir);
            return 'Could not write the project files.';
        }
        $meta = cad_project_meta($slug);
        $meta['title'] = $title;
        $meta['status'] = 'Draft';
        $meta['printer'] = 'Bambu Lab X2D';
        $meta['material'] = 'ASA';
        $meta['description'] = cad_gbase_description($spec);
        $meta['tags'] = ['gridfinity', 'base', 'base-blank', 'solidworks', 'gridfinity-base-creator', 'asa', 'bambu-x2d'];
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', $meta['tags']))));
        $meta['notes'] = 'Generated by the CAD Repo Gridfinity Base Creator.' . "\n"
            . 'Origin: XY centre of the footprint, Z = 0 at the bottom of the feet. Top face at Z = ' . cad_gbase_fmt($spec['H']) . ' mm.' . "\n"
            . 'Gridfinity feet match the Gridfinity Bin Generator (0.8 + 1.8 + 2.15 mm, 4.75 mm tall).' . "\n"
            . 'Print preset: ' . (string)($presets[$presetId]['label'] ?? $presetId) . '.';
        $bom = [];
        if ($spec['magnets']) {
            $bom[] = ['qty' => (int)$spec['magnet_count'], 'name' => 'Neodymium disc magnet, 6 mm diameter x 2 mm thick', 'spec' => 'Gridfinity base magnet, 6 x 2 mm.', 'usage' => 'Four per Gridfinity unit, pressed into the foot holes', 'links' => []];
        }
        if ($bom) {
            $meta['bom'] = $bom;
        }
        $meta['file_settings'] = cad_3mf_gridfinity_file_settings($pdir, $base, cad_3mf_gridfinity_brim_enabled($_POST));
        $meta['generator'] = [
            'name' => 'gridfinity-base',
            'print_preset' => $presetId,
            'nozzle' => cad_nozzle_generator_request($_POST['nozzle'] ?? null),
            'parameters' => cad_fuzzy_skin_params(cad_gbase_params($spec), $_POST),
        ];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_print_material_save($slug, $pdir, $base, $presetId);
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);
        if (function_exists('cad_thumb_auto')) {
            cad_job_stage_safe('Rendering thumbnail', 92);
            cad_thumb_auto($slug);
        }
        $c = cad_git_commit_paths([$slug], mb_substr($message, 0, 200), $user);
        if (function_exists('cad_revision_auto_initial')) {
            cad_revision_auto_initial($slug, $user);
        }
        cad_gbase_unstage($id);
        [$msg, $kind] = cad_commit_note($c, 'Saved ' . $slug . ' to CAD Repo and committed it.');
        cad_flash($msg, $kind);
        cad_job_finish_redirect('/project/' . rawurlencode($slug), 'Saved ' . $slug . ' to CAD Repo.');
    } finally {
        cad_gbase_unstage($id);
    }
    return '';
}

function cad_gbase_page(array $user): void {
    $error = '';
    $in = $_GET;
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST' && in_array((string)($_POST['action'] ?? ''), ['preview', 'autoname'], true)) {
        header('Content-Type: application/json');
        if (!cad_csrf_ok()) {
            cad_session_release();
            http_response_code(400);
            echo json_encode(['ok' => false, 'errors' => ['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $pr = cad_gbase_resolve($_POST);
        if ((string)$_POST['action'] === 'autoname') {
            $auto = cad_gbase_autoname($pr['spec']);
            if (function_exists('cad_autoname_payload')) {
                $auto = cad_autoname_payload($auto);
            }
            echo json_encode(['ok' => $pr['ok'], 'autoname' => $auto], JSON_UNESCAPED_SLASHES);
            exit;
        }
        echo json_encode(cad_gbase_preview_payload($pr), JSON_UNESCAPED_SLASHES);
        exit;
    }
    cad_gen_sweep();
    if ($method === 'POST') {
        $in = $_POST;
        $err = cad_job_handle_generator_post('gridfinity-base', $user);
        $error = $err ?? '';
    }
    $r = cad_gbase_resolve($in);
    $spec = $r['spec'];
    if (!$r['ok'] && $error === '') {
        $error = implode(' ', $r['errors']);
    }
    $printPresets = cad_3mf_presets();
    $printId = is_string($in['print_preset'] ?? null) && isset($printPresets[$in['print_preset']]) ? $in['print_preset'] : cad_print_generator_default_preset($in);
    $printId = cad_print_generator_preset($in, $printId);
    $f = static fn(string $k, int $d = 2): string => cad_h(cad_gbase_fmt((float)$spec[$k], $d));
    $sel = static fn(string $a, string $b): string => $a === $b ? ' selected' : '';
    $chk = static fn(bool $b): string => $b ? ' checked' : '';

    $h = '<div class="bracket-page bin-page gbase-page">';
    $h .= '<h1>Gridfinity Base Creator</h1>' . cad_gensave_banner($user) . '';
    $h .= '<p class="muted">Plain Gridfinity base blanks to import into SolidWorks and build your own holder on top of. Download STEP (best for SolidWorks), STL, a Bambu Studio .3MF, or the SolidCraft source. The feet match the Gridfinity Bin Generator.</p>';
    if ($error !== '') {
        $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    }
    foreach ($r['warnings'] as $w) {
        $h .= '<p class="flash warn">' . cad_h($w) . '</p>';
    }
    $h .= '<form method="post" action="' . cad_h(cad_url('/gridfinity-base')) . '" id="gbase-form">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';

    $h .= '<section class="panel"><h2>1. Size</h2><div class="bracket-fields">';
    $h .= '<label>Grid width (units)<input type="number" step="1" min="1" max="8" name="grid_x" value="' . (int)$spec['grid_x'] . '"><span class="small muted">42 mm pitch. 6 units = 251.5 mm, fits the X2D bed.</span></label>';
    $h .= '<label>Grid depth (units)<input type="number" step="1" min="1" max="8" name="grid_y" value="' . (int)$spec['grid_y'] . '"></label>';
    $h .= '<label>Height entered as<select name="height_mode">';
    foreach ([
        'above_mm' => 'Block above the feet, in mm',
        'above_u' => 'Block above the feet, in units (7 mm)',
        'full_u' => 'Full block height in Gridfinity units (3U, 5U, ...)',
    ] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, $spec['height_mode']) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select><span class="small muted">Only the field that matches this choice is used.</span></label>';
    $h .= '<label>Block above the feet (mm)<input type="number" step="any" min="0.8" max="200" name="above_mm" value="' . $f('above_mm') . '"><span class="small muted">Default 3 mm, so the flat top sits at Z = 7.75 mm.</span></label>';
    $h .= '<label>Block above the feet (U)<input type="number" step="0.25" min="0.25" max="28" name="above_u" value="' . $f('above_u') . '"></label>';
    $h .= '<label>Full block height (U)<input type="number" step="0.5" min="1" max="29" name="full_u" value="' . $f('full_u') . '"><span class="small muted">Overall height from the bottom of the feet, 7 mm per unit. 3U = 21 mm, 5U = 35 mm.</span></label>';
    $h .= '</div><div class="actions preset-row">';
    $h .= '<button class="btn secondary" type="button" data-preset="blank">Thin blank (3 mm)</button>';
    $h .= '<button class="btn secondary" type="button" data-preset="3u">Full block 3U</button>';
    $h .= '<button class="btn secondary" type="button" data-preset="5u">Full block 5U</button>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>2. Features</h2><div class="bracket-fields">';
    $h .= '<label class="check"><input type="hidden" name="magnets" value="0"><input type="checkbox" name="magnets" value="1"' . $chk($spec['magnets']) . '> Magnet holes in the feet (6 × 2 mm, 4 per unit)</label>';
    $h .= '<label class="check"><input type="hidden" name="screws" value="0"><input type="checkbox" name="screws" value="1"' . $chk($spec['screws']) . '> Screw holes in the feet (3 mm, up to 6 mm deep)</label>';
    $h .= '<label class="check"><input type="hidden" name="lip" value="0"><input type="checkbox" name="lip" value="1"' . $chk($spec['lip']) . '> Stacking lip (+4.4 mm, off by default for a blank)</label>';
    $h .= '<label>Top edge<select name="edge">';
    foreach (['none' => 'Sharp', 'chamfer' => 'Chamfer', 'fillet' => 'Fillet (round)'] as $k => $lab) {
        $h .= '<option value="' . $k . '"' . $sel($k, $spec['edge']) . '>' . cad_h($lab) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Top edge size (mm)<input type="number" step="0.1" min="0.2" max="5" name="edge_size" value="' . $f('edge_size') . '"></label>';
    $h .= '<label class="check"><input type="hidden" name="shell" value="0"><input type="checkbox" name="shell" value="1"' . $chk($spec['shell']) . '> Hollow shell instead of a solid block (bin-like starting point)</label>';
    $h .= '<label>Shell wall thickness (mm)<input type="number" step="0.1" min="0.8" max="6" name="wall" value="' . $f('wall') . '"></label>';
    $h .= '<label>Shell floor thickness (mm)<input type="number" step="0.05" min="0.8" max="20" name="floor" value="' . $f('floor') . '"><span class="small muted">Above the feet.</span></label>';
    $h .= '</div></section>';

    // Final steps are assembled here and rendered after the previews and summary.
    $beforeFinalPanels = $h;
    $h = '<section class="panel gen-print-panel" id="gen-print-settings"><h2>3. Print settings</h2><div class="bracket-fields">';
    $h .= cad_print_material_field($in, $printId);
    $h .= '<label>Print preset (.3MF)<select name="print_preset">';
    foreach ($printPresets as $pid => $pp) {
        $h .= '<option value="' . cad_h($pid) . '"' . ($pid === $printId ? ' selected' : '') . '>' . cad_h((string)$pp['label']) . '</option>';
    }
    $h .= '</select></label>';
    $h .= cad_3mf_gridfinity_brim_field($in);
    $h .= cad_fuzzy_skin_field($in);
    $h .= cad_nozzle_generator_field($in);
    $h .= '</div></section>';
    $h .= '<section class="panel gen-final-panel"><h2>4. Download or save</h2>';
    $h .= '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h .= '<p class="small muted">Preview builds the base from the options above and shows an isometric picture in the preview panel. Nothing is downloaded.</p>';
    $h .= '<div class="actions">';
    $h .= '<button class="btn" type="submit" name="action" value="step">Download STEP (SolidWorks)</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="zip">Download ZIP (STEP, STL, JSON, README)</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="stl">Download STL</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="3mf">Download .3MF</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="json">Download .json</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="sc">Download .sc</button>';
    $h .= '</div>';
    $auto = cad_gbase_autoname($spec);
    if (function_exists('cad_autoname_fields') && function_exists('cad_autoname_payload')) {
        $h .= cad_autoname_fields(cad_autoname_payload($auto), $in);
    } else {
        $h .= '<div class="save-row"><label>Project name<input type="text" name="project_slug" pattern="[a-z0-9][a-z0-9_-]{0,62}" placeholder="' . cad_h($auto['slug']) . '"></label>';
        $h .= '<label>Commit message<input type="text" name="commit_message" maxlength="200" placeholder="' . cad_h($auto['message']) . '"></label>';
    }
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : CAD_DEFAULT_VISIBILITY));
    $h .= '' . cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h .= '<p class="small muted">Saving creates a project with the STEP, STL, SolidCraft design, a Bambu Studio .3mf, a README with the origin convention, the generator script and its parameters, then commits it as Rev A.</p>';
    $h .= '</section>';
    $finalPanels = $h;
    $h = $beforeFinalPanels;
    $h .= '</div>';


    $h .= '<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><div id="gbase-svg"></div><p class="small muted">Top view (front at the bottom) and a side section. The origin is the XY centre, Z = 0 at the bottom of the feet.</p><div id="gbase-render"><p class="small muted" id="gbase-render-hint">Click Preview to render an isometric picture of the selected options.</p><img id="gbase-render-img" alt="Isometric preview of the Gridfinity base" hidden style="max-width:100%;height:auto;border:1px solid #ddd;background:#fff"><p id="gbase-render-stale" class="flash warn" hidden>Stale: the options changed after this preview. Click Preview again.</p></div><div id="gbase-live-notes"></div></section>';
    $specRowsHtml = '';
    foreach (cad_gbase_spec_rows($r) as $row) {
        $specRowsHtml .= '<tr><th>' . cad_h($row[0]) . '</th><td>' . cad_h($row[1]) . '</td></tr>';
    }
    $h .= '<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="gbase-spec"><tbody>' . $specRowsHtml . '</tbody></table></section>';
    $h .= '<section class="panel"><h2>SolidWorks import</h2><ul class="small">';
    $h .= '<li>Open the STEP file in SolidWorks (File &gt; Open, STEP). It comes in as a solid body.</li>';
    $h .= '<li>Origin: centred in X and Y on the footprint. Z = 0 is the bottom of the feet, +Z is up.</li>';
    $h .= '<li>+X runs along the grid width, +Y along the grid depth.</li>';
    $h .= '<li>Sketch on the flat top face. Its height is the "Top face Z" in the spec summary (4.75 mm feet + the block above them).</li>';
    $h .= '<li>The ZIP includes a README with the same notes.</li>';
    $h .= '</ul></section></div>' . $finalPanels . '</div></form></div>';
    $h .= '<script type="application/json" id="gbase-data">' . json_encode(cad_gbase_preview_payload($r), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    $h .= cad_gbase_page_js();
    if (function_exists('cad_autoname_js')) {
        $h .= cad_autoname_js();
    }
    $h .= cad_job_progress_js();
    cad_layout('Gridfinity Base Creator', $h, $user, '/gridfinity-base');
}

function cad_gbase_spec_rows(array $r): array {
    $s = $r['spec'];
    $f = fn(float $v, int $d = 2): string => cad_gbase_fmt($v, $d);
    $rows = [
        ['Grid', $s['grid_x'] . ' × ' . $s['grid_y']],
        ['Overall size', $f($s['W'], 1) . ' × ' . $f($s['D'], 1) . ' × ' . $f($s['top'], 2) . ' mm'],
        ['Block above the feet', $f($s['above'], 2) . ' mm (' . $f($s['above'] / 7.0, 2) . 'U)'],
        ['Top face Z', $f($s['H'], 2) . ' mm above the bottom of the feet'],
        ['Overall height', $f($s['top'], 2) . ' mm (' . $f($s['top'] / 7.0, 2) . 'U)' . ($s['lip'] ? ', including the 4.4 mm lip' : '')],
        ['Origin', 'XY centre, Z = 0 at the bottom of the feet'],
        ['Body', $s['shell'] ? 'Hollow shell, ' . $f($s['wall']) . ' mm walls, ' . $f($s['floor']) . ' mm floor above the feet' : 'Solid block'],
        ['Stacking lip', $s['lip'] ? 'yes (+4.4 mm)' : 'no'],
        ['Magnet holes', $s['magnets'] ? $s['magnet_count'] . ' (6 × 2 mm)' : 'none'],
        ['Screw holes', $s['screws'] ? $s['screw_count'] . ' (3 mm × ' . $f($s['screw_depth'], 1) . ' mm deep)' : 'none'],
        ['Top edge', $s['edge'] === 'none' ? 'sharp' : $s['edge'] . ' ' . $f($s['edge_size']) . ' mm'],
        ['Approx. volume', $f($s['volume_mm3'] / 1000.0, 1) . ' cm³'],
    ];
    return $rows;
}

function cad_gbase_preview_payload(array $r): array {
    $s = $r['spec'];
    $keep = ['grid_x', 'grid_y', 'W', 'D', 'H', 'top', 'above', 'lip', 'lip_h', 'shell', 'wall', 'floor', 'floor_z', 'magnets', 'screws', 'edge', 'edge_size', 'volume_mm3'];
    return ['ok' => $r['ok'], 'errors' => $r['errors'], 'warnings' => $r['warnings'], 'spec' => array_intersect_key($s, array_flip($keep)), 'spec_rows' => cad_gbase_spec_rows($r)];
}

function cad_gbase_page_js(): string {
    return <<<'JS'
<script>
(function () {
  var form = document.getElementById('gbase-form');
  var dataEl = document.getElementById('gbase-data');
  if (!form || !dataEl) return;
  var state = JSON.parse(dataEl.textContent);
  var timer = null;
  function fmt(v, d) { d = d === undefined ? 1 : d; return (Math.round(v * Math.pow(10, d)) / Math.pow(10, d)).toString(); }
  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function draw(p) {
    var s = p.spec;
    var svg = document.getElementById('gbase-svg');
    if (!svg || !s) return;
    var W = s.W, D = s.D, gx = s.grid_x, gy = s.grid_y;
    var k = Math.min(280 / W, 280 / D);
    var pad = 18;
    var topW = W * k + pad * 2;
    var secW = 250;
    var width = topW + secW + 20;
    var height = Math.max(D * k + pad * 2 + 14, 230);
    function TX(x) { return pad + (x + W / 2) * k; }
    function TY(y) { return pad + (D / 2 - y) * k; }
    var out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + width + ' ' + height + '" width="100%" style="max-width:' + width + 'px">';
    out += '<rect x="' + TX(-W / 2) + '" y="' + TY(D / 2) + '" width="' + W * k + '" height="' + D * k + '" rx="' + 3.75 * k + '" fill="' + (s.shell ? '#e8ebf0' : '#cfd6df') + '" stroke="#333"/>';
    if (s.shell) {
      var iw = s.wall;
      out += '<rect x="' + TX(-W / 2 + iw) + '" y="' + TY(D / 2 - iw) + '" width="' + (W - 2 * iw) * k + '" height="' + (D - 2 * iw) * k + '" rx="' + Math.max(0.4, 3.75 - iw) * k + '" fill="#ffffff" stroke="#8aa"/>';
    }
    for (var ix = 0; ix < gx; ix++) {
      for (var iy = 0; iy < gy; iy++) {
        var fx = -gx * 42 / 2 + 21 + ix * 42, fy = -gy * 42 / 2 + 21 + iy * 42;
        out += '<rect x="' + TX(fx - 20.75) + '" y="' + TY(fy + 20.75) + '" width="' + 41.5 * k + '" height="' + 41.5 * k + '" rx="' + 3.75 * k + '" fill="none" stroke="#9aa3af" stroke-dasharray="3 2"/>';
        if (s.magnets || s.screws) {
          [[-1, -1], [-1, 1], [1, -1], [1, 1]].forEach(function (q) {
            var cx = TX(fx + q[0] * 13), cy = TY(fy + q[1] * 13);
            if (s.magnets) out += '<circle cx="' + cx + '" cy="' + cy + '" r="' + 3 * k + '" fill="none" stroke="#555"/>';
            if (s.screws) out += '<circle cx="' + cx + '" cy="' + cy + '" r="' + 1.5 * k + '" fill="#555"/>';
          });
        }
      }
    }
    // origin marker
    out += '<line x1="' + (TX(0) - 8) + '" y1="' + TY(0) + '" x2="' + (TX(0) + 8) + '" y2="' + TY(0) + '" stroke="#c0392b"/>';
    out += '<line x1="' + TX(0) + '" y1="' + (TY(0) - 8) + '" x2="' + TX(0) + '" y2="' + (TY(0) + 8) + '" stroke="#c0392b"/>';
    out += '<text x="' + (TX(0) + 5) + '" y="' + (TY(0) - 5) + '" font-size="10" fill="#c0392b">origin</text>';
    out += '<text x="' + (topW / 2) + '" y="' + (height - 2) + '" text-anchor="middle" font-size="11" fill="#444">Top view, ' + fmt(W) + ' x ' + fmt(D) + ' mm</text>';
    // side section
    var sx = topW + 30;
    var ks = Math.min(200 / W, 150 / Math.max(s.top, 10));
    var base = height - 40;
    function SX(x) { return sx + 16 + (x + W / 2) * ks; }
    function SZ(z) { return base - z * ks; }
    var x0 = -W / 2, x1 = W / 2;
    out += '<polygon points="' + SX(x0 + 2.95) + ',' + SZ(0) + ' ' + SX(x1 - 2.95) + ',' + SZ(0) + ' ' + SX(x1 - 2.15) + ',' + SZ(0.8) + ' ' + SX(x1 - 2.15) + ',' + SZ(2.6) + ' ' + SX(x1) + ',' + SZ(4.75) + ' ' + SX(x0) + ',' + SZ(4.75) + ' ' + SX(x0 + 2.15) + ',' + SZ(2.6) + ' ' + SX(x0 + 2.15) + ',' + SZ(0.8) + '" fill="#c3c9d2" stroke="#333"/>';
    out += '<rect x="' + SX(x0) + '" y="' + SZ(s.H) + '" width="' + W * ks + '" height="' + (s.H - 4.75) * ks + '" fill="#d9dde3" stroke="#333"/>';
    if (s.lip) {
      out += '<rect x="' + SX(x0) + '" y="' + SZ(s.top) + '" width="' + W * ks + '" height="' + 4.4 * ks + '" fill="#b8c0cc" stroke="#333"/>';
    }
    if (s.shell) {
      out += '<rect x="' + SX(x0 + s.wall) + '" y="' + SZ(s.top) + '" width="' + (W - 2 * s.wall) * ks + '" height="' + (s.top - s.floor_z) * ks + '" fill="#fff" stroke="#8aa"/>';
    }
    // top face line and Z labels
    out += '<line x1="' + (SX(x0) - 6) + '" y1="' + SZ(s.H) + '" x2="' + (SX(x1) + 6) + '" y2="' + SZ(s.H) + '" stroke="#1f6feb" stroke-dasharray="4 2"/>';
    out += '<text x="' + (SX(x1) + 8) + '" y="' + (SZ(s.H) + 4) + '" font-size="10" fill="#1f6feb">top Z=' + fmt(s.H, 2) + '</text>';
    out += '<line x1="' + (SX(x0) - 6) + '" y1="' + SZ(0) + '" x2="' + (SX(x1) + 6) + '" y2="' + SZ(0) + '" stroke="#c0392b"/>';
    out += '<text x="' + (SX(x0) - 4) + '" y="' + (SZ(0) + 13) + '" font-size="10" fill="#c0392b">Z=0</text>';
    out += '<text x="' + ((SX(x0) + SX(x1)) / 2) + '" y="' + (height - 2) + '" text-anchor="middle" font-size="11" fill="#444">Side section</text>';
    out += '</svg>';
    svg.innerHTML = out;
    var tb = document.querySelector('#gbase-spec tbody');
    if (tb && p.spec_rows) {
      tb.innerHTML = p.spec_rows.map(function (r) { return '<tr><th>' + esc(r[0]) + '</th><td>' + esc(r[1]) + '</td></tr>'; }).join('');
    }
    var notes = document.getElementById('gbase-live-notes');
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
  form.querySelectorAll('[data-preset]').forEach(function (b) {
    b.addEventListener('click', function () {
      var p = b.getAttribute('data-preset');
      var mode = form.querySelector('[name="height_mode"]');
      if (p === 'blank') { mode.value = 'above_mm'; form.querySelector('[name="above_mm"]').value = '3'; }
      if (p === '3u') { mode.value = 'full_u'; form.querySelector('[name="full_u"]').value = '3'; }
      if (p === '5u') { mode.value = 'full_u'; form.querySelector('[name="full_u"]').value = '5'; }
      markStale();
      refresh();
      mode.dispatchEvent(new Event('change', { bubbles: true }));
    });
  });
  var rendered = false;
  function markStale() {
    if (!rendered) return;
    var img = document.getElementById('gbase-render-img');
    var st = document.getElementById('gbase-render-stale');
    if (img) img.style.opacity = '0.45';
    if (st) st.hidden = false;
  }
  window.addEventListener('cad-bin-preview', function (e) {
    var img = document.getElementById('gbase-render-img');
    var st = document.getElementById('gbase-render-stale');
    var hint = document.getElementById('gbase-render-hint');
    if (!img || !e.detail || !e.detail.preview) return;
    img.hidden = false;
    img.style.opacity = '1';
    img.src = e.detail.preview + (e.detail.preview.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now();
    if (st) st.hidden = true;
    if (hint) hint.hidden = true;
    rendered = true;
  });
  form.addEventListener('input', function () { markStale(); clearTimeout(timer); timer = setTimeout(refresh, 250); });
  form.addEventListener('change', function () { markStale(); clearTimeout(timer); timer = setTimeout(refresh, 100); });
  draw(state);
})();
</script>
JS;
}
