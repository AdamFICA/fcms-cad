<?php
/**
 * CNC tooling shipping bracket generator.
 *
 * Parametric SolidCraft JSON builder for Full Circle's pallet-mount shipping
 * brackets, modeled on the imported HSK-100.3mf (and CAT40 / HSK-63F) meshes.
 * Pure PHP: cad-web builds the JSON with solidcraft-cli and packs the .3mf
 * with threemf.php, no extra runtime needed.
 */

/** Measured geometry of Full Circle's existing brackets (mm). */
function cad_bracket_measured(): array {
    return [
        'HSK-100A' => [
            'pocket_diameter' => 101.0, 'lip_diameter' => 87.0, 'outer_diameter' => 116.0,
            'pocket_height' => 29.0, 'lip_thickness' => 6.0, 'boss_offset' => 1.0,
            'label' => 'HSK-100A', 'label_depth' => 0.6,
        ],
        'HSK-63F' => [
            'pocket_diameter' => 64.0, 'lip_diameter' => 54.0, 'outer_diameter' => 79.0,
            'pocket_height' => 26.0, 'lip_thickness' => 4.0, 'boss_offset' => 0.0,
            'label' => 'HSK-63F', 'label_depth' => 0.3,
        ],
        'CAT40' => [
            'pocket_diameter' => 64.0, 'lip_diameter' => 54.0, 'outer_diameter' => 79.0,
            'pocket_height' => 16.0, 'lip_thickness' => 4.0, 'boss_offset' => 0.0,
            'label' => 'CAT-40', 'label_depth' => 0.5,
        ],
    ];
}

/**
 * Standard CNC toolholder presets.
 * flange_od: nominal flange outside diameter from the cited standard.
 * flange_thickness: axial flange thickness where a verified value was found, else null.
 */
function cad_bracket_presets(): array {
    $hsk = 'DIN 69893 / ISO 12164';
    $rows = [
        ['id' => 'HSK-40A', 'family' => 'HSK', 'flange_od' => 40.0, 'flange_thickness' => 4.0, 'standard' => $hsk . '-1, form A', 'note' => 'Flange OD 40 mm, flange thickness 4.0 mm.'],
        ['id' => 'HSK-50A', 'family' => 'HSK', 'flange_od' => 50.0, 'flange_thickness' => 5.0, 'standard' => $hsk . '-1, form A', 'note' => 'Flange OD 50 mm, flange thickness 5.0 mm.'],
        ['id' => 'HSK-63A', 'family' => 'HSK', 'flange_od' => 63.0, 'flange_thickness' => 6.3, 'standard' => $hsk . '-1, form A', 'note' => 'Flange OD 63 mm, flange thickness 6.3 mm.'],
        ['id' => 'HSK-63F', 'family' => 'HSK', 'flange_od' => 63.0, 'flange_thickness' => 5.0, 'standard' => $hsk . '-6, form F', 'note' => 'Flange OD 63 mm, flange thickness 5.0 mm. Matches Full Circle HSK-63F.3mf exactly.'],
        ['id' => 'HSK-80A', 'family' => 'HSK', 'flange_od' => 80.0, 'flange_thickness' => 8.0, 'standard' => $hsk . '-1, form A', 'note' => 'Flange OD 80 mm, flange thickness 8.0 mm.'],
        ['id' => 'HSK-100A', 'family' => 'HSK', 'flange_od' => 100.0, 'flange_thickness' => 10.0, 'standard' => $hsk . '-1, form A', 'note' => 'Flange OD 100 mm, flange thickness 10.0 mm. Matches Full Circle HSK-100.3mf exactly.'],
        ['id' => 'HSK-125A', 'family' => 'HSK', 'flange_od' => 125.0, 'flange_thickness' => 12.5, 'standard' => $hsk . '-1, form A', 'note' => 'Flange OD 125 mm, flange thickness 12.5 mm.'],

        ['id' => 'CAT30', 'family' => 'CAT', 'flange_od' => 46.04, 'flange_thickness' => null, 'standard' => 'ASME B5.50', 'note' => 'V-flange OD about 1.8125 in (46.04 mm).'],
        ['id' => 'CAT40', 'family' => 'CAT', 'flange_od' => 63.50, 'flange_thickness' => 15.875, 'standard' => 'ASME B5.50', 'note' => 'V-flange OD 2.500 in (63.50 mm), flange thickness 0.625 in (15.875 mm). Matches Full Circle CAT40_Shipping_Bracket_V1.3mf exactly.'],
        ['id' => 'CAT50', 'family' => 'CAT', 'flange_od' => 98.43, 'flange_thickness' => null, 'standard' => 'ASME B5.50', 'note' => 'V-flange OD 3.875 in (98.43 mm).'],

        ['id' => 'BT30', 'family' => 'BT', 'flange_od' => 46.0, 'flange_thickness' => null, 'standard' => 'MAS 403 / JIS B 6339', 'note' => 'Flange OD 46 mm.'],
        ['id' => 'BT40', 'family' => 'BT', 'flange_od' => 63.0, 'flange_thickness' => null, 'standard' => 'MAS 403 / JIS B 6339', 'note' => 'Flange OD 63 mm. BT flanges are thicker than CAT, so check the pocket height.'],
        ['id' => 'BT50', 'family' => 'BT', 'flange_od' => 100.0, 'flange_thickness' => null, 'standard' => 'MAS 403 / JIS B 6339', 'note' => 'Flange OD 100 mm. BT flanges are thicker than CAT, so check the pocket height.'],

        ['id' => 'ISO30', 'family' => 'ISO / SK', 'flange_od' => 50.0, 'flange_thickness' => 15.85, 'standard' => 'DIN 69871 / ISO 7388-1', 'note' => 'Flange OD 50 mm, flange thickness 15.85 mm.'],
        ['id' => 'SK40 / ISO40', 'family' => 'ISO / SK', 'flange_od' => 63.55, 'flange_thickness' => 15.85, 'standard' => 'DIN 69871 / ISO 7388-1', 'note' => 'Flange OD 63.55 mm, flange thickness 15.85 mm.'],
        ['id' => 'SK50 / ISO50', 'family' => 'ISO / SK', 'flange_od' => 97.50, 'flange_thickness' => 15.85, 'standard' => 'DIN 69871 / ISO 7388-1', 'note' => 'Flange OD 97.50 mm, flange thickness 15.85 mm.'],

        ['id' => 'Custom', 'family' => 'Custom', 'flange_od' => 63.5, 'flange_thickness' => null, 'standard' => 'Custom', 'note' => 'Enter any flange diameter and adjust every bracket dimension.'],
    ];
    $out = [];
    foreach ($rows as $r) {
        $r['defaults'] = cad_bracket_defaults_for($r);
        $out[$r['id']] = $r;
    }
    return $out;
}

