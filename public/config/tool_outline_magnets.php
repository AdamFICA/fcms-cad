<?php

// ---------------------------------------------------------------- magnet dropper (0.31.0)
//
// Magnets are dropped in the editor in paper coordinates (mm, y down), like the
// outline and finger scoops. Single tool: absolute paper coordinates. Library
// tools and multi-tool layout items: relative to the tool outline's bounding-box
// centre, so they move, rotate and mirror with the tool.
//
// Install modes (per bin):
//   press  - tight open recess, about 0.10 mm radial, flush, friction holds it.
//   glue   - looser open recess, about 0.25 mm radial, seat depth = magnet thickness (flush),
//            with a 0.4 mm deeper center dimple under discs for glue. Default.
//   hidden - cavity enclosed under the pocket floor with a thin skin above it;
//            the 3MF gets a pause before the first layer that covers the cavity.

function cad_to_magnet_presets(): array {
    return [
        'd6x2' => ['shape' => 'disc', 'label' => 'Disc 6 × 2 mm', 'd' => 6.0, 't' => 2.0],
        'd6x3' => ['shape' => 'disc', 'label' => 'Disc 6 × 3 mm', 'd' => 6.0, 't' => 3.0],
        'd8x2' => ['shape' => 'disc', 'label' => 'Disc 8 × 2 mm', 'd' => 8.0, 't' => 2.0],
        'd8x3' => ['shape' => 'disc', 'label' => 'Disc 8 × 3 mm', 'd' => 8.0, 't' => 3.0],
        'd10x2' => ['shape' => 'disc', 'label' => 'Disc 10 × 2 mm', 'd' => 10.0, 't' => 2.0],
        'd10x3' => ['shape' => 'disc', 'label' => 'Disc 10 × 3 mm', 'd' => 10.0, 't' => 3.0],
        'd12x3' => ['shape' => 'disc', 'label' => 'Disc 12 × 3 mm', 'd' => 12.0, 't' => 3.0],
        'd14in' => ['shape' => 'disc', 'label' => 'Disc 1/4 × 1/8 in (6.35 × 3.18 mm)', 'd' => 6.35, 't' => 3.175],
        'd38in' => ['shape' => 'disc', 'label' => 'Disc 3/8 × 1/8 in (9.53 × 3.18 mm)', 'd' => 9.525, 't' => 3.175],
        'd12in' => ['shape' => 'disc', 'label' => 'Disc 1/2 × 1/8 in (12.7 × 3.18 mm)', 'd' => 12.7, 't' => 3.175],
        'b10x5x2' => ['shape' => 'block', 'label' => 'Block 10 × 5 × 2 mm', 'l' => 10.0, 'w' => 5.0, 't' => 2.0],
        'b20x10x2' => ['shape' => 'block', 'label' => 'Block 20 × 10 × 2 mm', 'l' => 20.0, 'w' => 10.0, 't' => 2.0],
        'b20x10x3' => ['shape' => 'block', 'label' => 'Block 20 × 10 × 3 mm', 'l' => 20.0, 'w' => 10.0, 't' => 3.0],
        'b25x10x3' => ['shape' => 'block', 'label' => 'Block 25 × 10 × 3 mm', 'l' => 25.0, 'w' => 10.0, 't' => 3.0],
        'b12in' => ['shape' => 'block', 'label' => 'Block 1/2 × 1/4 × 1/8 in (12.7 × 6.35 × 3.18 mm)', 'l' => 12.7, 'w' => 6.35, 't' => 3.175],
        'custom-disc' => ['shape' => 'disc', 'label' => 'Custom disc (D × T)'],
        'custom-block' => ['shape' => 'block', 'label' => 'Custom block (L × W × T)'],
    ];
}

/** Clean a list of magnets. Returns cleaned list; problems go to $errors. */
function cad_to_clean_magnets(mixed $v, array &$errors, string $who = ''): array {
    $raw = is_array($v) ? $v : (cad_to_json_field($v) ?? []);
    if (!is_array($raw)) return [];
    $presets = cad_to_magnet_presets();
    $out = [];
    $pre = $who !== '' ? $who . ': ' : '';
    foreach ($raw as $m) {
        if (!is_array($m) || !is_numeric($m['x'] ?? null) || !is_numeric($m['y'] ?? null)) {
            $errors[] = $pre . 'A magnet could not be read.';
            continue;
        }
        $preset = (string)($m['preset'] ?? 'd6x2');
        if (!isset($presets[$preset])) {
            $errors[] = $pre . 'Unknown magnet type ' . $preset . '.';
            continue;
        }
        $p = $presets[$preset];
        $o = [
            'x' => round((float)$m['x'], 3),
            'y' => round((float)$m['y'], 3),
            'rot' => round(fmod(cad_to_num($m['rot'] ?? null, 0.0), 360.0), 2),
            'preset' => $preset,
            'shape' => $p['shape'],
        ];
        if ($p['shape'] === 'disc') {
            $d = isset($p['d']) ? (float)$p['d'] : cad_to_num($m['d'] ?? null, 6.0);
            $t = isset($p['t']) ? (float)$p['t'] : cad_to_num($m['t'] ?? null, 2.0);
            if ($d < 2.0 || $d > 60.0 || $t < 0.5 || $t > 20.0) {
                $errors[] = $pre . 'Custom disc magnets must be 2 to 60 mm diameter and 0.5 to 20 mm thick.';
                $d = max(2.0, min(60.0, $d)); $t = max(0.5, min(20.0, $t));
            }
            $o['d'] = round($d, 3); $o['l'] = round($d, 3); $o['w'] = round($d, 3); $o['t'] = round($t, 3);
        } else {
            $l = isset($p['l']) ? (float)$p['l'] : cad_to_num($m['l'] ?? null, 10.0);
            $w = isset($p['w']) ? (float)$p['w'] : cad_to_num($m['w'] ?? null, 5.0);
            $t = isset($p['t']) ? (float)$p['t'] : cad_to_num($m['t'] ?? null, 2.0);
            if ($l < 2.0 || $l > 80.0 || $w < 2.0 || $w > 80.0 || $t < 0.5 || $t > 20.0) {
                $errors[] = $pre . 'Custom block magnets must be 2 to 80 mm long and wide and 0.5 to 20 mm thick.';
                $l = max(2.0, min(80.0, $l)); $w = max(2.0, min(80.0, $w)); $t = max(0.5, min(20.0, $t));
            }
            $o['d'] = 0.0; $o['l'] = round($l, 3); $o['w'] = round($w, 3); $o['t'] = round($t, 3);
        }
        $out[] = $o;
    }
    if (count($out) > 24) {
        $errors[] = $pre . 'Use at most 24 magnets per tool.';
        $out = array_slice($out, 0, 24);
    }
    return $out;
}

function cad_to_magnet_label(array $m): string {
    $p = cad_to_magnet_presets()[$m['preset']] ?? null;
    if ($p && !str_starts_with((string)$m['preset'], 'custom')) return (string)$p['label'];
    if ($m['shape'] === 'disc') return 'Custom disc ' . cad_to_fmt((float)$m['d'], 2) . ' × ' . cad_to_fmt((float)$m['t'], 2) . ' mm';
    return 'Custom block ' . cad_to_fmt((float)$m['l'], 2) . ' × ' . cad_to_fmt((float)$m['w'], 2) . ' × ' . cad_to_fmt((float)$m['t'], 2) . ' mm';
}

/** Bin-level magnet options. */
function cad_to_magnet_options(array $in, array &$s, array &$errors): void {
    $mode = cad_to_str($in, 'magnet_mode', 'glue');
    if (!in_array($mode, ['press', 'glue', 'hidden'], true)) $mode = 'glue';
    $s['magnet_mode'] = $mode;
    $modeDefault = $mode === 'press' ? 0.10 : 0.25;
    $c = cad_to_num($in['magnet_clearance'] ?? null, $modeDefault);
    if ($c < 0.0 || $c > 1.0) {
        $errors[] = 'Magnet fit clearance must be 0 to 1 mm.';
        $c = max(0.0, min(1.0, $c));
    }
    $s['magnet_clearance'] = round($c, 3);
    $s['magnet_clearance_used'] = round($c, 3);
    $s['magnet_glue_relief'] = $mode === 'glue' ? 0.4 : 0.0;
}