/** Default bracket dimensions derived from a preset (mm). */
function cad_bracket_defaults_for(array $p): array {
    $measured = cad_bracket_measured();
    $id = $p['id'];
    $f = (float)$p['flange_od'];
    if (isset($measured[$id])) {
        $m = $measured[$id];
        return [
            'flange_od' => $f,
            'clearance' => round($m['pocket_diameter'] - $f, 3),
            'pocket_diameter' => $m['pocket_diameter'],
            'lip_diameter' => $m['lip_diameter'],
            'outer_diameter' => $m['outer_diameter'],
            'wall' => round(($m['outer_diameter'] - $m['pocket_diameter']) / 2, 3),
            'pocket_height' => $m['pocket_height'],
            'lip_thickness' => $m['lip_thickness'],
            'boss_offset' => $m['boss_offset'],
            'label_text' => $m['label'],
            'source' => 'Measured from Full Circle\'s existing 3MF',
        ];
    }
    $clearance = 1.0; // diametral, matches 101-100 and 64-63
    $pocket = $f + $clearance;
    $wall = 7.5;
    $family = $p['family'];
    if ($family === 'HSK') {
        // Interpolate / extrapolate between HSK-63F (flange 63) and HSK-100A (flange 100).
        $t = ($f - 63.0) / 37.0;
        $lip = 54.0 + $t * (87.0 - 54.0);
        $pocketH = 26.0 + $t * (29.0 - 26.0);
        $lipT = 4.0 + $t * (6.0 - 4.0);
        $boss = max(0.0, min(1.0, $t));
        $source = 'Scaled between Full Circle HSK-63F and HSK-100 brackets';
    } else {
        // Steep-taper families follow the CAT40 bracket: lip ID 54 on a 63.5 flange, lip 4 mm.
        $lip = $f * (54.0 / 63.5);
        $lipT = 4.0;
        $boss = 0.0;
        if ($p['flange_thickness'] !== null) {
            $pocketH = (float)$p['flange_thickness'] + 0.125;
            $source = 'CAT40 bracket proportions; pocket height = flange thickness + 0.125 mm';
        } else {
            $pocketH = 16.0;
            $source = 'CAT40 bracket proportions; pocket height 16 mm as on the CAT40 bracket (adjust if the flange is thicker)';
        }
    }
    $lip = max(6.0, round($lip, 2));
    $pocketH = max(4.0, round($pocketH, 2));
    $lipT = max(2.0, round($lipT, 2));
    return [
        'flange_od' => $f,
        'clearance' => $clearance,
        'pocket_diameter' => round($pocket, 3),
        'lip_diameter' => $lip,
        'outer_diameter' => round($pocket + 2 * $wall, 3),
        'wall' => $wall,
        'pocket_height' => $pocketH,
        'lip_thickness' => $lipT,
        'boss_offset' => round($boss, 3),
        'label_text' => cad_bracket_label_for($id),
        'source' => $source,
    ];
}

function cad_bracket_label_for(string $id): string {
    $s = str_replace([' / ', ' '], ['/', ''], $id);
    if ($s === 'Custom') {
        return 'CUSTOM';
    }
    // Consistent family-hyphen-size labels, including each half of SK/ISO presets.
    $parts = explode('/', strtoupper($s));
    foreach ($parts as &$part) {
        $part = preg_replace('/^(BT|CAT|HSK|ISO|SK)-?(\d)/', '$1-$2', $part) ?? $part;
    }
    unset($part);
    return implode('/', $parts);
}

/** Pallet screw presets. The default reproduces the measured Ø6.0 mm hole and Ø12 mm 90° countersink. */
function cad_bracket_screws(): array {
    return [
        'fc-default' => ['label' => 'Full Circle standard (as on HSK-100 / CAT40): Ø6.0 mm hole, Ø12 mm countersink', 'hole' => 6.0, 'cs' => 12.0, 'angle' => 90.0],
        '8' => ['label' => '#8 flat-head wood screw', 'hole' => 4.5, 'cs' => 8.6, 'angle' => 82.0],
        '10' => ['label' => '#10 flat-head wood screw', 'hole' => 5.2, 'cs' => 10.0, 'angle' => 82.0],
        '12' => ['label' => '#12 flat-head wood screw', 'hole' => 5.8, 'cs' => 11.4, 'angle' => 82.0],
        '14' => ['label' => '1/4 in flat-head wood screw', 'hole' => 6.8, 'cs' => 13.5, 'angle' => 82.0],
        'm5' => ['label' => 'M5 countersunk (ISO 10642)', 'hole' => 5.5, 'cs' => 11.2, 'angle' => 90.0],
        'm6' => ['label' => 'M6 countersunk (ISO 10642)', 'hole' => 6.6, 'cs' => 13.4, 'angle' => 90.0],
        'custom' => ['label' => 'Custom hole / countersink', 'hole' => 6.0, 'cs' => 12.0, 'angle' => 90.0],
    ];
}

function cad_bracket_num(mixed $v, float $default): float {
    if (is_string($v)) {
        $v = trim($v);
    }
    if ($v === null || $v === '' || !is_numeric($v)) {
        return $default;
    }
    return (float)$v;
}

/**
 * Resolve posted/query parameters into a complete bracket specification.
 * @return array{ok:bool, errors:list<string>, spec:array}
 */