/** Layer height and first-layer height of the print preset in use. */
function cad_to_magnet_layers(array $in): array {
    $lh = 0.24; $first = 0.3;
    $pid = is_string($in['print_preset'] ?? null) ? $in['print_preset'] : '';
    if ($pid !== '' && function_exists('cad_3mf_presets')) {
        $all = cad_3mf_presets();
        if (isset($all[$pid]['settings']['layer_height'])) {
            $lh = (float)$all[$pid]['settings']['layer_height'];
            $noz = (string)($all[$pid]['nozzle_diameter'] ?? '');
            $first = abs($noz !== '' ? (float)$noz - 0.6 : 1.0) < 0.01 ? 0.3 : $lh;
        }
    }
    return [$lh, $first];
}

/** Snap z down onto a printed layer boundary (first layer, then layer height steps). */
function cad_to_magnet_snap_down(float $z, float $lh, float $first): float {
    if ($z <= $first + 1e-6) return $first;
    $n = floor(($z - $first) / $lh + 1e-6);
    return round($first + $n * $lh, 4);
}

function cad_to_magnet_next_layer_top(float $z, float $lh, float $first): float {
    if ($z < $first - 1e-6) return $first;
    $n = floor(($z - $first) / $lh + 1e-6) + 1;
    return round($first + $n * $lh, 4);
}

/** Outline of a placed magnet (CAD coordinates), as a polygon. */
function cad_to_magnet_poly(array $m, float $grow = 0.0): array {
    $pts = [];
    if ($m['shape'] === 'disc') {
        $r = (float)$m['d'] / 2 + $grow;
        for ($i = 0; $i < 48; $i++) {
            $a = 2 * M_PI * $i / 48;
            $pts[] = [$m['x'] + $r * cos($a), $m['y'] + $r * sin($a)];
        }
        return $pts;
    }
    $hx = (float)$m['l'] / 2 + $grow; $hy = (float)$m['w'] / 2 + $grow;
    $a = deg2rad((float)$m['rot']); $c = cos($a); $s = sin($a);
    foreach ([[-$hx, -$hy], [$hx, -$hy], [$hx, $hy], [-$hx, $hy]] as [$x, $y]) {
        $pts[] = [$m['x'] + $x * $c - $y * $s, $m['y'] + $x * $s + $y * $c];
    }
    return $pts;
}

function cad_to_magnet_edge_dist(array $poly, float $x, float $y): float {
    $best = INF; $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        $best = min($best, cad_to_seg_dist([$x, $y], $poly[$i], $poly[($i + 1) % $n]));
    }
    return $best;
}

/** Signed distance to the bin outer rounded rectangle (positive inside). */
function cad_to_magnet_outer_sd(float $x, float $y, float $W, float $D, float $r = 3.75): float {
    $qx = abs($x) - ($W / 2 - $r); $qy = abs($y) - ($D / 2 - $r);
    $outside = hypot(max($qx, 0.0), max($qy, 0.0));
    $inside = min(max($qx, $qy), 0.0);
    return -($outside + $inside - $r);
}

/**
 * Place, check and size the magnet cavities.
 * $groups: list of ['name', 'magnets' (placed CAD coords), 'pocket', 'floor_z', 'depth', 'index'].
 */
function cad_to_magnets_plan(array &$s, array $groups, array $in, array &$errors, array &$warnings): void {
    cad_to_magnet_options($in, $s, $errors);
    [$lh, $first] = cad_to_magnet_layers($in);
    $s['magnet_layer_height'] = $lh;
    $s['magnet_first_layer'] = $first;
    $hidden = $s['magnet_mode'] === 'hidden';
    $clr = (float)$s['magnet_clearance_used'];
    $skin = $hidden ? max(0.6, 3 * $lh) : 0.0;
    $s['magnet_skin'] = round($skin, 3);
    $placed = [];
    $H = (float)$s['H'];
    $footTop = 4.75;
    foreach ($groups as $g) {
        foreach ($g['magnets'] as $k => $m) {
            $m['tool'] = $g['name'];
            $m['group'] = $g['index'];
            $m['floor_z'] = (float)$g['floor_z'];
            $poly = cad_to_magnet_poly($m, $clr);
            $cav = cad_to_magnet_poly($m, $clr);
            $label = cad_to_magnet_label($m) . ' (' . $g['name'] . ' #' . ($k + 1) . ')';
            $m['label'] = $label;
            // Under a pocket floor?
            $pocket = $g['pocket'];
            $inside = true; $minEdge = INF;
            foreach ($poly as $q) {
                if (!cad_to_point_in($pocket, $q[0], $q[1])) $inside = false;
                $minEdge = min($minEdge, cad_to_magnet_edge_dist($pocket, $q[0], $q[1]));
            }
            if (!$inside) {
                $warnings[] = 'Magnet ' . $label . ' is not fully under the pocket floor. Move it inside the pocket.';
            } else {
                $rf = (float)($s['pocket_floor_radius_used'] ?? 0.0);
                if ($rf > 0.01 && $minEdge < $rf - 1e-6) {
                    $warnings[] = 'Magnet ' . $label . ' overlaps the pocket floor fillet (' . cad_to_fmt($rf, 2) . ' mm from the wall). Move it at least ' . cad_to_fmt($rf, 2) . ' mm from the pocket edge.';
                }
            }
            // Outer base profile.
            $outer = INF;
            foreach ($poly as $q) $outer = min($outer, cad_to_magnet_outer_sd($q[0], $q[1], (float)$s['W'], (float)$s['D']));
            if ($outer <= 0.0) {
                $warnings[] = 'Magnet ' . $label . ' breaks through the outer bin wall (' . cad_to_fmt(-$outer, 2) . ' mm past the edge). Move it inward.';
            } elseif ($outer < 1.0 - 1e-6) {
                $warnings[] = 'Magnet ' . $label . ' is closer than 1 mm to the Gridfinity base profile (' . cad_to_fmt($outer, 2) . ' mm).';
            }
            $m['poly'] = $cav;
            $placed[] = $m;
        }
    }
    // Overlaps between magnets.
    $n = count($placed);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            if (cad_to_poly_distance($placed[$i]['poly'], $placed[$j]['poly']) <= 0.0) {
                $warnings[] = 'Magnets ' . $placed[$i]['label'] . ' and ' . $placed[$j]['label'] . ' overlap.';
            }
        }
    }
    // Vertical sizing, per pocket.
    $raise = [];
    foreach ($placed as $i => $m) {
        $floor = (float)$m['floor_z'];
        $t = (float)$m['t'];
        if ($hidden) {
            $top = cad_to_magnet_snap_down($floor - $skin, $lh, $first);
            $depth = $t + 0.2;
        } else {
            $top = $floor;
            $depth = $t;
        }
        $bottom = $top - $depth;
        $need = $footTop + 1.0;
        $lowest = $bottom - (($s['magnet_mode'] === 'glue' && $m['shape'] === 'disc') ? 0.4 : 0.0);
        if ($lowest < $need - 1e-6) {
            $shift = $need - $lowest;
            $gi = $m['group'];
            $raise[$gi] = max($raise[$gi] ?? 0.0, $shift);
        }
        $placed[$i]['cav_top'] = $top;
        $placed[$i]['cav_bottom'] = $bottom;
        $placed[$i]['cav_depth'] = $depth;
    }
    if ($raise) {
        foreach ($raise as $gi => $shift) {
            foreach ($groups as $g) {
                if ($g['index'] !== $gi) continue;
                $newFloor = (float)$g['floor_z'] + $shift;
                $newDepth = $H - $newFloor;
                $warnings[] = 'The pocket floor of ' . $g['name'] . ' was raised by ' . cad_to_fmt($shift, 2) . ' mm (pocket depth ' . cad_to_fmt((float)$g['depth'], 2) . ' → ' . cad_to_fmt($newDepth, 2) . ' mm) so the magnet cavities keep 1 mm above the 4.75 mm feet.';
                if ($newDepth < 1.0) {
                    $errors[] = 'The magnet cavities under ' . $g['name'] . ' do not fit even with a 1 mm pocket. Increase the bin height.';
                }
            }
        }
        // Apply raises and recompute vertical positions.
        foreach ($placed as $i => $m) {
            $gi = $m['group'];
            if (!isset($raise[$gi])) continue;
            $floor = (float)$m['floor_z'] + $raise[$gi];
            $placed[$i]['floor_z'] = $floor;
            if ($hidden) {
                $top = cad_to_magnet_snap_down($floor - $skin, $lh, $first);
            } else {
                $top = $floor;
            }
            $placed[$i]['cav_top'] = $top;
            $placed[$i]['cav_bottom'] = $top - (float)$m['cav_depth'];
        }
        $s['magnet_floor_raise'] = $raise;
    }
    // Pause: before the first layer that covers the cavity (its bottom at or above the cavity top).
    $pause = null;
    if ($hidden && $placed) {
        foreach ($placed as $m) {
            $z = cad_to_magnet_next_layer_top((float)$m['cav_top'] - 1e-6, $lh, $first);
            // next_layer_top returns the first boundary strictly above z; if cav_top is a boundary, the covering layer starts there and its top is cav_top + lh.
            if (abs($z - (float)$m['cav_top']) < 1e-4) $z = round($z + $lh, 4);
            $pause = $pause === null ? $z : min($pause, $z);
        }
    }
    $s['magnet_pause_z'] = $pause;
    $s['magnets_placed'] = $placed;
    $s['magnet_count'] = count($placed);
}