function cad_bracket_resolve(array $in): array {
    $presets = cad_bracket_presets();
    $pid = is_string($in['preset'] ?? null) ? $in['preset'] : 'HSK-100A';
    if (!isset($presets[$pid])) {
        $pid = 'HSK-100A';
    }
    $p = $presets[$pid];
    $d = $p['defaults'];
    $errors = [];

    $flange = cad_bracket_num($in['flange_od'] ?? null, (float)$d['flange_od']);
    $clear = cad_bracket_num($in['clearance'] ?? null, (float)$d['clearance']);
    $pocket = cad_bracket_num($in['pocket_diameter'] ?? null, $flange + $clear);
    // If the user changed flange or clearance but left pocket at the preset default, recompute.
    if (!isset($in['pocket_diameter']) || $in['pocket_diameter'] === '' ) {
        $pocket = $flange + $clear;
    }
    $lip = cad_bracket_num($in['lip_diameter'] ?? null, (float)$d['lip_diameter']);
    $wall = cad_bracket_num($in['wall'] ?? null, (float)$d['wall']);
    $outer = cad_bracket_num($in['outer_diameter'] ?? null, $pocket + 2 * $wall);
    if (!isset($in['outer_diameter']) || $in['outer_diameter'] === '') {
        $outer = $pocket + 2 * $wall;
    }
    $pocketH = cad_bracket_num($in['pocket_height'] ?? null, (float)$d['pocket_height']);
    $lipT = cad_bracket_num($in['lip_thickness'] ?? null, (float)$d['lip_thickness']);
    $bossOff = cad_bracket_num($in['boss_offset'] ?? null, (float)$d['boss_offset']);
    $bossD = cad_bracket_num($in['boss_diameter'] ?? null, 15.0);

    $screws = cad_bracket_screws();
    $sid = is_string($in['screw'] ?? null) ? $in['screw'] : 'fc-default';
    if (!isset($screws[$sid])) {
        $sid = 'fc-default';
    }
    $sc = $screws[$sid];
    $hole = cad_bracket_num($in['hole_diameter'] ?? null, (float)$sc['hole']);
    $cs = cad_bracket_num($in['cs_diameter'] ?? null, (float)$sc['cs']);
    $angle = cad_bracket_num($in['cs_angle'] ?? null, (float)$sc['angle']);
    if ($sid !== 'custom' && (!isset($in['hole_diameter']) || $in['hole_diameter'] === '')) {
        $hole = (float)$sc['hole'];
    }

    $qtyRaw = is_string($in['quantity'] ?? null) ? $in['quantity'] : '1';
    $qty = $qtyRaw === 'auto' ? 'auto' : max(1, min(24, (int)$qtyRaw));

    $labelOn = (string)($in['label_on'] ?? '1') !== '0';
    $labelText = is_string($in['label_text'] ?? null) ? trim($in['label_text']) : (string)$d['label_text'];
    $labelText = mb_substr(preg_replace('/[^A-Za-z0-9 \-\/\.]/', '', $labelText) ?? '', 0, 16);
    $labelDepth = cad_bracket_num($in['label_depth'] ?? null, 0.64);
    $labelHeight = cad_bracket_num($in['label_height'] ?? null, 0.0); // 0 = auto

    $checks = [
        'Flange diameter' => [$flange, 10, 220],
        'Fit clearance' => [$clear, 0, 6],
        'Pocket diameter' => [$pocket, 8, 240],
        'Lip diameter' => [$lip, 4, 230],
        'Outer diameter' => [$outer, 12, 250],
        'Pocket height' => [$pocketH, 2, 120],
        'Lip thickness' => [$lipT, 1.2, 30],
        'Boss diameter' => [$bossD, 8, 40],
        'Screw hole diameter' => [$hole, 2, 16],
        'Countersink diameter' => [$cs, 3, 30],
        'Countersink angle' => [$angle, 60, 120],
        'Label depth' => [$labelDepth, 0.2, 2.0],
    ];
    foreach ($checks as $name => [$v, $lo, $hi]) {
        if ($v < $lo || $v > $hi) {
            $errors[] = $name . ' must be between ' . $lo . ' and ' . $hi . ' mm.';
        }
    }
    if ($lip >= $pocket) {
        $errors[] = 'Lip diameter must be smaller than the pocket diameter so the lip overhangs the flange.';
    }
    if ($outer <= $pocket + 2) {
        $errors[] = 'Outer diameter must be at least 2 mm larger than the pocket diameter.';
    }
    if ($cs <= $hole) {
        $errors[] = 'Countersink diameter must be larger than the screw hole diameter.';
    }
    if ($cs >= $bossD - 1.0) {
        $errors[] = 'Countersink diameter must leave at least 0.5 mm of boss wall.';
    }
    $csDepth = (($cs - $hole) / 2) / tan(deg2rad($angle / 2));
    $height = $pocketH + $lipT;
    if ($csDepth >= $height - 1.0) {
        $errors[] = 'The countersink is deeper than the bracket is tall.';
    }
    if ($labelDepth >= $lipT - 0.6) {
        $errors[] = 'Label depth must be at least 0.6 mm less than the lip thickness.';
    }

    $spec = [
        'preset' => $pid,
        'family' => $p['family'],
        'standard' => $p['standard'],
        'flange_od' => $flange,
        'flange_thickness' => $p['flange_thickness'],
        'clearance' => $clear,
        'pocket_diameter' => $pocket,
        'lip_diameter' => $lip,
        'outer_diameter' => $outer,
        'wall' => ($outer - $pocket) / 2,
        'pocket_height' => $pocketH,
        'lip_thickness' => $lipT,
        'height' => $height,
        'boss_diameter' => $bossD,
        'boss_offset' => $bossOff,
        'boss_center_radius' => $outer / 2 + $bossOff,
        'screw' => $sid,
        'screw_label' => $sc['label'],
        'hole_diameter' => $hole,
        'cs_diameter' => $cs,
        'cs_angle' => $angle,
        'cs_depth' => $csDepth,
        'quantity' => $qty,
        'label_on' => $labelOn,
        'label_text' => $labelText,
        'label_depth' => $labelDepth,
        'label_height' => $labelHeight,
        'source' => $d['source'],
    ];
    $spec['screw_spacing'] = $spec['boss_center_radius'] * sqrt(2);
    $bb = cad_bracket_bbox($spec);
    $spec['footprint_x'] = $bb['width'];
    $spec['footprint_y'] = $bb['depth'];
    $layout = cad_bracket_layout($spec, $qty);
    $spec['layout'] = $layout;
    $spec['count'] = count($layout);
    return ['ok' => !$errors, 'errors' => $errors, 'spec' => $spec];
}

/** Bounding box of one bracket in its own coordinates (opening faces +X, arc centre at origin). */
function cad_bracket_bbox(array $s): array {
    $ro = $s['outer_diameter'] / 2;
    $bc = $s['boss_center_radius'];
    $rb = $s['boss_diameter'] / 2;
    $minX = -$ro;
    $maxX = 0.0;
    $maxY = $ro;
    foreach ([135.0, -135.0] as $a) {
        $cx = $bc * cos(deg2rad($a));
        $cy = $bc * sin(deg2rad($a));
        $minX = min($minX, $cx - $rb);
        $maxX = max($maxX, $cx + $rb);
        $maxY = max($maxY, abs($cy) + $rb);
    }
    return ['min_x' => $minX, 'max_x' => $maxX, 'width' => $maxX - $minX, 'depth' => 2 * $maxY];
}

/**
 * Positions (translation of the arc centre) for N brackets on a 256 x 256 bed.
 * quantity "auto" fills the bed. Returns list of [x, y].
 */
function cad_bracket_layout(array $s, int|string $qty): array {
    $bed = 256.0;
    $margin = 6.0;
    $gap = 5.0;
    $bb = cad_bracket_bbox($s);
    $w = $bb['width'];
    $h = $bb['depth'];
    $cols = max(1, (int)floor(($bed - 2 * $margin + $gap) / ($w + $gap)));
    $rows = max(1, (int)floor(($bed - 2 * $margin + $gap) / ($h + $gap)));
    $cap = $cols * $rows;
    $n = $qty === 'auto' ? $cap : min((int)$qty, $cap);
    $n = max(1, $n);
    // Use as many columns as needed, balanced rows.
    $useCols = min($cols, $n);
    $useRows = (int)ceil($n / $useCols);
    $totalW = $useCols * $w + ($useCols - 1) * $gap;
    $totalH = $useRows * $h + ($useRows - 1) * $gap;
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $c = $i % $useCols;
        $r = intdiv($i, $useCols);
        // cell lower-left
        $x0 = -$totalW / 2 + $c * ($w + $gap);
        $y0 = -$totalH / 2 + $r * ($h + $gap);
        // translate so bbox min maps to cell origin
        $out[] = [round($x0 - $bb['min_x'], 3), round($y0 + $h / 2, 3)];
    }
    return $out;
}

function cad_bracket_mm(float $v): string {
    return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.') . ' mm';
}

/** Build the SolidCraft command script for the resolved spec. */
function cad_bracket_script(array $s): array {
    $cmds = [];
    $add = function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_bracket_mm';
    $ro = $s['outer_diameter'] / 2;
    $rp = $s['pocket_diameter'] / 2;
    $rl = $s['lip_diameter'] / 2;
    $H = $s['height'];
    $hp = $s['pocket_height'];
    $bc = $s['boss_center_radius'];
    $bd = $s['boss_diameter'];

    $params = [
        'flange_od' => $s['flange_od'],
        'pocket_diameter' => $s['pocket_diameter'],
        'lip_diameter' => $s['lip_diameter'],
        'outer_diameter' => $s['outer_diameter'],
        'pocket_height' => $hp,
        'lip_thickness' => $s['lip_thickness'],
        'boss_diameter' => $bd,
        'screw_hole' => $s['hole_diameter'],
        'countersink_diameter' => $s['cs_diameter'],
    ];
    foreach ($params as $k => $v) {
        $add('parameters.add', ['name' => $k, 'expression' => $mm((float)$v), 'unit' => 'mm']);
    }

    $body = 'Bracket';
    $add('solid.cylinder', ['diameter' => $mm(2 * $ro), 'height' => $mm($H), 'base' => ['0 mm', '0 mm', '0 mm'], 'operation' => 'new', 'body_name' => $body, 'name' => 'OuterRing']);
    // Through bore at the lip diameter, then open the lower pocket to the flange diameter.
    $add('solid.cylinder', ['diameter' => $mm(2 * $rl), 'height' => $mm($H + 2), 'base' => ['0 mm', '0 mm', '-1 mm'], 'operation' => 'cut', 'targets' => [$body], 'name' => 'LipBore']);
    $add('solid.cylinder', ['diameter' => $mm(2 * $rp), 'height' => $mm($hp + 1), 'base' => ['0 mm', '0 mm', '-1 mm'], 'operation' => 'cut', 'targets' => [$body], 'name' => 'FlangePocket']);
    // Open the +X half to make the C.
    $span = $ro + $bd + 20;
    $add('solid.box', ['length' => $mm($span), 'width' => $mm(2 * $span), 'height' => $mm($H + 2), 'corner' => ['0 mm', $mm(-$span), '-1 mm'], 'operation' => 'cut', 'targets' => [$body], 'name' => 'OpenHalf']);

    $bosses = [];
    foreach ([135.0, -135.0] as $i => $a) {
        $cx = $bc * cos(deg2rad($a));
        $cy = $bc * sin(deg2rad($a));
        $bosses[] = [$cx, $cy];
        $add('solid.cylinder', ['diameter' => $mm($bd), 'height' => $mm($H), 'base' => [$mm($cx), $mm($cy), '0 mm'], 'operation' => 'join', 'targets' => [$body], 'name' => 'ScrewBoss' . ($i + 1)]);
    }
    foreach ($bosses as $i => [$cx, $cy]) {
        $add('solid.hole', [
            'position' => [$mm($cx), $mm($cy), $mm($H)],
            'direction' => [0, 0, -1],
            'diameter' => $mm($s['hole_diameter']),
            'type' => 'countersink',
            'cs_diameter' => $mm($s['cs_diameter']),
            'cs_angle' => rtrim(rtrim(number_format($s['cs_angle'], 2, '.', ''), '0'), '.') . ' deg',
            'targets' => [$body],
            'name' => 'PalletScrewHole' . ($i + 1),
        ]);
    }

    if ($s['label_on'] && $s['label_text'] !== '') {
        // Curved label on the top face, centred on the back of the arc (180 deg), following the ring.
        $rm = ($rl + $ro) / 2;
        $textH = $s['label_height'] > 0 ? $s['label_height'] : max(4.0, min(9.0, ($ro - $rl) * 0.55));
        $add('sketch.create', ['plane' => 'XY', 'name' => 'SizeLabel', 'offset' => $mm($H)]);
        // Mirror the same rounded endpoint about the X axis. Independently rounded
        // endpoints differ by 0.0001 mm for some sizes, which can flip the text.
        $arcX = round($rm * cos(deg2rad(120)), 4);
        $arcY = round($rm * sin(deg2rad(120)), 4);
        // Arc across the back: the tops of the letters face the outer edge on every bracket.
        $add('sketch.arc.center_point', [
            'center' => [0, 0],
            'start' => [$arcX, -$arcY],
            'end' => [$arcX, $arcY],
            'clockwise' => true,
            'construction' => true,
        ]);
        $add('sketch.text', [
            'text' => $s['label_text'],
            'at' => [0, 0],
            'path' => 'a1',
            'height' => $mm($textH),
            'align' => 'center',
            'vertical_align' => 'middle',
            'reverse' => true,
        ]);
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($s['label_depth']), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => 'SizeLabelCut']);
    }

    // Copies for batch printing.
    $layout = $s['layout'];
    $names = [$body];
    $add('solid.move', ['bodies' => [$body], 'translate' => [$mm($layout[0][0]), $mm($layout[0][1]), '0 mm'], 'name' => 'Place1']);
    for ($i = 1; $i < count($layout); $i++) {
        $dx = $layout[$i][0] - $layout[0][0];
        $dy = $layout[$i][1] - $layout[0][1];
        $add('solid.move', ['bodies' => [$body], 'translate' => [$mm($dx), $mm($dy), '0 mm'], 'copy' => true, 'name' => 'Copy' . ($i + 1)]);
    }

    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => ['generator' => 'bracket-generator', 'preset' => $s['preset']]]);
    return $cmds;
}

function cad_bracket_json(array $s): string {
    return json_encode(cad_bracket_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function cad_bracket_basename(array $s): string {
    $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $s['preset']) ?? 'bracket');
    $slug = trim($slug, '-');
    $n = (int)$s['count'];
    return $slug . '-shipping-bracket' . ($n > 1 ? '-x' . $n : '');
}

/**
 * Bracket Generator page: /cad/brackets
 */

function cad_bracket_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

function cad_bracket_3mf_presets(): array {
    return cad_3mf_presets();
}

/** Temporary staging folder inside designs/ that cad_projects() never lists (leading dot). */
function cad_bracket_stage(array $spec, string $base): array {
    $id = '.bracket-gen-' . bin2hex(random_bytes(5));
    $dir = CAD_DESIGNS . '/' . $id;
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create a temporary folder.'];
    }
    $json = $dir . '/' . $base . '.json';
    if (file_put_contents($json, cad_bracket_json($spec)) === false) {
        cad_rmdir_tree($dir);
        return ['ok' => false, 'error' => 'Could not write the generated design.'];
    }
    return ['ok' => true, 'id' => $id, 'dir' => $dir, 'json' => $json, 'rel' => $id . '/' . $base . '.json'];
}

function cad_bracket_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['bracket'] = null;
    if (!preg_match('/^\.bracket-gen-[a-f0-9]{10}$/', $id)) {
        return;
    }
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

function cad_bracket_send_file(string $path, string $name, string $type): void {
    header('Content-Type: ' . $type);
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
}

function cad_bracket_build_stl(string $json, string $stl): array {
    $run = cad_proc([CAD_CLI, 'run', $json, '--out', $stl], dirname($json), CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($stl) || filesize($stl) <= 84) {
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        if (!empty($run['timed_out'])) {
            return ['ok' => false, 'error' => cad_job_timeout_message('brackets')];
        }
        return ['ok' => false, 'error' => 'SolidCraft could not build the bracket.' . ($msg !== '' ? ' ' . mb_substr($msg, 0, 400) : '')];
    }
    return ['ok' => true];
}

function cad_bracket_build_sc(string $json, string $sc): array {
    $run = cad_proc([CAD_CLI, 'run', $json, '--save', $sc], dirname($json), CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($sc) || filesize($sc) < 16) {
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        if (!empty($run['timed_out'])) {
            return ['ok' => false, 'error' => cad_job_timeout_message('brackets')];
        }
        return ['ok' => false, 'error' => 'SolidCraft could not save the .sc file.' . ($msg !== '' ? ' ' . mb_substr($msg, 0, 400) : '')];
    }
    return ['ok' => true];
}

function cad_bracket_description(array $s): string {
    $n = (int)$s['count'];
    $label = $s['label_on'] && $s['label_text'] !== '' ? ' Debossed "' . $s['label_text'] . '" size label on the top face.' : '';
    return $s['preset'] . ' pallet-mount shipping bracket generated by the CAD Repo Shipping Brackets Generator, modeled on Full Circle\'s HSK-100 bracket: '
        . 'a half-ring hold-down collar whose lower pocket (Ø' . cad_bracket_fmt($s['pocket_diameter']) . ' mm, ' . cad_bracket_fmt($s['pocket_height']) . ' mm deep) surrounds the toolholder flange '
        . 'and whose top lip (Ø' . cad_bracket_fmt($s['lip_diameter']) . ' mm, ' . cad_bracket_fmt($s['lip_thickness']) . ' mm thick) holds the flange down, '
        . 'with two Ø' . cad_bracket_fmt($s['boss_diameter']) . ' mm screw bosses and countersunk pallet-screw holes (Ø' . cad_bracket_fmt($s['hole_diameter']) . ' mm hole, Ø' . cad_bracket_fmt($s['cs_diameter']) . ' mm countersink) '
        . cad_bracket_fmt($s['screw_spacing']) . ' mm apart. Overall ' . cad_bracket_fmt($s['footprint_x']) . ' × ' . cad_bracket_fmt($s['footprint_y']) . ' × ' . cad_bracket_fmt($s['height']) . ' mm. '
        . $n . ' ' . ($n === 1 ? 'copy' : 'copies') . ' per plate.' . $label;
}