function cad_to_magnet_cuts(array $s, callable $add): void {
    $mm = 'cad_bin_mm';
    $k = 0;
    foreach (($s['magnets_placed'] ?? []) as $m) {
        $k++;
        $name = 'Magnet' . $k;
        $bottom = (float)$m['cav_bottom'];
        $top = (float)$m['cav_top'];
        $hidden = ($s['magnet_mode'] ?? 'press') === 'hidden';
        $cutTop = $hidden ? $top : (float)$m['floor_z'] + 0.05;
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm(round($bottom, 3))]);
        if ($m['shape'] === 'disc') {
            $add('sketch.circle.center', ['center' => [round($m['x'], 3), round($m['y'], 3)], 'radius' => round(((float)$m['d'] + 2 * (float)$s['magnet_clearance_used']) / 2, 3)]);
        } else {
            $pts = cad_bin_ccw($m['poly']);
            $add('sketch.line', ['points' => array_map(static fn($q) => [$mm(round($q[0], 3)), $mm(round($q[1], 3))], $pts), 'closed' => true]);
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm(round($cutTop - $bottom, 3)), 'operation' => 'cut', 'targets' => ['Bin'], 'name' => $name . 'Cut']);
        $relief = (float)($s['magnet_glue_relief'] ?? 0.0);
        if (($s['magnet_mode'] ?? '') === 'glue' && $m['shape'] === 'disc' && $relief > 0.01) {
            $dimpleD = max(1.5, min((float)$m['d'] * 0.5, (float)$m['d'] - 2.0));
            $add('sketch.create', ['plane' => 'XY', 'name' => $name . 'Glue', 'offset' => $mm(round($bottom - $relief, 3))]);
            $add('sketch.circle.center', ['center' => [round($m['x'], 3), round($m['y'], 3)], 'radius' => round($dimpleD / 2, 3)]);
            $add('sketch.finish', new stdClass());
            $add('solid.extrude', ['distance' => $mm(round($relief + 0.05, 3)), 'operation' => 'cut', 'targets' => ['Bin'], 'name' => $name . 'GlueRelief']);
        }
    }
}

function cad_to_magnet_rows(array $s): array {
    $rows = [];
    $n = (int)($s['magnet_count'] ?? 0);
    if ($n === 0) {
        $rows[] = ['Magnets', 'none'];
        return $rows;
    }
    $counts = [];
    foreach ($s['magnets_placed'] as $m) {
        $lab = cad_to_magnet_label($m);
        $counts[$lab] = ($counts[$lab] ?? 0) + 1;
    }
    $parts = [];
    foreach ($counts as $lab => $c) $parts[] = $c . ' × ' . $lab;
    $rows[] = ['Magnets', $n . ': ' . implode(', ', $parts)];
    $mode = (string)($s['magnet_mode'] ?? 'glue');
    $hidden = $mode === 'hidden';
    $modeText = [
        'press' => 'Press-fit: tight open recess in the pocket floor, magnet top flush, held by friction',
        'glue' => 'Glue-in (super glue): looser open recess in the pocket floor, magnet top flush, glued in place; discs get a 0.4 mm deeper center dimple for glue',
        'hidden' => 'Hidden (print pause): enclosed under the pocket floor',
    ];
    $rows[] = ['Magnet install', $modeText[$mode] ?? $modeText['glue']];
    $rows[] = ['Magnet fit clearance', cad_to_fmt((float)$s['magnet_clearance_used'], 2) . ' mm radial'];
    if ($hidden) {
        $rows[] = ['Skin above hidden magnets', cad_to_fmt((float)$s['magnet_skin'], 2) . ' mm minimum'];
        if ($s['magnet_pause_z'] !== null) {
            $rows[] = ['Print pause height', 'Z ' . cad_to_fmt((float)$s['magnet_pause_z'], 2) . ' mm (pause before the first layer that covers the magnet cavities; insert the magnets, then resume)'];
        }
    }
    return $rows;
}

/** BOM rows for the placed magnets. */
function cad_to_magnet_bom(array $s): array {
    $links = [
        'd6x2' => ['', 'https://www.amazon.com/FamouSheen-D6x2mm-Neodymium-Magnets/dp/B0GLXKB547'],
        'd6x3' => ['', 'https://www.amazon.com/rhinocats-n52-Small-Magnets-6x3mm/dp/B0HNW8KJRX'],
        'd8x2' => ['', 'https://www.amazon.com/dp/B0F4CTQCKB'],
        'd8x3' => ['', 'https://www.amazon.com/dp/B0GF7L9BMC'],
        'd10x2' => ['', 'https://www.amazon.com/dp/B0F4CDKM9J'],
        'd10x3' => ['', 'https://www.amazon.com/dp/B0GF7RLFXR'],
        'd12x3' => ['', 'https://www.amazon.com/Round-Disc-Magnets-12x3mm-Multipurpose/dp/B0C8362GRN'],
        'd14in' => ['5862K103', 'https://www.amazon.com/AplysiaTech-N52-1-Neodymium-Scientific-0-25x0-125/dp/B0DGFYDDFJ'],
        'd38in' => ['5862K104', 'https://www.amazon.com/FamouSheen-Strong-Magnet-N52-3-Refrigerator/dp/B0DJVQVXX6'],
        'd12in' => ['5862K105', 'https://www.amazon.com/Inch-Strong-Neodymium-Earth-Magnets/dp/B0CGDW7W5B'],
        'b10x5x2' => ['', 'https://www.amazon.com/dp/B0DMCY4FN1'],
        'b20x10x2' => ['', 'https://www.amazon.com/Powerful-Neodymium-Magnets-Rare-Earth-20x10x2mm/dp/B0CL8DDCQ1'],
        'b20x10x3' => ['', 'https://www.amazon.com/Powerful-Neodymium-Magnets-Rare-Earth-20x10x3mm/dp/B0CL8Y7ZP9'],
        'b25x10x3' => ['', ''],
        'b12in' => ['', 'https://www.amazon.com/Inch-Strong-Neodymium-Earth-Magnets/dp/B0CGLZ5S87'],
    ];
    $groups = [];
    foreach (($s['magnets_placed'] ?? []) as $m) {
        $key = $m['preset'] . '|' . $m['l'] . '|' . $m['w'] . '|' . $m['t'] . '|' . $m['d'];
        if (!isset($groups[$key])) $groups[$key] = ['m' => $m, 'n' => 0];
        $groups[$key]['n']++;
    }
    $bom = [];
    $mode = (string)($s['magnet_mode'] ?? 'glue');
    $hidden = $mode === 'hidden';
    foreach ($groups as $g) {
        $m = $g['m'];
        $ln = [];
        $pn = '';
        $lk = $links[$m['preset']] ?? ['', ''];
        if ($lk[0] !== '') {
            $pn = $lk[0];
            $ln[] = ['label' => 'McMaster-Carr', 'url' => 'https://www.mcmaster.com/' . $lk[0] . '/'];
        }
        if ($lk[1] !== '') $ln[] = ['label' => 'Amazon', 'url' => $lk[1]];
        $bom[] = [
            'qty' => $g['n'],
            'name' => 'Neodymium magnet, ' . cad_to_magnet_label($m),
            'spec' => 'N52 neodymium' . ($pn !== '' ? '. McMaster-Carr ' . $pn : '') . '.',
            'usage' => $hidden
                ? 'Hidden under the pocket floor; insert at the print pause'
                : ($mode === 'press'
                    ? 'Press-fit into the tight pocket-floor recess; friction holds it'
                    : 'Drop into the pocket-floor recess and glue with super glue' . ($m['shape'] === 'disc' ? '; center dimple holds excess glue' : '')),
            'part_number' => $pn,
            'links' => $ln,
        ];
    }
    return $bom;
}