function cad_bracket_bom(array $s): array {
    $screwNames = [
        'fc-default' => 'Flat-head wood screw sized for the Ø6.0 mm hole and Ø12 mm countersink (as used on the HSK-100 bracket)',
        '8' => '#8 flat-head wood screw',
        '10' => '#10 flat-head wood screw',
        '12' => '#12 flat-head wood screw',
        '14' => '1/4 in flat-head wood screw',
        'm5' => 'M5 countersunk screw',
        'm6' => 'M6 countersunk screw',
        'custom' => 'Flat-head screw for a Ø' . cad_bracket_fmt($s['hole_diameter']) . ' mm hole',
    ];
    $name = $screwNames[$s['screw']] ?? 'Flat-head pallet screw';
    $q = urlencode($name);
    return [[
        'qty' => (string)(2 * (int)$s['count']),
        'name' => $name,
        'spec' => 'Clearance hole Ø' . cad_bracket_fmt($s['hole_diameter']) . ' mm, countersink Ø' . cad_bracket_fmt($s['cs_diameter']) . ' mm at ' . cad_bracket_fmt($s['cs_angle'], 0) . '°. Length to suit the 1/2 in plywood pallet.',
        'usage' => 'Two per bracket, through the countersunk screw bosses into the pallet',
        'links' => [
            ['label' => 'McMaster-Carr', 'url' => 'https://www.mcmaster.com/products/wood-screws/'],
            ['label' => 'Amazon', 'url' => 'https://www.amazon.com/s?k=' . $q],
        ],
    ]];
}

/** Handle a Bracket Generator POST. Returns an error message, or never returns on a download/redirect. */
function cad_bracket_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) {
        return 'The form expired. Reload the page and try again.';
    }
    $r = cad_bracket_resolve($_POST);
    if (!$r['ok']) {
        return implode(' ', $r['errors']);
    }
    $spec = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['3mf', 'sc', 'stl', 'save'], true)) {
        return 'Unknown action.';
    }
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : 'x2d-08-asa-fast';
    if (!isset($presets[$presetId])) {
        $presetId = 'x2d-08-asa-fast';
    }
    $base = cad_bracket_basename($spec);
    $stage = cad_bracket_stage($spec, $base);
    if (!$stage['ok']) {
        return $stage['error'];
    }
    $id = $stage['id'];
    $GLOBALS['cad_staged_ids']['bracket'] = $id;
    cad_job_stage_safe('Generating design', 5);
    try {
        if ($action === 'sc') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $sc = $stage['dir'] . '/' . $base . '.sc';
            $b = cad_bracket_build_sc($stage['json'], $sc);
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_deliver($sc, $base . '.sc', 'application/x-solidcraft');
            cad_bracket_unstage($id);
            exit;
        }
        if ($action === 'stl') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $stl = $stage['dir'] . '/' . $base . '.stl';
            $b = cad_bracket_build_stl($stage['json'], $stl);
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_deliver($stl, $base . '.stl', 'model/stl');
            cad_bracket_unstage($id);
            exit;
        }
        // 3mf download or save: pack with the preset engine.
        cad_job_stage_safe('Building with solidcraft-cli', 10, ($action === '3mf' ? ['build', 'pack'] : ['build', 'pack', 'save']));
        $dest = $stage['dir'] . '/' . $base . '.3mf';
        $built = cad_build_multiplate_3mf($id, [['rel' => $stage['rel'], 'name' => $spec['preset'] . ' shipping bracket']], $dest, ['preset' => $presetId, 'flip_z' => true]);
        if (!$built['ok'] || !is_file($dest)) {
            return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        }
        cad_job_stage_safe('Packing .3mf', 85, ['pack']);
        if ($action === '3mf') {
            cad_job_deliver($dest, $base . '.3mf', 'model/3mf');
            cad_bracket_unstage($id);
            exit;
        }

        // Save to CAD Repo as a project.
        $slug = strtolower(trim((string)($_POST['project_slug'] ?? '')));
        if ($slug === '') {
            $slug = $base;
        }
        if (!cad_slug_ok($slug)) {
            return 'Project name must be lowercase letters, numbers, dash or underscore.';
        }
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
        // Record visibility before any design files are copied into the project.
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($dir . '/print-files', 0775, true)) {
            cad_rmdir_tree($dir);
            return 'Could not create the project folder.';
        }
        $sc = $stage['dir'] . '/' . $base . '.sc';
        $b = cad_bracket_build_sc($stage['json'], $sc);
        $ok = copy($stage['json'], $dir . '/' . $base . '.json')
            && copy($dest, $dir . '/print-files/' . $base . '.3mf')
            && (!$b['ok'] || copy($sc, $dir . '/' . $base . '.sc'));
        if (!$ok) {
            cad_rmdir_tree($dir);
            return 'Could not write the project files.';
        }
        $meta = cad_project_meta($slug);
        $meta['title'] = $spec['preset'] . ' Shipping Bracket';
        $meta['part_number'] = $spec['preset'] === 'Custom' ? '' : $spec['preset'];
        $meta['status'] = 'Draft';
        $meta['printer'] = 'Bambu Lab X2D';
        $meta['material'] = 'ASA';
        $meta['description'] = cad_bracket_description($spec);
        $meta['tags'] = ['shipping-bracket', 'bracket-generator', 'cnc-tooling', strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $spec['preset']) ?? 'custom')];
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', $meta['tags']))));
        $meta['notes'] = 'Generated by the CAD Repo Shipping Brackets Generator.' . "\n"
            . 'Dimension source: ' . $spec['source'] . '.' . "\n"
            . 'Print preset: ' . (string)($presets[$presetId]['label'] ?? $presetId) . '.' . "\n"
            . 'Pallet screws: ' . $spec['screw_label'] . '.';
        $meta['bom'] = cad_bracket_bom($spec);
        $meta['generator'] = [
            'name' => 'bracket-generator',
            'preset' => $spec['preset'],
            'print_preset' => $presetId,
            'parameters' => array_intersect_key($spec, array_flip([
                'flange_od', 'clearance', 'pocket_diameter', 'lip_diameter', 'outer_diameter', 'pocket_height', 'lip_thickness',
                'boss_diameter', 'boss_offset', 'screw', 'hole_diameter', 'cs_diameter', 'cs_angle', 'quantity', 'count',
                'label_on', 'label_text', 'label_depth',
            ])),
        ];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_project_stamp_creator($slug, $user);
        $message = trim((string)($_POST['commit_message'] ?? ''));
        if ($message === '') {
            $message = 'Add ' . $spec['preset'] . ' shipping bracket generated by the Shipping Brackets Generator';
        }
        cad_job_stage_safe('Rendering thumbnail', 92);
        $thumb = cad_thumb_auto($slug);
        $c = cad_git_commit_paths([$slug], mb_substr($message, 0, 200), $user);
        cad_revision_auto_initial($slug, $user);
        cad_bracket_unstage($id);
        [$msg, $kind] = cad_commit_note($c, 'Saved ' . $slug . ' to CAD Repo and committed it.');
        cad_flash($msg, $kind);
        cad_job_finish_redirect('/project/' . rawurlencode($slug), 'Saved ' . $slug . ' to CAD Repo.');
    } finally {
        cad_bracket_unstage($id);
    }
    return '';
}