/** Add the pause to a built 3MF, using the layer heights stored in it. */
function cad_to_magnet_apply_pause(string $path, array $s): array {
    if (($s['magnet_mode'] ?? '') !== 'hidden' || empty($s['magnets_placed'])) return ['ok' => true, 'pause_z' => null];
    try {
        $z = cad_zip_read($path);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not read the .3mf to add the magnet pause.'];
    }
    $cfg = json_decode((string)($z['Metadata/project_settings.config'] ?? ''), true);
    $lh = is_array($cfg) ? (float)($cfg['layer_height'] ?? 0.24) : 0.24;
    $first = is_array($cfg) && isset($cfg['initial_layer_print_height']) ? (float)$cfg['initial_layer_print_height'] : $lh;
    if ($lh <= 0) $lh = 0.24;
    if ($first <= 0) $first = $lh;
    $pause = null;
    foreach ($s['magnets_placed'] as $m) {
        $top = (float)$m['cav_top'];
        $zz = cad_to_magnet_next_layer_top($top - 1e-6, $lh, $first);
        if (abs($zz - $top) < 1e-4) $zz = round($zz + $lh, 4);
        $pause = $pause === null ? $zz : min($pause, $zz);
    }
    $xml = chr(60) . '?xml version="1.0" encoding="utf-8"?>' . "\n<custom_gcodes_per_layer>\n<plate>\n<plate_info id=\"1\"/>\n" 
        . '<layer top_z="' . sprintf('%.4f', $pause) . '" type="1" extruder="1" color="" extra="" gcode="M400 U1"/>' . "\n"
        . "<mode value=\"SingleExtruder\"/>\n</plate>\n</custom_gcodes_per_layer>\n";
    $z['Metadata/custom_gcode_per_layer.xml'] = $xml;
    $tmp = $path . '.pause.tmp';
    try {
        cad_zip_write($tmp, $z);
    } catch (Throwable $e) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not write the magnet pause: ' . $e->getMessage()];
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not save the magnet pause.'];
    }
    return ['ok' => true, 'pause_z' => $pause];
}

function cad_to_magnets_single(array $in, array &$s, array &$errors, array &$warnings): void {
    $mags = cad_to_clean_magnets($in['magnets'] ?? [], $errors);
    $s['magnets'] = $mags;
    $placed = [];
    if ($mags && $s['pocket']) {
        $flip = array_map(static fn($p) => [$p[0], -$p[1]], $s['outline']);
        $pk = cad_to_pocket_polygon($flip, (float)$s['clearance'], array_map(static fn($c) => ['x' => $c['x'], 'y' => -$c['y'], 'r' => $c['r']], $s['scoops']), (float)($s['fill_gaps'] ?? 0));
        $angle = (float)$s['rotation_used'];
        $pocket = $pk ? $pk['poly'] : [];
        [$bx0, $by0, $bx1, $by1] = $pocket ? cad_to_bbox(cad_to_rotate($pocket, $angle)) : [0, 0, 0, 0];
        $cx = ($bx0 + $bx1) / 2; $cy = ($by0 + $by1) / 2;
        foreach ($mags as $m) {
            $q = cad_to_rotate([[$m['x'], -$m['y']]], $angle)[0];
            $m['x'] = $q[0] - $cx;
            $m['y'] = $q[1] - $cy;
            $m['rot'] = round(-((float)$m['rot']) + $angle, 2);
            $placed[] = $m;
        }
    }
    $groups = [];
    if ($placed) {
        $groups[] = ['name' => trim((string)$s['tool_name']) !== '' ? (string)$s['tool_name'] : 'the tool', 'magnets' => $placed, 'pocket' => $s['pocket'], 'floor_z' => (float)$s['pocket_bottom_z'], 'depth' => (float)$s['pocket_depth'], 'index' => 0];
    }
    cad_to_magnets_plan($s, $groups, $in, $errors, $warnings);
    if (!empty($s['magnet_floor_raise'][0])) {
        $s['pocket_bottom_z'] = (float)$s['pocket_bottom_z'] + (float)$s['magnet_floor_raise'][0];
        $s['pocket_depth'] = (float)$s['H'] - (float)$s['pocket_bottom_z'];
        $s['floor_under'] = (float)$s['pocket_bottom_z'] - 4.75;
    }
}

function cad_to_magnets_multi(array $in, array &$s, array &$errors, array &$warnings): void {
    $groups = [];
    $H = (float)$s['H'];
    foreach ($s['items'] as $idx => $it) {
        $placed = [];
        foreach (($it['magnets'] ?? []) as $m) {
            $q = cad_to_place_point([$m['x'], $m['y']], $it);
            $rot = (float)$m['rot'];
            // paper y-down -> CAD y-up mirrors the angle; mirroring x mirrors it again.
            $ang = !empty($it['flip']) ? $rot : -$rot;
            $m['x'] = $q[0];
            $m['y'] = $q[1];
            $m['rot'] = round($ang + (float)$it['rot'], 2);
            $placed[] = $m;
        }
        if (!$placed) continue;
        $groups[] = [
            'name' => (string)$it['name'],
            'magnets' => $placed,
            'pocket' => $it['pocket'],
            'floor_z' => $H - (float)$it['depth'],
            'depth' => (float)$it['depth'],
            'index' => $idx,
        ];
    }
    $s['magnets'] = [];
    cad_to_magnets_plan($s, $groups, $in, $errors, $warnings);
    foreach (($s['magnet_floor_raise'] ?? []) as $gi => $shift) {
        if (!isset($s['items'][$gi])) continue;
        $s['items'][$gi]['depth'] = round((float)$s['items'][$gi]['depth'] - (float)$shift, 3);
    }
    if (!empty($s['magnet_floor_raise'])) {
        $deepest = 0.0;
        foreach ($s['items'] as $it) $deepest = max($deepest, (float)$it['depth']);
        $s['floor_under'] = $H - $deepest - 4.75;
        $s['pocket_bottom_z'] = $H - $deepest;
        if (isset($s['layout']['items'])) {
            foreach ($s['layout']['items'] as $k => $li) {
                foreach ($s['items'] as $it) {
                    if (($it['uid'] ?? '') === ($li['uid'] ?? null)) $s['layout']['items'][$k]['depth'] = $it['depth'];
                }
            }
        }
    }
}