function cad_bracket_page(array $user): void {
    $error = '';
    $in = $_GET;
    cad_gen_sweep();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $in = $_POST;
        $err = cad_job_handle_generator_post('brackets', $user);
        $error = $err ?? '';
    }
    $r = cad_bracket_resolve($in);
    $spec = $r['spec'];
    if (!$r['ok'] && $error === '') {
        $error = implode(' ', $r['errors']);
    }
    $presets = cad_bracket_presets();
    $screws = cad_bracket_screws();
    $printPresets = cad_3mf_presets();
    $printId = is_string($in['print_preset'] ?? null) && isset($printPresets[$in['print_preset']]) ? $in['print_preset'] : 'x2d-08-asa-heavy';
    $f = static fn(string $k, int $d = 2): string => cad_h(cad_bracket_fmt((float)$spec[$k], $d));

    $families = ['HSK' => [], 'CAT' => [], 'BT' => [], 'ISO / SK' => [], 'Custom' => []];
    foreach ($presets as $p) {
        $families[$p['family']][] = $p;
    }

    $h = '<div class="bracket-page">';
    $h .= '<h1>Shipping Brackets Generator</h1>';
    $h .= '<p class="muted">Generate CNC tooling shipping brackets for pallet shipment, modeled on Full Circle\'s HSK-100 bracket: a half-ring collar that drops over the toolholder flange, with a top lip that holds it down and two countersunk screw bosses that screw into the 1/2 in plywood pallet.</p>';
    if ($error !== '') {
        $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    }
    $h .= '<form method="post" action="' . cad_h(cad_url('/brackets')) . '" id="bracket-form">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $h .= '<input type="hidden" name="preset" id="preset" value="' . cad_h($spec['preset']) . '">';

    $h .= '<section class="panel"><h2>1. Tooling size</h2><div class="family-tabs" role="tablist">';
    foreach ($families as $fam => $list) {
        if (!$list) {
            continue;
        }
        $active = $fam === $spec['family'] ? ' active' : '';
        $h .= '<button type="button" class="tag family-tab' . $active . '" data-family="' . cad_h($fam) . '">' . cad_h($fam) . '</button>';
    }
    $h .= '</div><div class="preset-grid">';
    foreach ($presets as $p) {
        $sel = $p['id'] === $spec['preset'] ? ' selected' : '';
        $hide = $p['family'] === $spec['family'] ? '' : ' hidden';
        $h .= '<button type="button" class="preset-btn' . $sel . '" data-preset="' . cad_h($p['id']) . '" data-family="' . cad_h($p['family']) . '"' . $hide . '>'
            . '<strong>' . cad_h($p['id'] === 'Custom' ? $p['id'] : cad_bracket_label_for($p['id'])) . '</strong><span>Flange Ø' . cad_h(cad_bracket_fmt((float)$p['flange_od'])) . ' mm</span></button>';
    }
    $h .= '</div></section>';

    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';
    $h .= '<section class="panel"><h2>2. Bracket dimensions <span class="muted">(mm)</span></h2>';
    $h .= '<p class="small muted" id="source-note">' . cad_h($spec['source']) . '</p>';
    $fields = [
        ['flange_od', 'Flange OD (toolholder)', 'Nominal flange outside diameter of the toolholder.'],
        ['clearance', 'Fit clearance (diametral)', 'Added to the flange OD to get the pocket diameter.'],
        ['pocket_diameter', 'Pocket diameter', 'Lower bore that surrounds the flange.'],
        ['lip_diameter', 'Lip inner diameter', 'Top lip opening; smaller than the flange so it holds the tool down.'],
        ['wall', 'Radial wall', 'Outer diameter = pocket diameter + 2 × wall.'],
        ['outer_diameter', 'Outer diameter', 'Outside of the ring.'],
        ['pocket_height', 'Pocket height', 'Height under the lip.'],
        ['lip_thickness', 'Lip thickness', 'Thickness of the top retaining lip.'],
        ['boss_diameter', 'Screw boss diameter', 'Outside diameter of each screw ear (15 mm on the existing brackets).'],
        ['boss_offset', 'Boss offset', 'How far the boss centre sits outside the outer radius (1 mm on HSK-100, 0 on CAT40).'],
    ];
    $h .= '<div class="bracket-fields">';
    foreach ($fields as [$k, $label, $help]) {
        $h .= '<label>' . cad_h($label) . '<input type="number" step="0.01" name="' . $k . '" data-field="' . $k . '" value="' . $f($k) . '"><span class="small muted">' . cad_h($help) . '</span></label>';
    }
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>3. Pallet screws, quantity and label</h2><div class="bracket-fields">';
    $h .= '<label>Pallet screw<select name="screw" id="screw">';
    foreach ($screws as $sid => $sc) {
        $h .= '<option value="' . cad_h($sid) . '"' . ($sid === $spec['screw'] ? ' selected' : '') . '>' . cad_h($sc['label']) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Screw hole diameter<input type="number" step="0.01" name="hole_diameter" data-field="hole_diameter" value="' . $f('hole_diameter') . '"></label>';
    $h .= '<label>Countersink diameter<input type="number" step="0.01" name="cs_diameter" data-field="cs_diameter" value="' . $f('cs_diameter') . '"></label>';
    $h .= '<label>Countersink angle (deg)<input type="number" step="1" name="cs_angle" data-field="cs_angle" value="' . $f('cs_angle', 0) . '"></label>';
    $qty = (string)$spec['quantity'];
    $h .= '<label>Quantity per plate<select name="quantity" id="quantity">';
    foreach (['1' => '1', '2' => '2', '4' => '4', '6' => '6', 'auto' => 'Auto-fit the X2D bed (256 × 256 mm)'] as $qv => $ql) {
        $h .= '<option value="' . $qv . '"' . ($qty === $qv ? ' selected' : '') . '>' . cad_h($ql) . '</option>';
    }
    if (!in_array($qty, ['1', '2', '4', '6', 'auto'], true)) {
        $h .= '<option value="' . cad_h($qty) . '" selected>' . cad_h($qty) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Print preset<select name="print_preset">';
    foreach ($printPresets as $pid => $pp) {
        $h .= '<option value="' . cad_h($pid) . '"' . ($pid === $printId ? ' selected' : '') . '>' . cad_h((string)$pp['label']) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label class="check"><input type="hidden" name="label_on" value="0"><input type="checkbox" name="label_on" value="1" id="label_on"' . ($spec['label_on'] ? ' checked' : '') . '> Debossed size label on the top face</label>';
    $h .= '<label>Label text<input type="text" name="label_text" data-field="label_text" maxlength="16" value="' . cad_h($spec['label_text']) . '"></label>';
    $h .= '<label>Label depth<input type="number" step="0.01" name="label_depth" data-field="label_depth" value="' . $f('label_depth') . '"></label>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>4. Generate</h2><div class="actions">';
    $h .= '<button class="btn" type="submit" name="action" value="3mf">Download .3MF</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="sc">Download .SC (SolidCraft)</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button>';
    $h .= '</div>';
    $h .= '<div class="save-row"><label>Project name<input type="text" name="project_slug" pattern="[a-z0-9][a-z0-9_-]{0,62}" placeholder="' . cad_h(cad_bracket_basename($spec)) . '" value="' . cad_h(is_string($in['project_slug'] ?? null) ? $in['project_slug'] : '') . '"></label>';
    $h .= '<label>Commit message<input type="text" name="commit_message" maxlength="200" placeholder="Add ' . cad_h($spec['preset']) . ' shipping bracket generated by the Shipping Brackets Generator"></label>';
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : CAD_DEFAULT_VISIBILITY));
    $h .= '<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button></div>';
    $h .= '<p class="small muted">Saving creates a new project with the SolidCraft .json and .sc design, a Bambu Studio .3mf in the chosen print preset, project info, and a hardware BOM for the pallet screws, then commits it to the local designs history.</p>';
    $h .= '</section></div>';

    $h .= '<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><div id="bracket-svg"></div><p class="small muted">Top view (left) and section through the ring (right). Updates as you change the taper or dimensions.</p></section>';
    $h .= '<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="spec-table"><tbody>';
    $rows = [
        ['Tooling', cad_h($spec['preset'] === 'Custom' ? $spec['preset'] : cad_bracket_label_for($spec['preset']))],
        ['Standard', cad_h($spec['standard'])],
        ['Nominal flange OD', $f('flange_od') . ' mm'],
        ['Nominal flange thickness', $spec['flange_thickness'] !== null ? cad_h(cad_bracket_fmt((float)$spec['flange_thickness'])) . ' mm' : '—'],
        ['Pocket diameter', $f('pocket_diameter') . ' mm'],
        ['Lip inner diameter', $f('lip_diameter') . ' mm'],
        ['Outer diameter', $f('outer_diameter') . ' mm'],
        ['Overall height', $f('height') . ' mm'],
        ['Screw centre spacing', $f('screw_spacing') . ' mm'],
        ['One bracket footprint', $f('footprint_x') . ' × ' . $f('footprint_y') . ' mm'],
        ['Copies on plate', (string)(int)$spec['count']],
    ];
    foreach ($rows as [$k, $v]) {
        $h .= '<tr><th>' . $k . '</th><td>' . $v . '</td></tr>';
    }
    $h .= '</tbody></table></section></div></div></form></div>';

    $data = ['presets' => [], 'screws' => []];
    foreach ($presets as $p) {
        $data['presets'][$p['id']] = [
            'display_name' => $p['id'] === 'Custom' ? $p['id'] : cad_bracket_label_for($p['id']),
            'family' => $p['family'],
            'standard' => $p['standard'],
            'flange_thickness' => $p['flange_thickness'],
            'defaults' => $p['defaults'],
        ];
    }
    foreach ($screws as $sid => $sc) {
        $data['screws'][$sid] = ['hole' => $sc['hole'], 'cs' => $sc['cs'], 'angle' => $sc['angle']];
    }
    $h .= '<script type="application/json" id="bracket-data">' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    $h .= cad_bracket_page_js();
    $h .= cad_job_progress_js();
    cad_layout('Shipping Brackets Generator', $h, $user, '/brackets');
}

function cad_bracket_page_js(): string {
    return <<<'JS'
<script>
(function () {
  var dataEl = document.getElementById('bracket-data');
  if (!dataEl) return;
  var DATA = JSON.parse(dataEl.textContent);
  var form = document.getElementById('bracket-form');
  var presetInput = document.getElementById('preset');
  function field(name) { return form.querySelector('[data-field="' + name + '"]'); }
  function num(name, fallback) {
    var el = field(name);
    var v = el ? parseFloat(el.value) : NaN;
    return isFinite(v) ? v : fallback;
  }
  function fmt(v) {
    if (!isFinite(v)) return '—';
    return (Math.round(v * 100) / 100).toString();
  }
  function setVal(name, v) {
    var el = field(name);
    if (el) el.value = (typeof v === 'number') ? fmt(v) : v;
  }
  function applyPreset(id) {
    var p = DATA.presets[id];
    if (!p) return;
    presetInput.value = id;
    var d = p.defaults;
    ['flange_od', 'clearance', 'pocket_diameter', 'lip_diameter', 'wall', 'outer_diameter', 'pocket_height', 'lip_thickness', 'boss_offset'].forEach(function (k) {
      setVal(k, d[k]);
    });
    setVal('label_text', d.label_text);
    document.getElementById('source-note').textContent = d.source;
    document.querySelectorAll('.preset-btn').forEach(function (b) {
      b.classList.toggle('selected', b.getAttribute('data-preset') === id);
    });
    showFamily(p.family);
    update();
  }
  function showFamily(fam) {
    document.querySelectorAll('.family-tab').forEach(function (t) {
      t.classList.toggle('active', t.getAttribute('data-family') === fam);
    });
    document.querySelectorAll('.preset-btn').forEach(function (b) {
      b.hidden = b.getAttribute('data-family') !== fam;
    });
  }
  document.querySelectorAll('.family-tab').forEach(function (t) {
    t.addEventListener('click', function () { showFamily(t.getAttribute('data-family')); });
  });
  document.querySelectorAll('.preset-btn').forEach(function (b) {
    b.addEventListener('click', function () { applyPreset(b.getAttribute('data-preset')); });
  });
  var screw = document.getElementById('screw');
  screw.addEventListener('change', function () {
    var s = DATA.screws[screw.value];
    if (!s || screw.value === 'custom') { update(); return; }
    setVal('hole_diameter', s.hole);
    setVal('cs_diameter', s.cs);
    setVal('cs_angle', s.angle);
    update();
  });
  ['hole_diameter', 'cs_diameter', 'cs_angle'].forEach(function (n) {
    field(n).addEventListener('input', function () { screw.value = 'custom'; });
  });

  function bbox(o) {
    var ro = o.outer / 2, bc = o.outer / 2 + o.bossOff, rb = o.bossD / 2;
    var minX = -ro, maxX = 0, maxY = ro;
    [135, -135].forEach(function (a) {
      var cx = bc * Math.cos(a * Math.PI / 180), cy = bc * Math.sin(a * Math.PI / 180);
      minX = Math.min(minX, cx - rb); maxX = Math.max(maxX, cx + rb); maxY = Math.max(maxY, Math.abs(cy) + rb);
    });
    return { minX: minX, maxX: maxX, w: maxX - minX, d: 2 * maxY };
  }
  function layoutCount(o, qty) {
    var bb = bbox(o), bed = 256, margin = 6, gap = 5;
    var cols = Math.max(1, Math.floor((bed - 2 * margin + gap) / (bb.w + gap)));
    var rows = Math.max(1, Math.floor((bed - 2 * margin + gap) / (bb.d + gap)));
    var cap = cols * rows;
    return qty === 'auto' ? cap : Math.max(1, Math.min(parseInt(qty, 10) || 1, cap));
  }
  function arc(cx, cy, r, a0, a1, sweep) {
    var x0 = cx + r * Math.cos(a0 * Math.PI / 180), y0 = cy - r * Math.sin(a0 * Math.PI / 180);
    var x1 = cx + r * Math.cos(a1 * Math.PI / 180), y1 = cy - r * Math.sin(a1 * Math.PI / 180);
    return 'M ' + x0 + ' ' + y0 + ' A ' + r + ' ' + r + ' 0 0 ' + sweep + ' ' + x1 + ' ' + y1;
  }
  function update() {
    var flange = num('flange_od', 100);
    var pocket = num('pocket_diameter', flange + num('clearance', 1));
    var lip = num('lip_diameter', pocket * 0.85);
    var outer = num('outer_diameter', pocket + 2 * num('wall', 7.5));
    var ph = num('pocket_height', 16), lt = num('lip_thickness', 4);
    var bossD = num('boss_diameter', 15), bossOff = num('boss_offset', 0);
    var hole = num('hole_diameter', 6), cs = num('cs_diameter', 12);
    var o = { outer: outer, bossOff: bossOff, bossD: bossD };
    var bb = bbox(o);
    var qty = document.getElementById('quantity').value;
    var count = layoutCount(o, qty);
    var H = ph + lt;
    var spacing = (outer / 2 + bossOff) * Math.SQRT2;

    // Drawing: top view on the left, radial section on the right.
    var pad = 14;
    var topW = bb.w, secW = outer / 2 + 8;
    var scale = Math.min(300 / Math.max(bb.d, H + 20), 2.2);
    var W = (topW + secW) * scale + pad * 4 + 30;
    var Hh = Math.max(bb.d, H) * scale + pad * 2 + 46;
    var ox = pad + (-bb.minX) * scale;
    var oy = pad + 18 + (bb.d / 2) * scale;
    var ro = outer / 2 * scale, rp = pocket / 2 * scale, rl = lip / 2 * scale, rb = bossD / 2 * scale;
    var bc = (outer / 2 + bossOff) * scale;
    var svg = '<svg viewBox="0 0 ' + W + ' ' + Hh + '" width="100%" role="img" aria-label="Bracket dimension diagram">';
    svg += '<text x="' + pad + '" y="14" class="dg-title">Top</text>';
    // ring: outer arc from 90 to 270, close along diameter
    var ring = 'M ' + ox + ' ' + (oy - ro) + ' A ' + ro + ' ' + ro + ' 0 0 0 ' + ox + ' ' + (oy + ro) + ' L ' + ox + ' ' + (oy + rl) +
      ' A ' + rl + ' ' + rl + ' 0 0 1 ' + ox + ' ' + (oy - rl) + ' Z';
    svg += '<path d="' + ring + '" fill="#d7dbe1" stroke="#1f2328" stroke-width="1.2"/>';
    // pocket outline (hidden edge) between lip and pocket radius, dashed
    svg += '<path d="' + arc(ox, oy, rp, 90, 270, 0) + '" fill="none" stroke="#6b7280" stroke-width="1" stroke-dasharray="4 3"/>';
    [135, -135].forEach(function (a) {
      var cx = ox + bc * Math.cos(a * Math.PI / 180), cy = oy - bc * Math.sin(a * Math.PI / 180);
      svg += '<circle cx="' + cx + '" cy="' + cy + '" r="' + rb + '" fill="#d7dbe1" stroke="#1f2328" stroke-width="1.2"/>';
      svg += '<circle cx="' + cx + '" cy="' + cy + '" r="' + (cs / 2 * scale) + '" fill="none" stroke="#1f2328" stroke-width="0.8"/>';
      svg += '<circle cx="' + cx + '" cy="' + cy + '" r="' + (hole / 2 * scale) + '" fill="#fff" stroke="#1f2328" stroke-width="0.8"/>';
    });
    var labelOn = document.getElementById('label_on').checked;
    var lt2 = field('label_text').value;
    if (labelOn && lt2) {
      svg += '<text x="' + (ox - (rl + ro) / 2) + '" y="' + (oy + 4) + '" text-anchor="middle" class="dg-label" transform="rotate(-90 ' + (ox - (rl + ro) / 2) + ' ' + oy + ')">' + lt2.replace(/[<>&]/g, '') + '</text>';
    }
    // dimension labels
    var yb = oy + bb.d / 2 * scale + 16;
    svg += '<text x="' + (ox - ro / 2) + '" y="' + yb + '" text-anchor="middle" class="dg-dim">Ø' + fmt(outer) + ' outer · Ø' + fmt(pocket) + ' pocket · Ø' + fmt(lip) + ' lip</text>';
    svg += '<text x="' + (ox - ro / 2) + '" y="' + (yb + 14) + '" text-anchor="middle" class="dg-dim">screw spacing ' + fmt(spacing) + ' mm</text>';

    // Section through the back of the ring (left half), drawn as the radial profile.
    var sx = pad * 3 + topW * scale + 30;
    svg += '<text x="' + sx + '" y="14" class="dg-title">Section</text>';
    var base = pad + 18 + Math.max(bb.d, H) * scale;
    var k = scale;
    function X(r) { return sx + (r) * k; }
    function Y(z) { return base - z * k; }
    // profile: from lip inner at top, out to outer, down to bottom, in to pocket, up to pocket height, in to lip, up.
    var prof = [
      [lip / 2, H], [outer / 2, H], [outer / 2, 0], [pocket / 2, 0], [pocket / 2, ph], [lip / 2, ph]
    ];
    var dpath = prof.map(function (p, i) { return (i ? 'L ' : 'M ') + X(p[0]) + ' ' + Y(p[1]); }).join(' ') + ' Z';
    svg += '<path d="' + dpath + '" fill="#d7dbe1" stroke="#1f2328" stroke-width="1.2"/>';
    // mirrored faint other side omitted; axis
    svg += '<line x1="' + X(0) + '" y1="' + (Y(H) - 8) + '" x2="' + X(0) + '" y2="' + (Y(0) + 6) + '" stroke="#c8102e" stroke-dasharray="6 3" stroke-width="0.8"/>';
    // flange ghost
    svg += '<rect x="' + X(0) + '" y="' + Y(ph - 0.125) + '" width="' + (flange / 2 * k) + '" height="' + Math.min(ph, 6) * k + '" fill="rgba(200,16,46,0.12)" stroke="#c8102e" stroke-width="0.6" stroke-dasharray="3 2"/>';
    svg += '<text x="' + (sx + secW * k / 2) + '" y="' + yb + '" text-anchor="middle" class="dg-dim">pocket ' + fmt(ph) + ' + lip ' + fmt(lt) + ' = ' + fmt(H) + ' mm tall</text>';
    svg += '</svg>';
    document.getElementById('bracket-svg').innerHTML = svg;

    var p = DATA.presets[presetInput.value] || {};
    var rows = [
      ['Tooling', p.display_name || presetInput.value],
      ['Standard', p.standard || ''],
      ['Nominal flange OD', fmt(flange) + ' mm'],
      ['Nominal flange thickness', p.flange_thickness == null ? '—' : fmt(p.flange_thickness) + ' mm'],
      ['Pocket diameter', fmt(pocket) + ' mm'],
      ['Lip inner diameter', fmt(lip) + ' mm'],
      ['Outer diameter', fmt(outer) + ' mm'],
      ['Overall height', fmt(H) + ' mm'],
      ['Screw centre spacing', fmt(spacing) + ' mm'],
      ['One bracket footprint', fmt(bb.w) + ' × ' + fmt(bb.d) + ' mm'],
      ['Copies on plate', String(count)]
    ];
    document.querySelector('#spec-table tbody').innerHTML = rows.map(function (r) {
      return '<tr><th>' + r[0] + '</th><td>' + String(r[1]).replace(/[<>&]/g, '') + '</td></tr>';
    }).join('');
  }

  // Keep pocket/outer in sync when flange, clearance or wall changes.
  field('flange_od').addEventListener('input', function () {
    setVal('pocket_diameter', num('flange_od', 0) + num('clearance', 0));
    setVal('outer_diameter', num('pocket_diameter', 0) + 2 * num('wall', 0));
  });
  field('clearance').addEventListener('input', function () {
    setVal('pocket_diameter', num('flange_od', 0) + num('clearance', 0));
    setVal('outer_diameter', num('pocket_diameter', 0) + 2 * num('wall', 0));
  });
  field('pocket_diameter').addEventListener('input', function () {
    setVal('clearance', num('pocket_diameter', 0) - num('flange_od', 0));
    setVal('outer_diameter', num('pocket_diameter', 0) + 2 * num('wall', 0));
  });
  field('wall').addEventListener('input', function () {
    setVal('outer_diameter', num('pocket_diameter', 0) + 2 * num('wall', 0));
  });
  field('outer_diameter').addEventListener('input', function () {
    setVal('wall', (num('outer_diameter', 0) - num('pocket_diameter', 0)) / 2);
  });
  form.addEventListener('input', update);
  form.addEventListener('change', update);
  update();
})();
</script>
JS;
}
