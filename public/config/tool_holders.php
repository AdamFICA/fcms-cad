<?php
/**
 * Tool Holder Generator (/cad/tool-holder).
 * Parametric Gridfinity holders for pliers and combination wrenches.
 * Tools stand on edge and lean together toward +X, like books on a shelf.
 */

function cad_th_mm(float $v): string {
    $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    return ($s === '' || $s === '-0' ? '0' : $s) . ' mm';
}
function cad_th_fmt(float $v, int $d = 1): string {
    $s = number_format($v, $d, '.', '');
    if (str_contains($s, '.')) $s = rtrim(rtrim($s, '0'), '.');
    return ($s === '-0' || $s === '') ? '0' : $s;
}
function cad_th_tool(string $name, float $length, float $span, float $thickness, string $type = 'pliers'): array {
    return ['name' => $name, 'length' => $length, 'span' => $span, 'thickness' => $thickness, 'type' => $type];
}

function cad_th_wrench_data(): array {
    // Typical reference dimensions converted from the GEARWRENCH combination wrench
    // catalogue: head width, the thicker of the two ends, and overall length.
    // These are typical values, not measurements of any particular tool.
    $metric = [
        [8,.768,.272,5.508],[9,.768,.272,5.882],[10,.862,.303,6.252],
        [11,.953,.323,6.504],[12,1.047,.339,6.756],[13,1.146,.339,7.004],
        [14,1.228,.370,7.504],[15,1.327,.390,7.854],[16,1.358,.406,8.197],
        [17,1.492,.421,8.878],[18,1.583,.441,9.315],[19,1.626,.441,9.764],
    ];
    $sae = [
        ['5/16',.768,.272,5.508],['3/8',.862,.303,6.252],['7/16',.953,.323,6.504],
        ['1/2',1.146,.339,7.004],['9/16',1.228,.370,7.504],['5/8',1.358,.406,8.197],
        ['11/16',1.492,.421,8.878],['3/4',1.626,.441,9.764],
    ];
    $out = ['metric' => [], 'sae' => []];
    foreach (['metric' => $metric, 'sae' => $sae] as $sys => $rows) {
        foreach ($rows as $r) {
            $name = $sys === 'metric' ? $r[0] . ' mm' : $r[0] . '"';
            $out[$sys][(string)$r[0]] = cad_th_tool($name, round($r[3] * 25.4, 1), round($r[1] * 25.4, 1), round($r[2] * 25.4, 1), 'wrenches');
        }
    }
    return $out;
}

function cad_th_defaults(): array {
    return [
        'tool_type' => 'pliers', 'grid_x' => 2, 'grid_y' => 4,
        'lean' => 36.0, 'alternate' => true, 'clearance' => 1.2,
        'fin' => 2.0, 'height' => 30.0, 'drawer' => 58.4,
        'trim' => true, 'sizing' => 'uniform', 'sort' => false,
        'stepped' => false, 'align' => 'center',
        'tools' => [],
    ];
}

function cad_th_presets(): array {
    $nn = cad_th_tool('8" needle-nose', 203.2, 48.0, 10.4);
    $cl = cad_th_tool('10" Channellock', 250.0, 54.0, 11.1);
    $d = cad_th_defaults();
    $wd = cad_th_wrench_data();
    $w = array_merge($d, [
        'tool_type' => 'wrenches', 'grid_x' => 3, 'grid_y' => 6,
        'lean' => 10.0, 'clearance' => 1.2, 'fin' => 1.6, 'height' => 22.0,
        'sizing' => 'individual', 'sort' => true, 'stepped' => true, 'align' => 'center',
    ]);
    $common = [];
    foreach ([8,10,11,12,13,14,15,16,17,19] as $k) $common[] = $wd['metric'][(string)$k];
    return [
        'pliers-2x4' => ['label' => 'Pliers 2×4 (4 slots, trimmed edge): 8" needle-nose + 10" Channellock + 2 × 8" needle-nose',
            'params' => array_merge($d, ['tools' => [$nn,$cl,$nn,$nn]])],
        'pliers-2x4-original' => ['label' => 'Pliers 2×4 original (3 slots, full walls): 8" needle-nose + 10" Channellock + 8" needle-nose',
            'params' => array_merge($d, ['trim' => false, 'tools' => [$nn,$cl,$nn]])],
        'metric' => ['label' => 'Metric combination wrenches 8–19 mm (10 common sizes, 3×6)',
            'params' => array_merge($w, ['clearance' => 1.0, 'tools' => $common])],
        'metric-full' => ['label' => 'Metric combination wrenches 8–19 mm (all 12 sizes, 4×6)',
            'params' => array_merge($w, ['grid_x' => 4, 'fin' => 2.0, 'tools' => array_values($wd['metric'])])],
        'sae' => ['label' => 'SAE combination wrenches 5/16–3/4 (3×6)',
            'params' => array_merge($w, ['fin' => 2.0, 'tools' => array_values($wd['sae'])])],
        'pliers-2x6' => ['label' => 'Pliers 2×6 (no overhang)',
            'params' => array_merge($d, ['grid_y' => 6, 'tools' => [$nn,$cl,$nn,$nn]])],
    ];
}

function cad_th_point(array $slot, float $a, float $b, float $c, float $s): array {
    return [$slot['x'] + $a * $c + $b * $s, $slot['oz'] - $a * $s + $b * $c];
}

/** Relative layout and the range of horizontal shifts that fit. */
function cad_th_pack(array $tools, array $p, bool $trim): array {
    $ang = deg2rad($p['lean']);
    $c = cos($ang); $s = sin($ang);
    $W = $p['grid_x'] * 42.0 - 0.5;
    $H = (float)$p['height'];
    $maxT = 0.0; $maxS = 0.0;
    foreach ($tools as $t) { $maxT = max($maxT, $t['thickness']); $maxS = max($maxS, $t['span']); }
    $slots = [];
    foreach ($tools as $i => $t) {
        $w = ($p['sizing'] === 'uniform' ? $maxT : $t['thickness']) + $p['clearance'];
        $floor = 6.35;
        $oz = $floor + $w / 2 * $s;
        $x = 0.0;
        if ($i > 0) {
            $prev = $slots[$i - 1];
            // Keep the perpendicular gap between neighbouring slots equal to the fin thickness.
            $prevN = $prev['x'] * $c - $prev['oz'] * $s;
            $n = $prevN + ($prev['w'] + $w) / 2 + $p['fin'];
            $x = ($n + $oz * $s) / $c;
        }
        $slots[] = ['x' => $x, 'oz' => $oz, 'w' => $w, 'floor' => $floor, 'tool' => $t];
    }
    $lo = -INF; $hi = INF;
    foreach ($slots as $sl) {
        $w = $sl['w']; $t = $sl['tool'];
        if (!$trim) {
            $span = $p['sizing'] === 'uniform' ? $maxS : $t['span'];
            foreach ([-$w/2, $w/2] as $a) {
                foreach ([0.0, $span] as $b) {
                    [$x] = cad_th_point($sl, $a, $b, $c, $s);
                    $lo = max($lo, -$W/2 - $x);
                    $hi = min($hi, $W/2 - $x);
                }
            }
            // The cut itself must also remain inside the holder for short tools.
            foreach ([-$w/2, $w/2] as $a) {
                $zFloor = $sl['oz'] - $a * $s;
                $bTop = max(0.0, ($H - $zFloor) / $c);
                if ($bTop > $span && $a > 0) {
                    [$x] = cad_th_point($sl, $a, $bTop, $c, $s);
                    // Short tools: allow the upper cut up to the holder top if stepped fins lower it.
                }
            }
        } else {
            // Trimmed layout: keep every slot floor on the base with at least 2 mm outside it.
            $edge = 2.0;
            [$xl] = cad_th_point($sl, -$w/2, 0.0, $c, $s);
            $lo = max($lo, -$W/2 + $edge - $xl);
            // Support the leaning (right) side for at least part of the tool.
            $support = min(12.0, $t['span'] * 0.35);
            [$xr] = cad_th_point($sl, $w/2, $support, $c, $s);
            $hi = min($hi, $W/2 - $edge - $xr);
        }
    }
    return ['slots' => $slots, 'lo' => $lo, 'hi' => $hi, 'fits' => $slots !== [] && $lo <= $hi + 1e-6];
}

function cad_th_capacity(array $tools, array $p, bool $trim): int {
    if (!$tools) return 0;
    $test = [];
    $cap = 0;
    $last = $tools[count($tools) - 1];
    for ($i = 0; $i < 60; $i++) {
        $test[] = $tools[$i] ?? $last;
        $q = $p;
        // Extra slots use the same width as the current set when uniform.
        $pack = cad_th_pack($test, $q, $trim);
        if (!$pack['fits']) {
            if (!$trim || !cad_th_pack($test, $q, false)['fits']) break;
        }
        $cap++;
        // Stop after finding additional capacity; 40 is the editable list maximum.
        if ($cap >= 40) break;
    }
    return $cap;
}

function cad_th_resolve(array $in): array {
    $presets = cad_th_presets();
    $preset = is_string($in['preset'] ?? null) && isset($presets[$in['preset']]) ? $in['preset'] : 'pliers-2x4';
    $d = $presets[$preset]['params'];
    $errors = []; $warnings = [];
    $choice = static function (string $k, array $allowed) use ($in, $d): string {
        if (!array_key_exists($k, $in)) return (string)$d[$k];
        return is_string($in[$k]) && in_array($in[$k], $allowed, true) ? $in[$k] : (string)$d[$k];
    };
    $num = static function (string $k, float $lo, float $hi, string $label, bool $int = false) use ($in, $d, &$errors): float|int {
        $v = array_key_exists($k, $in) ? $in[$k] : $d[$k];
        if (is_array($v) || !is_numeric($v) || !is_finite((float)$v)) {
            $errors[] = $label . ' must be a number.';
            $v = $d[$k];
        }
        $v = (float)$v;
        if ($v < $lo || $v > $hi || ($int && abs($v - round($v)) > 1e-8)) {
            $errors[] = $label . ' must be ' . ($int ? 'a whole number ' : '') . 'from ' . cad_th_fmt($lo) . ' to ' . cad_th_fmt($hi) . '.';
            $v = max($lo, min($hi, $v));
            if ($int) $v = round($v);
        }
        return $int ? (int)round($v) : $v;
    };
    $bool = static function (string $k) use ($in, $d): bool {
        if (!array_key_exists($k, $in)) return (bool)$d[$k];
        $v = $in[$k];
        if (is_array($v)) $v = end($v);
        return !in_array((string)$v, ['0','','false','off'], true);
    };
    $p = [
        'tool_type' => $choice('tool_type', ['pliers','wrenches','mixed']),
        'grid_x' => $num('grid_x', 1, 6, 'Grid width', true),
        'grid_y' => $num('grid_y', 1, 6, 'Grid depth', true),
        'lean' => $num('lean', 0, 40, 'Lean angle (keeps walls printable without supports)'),
        'alternate' => $bool('alternate'),
        'clearance' => $num('clearance', 0.2, 5, 'Clearance'),
        'fin' => $num('fin', 1.2, 8, 'Fin thickness'),
        'height' => $num('height', 12, 100, 'Holder height'),
        'drawer' => $num('drawer', 15, 300, 'Drawer height'),
        'trim' => $bool('trim'),
        'sizing' => $choice('sizing', ['uniform','individual']),
        'sort' => $bool('sort'),
        'stepped' => $bool('stepped'),
        'align' => $choice('align', ['center','front','back','head']),
    ];
    $raw = $in['tools'] ?? $d['tools'];
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) { $errors[] = 'The tool list could not be read.'; $raw = $d['tools']; }
        else $raw = $decoded;
    }
    if (!is_array($raw)) { $errors[] = 'The tool list could not be read.'; $raw = $d['tools']; }
    $raw = array_values($raw);
    if (!$raw) { $errors[] = 'Add at least one tool.'; $raw = $d['tools']; }
    if (count($raw) > 40) { $errors[] = 'Use at most 40 tools.'; $raw = array_slice($raw, 0, 40); }
    $tools = [];
    foreach ($raw as $i => $t) {
        if (!is_array($t)) { $errors[] = 'Tool ' . ($i+1) . ' is invalid.'; continue; }
        $name = is_scalar($t['name'] ?? null) ? trim((string)$t['name']) : '';
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        if ($name === '') $name = 'Tool ' . ($i+1);
        $name = mb_substr($name, 0, 60);
        $vals = [];
        foreach (['length' => [20,600,'length'], 'span' => [5,150,'span'], 'thickness' => [1,50,'thickness']] as $k => [$lo,$hi,$lab]) {
            $v = $t[$k] ?? null;
            if (is_array($v) || !is_numeric($v) || !is_finite((float)$v) || (float)$v < $lo || (float)$v > $hi) {
                $errors[] = 'Tool ' . ($i+1) . ': ' . $lab . ' must be from ' . $lo . ' to ' . $hi . ' mm.';
                $v = is_numeric($v) && is_finite((float)$v) ? max($lo, min($hi, (float)$v)) : ($k === 'length' ? 150 : ($k === 'span' ? 30 : 8));
            }
            $vals[$k] = (float)$v;
        }
        $type = $p['tool_type'];
        if ($type === 'mixed') $type = (($t['type'] ?? '') === 'wrenches') ? 'wrenches' : 'pliers';
        $tools[] = cad_th_tool($name, $vals['length'], $vals['span'], $vals['thickness'], $type);
    }
    if (!$tools) $tools = $presets['pliers-2x4']['params']['tools'];

    $ordered = $tools;
    if ($p['sort']) {
        // Stable sort from smallest to largest.
        $idx = array_keys($ordered);
        usort($idx, static function ($a, $b) use ($ordered): int {
            $x = $ordered[$a]; $y = $ordered[$b];
            return [$x['span'], $x['length'], $x['thickness'], $a] <=> [$y['span'], $y['length'], $y['thickness'], $b];
        });
        $ordered = array_map(static fn($i) => $ordered[$i], $idx);
    }

    $W = $p['grid_x'] * 42.0 - 0.5;
    $D = $p['grid_y'] * 42.0 - 0.5;
    $H = (float)$p['height'];
    $c = cos(deg2rad($p['lean'])); $s = sin(deg2rad($p['lean']));
    $full = cad_th_pack($ordered, $p, false);
    $trimmed = cad_th_pack($ordered, $p, true);
    $useTrim = false;
    $pack = $full;
    if ($p['trim'] && !$full['fits'] && $trimmed['fits']) {
        $useTrim = true;
        $pack = $trimmed;
    }
    if ($useTrim) {
        // Shift left to leave as little side overhang as possible on the leaning side.
        $shift = $pack['lo'];
    } elseif ($full['fits']) {
        $shift = ($full['lo'] + $full['hi']) / 2;
    } else {
        $errors[] = count($ordered) . ' tools do not fit across a ' . $p['grid_x'] . '-unit width. Remove tools, reduce the lean angle, or increase the grid width.';
        $shift = is_finite($full['lo']) && is_finite($full['hi']) ? ($full['lo'] + $full['hi']) / 2 : 0.0;
    }

    $slots = [];
    $top = $H;
    $sideLeft = 0.0; $sideRight = 0.0;
    $sideRightStart = null;
    $frontMax = 0.0; $backMax = 0.0;
    foreach ($pack['slots'] as $i => $sl) {
        $sl['x'] += $shift;
        $t = $sl['tool']; $w = $sl['w'];
        $dir = ($p['alternate'] && $i % 2 === 1) ? -1 : 1; // +1 = head/box end toward back (+Y)
        $toolTop = $sl['floor'] + $t['span'] * $c + $t['thickness'] * $s;
        $top = max($top, $toolTop);
        // Tool rests against the lower (right) side of its slot.
        $ar = $w/2; $al = $w/2 - $t['thickness'];
        $toolPoly = [];
        foreach ([[$al,0],[$ar,0],[$ar,$t['span']],[$al,$t['span']]] as [$a,$b]) {
            $toolPoly[] = cad_th_point($sl, $a, (float)$b, $c, $s);
        }
        foreach ($toolPoly as [$x,$z]) {
            $sideRight = max($sideRight, $x - $W/2);
            $sideLeft = max($sideLeft, -$W/2 - $x);
        }
        [$xr,$zr] = cad_th_point($sl, $ar, 0.0, $c, $s);
        if ($s > 1e-9 && $toolPoly[2][0] > $W/2) {
            $b = max(0.0, ($W/2 - $xr) / $s);
            [,$zCross] = cad_th_point($sl, $ar, $b, $c, $s);
            $sideRightStart = $sideRightStart === null ? $zCross : min($sideRightStart, $zCross);
        }
        $len = $t['length'];
        switch ($p['align']) {
            case 'front': $y0 = -$D/2; break;
            case 'back': $y0 = $D/2 - $len; break;
            case 'head': $y0 = $dir > 0 ? $D/2 - $len : -$D/2; break;
            default: $y0 = -$len/2;
        }
        $y1 = $y0 + $len;
        $front = max(0.0, -$D/2 - $y0);
        $back = max(0.0, $y1 - $D/2);
        // Aligning a shorter tool inside: the chosen mode above already keeps it inside.
        $frontMax = max($frontMax, $front); $backMax = max($backMax, $back);

        $n = ($sl['x'] * $c - $sl['oz'] * $s);
        $sl += [
            'dir' => $dir, 'top' => $toolTop, 'tool_poly' => $toolPoly,
            'y0' => $y0, 'y1' => $y1, 'front' => $front, 'back' => $back, 'n' => $n,
        ];
        $finTop = $H;
        if ($p['stepped']) {
            $lowerTop = $sl['floor'] + $t['span'] * $c;
            $expose = max(5.0, min(10.0, $t['span'] * 0.3));
            $minFin = $sl['floor'] + $w * $s + 3.0;
            $finTop = min($H, max($minFin, $lowerTop - $expose));
        }
        $sl['fin_top'] = $finTop;
        $slots[] = $sl;
    }

    // Cutter polygons in the X/Z front section, reused by the solid and the SVG.
    $cuts = [];
    $nSlots = count($slots);
    foreach ($slots as $i => $sl) {
        $w = $sl['w'];
        $bmax = ($H + 10 - $sl['oz']) / $c + 10;
        $poly = [];
        foreach ([[-$w/2,0],[$w/2,0],[$w/2,$bmax],[-$w/2,$bmax]] as [$a,$b]) {
            $poly[] = cad_th_point($sl, $a, (float)$b, $c, $s);
        }
        $cuts[] = ['name' => 'Slot' . ($i+1), 'kind' => 'slot', 'poly' => $poly];
    }

    $minTrim = 8.75; // 4.75 mm feet + 4 mm continuous base
    $leftTrim = null; $rightTrim = null;
    if ($useTrim) {
        $first = $slots[0];
        $a = -$first['w']/2 - $p['fin'];
        // x as a function of z along the bevel line.
        $xAt = static function (float $z) use ($first,$a,$c,$s): float {
            $b = ($z - $first['oz'] + $a * $s) / $c;
            return $first['x'] + $a * $c + $b * $s;
        };
        if ($p['lean'] > 0.01 && $xAt($H) > -$W/2 + 0.05) {
            $zEdge = $first['oz'] - $a*$s + ((-$W/2 - $first['x'] - $a*$c) / $s) * $c;
            $zStart = max($minTrim, $zEdge);
            $poly = [
                [-$W/2-5, $zStart],
                [$xAt($zStart), $zStart],
                [$xAt($H+5), $H+5],
                [-$W/2-5, $H+5],
            ];
            $cuts[] = ['name' => 'TrimLeft', 'kind' => 'trim', 'poly' => $poly];
            $leftTrim = ['height' => $zStart, 'top_width' => min($W, $xAt($H) + $W/2)];
        } elseif ($p['lean'] <= 0.01) {
            // Vertical slots: lower the outer left wall with a flat step, retaining the outer fin.
            [$xl] = cad_th_point($first, $a, 0.0, $c, $s);
            if ($xl > -$W/2 + 0.05) {
                $z = max($minTrim, min($H, $first['floor'] + 6));
                if ($z < $H - 0.01) {
                    $cuts[] = ['name'=>'TrimLeft','kind'=>'trim','poly'=>[[-$W/2-5,$z],[$xl,$z],[$xl,$H+5],[-$W/2-5,$H+5]]];
                    $leftTrim = ['height'=>$z,'top_width'=>$xl+$W/2];
                }
            }
        }

        $last = $slots[$nSlots-1];
        // If the last slot breaks through the right edge, remove the thin upper sliver
        // to the right of it with a bevel parallel to the lean.
        [$xr0,$zr0] = cad_th_point($last, $last['w']/2, 0.0, $c, $s);
        if ($s > 1e-9) {
            $bCross = ($W/2 - $xr0) / $s;
            [,$zCross] = cad_th_point($last, $last['w']/2, $bCross, $c, $s);
            if ($zCross < $H) {
                $a2 = $last['w']/2 + 0.0;
                $xrAt = static function (float $z) use ($last,$a2,$c,$s): float {
                    $b = ($z - $last['oz'] + $a2*$s) / $c;
                    return $last['x'] + $a2*$c + $b*$s;
                };
                $z = max($minTrim, $zCross);
                // Lower the right outer wall starting where the slot exits.
                if ($H - $z > 0.05) {
                    $cuts[] = ['name'=>'TrimRight','kind'=>'trim','poly'=>[
                        [min($W/2, $xrAt($z)), $z],
                        [$W/2+5, $z],
                        [$W/2+5, $H+5],
                        [min($W/2, $xrAt($z)), $H+5],
                    ]];
                    // The vertical cut above would remove support; replace it below.
                    array_pop($cuts);
                }
                // Cut everything on the right that lies above the horizontal line through z.
                // Keep a supporting right wall up to the exit height.
                if ($H-$z > 0.05) {
                    $cuts[] = ['name'=>'TrimRight','kind'=>'trim','poly'=>[
                        [max(-$W/2, $xrAt($z)),$z],
                        [$W/2+5,$z],
                        [$W/2+5,$H+5],
                        [max(-$W/2,$xrAt($H+5)),$H+5],
                    ]];
                    $rightTrim=['height'=>$z,'top_width'=>max(0.0,$W/2-$xrAt($H))];
                }
            }
        }
    }

    if ($p['stepped']) {
        foreach ($slots as $i => $sl) {
            if ($sl['fin_top'] >= $H - 0.01) continue;
            $z = $sl['fin_top'];
            $left = $i === 0 ? null : ($slots[$i-1]['n'] + $slots[$i-1]['w']/2 + $sl['n'] - $sl['w']/2) / 2;
            $right = $i === $nSlots-1 ? null : ($sl['n'] + $sl['w']/2 + $slots[$i+1]['n'] - $slots[$i+1]['w']/2) / 2;
            $xN = static fn(float $n, float $zz): float => ($n + $zz*$s)/$c;
            $z1 = $H + 5;
            $l0 = $left === null ? -$W/2-5 : $xN($left,$z);
            $l1 = $left === null ? -$W/2-5 : $xN($left,$z1);
            $r0 = $right === null ? $W/2+5 : $xN($right,$z);
            $r1 = $right === null ? $W/2+5 : $xN($right,$z1);
            $cuts[] = ['name'=>'Step'.($i+1),'kind'=>'step','poly'=>[[$l0,$z],[$r0,$z],[$r1,$z1],[$l1,$z1]]];
        }
    }

    $gap = $p['drawer'] - $top;
    if ($gap < -0.001) {
        $warnings[] = 'Too tall for the drawer by ' . cad_th_fmt(-$gap) . ' mm. Increase the lean angle or reduce the holder height.';
    } elseif ($gap < 1.5) {
        $warnings[] = 'Only ' . cad_th_fmt($gap) . ' mm below the drawer lid; at least 1.5 mm is recommended.';
    }
    if ($frontMax > 0.001 || $backMax > 0.001) {
        $warnings[] = 'Tools overhang the ends: front ' . cad_th_fmt($frontMax) . ' mm, back ' . cad_th_fmt($backMax) . ' mm. Keep those neighbouring cells low or empty.';
    }
    foreach ($slots as $i => $sl) {
        if ($sl['tool']['span'] * $c + $sl['floor'] <= 6.35 + 3) {
            $warnings[] = 'Slot ' . ($i+1) . ' provides very little support for ' . $sl['tool']['name'] . '.';
        }
        if ($sl['w'] < 2.0) $warnings[] = 'Slot ' . ($i+1) . ' is very narrow.';
    }

    $capTrim = cad_th_capacity($ordered, $p, true);
    $capFull = cad_th_capacity($ordered, $p, false);
    $capTrim = max($capTrim, $capFull);

    return [
        'ok' => $errors === [],
        'errors' => array_values(array_unique($errors)),
        'warnings' => array_values(array_unique($warnings)),
        'spec' => array_merge($p, [
            'preset'=>$preset,'tools'=>$tools,'slots'=>$slots,'cuts'=>$cuts,
            'count'=>count($slots),'W'=>$W,'D'=>$D,'top'=>$top,'drawer_gap'=>$gap,
            'trimmed'=>$useTrim,'left_trim'=>$leftTrim,'right_trim'=>$rightTrim,
            'side_left'=>$sideLeft,'side_right'=>$sideRight,'side_right_start'=>$sideRightStart,
            'front_overhang'=>$frontMax,'back_overhang'=>$backMax,
            'capacity'=>$p['trim'] ? $capTrim : $capFull,
            'capacity_trim'=>$capTrim,'capacity_full'=>$capFull,
        ]),
    ];
}

function cad_th_params(array $s): array {
    $keys = array_keys(cad_th_defaults());
    $out = array_intersect_key($s, array_flip($keys));
    return $out;
}

function cad_th_feet(int $gx, int $gy, string $body): array {
    // Reuse the Gridfinity Bin Generator's foot commands exactly.
    if (function_exists('cad_bin_resolve') && function_exists('cad_bin_script')) {
        $bin = cad_bin_resolve(['grid_x'=>$gx,'grid_y'=>$gy,'layout'=>'none','lip'=>false]);
        if (!$bin['ok']) throw new RuntimeException('Could not generate Gridfinity feet.');
        $cmds = cad_bin_script($bin['spec']);
        $out = []; $take = false;
        foreach ($cmds as $cmd) {
            $pr = (array)$cmd['params'];
            if ($cmd['command'] === 'sketch.create' && ($pr['name'] ?? '') === 'ft_top0') $take = true;
            if ($take) {
                if (isset($pr['targets'])) {
                    $pr['targets'] = [$body];
                    $cmd['params'] = $pr;
                }
                $out[] = $cmd;
                $name = (string)($pr['name'] ?? '');
                if (($gx*$gy > 1 && $name === 'GridFootPattern') ||
                    ($gx*$gy === 1 && $name === 'GridFootBot' && $cmd['command'] === 'solid.loft')) break;
            }
        }
        if (!$out) throw new RuntimeException('Gridfinity foot commands were not found.');
        return $out;
    }
    // Standalone copy saved in a project: same profile as the bin generator.
    $out = [];
    $mm = 'cad_th_mm';
    $add = static function(string $c, array|stdClass $p) use (&$out): void { $out[]=['command'=>$c,'params'=>$p]; };
    $cx = -$gx*42/2+21; $cy=-$gy*42/2+21;
    $rect=static function(string $name,float $z,float $size,float $r) use($add,$mm,$cx,$cy):void {
        $add('sketch.create',['plane'=>'XY','name'=>$name,'offset'=>$mm($z)]);
        $add('sketch.rectangle.rounded',['p0'=>[$mm($cx-$size/2),$mm($cy-$size/2)],'p1'=>[$mm($cx+$size/2),$mm($cy+$size/2)],'radius'=>$mm($r)]);
        $add('sketch.finish',new stdClass());
    };
    $rect('ft_top0',2.6,37.2,1.6); $rect('ft_top1',4.75,41.5,3.75);
    $add('solid.loft',['sections'=>[['sketch'=>'ft_top0'],['sketch'=>'ft_top1']],'operation'=>'join','targets'=>[$body],'name'=>'GridFootTop']);
    $rect('ft_mid',0.8,37.2,1.6);
    $add('solid.extrude',['distance'=>'1.8 mm','operation'=>'join','targets'=>[$body],'name'=>'GridFootMid']);
    $rect('ft_bot0',0,35.6,0.8); $rect('ft_bot1',0.8,37.2,1.6);
    $add('solid.loft',['sections'=>[['sketch'=>'ft_bot0'],['sketch'=>'ft_bot1']],'operation'=>'join','targets'=>[$body],'name'=>'GridFootBot']);
    if($gx*$gy>1) $add('solid.pattern.rectangular',['features'=>['GridFootTop','GridFootMid','GridFootBot'],'dir1'=>[1,0,0],'count1'=>$gx,'spacing1'=>'42 mm','dir2'=>[0,1,0],'count2'=>$gy,'spacing2'=>'42 mm','name'=>'GridFootPattern']);
    return $out;
}

function cad_th_script(array $s): array {
    $cmds = [];
    $add = static function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command'=>$c,'params'=>($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_th_mm';
    $W=$s['W']; $D=$s['D']; $H=(float)$s['height'];
    foreach ([
        ['grid_x',(string)$s['grid_x'],''],
        ['grid_y',(string)$s['grid_y'],''],
        ['lean_angle',cad_th_fmt((float)$s['lean'],2).' deg','deg'],
        ['slot_count',(string)$s['count'],''],
        ['slot_clearance',$mm($s['clearance']),'mm'],
        ['fin_thickness',$mm($s['fin']),'mm'],
        ['holder_top',$mm($H),'mm'],
        ['drawer_height',$mm($s['drawer']),'mm'],
        ['foot_height','4.75 mm','mm'],
    ] as [$k,$v,$u]) {
        $add('parameters.add',['name'=>$k,'expression'=>$v,'unit'=>$u]);
    }
    foreach($s['slots'] as $i=>$sl) {
        $add('parameters.add',['name'=>'slot_'.($i+1).'_width','expression'=>$mm($sl['w']),'unit'=>'mm']);
    }
    $body='ToolHolder';
    $add('sketch.create',['plane'=>'XY','name'=>'BodyOutline','offset'=>'4.75 mm']);
    $add('sketch.rectangle.rounded',['p0'=>[$mm(-$W/2),$mm(-$D/2)],'p1'=>[$mm($W/2),$mm($D/2)],'radius'=>'3.75 mm']);
    $add('sketch.finish',new stdClass());
    $add('solid.extrude',['distance'=>$mm($H-4.75),'body_name'=>$body,'name'=>'Body']);
    foreach(cad_th_feet((int)$s['grid_x'],(int)$s['grid_y'],$body) as $cmd) $cmds[]=$cmd;

    $cut=static function(string $name,array $polys) use($add,$mm,$D,$body):void {
        $add('sketch.create',['plane'=>['origin'=>['0 mm',$mm(-$D/2-2),'0 mm'],'x_dir'=>[1,0,0],'y_dir'=>[0,0,1]],'name'=>$name]);
        foreach($polys as $poly) {
            $add('sketch.line',['points'=>array_map(static fn($p)=>[round($p[0],4),round($p[1],4)],$poly),'closed'=>true]);
        }
        $add('sketch.finish',new stdClass());
        $add('solid.extrude',['distance'=>$mm($D+4),'direction'=>'negative','operation'=>'cut','targets'=>[$body],'name'=>$name.'Cut']);
    };
    foreach($s['cuts'] as $ct) {
        if($ct['kind']==='slot') $cut($ct['name'],[$ct['poly']]);
    }
    // Merge edge trims and stepped fins: apply separately is simpler and reliable.
    foreach($s['cuts'] as $ct) {
        if($ct['kind']!=='slot') $cut($ct['name'],[$ct['poly']]);
    }
    return $cmds;
}

function cad_th_json(array $s): string {
    return json_encode(cad_th_script($s),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
}

function cad_th_names(array $s): array {
    $grid=$s['grid_x'].'x'.$s['grid_y'];
    $names=array_map(static fn($t)=>$t['name'],$s['tools']);
    $sys='';
    if($s['tool_type']==='wrenches') {
        $metric=true;$sae=true;
        foreach($names as $n) {
            if(!preg_match('/^\d+(?:\.\d+)?\s*mm$/',$n))$metric=false;
            if(!preg_match('~^\d+(?:/\d+)?"$~',$n))$sae=false;
        }
        $sorted=$names;
        usort($sorted,static function($a,$b)use($sae):int {
            $v=static function($x)use($sae):float {
                if($sae){$x=rtrim($x,'"');$f=explode('/',$x);return count($f)===2?(float)$f[0]/(float)$f[1]:(float)$f[0];}
                return (float)$x;
            };
            return $v($a)<=>$v($b);
        });
        if($metric)$sys=(float)$sorted[0] . '-' . (float)$sorted[count($sorted)-1] . 'mm';
        elseif($sae)$sys=rtrim($sorted[0],'"').'-'.rtrim($sorted[count($sorted)-1],'"').'in';
        $title=($metric?'Metric ':($sae?'SAE ':'')).'Wrench Holder '.$grid.' '.($sys!==''?$sys:$s['count'].' Slots');
    } else {
        $title=($s['tool_type']==='mixed'?'Mixed Tool Holder ':'Pliers Holder ').$grid.' '.$s['count'].' Slots';
    }
    if(function_exists('cad_autoname_slugify')) $slug=cad_autoname_slugify($title);
    else $slug=trim((string)preg_replace('/[^a-z0-9]+/','-',strtolower($title)),'-');
    $msg='Generate '.strtolower($s['tool_type']==='wrenches'?'wrench holder':($s['tool_type']==='mixed'?'mixed tool holder':'pliers holder'))
        .': '.$grid.' grid, '.$s['count'].' slots, '.cad_th_fmt((float)$s['lean']).'° lean, '
        .cad_th_fmt((float)$s['height']).' mm tall, '.($s['trim']?'edge trim enabled':'full edge walls').', '
        .($s['alternate']?'alternating direction':'same direction').'; '.implode(', ',$names);
    return ['slug'=>substr(trim($slug,'-'),0,63),'title'=>$title,'message'=>mb_substr($msg,0,200)];
}

function cad_th_side_text(array $s): string {
    $parts=[];
    if($s['side_left']>0.05)$parts[]='left '.cad_th_fmt($s['side_left']).' mm';
    if($s['side_right']>0.05)$parts[]='right '.cad_th_fmt($s['side_right']).' mm';
    if(!$parts)return 'None; tools stay within the side edges.';
    $t=implode(', ',$parts).' past the holder edge';
    if($s['side_right']>0.05 && $s['side_right_start']!==null)$t.='. The tools cross the right edge between '.cad_th_fmt((float)$s['side_right_start']).' and '.cad_th_fmt((float)$s['top']).' mm above the drawer floor';
    return $t;
}
function cad_th_svg(array $s): string {
    $W=$s['W'];$D=$s['D'];$H=(float)$s['height'];
    $esc='cad_h';
    $colors=['#60a5fa','#fb923c','#34d399','#c084fc','#facc15','#f472b6'];
    $minX=-$W/2-8;$maxX=$W/2+8;$minY=-$D/2-5;$maxY=$D/2+5;
    foreach($s['slots'] as $sl){
        foreach($sl['tool_poly'] as $p){$minX=min($minX,$p[0]-5);$maxX=max($maxX,$p[0]+5);}
        $minY=min($minY,$sl['y0']-5);$maxY=max($maxY,$sl['y1']+5);
    }
    $maxZ=max($H,$s['top'],(float)$s['drawer'])+8;
    $k=min(540/($maxX-$minX),250/$maxZ);
    $SW=600;
    $ox=($SW-($maxX-$minX)*$k)/2;
    $X=static fn(float $x):float=>round($ox+($x-$minX)*$k,2);
    $Z=static fn(float $z):float=>round(24+($maxZ-$z)*$k,2);
    $poly=static function(array $pts)use($X,$Z):string{
        return implode(' ',array_map(static fn($p)=>$X($p[0]).','.$Z($p[1]),$pts));
    };
    $sectionBottom=$Z(0)+28;
    $id='th'.substr(md5(json_encode([$W,$H,$s['cuts']])),0,8);
    $o='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 '.round($sectionBottom+410).'" width="100%" style="background:#fff;border-radius:6px" role="img" aria-label="Tool holder front section and top view">';
    $o.='<defs><mask id="'.$id.'" maskUnits="userSpaceOnUse" x="0" y="0" width="600" height="'.round($sectionBottom).'"><rect x="0" y="0" width="600" height="'.round($sectionBottom).'" fill="white"/>';
    foreach($s['cuts'] as $ct)$o.='<polygon points="'.$poly($ct['poly']).'" fill="black"/>';
    $o.='</mask></defs>';
    $o.='<text x="300" y="16" text-anchor="middle" font-size="13" font-weight="600" fill="#222">Front section, looking along the slots</text>';
    $o.='<line x1="10" x2="590" y1="'.$Z((float)$s['drawer']).'" y2="'.$Z((float)$s['drawer']).'" stroke="#dc2626" stroke-dasharray="5 4"/>';
    $o.='<text x="588" y="'.($Z((float)$s['drawer'])-4).'" text-anchor="end" font-size="11" fill="#dc2626">Drawer '.cad_th_fmt((float)$s['drawer']).' mm</text>';
    for($i=0;$i<$s['grid_x'];$i++){
        $cx=-$s['grid_x']*21+21+42*$i;
        $o.='<polygon points="'.$poly([[$cx-17.8,0],[$cx+17.8,0],[$cx+20.75,4.75],[$cx-20.75,4.75]]).'" fill="#94a3b8"/>';
    }
    $o.='<rect x="'.$X(-$W/2).'" y="'.$Z($H).'" width="'.round($W*$k,2).'" height="'.round(($H-4.75)*$k,2).'" fill="#94a3b8" mask="url(#'.$id.')"/>';
    foreach([-1,1] as $side){
        $x=$side*$W/2;
        $o.='<line x1="'.$X($x).'" x2="'.$X($x).'" y1="'.$Z(0).'" y2="'.$Z($maxZ-4).'" stroke="#64748b" stroke-width=".8" stroke-dasharray="2 3"/>';
    }
    foreach($s['slots'] as $i=>$sl){
        $col=$colors[$i%count($colors)];
        $o.='<polygon points="'.$poly($sl['tool_poly']).'" fill="'.$col.'" fill-opacity=".38" stroke="'.$col.'" stroke-width="1.5"><title>'.$esc(($i+1).'. '.$sl['tool']['name']).'</title></polygon>';
        $tp=$sl['tool_poly'];
        $cx=($tp[2][0]+$tp[3][0])/2;$cz=($tp[2][1]+$tp[3][1])/2;
        $o.='<text x="'.$X($cx).'" y="'.($Z($cz)-3).'" text-anchor="middle" font-size="10" fill="#111">'.($i+1).'</text>';
    }
    $o.='<text x="300" y="'.round($Z(0)+18,2).'" text-anchor="middle" font-size="11" fill="#444">'.cad_th_fmt($W).' mm wide · holder '.cad_th_fmt($H).' mm tall</text>';

    $yStart=$sectionBottom+18;
    $kt=min(330/($maxX-$minX),330/($maxY-$minY));
    $tx=static fn(float $x):float=>round(175+($x-($minX+$maxX)/2)*$kt,2);
    $ty=static fn(float $y):float=>round($yStart+24+($maxY-$y)*$kt,2);
    $o.='<text x="175" y="'.round($yStart+3,2).'" text-anchor="middle" font-size="13" font-weight="600" fill="#222">Top view, front at bottom</text>';
    $o.='<rect x="'.$tx(-$W/2).'" y="'.$ty($D/2).'" width="'.round($W*$kt,2).'" height="'.round($D*$kt,2).'" rx="'.round(3.75*$kt,2).'" fill="#cbd5e1" stroke="#334155"/>';
    foreach($s['slots'] as $i=>$sl){
        $col=$colors[$i%count($colors)];
        $xs=array_column($sl['tool_poly'],0);
        $x0=min($xs);$x1=max($xs);
        // Draw each tool at its actual thickness around the centre of its projection,
        // so neighbouring tools remain distinguishable in the top view.
        $mid=($x0+$x1)/2;
        $half=min(($x1-$x0)/2,max(2.0,$sl['w']/2));
        $x0=$mid-$half;$x1=$mid+$half;
        $o.='<rect x="'.$tx($x0).'" y="'.$ty($sl['y1']).'" width="'.max(.5,round(($x1-$x0)*$kt,2)).'" height="'.round(($sl['y1']-$sl['y0'])*$kt,2).'" fill="'.$col.'" fill-opacity=".48" stroke="'.$col.'"><title>'.$esc(($i+1).'. '.$sl['tool']['name']).'</title></rect>';
        $headLen=min(28,$sl['tool']['length']*.18);
        $hy=$sl['dir']>0?$sl['y1']-$headLen:$sl['y0'];
        $o.='<rect x="'.$tx($x0).'" y="'.$ty($hy+$headLen).'" width="'.max(.5,round(($x1-$x0)*$kt,2)).'" height="'.round($headLen*$kt,2).'" fill="'.$col.'" stroke="#334155" stroke-width=".5"/>';
        $o.='<text x="'.$tx($mid).'" y="'.round($ty(($sl['y0']+$sl['y1'])/2)+3,2).'" text-anchor="middle" font-size="10" fill="#111">'.($i+1).'</text>';
    }
    $legendStep=min(25,330/max(1,count($s['slots'])));
    foreach($s['slots'] as $i=>$sl){
        $yy=$yStart+27+$i*$legendStep;
        $o.='<rect x="360" y="'.round($yy-9,2).'" width="10" height="10" fill="'.$colors[$i%count($colors)].'"/>';
        $label=($i+1).'. '.$sl['tool']['name'].' — '.cad_th_fmt($sl['w']).' mm slot';
        if(mb_strlen($label)>39)$label=mb_substr($label,0,38).'…';
        $o.='<text x="375" y="'.round($yy,2).'" font-size="'.($legendStep<14?9:11).'" fill="#222">'.$esc($label).'</text>';
    }
    $o.='<text x="360" y="'.round($yStart+375,2).'" font-size="11" fill="#444">Dark ends: '.($s['tool_type']==='wrenches'?'box ends':($s['tool_type']==='pliers'?'plier heads':'heads / box ends')).'</text>';
    $o.='</svg>';
    return $o;
}

function cad_th_rows(array $s): array {
    $rows=[
        ['Grid',$s['grid_x'].' × '.$s['grid_y']],
        ['Outer size',cad_th_fmt($s['W']).' × '.cad_th_fmt($s['D']).' × '.cad_th_fmt((float)$s['height']).' mm'],
        ['Capacity',$s['count'].' tool'.($s['count']===1?'':'s').' listed; fits up to '.$s['capacity'].' ('.($s['trim']?'with edge trim':'full walls').'). Full walls: '.$s['capacity_full'].'; trimmed edge: '.$s['capacity_trim'].'.'],
        ['Lean',cad_th_fmt((float)$s['lean']).'° from vertical, '.($s['alternate']?'alternating direction':'all the same direction')],
        ['Fins',cad_th_fmt((float)$s['fin'],2).' mm between slots; clearance '.cad_th_fmt((float)$s['clearance'],2).' mm'],
        ['Edge trim',$s['trimmed']
            ? (($s['left_trim']?'Left wall bevelled down to '.cad_th_fmt((float)$s['left_trim']['height']).' mm at the outer edge. ':'')
              .($s['right_trim']?'Right wall lowered to '.cad_th_fmt((float)$s['right_trim']['height']).' mm. ':'' )
              .(!$s['left_trim']&&!$s['right_trim']?'Shifted layout; no additional bevel needed.':''))
            : ($s['trim']?'Enabled; not needed for this tool list.':'Off; full walls.')],
        ['Loaded height',cad_th_fmt((float)$s['top']).' mm'.($s['drawer_gap']>=0?' — '.cad_th_fmt((float)$s['drawer_gap']).' mm below the drawer lid':' — '.cad_th_fmt(-(float)$s['drawer_gap']).' mm above the drawer lid')],
        ['End overhang','Front '.cad_th_fmt((float)$s['front_overhang']).' mm; back '.cad_th_fmt((float)$s['back_overhang']).' mm'],
        ['Side overhang',cad_th_side_text($s)],
    ];
    foreach($s['slots'] as $i=>$sl){
        $t=$sl['tool'];
        $v=cad_th_fmt($sl['w'],2).' mm slot · top '.cad_th_fmt((float)$sl['top']).' mm · '
          .($sl['dir']>0?'back':'front').' '.($t['type']==='wrenches'?'box end':'head');
        if($sl['front']>0.01||$sl['back']>0.01)$v.=' · overhang F '.cad_th_fmt((float)$sl['front']).' / B '.cad_th_fmt((float)$sl['back']).' mm';
        $rows[]=[($i+1).'. '.$t['name'],$v];
    }
    return $rows;
}

function cad_th_rows_html(array $s): string {
    $h='';
    foreach(cad_th_rows($s) as $r)$h.='<tr><th>'.cad_h($r[0]).'</th><td>'.cad_h($r[1]).'</td></tr>';
    return $h;
}

function cad_th_payload(array $r): array {
    $s=$r['spec'];
    return [
        'ok'=>$r['ok'],'errors'=>$r['errors'],'warnings'=>$r['warnings'],
        'svg'=>cad_th_svg($s),'rows'=>cad_th_rows_html($s),
        'capacity'=>$s['capacity'],'count'=>$s['count'],
    ];
}

function cad_th_assumptions(array $s): string {
    $t="Dimensions in the presets are typical reference values, not measurements of your tools. Edit any tool to match your own.\n\n";
    $t.="| Tool | Length (mm) | Span on edge (mm) | Thickness (mm) |\n| --- | --- | --- | --- |\n";
    foreach($s['slots'] as $sl){
        $q=$sl['tool'];
        $t.='| '.str_replace('|','/',$q['name']).' | '.cad_th_fmt($q['length']).' | '.cad_th_fmt($q['span']).' | '.cad_th_fmt($q['thickness']).' |\n';
    }
    $t.="\nPliers presets use the published dimensions previously recorded for the Channellock 317 8 in needle-nose and Channellock 430 10 in tongue-and-groove pliers. "
      ."Wrench presets use typical dimensions rounded from the GEARWRENCH combination wrench catalogue (largest head width, thickest end and overall length); ratcheting wrenches give a slightly conservative thickness. Other brands vary, especially long-pattern wrenches.\n";
    return $t;
}

function cad_th_description(array $s): string {
    $kind=$s['tool_type']==='wrenches'?'wrench':($s['tool_type']==='mixed'?'mixed tool':'pliers');
    return 'Parametric '.$s['grid_x'].' × '.$s['grid_y'].' Gridfinity '.$kind.' holder generated by the CAD Repo Tool Holder Generator. '
      .$s['count'].' slots hold the tools on edge, leaning '.cad_th_fmt((float)$s['lean']).'° from vertical'
      .($s['alternate']?', alternating direction':'').'. '
      .($s['trimmed']?'The outer edge is trimmed to fit additional slots. ':'')
      .'Loaded height '.cad_th_fmt((float)$s['top']).' mm; drawer limit '.cad_th_fmt((float)$s['drawer']).' mm. '
      .'End overhang: front '.cad_th_fmt((float)$s['front_overhang']).' mm, back '.cad_th_fmt((float)$s['back_overhang']).' mm. '
      .'Side overhang: '.cad_th_side_text($s);
}

function cad_th_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['tool']=null;
    if(!preg_match('/^\.tool-gen-[a-f0-9]{10}$/',$id))return;
    cad_rmdir_tree(CAD_DESIGNS.'/'.$id);
    cad_rmdir_tree(CAD_EXPORTS.'/'.$id);
}

function cad_th_save_names(array $s,array $post): array {
    $auto=cad_th_names($s);
    if(function_exists('cad_autoname_for_save'))return cad_autoname_for_save($auto,$post);
    $typed=is_string($post['project_slug']??null)?trim($post['project_slug']):'';
    $slug=$typed!==''?strtolower($typed):$auto['slug'];
    if($typed===''){
        $base=$slug;
        for($i=2;file_exists(CAD_DESIGNS.'/'.$slug);$i++)$slug=rtrim(substr($base,0,58),'-').'-'.$i;
    }
    $msg=is_string($post['commit_message']??null)?trim($post['commit_message']):'';
    return ['ok'=>cad_slug_ok($slug),'error'=>'Project name must be lowercase letters, numbers, dash or underscore.',
        'slug'=>$slug,'title'=>$typed!==''&&$typed!==$auto['slug']?$typed:$auto['title'],
        'message'=>mb_substr($msg!==''?$msg:$auto['message'],0,200),'auto'=>$typed===''];
}

function cad_th_handle_post(array $user): string {
    if(cad_job_current()===null&&!cad_csrf_ok())return 'The form expired. Reload the page and try again.';
    $r=cad_th_resolve($_POST);
    if(!$r['ok'])return implode(' ',$r['errors']);
    $s=$r['spec'];
    $action=(string)($_POST['action']??'');
    if(!in_array($action,['3mf','stl','save','render'],true))return 'Unknown action.';
    $presets=cad_3mf_presets();
    $presetId=is_string($_POST['print_preset']??null)?$_POST['print_preset']:cad_print_generator_default_preset($_POST);
    if(!isset($presets[$presetId]))$presetId=cad_print_generator_default_preset($_POST);
    $presetId=cad_print_generator_preset($_POST,$presetId);
    $base=cad_th_names($s)['slug'];
    $id='.tool-gen-'.bin2hex(random_bytes(5));
    $tmp=CAD_DESIGNS.'/'.$id;
    if(!mkdir($tmp,0775,true)&&!is_dir($tmp))return 'Could not create a temporary folder.';
    $GLOBALS['cad_staged_ids']['tool']=$id;
    register_shutdown_function(static function()use($id):void{cad_th_unstage($id);});
    try{
        cad_job_stage_safe('Generating design',5);
        $json=$tmp.'/'.$base.'.json';
        if(file_put_contents($json,cad_th_json($s))===false)return 'Could not write the generated design.';
        $brim=cad_3mf_gridfinity_brim_enabled($_POST);
        cad_job_stage_safe('Building with solidcraft-cli',10,$action==='save'?['build','pack','save']:($action==='3mf'?['build','pack']:['build']));
        if($action==='render'||$action==='stl'){
            $stl=$tmp.'/'.$base.'.stl';
            $b=cad_bin_build($json,$stl);
            if(!$b['ok'])return str_replace('the bin','the tool holder',$b['error']);
            if($action==='stl'){cad_job_deliver($stl,$base.'.stl','model/stl');return '';}
            cad_job_stage_safe('Rendering preview',75,['build']);
            $png=$tmp.'/'.$base.'.png';
            $shot=cad_thumb_render($stl,$png);
            if(!$shot['ok'])return $shot['error'];
            $jobId=cad_job_current();
            if($jobId===null){
                header('Content-Type: image/png');header('Cache-Control: no-store');
                readfile($png);cad_th_unstage($id);exit;
            }
            if(!@copy($png,cad_job_dir($jobId).'/preview.png'))return 'Could not store the preview image.';
            cad_job_update($jobId,['state'=>'done','stage'=>'Preview ready','percent'=>100,'preview'=>true,'finished'=>microtime(true)]);
            return '';
        }
        $dest=$tmp.'/'.$base.'.3mf';
        $built=cad_build_multiplate_3mf($id,[['rel'=>$id.'/'.$base.'.json','name'=>cad_th_names($s)['title'],'gridfinity_base'=>true]],$dest,['preset'=>$presetId,'brim'=>$brim,'fuzzy_skin'=>cad_fuzzy_skin_enabled($_POST)]);
        if(!$built['ok']||!is_file($dest))return 'Could not build the .3mf: '.(string)($built['error']??'unknown error');
        if($action==='3mf'){cad_job_deliver($dest,cad_print_material_filename($base,$presetId),'model/3mf');return '';}

        $names=cad_th_save_names($s,$_POST);
        if(!$names['ok'])return $names['error'];
        $slug=$names['slug'];$dir=CAD_DESIGNS.'/'.$slug;
        if(file_exists($dir)){
            if(!cad_can_view_project($slug,$user))return 'That project name is not available. Choose another project name.';
            return 'A project named '.$slug.' already exists. Choose another project name.';
        }
        $visibility=cad_requested_visibility($_POST);
        if($visibility===null)return 'Visibility must be public or private.';
        if(!mkdir($dir,0775))return 'Could not create the project folder.';
        if(!cad_initialize_project_access($slug,$user,$visibility)||!mkdir($dir.'/print-files',0775,true)){
            cad_rmdir_tree($dir);return 'Could not create the project folder.';
        }
        $sc=$tmp.'/'.$base.'.sc';
        $b=cad_bin_build($json,$sc,true);
        $ok=copy($json,$dir.'/'.$base.'.json')
          &&copy($dest,$dir.'/print-files/'.$base.'.3mf')
          &&(!$b['ok']||copy($sc,$dir.'/'.$base.'.sc'))
          &&copy(__FILE__,$dir.'/generate_tool_holder.php')
          &&file_put_contents($dir.'/generator-params.json',json_encode(cad_fuzzy_skin_params(cad_th_params($s),$_POST),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n")!==false;
        if(!$ok){cad_rmdir_tree($dir);return 'Could not write the project files.';}
        $readme='# '.$names['title']."\n\n".cad_th_description($s)."\n\n## Slots\n\n";
        foreach(cad_th_rows($s) as $row)$readme.='- **'.$row[0].':** '.$row[1]."\n";
        $readme.="\n## Assumed tool dimensions\n\n".cad_th_assumptions($s)
          ."\n## Printing and regenerating\n\nPrint preset: ".$presetId.". ".($brim?'Brim enabled.':'No brim on the Gridfinity base.')." Prints upright without supports.\n\n"
          ."generator-params.json contains all dimensions and options. Regenerate with:\n\n"
          ."    php generate_tool_holder.php generator-params.json ".$base.".json\n\n"
          ."    solidcraft-cli run ".$base.".json --out ".$base.".stl --save ".$base.".sc\n";
        file_put_contents($dir.'/README.md',$readme);
        $meta=cad_project_meta($slug);
        $meta['title']=$names['title'];
        $meta['status']='Draft';
        $meta['printer']='Bambu Lab X2D';
        $meta['material']='ASA';
        $meta['description']=cad_th_description($s);
        $meta['tags']=array_values(array_unique(array_filter(array_map('cad_tag_slug',['gridfinity',$s['tool_type'],'tool-holder','asa','bambu-x2d']))));
        $meta['notes']="Generated by the CAD Repo Tool Holder Generator.\nGenerator: generate_tool_holder.php with generator-params.json.\nPrint preset: ".(string)($presets[$presetId]['label']??$presetId).'.';
        $meta['file_settings']=cad_3mf_gridfinity_file_settings($dir,$base,$brim);
        $meta['generator']=['name'=>'tool-holder','script'=>'generate_tool_holder.php','print_preset'=>$presetId,'nozzle'=>cad_nozzle_generator_request($_POST['nozzle']??null),'parameters'=>cad_fuzzy_skin_params(cad_th_params($s),$_POST)];
        $meta['visibility']=$visibility;
        $meta['owner']=cad_owner_identity($user);
        cad_project_meta_write($slug,$meta);
        cad_print_material_save($slug, $dir, $base, $presetId);
        cad_project_stamp_creator($slug,$user);
        cad_stamp_solidcraft_version($slug);
        if(function_exists('cad_thumb_auto')){cad_job_stage_safe('Rendering thumbnail',92);cad_thumb_auto($slug);}
        $c=cad_git_commit_paths([$slug],mb_substr($names['message'],0,200),$user);
        if(function_exists('cad_revision_auto_initial'))cad_revision_auto_initial($slug,$user);
        cad_th_unstage($id);
        [$msg,$kind]=cad_commit_note($c,'Saved '.$slug.' to CAD Repo and committed it.');
        cad_flash($msg,$kind);
        cad_job_finish_redirect('/project/'.rawurlencode($slug),'Saved '.$slug.' to CAD Repo.');
    } finally {
        cad_th_unstage($id);
    }
    return '';
}

function cad_th_page(array $user): void {
    require_once __DIR__.'/autoname.php';
    $method=(string)($_SERVER['REQUEST_METHOD']??'GET');
    $action=$method==='POST'?(string)($_POST['action']??''):'';
    if($action==='preview'||$action==='autoname'){
        header('Content-Type: application/json');
        if(!cad_csrf_ok()){
            cad_session_release();
            http_response_code(400);
            echo json_encode(['ok'=>false,'errors'=>['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $r=cad_th_resolve($_POST);
        if($action==='autoname'){
            $auto=cad_th_names($r['spec']);
            echo json_encode(['autoname'=>function_exists('cad_autoname_payload')?cad_autoname_payload($auto):$auto],JSON_UNESCAPED_SLASHES);
        }else{
            echo json_encode(cad_th_payload($r),JSON_UNESCAPED_SLASHES);
        }
        exit;
    }
    cad_gen_sweep();
    $in=$_GET;$error='';
    if($method==='POST'){
        $in=$_POST;
        $error=cad_job_handle_generator_post('tool-holder',$user)??'';
    }
    $r=cad_th_resolve($in);$s=$r['spec'];
    if(!$r['ok']&&$error==='')$error=implode(' ',$r['errors']);
    $presets=cad_th_presets();
    $printPresets=cad_3mf_presets();
    $printId=is_string($in['print_preset']??null)&&isset($printPresets[$in['print_preset']])?$in['print_preset']:cad_print_generator_default_preset($in);
    $printId = cad_print_generator_preset($in, $printId);
    $h='<div class="bracket-page tool-holder-page"><h1>Tool Holder Generator</h1>' . cad_gensave_banner($user) . ''
      .'<p class="muted">Parametric Gridfinity holders for pliers and combination wrenches. Tools stand on edge and lean together, like books on a shelf. Load a preset, then edit the tools to match yours.</p>';
    if($error!=='')$h.='<p class="flash err">'.cad_h($error).'</p>';
    $h.='<style>
.tool-holder-tools{width:100%;border-collapse:collapse;margin-bottom:10px;table-layout:fixed}
main.wrap:has(.tool-holder-page){max-width:1400px}
@media(min-width:900px){.tool-holder-page .bracket-layout{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}}
.tool-holder-tools th:first-child{width:25px}
.tool-holder-tools th:last-child{width:38px}
.tool-holder-tools th{font-size:12px;text-align:left;padding:4px;font-weight:600}
.tool-holder-tools td{padding:3px}
.tool-holder-tools input,.tool-holder-tools select{width:100%;min-width:0;box-sizing:border-box}
.tool-holder-tools .th-name{width:36%}
.tool-holder-tools .th-remove{cursor:pointer;padding:4px 8px;background:#fff;color:#b91c1c;border:1px solid #d1d5db;border-radius:4px;width:32px}
.tool-holder-page .th-wide{grid-column:1/-1}
.tool-holder-capacity{font-weight:600;margin:8px 0}
@media(max-width:600px){.tool-holder-tools th{font-size:11px}.tool-holder-tools td{padding:2px}}
</style>';
    $h.='<form method="post" action="'.cad_h(cad_url('/tool-holder')).'" id="tool-holder-form">';
    $h.='<input type="hidden" name="csrf" value="'.cad_h(cad_csrf()).'">';
    $h.='<div class="bracket-layout"><div class="bracket-form-col">';
    $select=static function(string $key,string $label,array $opts,string $value,string $extra=''):string{
        $o='<label>'.cad_h($label).'<select name="'.cad_h($key).'" id="th-'.cad_h($key).'" '.$extra.'>';
        foreach($opts as $k=>$v)$o.='<option value="'.cad_h((string)$k).'"'.((string)$k===$value?' selected':'').'>'.cad_h($v).'</option>';
        return $o.'</select></label>';
    };
    $number=static function(string $key,string $label,float $min,float $max,string $step,string $hint='')use($s):string{
        return '<label>'.cad_h($label).'<input type="number" name="'.$key.'" min="'.$min.'" max="'.$max.'" step="'.$step.'" value="'.cad_h(cad_th_fmt((float)$s[$key],2)).'">'
          .($hint!==''?'<span class="small muted">'.cad_h($hint).'</span>':'').'</label>';
    };
    $check=static function(string $key,string $label)use($s):string{
        return '<label class="check"><input type="hidden" name="'.$key.'" value="0"><input type="checkbox" name="'.$key.'" value="1"'.($s[$key]?' checked':'').'> '.cad_h($label).'</label>';
    };

    $h.='<section class="panel"><h2>1. Preset and size</h2><div class="bracket-fields">';
    $po=[];foreach($presets as $k=>$p)$po[$k]=$p['label'];
    $h.='<div class="th-wide" style="grid-column:1/-1">'.$select('preset','Preset',$po,(string)$s['preset']).'<button type="button" class="btn secondary" id="th-load-preset" style="margin-top:6px">Reload preset</button></div>';
    $h.=$select('tool_type','Tool type',['pliers'=>'Pliers','wrenches'=>'Wrenches','mixed'=>'Mixed pliers and wrenches'],$s['tool_type']);
    $h.=$number('grid_x','Grid width (units)',1,6,'1','Across the slots. 42 mm per unit.');
    $h.=$number('grid_y','Grid depth (units)',1,6,'1','Along the length of the tools.');
    $h.='</div></section>';

    $h.='<section class="panel"><h2>2. Tools</h2><p class="small muted">All dimensions in mm. Length is the overall length. Span is the closed handle or head width, which becomes the height when the tool stands on edge. Thickness is the thickest point and sets the slot width.</p>';
    $h.='<table class="tool-holder-tools"><thead><tr id="th-tool-head"></tr></thead><tbody id="th-tools">';
    foreach($s['tools'] as $i=>$t){
        $h.='<tr><td>'.($i+1).'</td><td><input name="tools['.$i.'][name]" value="'.cad_h($t['name']).'"></td>';
        foreach(['length','span','thickness'] as $k)$h.='<td><input type="number" step="any" name="tools['.$i.']['.$k.']" value="'.cad_h(cad_th_fmt((float)$t[$k],2)).'"></td>';
        $h.='<td><input type="hidden" name="tools['.$i.'][type]" value="'.cad_h($t['type']).'"></td></tr>';
    }
    $h.='</tbody></table><div class="actions"><button type="button" class="btn secondary" id="th-add">Add tool</button><button type="button" class="btn secondary" id="th-fill">Fill remaining capacity</button></div>';
    $h.='<p class="th-capacity" id="th-capacity">'.$s['count'].' tools listed; capacity '.$s['capacity'].'.</p></section>';

    $h.='<section class="panel"><h2>3. Slots and drawer</h2><div class="bracket-fields">';
    $h.=$number('lean','Lean angle (degrees from vertical)',0,40,'1','36° for pliers; 10° for wrenches, which are shorter on edge.');
    $h.=$number('clearance','Clearance (mm)',.2,5,'.1','Added to the tool thickness. Total clearance.');
    $h.=$number('fin','Fin thickness (mm)',1.2,8,'.1','Measured perpendicular to the slots.');
    $h.=$number('height','Holder height (mm)',12,100,'.5','Includes the 4.75 mm Gridfinity feet.');
    $h.=$number('drawer','Drawer height limit (mm)',15,300,'.1','58.4 mm for the Milwaukee PACKOUT 4-drawer.');
    $h.=$select('sizing','Slot widths',['individual'=>'Individual: each tool thickness + clearance','uniform'=>'Same width: thickest tool + clearance'],$s['sizing']);
    $h.=$select('align','Position along the length',['center'=>'Centered','front'=>'Against the front','back'=>'Against the back','head'=>'Stagger toward alternating head ends'],$s['align']);
    $h.='<div style="grid-column:1/-1">'.$check('trim','Trim edge wall to fit an extra slot').'<p class="small muted">If needed, shifts the slots left and bevels the top of the edge wall. At least 8.75 mm remains at the base, leaving the feet untouched.</p></div>';
    $h.=$check('alternate','Alternate direction (head to tail)');
    $h.=$check('sort','Sort tools from small to large');
    $h.=$check('stepped','Step fin heights to expose smaller tools');
    $h.='</div></section>';

    // Final steps are assembled here and rendered after the previews and summary.
    $beforeFinalPanels = $h;
    $h = '<section class="panel gen-print-panel" id="gen-print-settings"><h2>4. Print settings</h2><div class="bracket-fields">';
    $h.=cad_print_material_field($in,$printId);
    $h.=$select('print_preset','Print preset',array_map(static fn($p)=>(string)$p['label'],$printPresets),$printId);
    $h.=cad_3mf_gridfinity_brim_field($in);
    $h.=cad_fuzzy_skin_field($in);
    $h.=cad_nozzle_generator_field($in);
    $h.='</div></section>';
    $h.='<section class="panel gen-final-panel"><h2>5. Generate</h2>';
    $h.='<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h.='<p class="small muted">Preview builds the holder from the options above and shows an isometric picture. Nothing is downloaded.</p>';
    $h.='<div class="actions"><button class="btn" type="submit" name="action" value="3mf">Download .3MF</button><button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button></div>';
    if(function_exists('cad_autoname_fields')){
        $h.=cad_autoname_fields(cad_autoname_payload(cad_th_names($s)),$in);
    }else{
        $auto=cad_th_names($s);
        $h.='<div class="save-row"><label>Project name<input type="text" name="project_slug" maxlength="80" value="'.cad_h(is_string($in['project_slug']??null)?$in['project_slug']:$auto['slug']).'" data-auto="1"></label>'
          .'<label>Commit message<input type="text" name="commit_message" maxlength="200" value="'.cad_h(is_string($in['commit_message']??null)?$in['commit_message']:$auto['message']).'" data-auto="1"></label>';
    }
    $h.=cad_visibility_select((string)(is_string($in['visibility']??null)?$in['visibility']:CAD_DEFAULT_VISIBILITY));
    $h.='' . cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h.='<p class="small muted">Saving creates a project with the SolidCraft design, a Bambu Studio .3mf, the generator script and its parameters, a thumbnail, and Rev A.</p></section>';
    $finalPanels = $h;
    $h = $beforeFinalPanels;


    $h.='<section class="panel"><details><summary><strong>Layout and assumed dimensions</strong></summary>'
      .'<p>Pliers lean 36° so their wide closed handles fit under the drawer lid. Combination wrenches are narrower across the head, so they lean only 10°. That packs more wrenches into the same width. Wrenches run from small to large, each slot matches its own wrench, and the fins step down around smaller wrenches so every wrench can be grabbed. Alternating box ends and open ends keeps neighbouring heads apart.</p>'
      .'<p>Edge trimming is used only when the listed tools need it. The capacity readout includes the extra space that trimming provides. Tools may then lean over the right-hand neighbouring cells; the spec summary reports by how much.</p>'
      .'<p>Preset dimensions are <strong>typical values</strong>. Pliers: 8 in needle-nose, 203.2 mm long, 48 mm closed span, 10.4 mm thick; 10 in tongue-and-groove, 250 mm long, 54 mm span, 11.1 mm thick. Wrenches are based on dimensions in the GEARWRENCH combination wrench catalogue, rounded to 0.1 mm:</p>'
      .'<div style="overflow:auto"><table class="spec-table"><thead><tr><th>Wrench</th><th>Length / span / thickness (mm)</th></tr></thead><tbody>';
    $wd=cad_th_wrench_data();
    foreach(['metric','sae'] as $sys){
        foreach($wd[$sys] as $t){
            if($sys==='metric'&&in_array($t['name'],['9 mm','11 mm','15 mm','18 mm'],true))continue;
            $h.='<tr><th>'.cad_h(($sys==='sae'?'SAE ':'Metric ').$t['name']).'</th><td>'.cad_th_fmt($t['length']).' / '.cad_th_fmt($t['span']).' / '.cad_th_fmt($t['thickness']).'</td></tr>';
        }
    }
    $h.='</tbody></table></div><p>Measure your own tools before printing, particularly their thickest point. The holder prints upright on its Gridfinity feet without supports.</p></details></section>';
    $h.='</div>';

    $payload=cad_th_payload($r);
    $h.='<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><div id="th-svg">'.$payload['svg'].'</div><div id="th-live-notes"></div>'
      .'<div id="th-render"><p class="small muted" id="th-render-hint">Click Preview to render an isometric picture of the selected options.</p>'
      .'<img id="th-render-img" alt="Isometric preview of the tool holder" hidden style="max-width:100%;height:auto;border:1px solid #ddd;background:#fff">'
      .'<p id="th-render-stale" class="flash warn" hidden>Stale: the options changed after this preview. Click Preview again.</p></div></section>'
      .'<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="th-spec"><tbody>'.$payload['rows'].'</tbody></table></section></div>' . $finalPanels . '</div></form></div>';
    $data=['presets'=>$presets,'tools'=>$s['tools'],'errors'=>$r['errors'],'warnings'=>$r['warnings']];
    $h.='<script type="application/json" id="th-data">'.json_encode($data,JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_UNESCAPED_UNICODE).'</script>';
    $h.=cad_th_page_js();
    if(function_exists('cad_autoname_js'))$h.=cad_autoname_js();
    $h.=cad_job_progress_js();
    cad_layout('Tool Holder Generator',$h,$user,'/tool-holder');
}

function cad_th_page_js(): string {
return <<<'JS'
<script>
(function(){
  var form=document.getElementById('tool-holder-form');
  var dataEl=document.getElementById('th-data');
  if(!form||!dataEl)return;
  var data=JSON.parse(dataEl.textContent);
  var body=document.getElementById('th-tools');
  var timer=null,seq=0,rendered=false,lastCapacity=0;
  function tools(){
    return Array.from(body.querySelectorAll('tr')).map(function(tr){
      var get=function(k){var e=tr.querySelector('[data-k="'+k+'"]');return e?e.value:'';};
      return {name:get('name'),length:get('length'),span:get('span'),thickness:get('thickness'),type:get('type')};
    });
  }
  function setTools(list){
    var type=form.elements.namedItem('tool_type').value;
    var head=document.getElementById('th-tool-head');
    head.replaceChildren();
    ['#','Name'].concat(type==='mixed'?['Type']:[]).concat(['Length','Span','Thickness','']).forEach(function(t){
      var th=document.createElement('th');th.textContent=t;if(t==='Name')th.className='th-name';head.appendChild(th);
    });
    body.replaceChildren();
    list.forEach(function(t,i){
      var tr=document.createElement('tr');
      var td=document.createElement('td');td.textContent=String(i+1);tr.appendChild(td);
      function add(k,label,kind){
        var cell=document.createElement('td'),e;
        if(kind==='select'){
          e=document.createElement('select');
          [['pliers','Pliers'],['wrenches','Wrench']].forEach(function(o){var op=document.createElement('option');op.value=o[0];op.textContent=o[1];e.appendChild(op);});
        }else{
          e=document.createElement('input');e.type=kind;
          if(kind==='number'){e.step='any';e.required=true;}
          if(kind==='text')e.maxLength=60;
        }
        e.name='tools['+i+']['+k+']';e.setAttribute('data-k',k);e.setAttribute('aria-label','Tool '+(i+1)+' '+label);
        e.value=t[k]===undefined?'':String(t[k]);
        cell.appendChild(e);tr.appendChild(cell);
      }
      add('name','name','text');
      add('type','type',type==='mixed'?'select':'hidden');
      add('length','length','number');add('span','span','number');add('thickness','thickness','number');
      var cell=document.createElement('td'),rm=document.createElement('button');
      rm.type='button';rm.className='th-remove';rm.textContent='×';rm.title='Remove tool';rm.setAttribute('aria-label','Remove tool '+(i+1));
      rm.disabled=list.length<=1;
      rm.addEventListener('click',function(){var a=tools();a.splice(i,1);setTools(a);changed();});
      cell.appendChild(rm);tr.appendChild(cell);body.appendChild(tr);
    });
  }
  function esc(v){return String(v).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
  function notes(errors,warnings){
    var n=document.getElementById('th-live-notes');
    n.innerHTML=(errors||[]).map(function(m){return '<p class="flash err">'+esc(m)+'</p>';}).join('')
      +(warnings||[]).map(function(m){return '<p class="flash warn">'+esc(m)+'</p>';}).join('');
  }
  function refresh(){
    var mine=++seq,fd=new FormData(form);
    fd.set('action','preview');
    var url=form.getAttribute('action')||window.location.pathname;
    fetch(url,{method:'POST',body:fd,headers:{'Accept':'application/json','X-Requested-With':'fetch'},credentials:'same-origin'})
      .then(function(r){return r.json();})
      .then(function(p){
        if(mine!==seq||!p)return;
        notes(p.errors,p.warnings);
        if(p.svg)document.getElementById('th-svg').innerHTML=p.svg;
        if(p.rows!==undefined)document.querySelector('#th-spec tbody').innerHTML=p.rows;
        if(p.capacity!==undefined){
          lastCapacity=p.capacity;
          document.getElementById('th-capacity').textContent=p.count+' tools listed; capacity '+p.capacity+'.';
          document.getElementById('th-fill').disabled=p.count>=p.capacity;
        }
      })
      .catch(function(){if(mine===seq)notes(['Could not update the preview. Try again.'],[]);});
  }
  function changed(){
    if(rendered){
      document.getElementById('th-render-img').style.opacity='.45';
      document.getElementById('th-render-stale').hidden=false;
    }
    clearTimeout(timer);timer=setTimeout(refresh,200);
  }
  function loadPreset(){
    var p=data.presets[form.elements.namedItem('preset').value];
    if(!p)return;
    Object.keys(p.params).forEach(function(k){
      if(k==='tools')return;
      var els=Array.from(form.querySelectorAll('[name="'+k+'"]'));
      els.forEach(function(e){
        if(e.type==='checkbox')e.checked=!!p.params[k];
        else if(e.type!=='hidden'||els.length===1)e.value=String(p.params[k]);
      });
    });
    setTools(p.params.tools);
    form.dispatchEvent(new Event('change',{bubbles:true}));
  }
  form.elements.namedItem('preset').addEventListener('change',loadPreset);
  document.getElementById('th-load-preset').addEventListener('click',loadPreset);
  form.elements.namedItem('tool_type').addEventListener('change',function(){
    var type=this.value;
    // Changing the type loads the corresponding starting preset.
    var current=form.elements.namedItem('preset');
    if(type==='wrenches'){current.value='metric';loadPreset();}
    else if(type==='pliers'){current.value='pliers-2x4';loadPreset();}
    else{setTools(tools());changed();}
  });
  function appendTool(){
    var a=tools();if(a.length>=40)return false;
    var t=Object.assign({},a[a.length-1]);
    a.push(t);return a;
  }
  document.getElementById('th-add').addEventListener('click',function(){var a=appendTool();if(a){setTools(a);changed();}});
  document.getElementById('th-fill').addEventListener('click',function(){
    var a=tools();
    while(a.length<lastCapacity&&a.length<40)a.push(Object.assign({},a[a.length-1]));
    setTools(a);changed();
  });
  window.addEventListener('cad-bin-preview',function(e){
    if(!e.detail||!e.detail.preview)return;
    var img=document.getElementById('th-render-img');
    img.hidden=false;img.style.opacity='1';
    img.src=e.detail.preview+(e.detail.preview.indexOf('?')>=0?'&':'?')+'t='+Date.now();
    document.getElementById('th-render-stale').hidden=true;
    document.getElementById('th-render-hint').hidden=true;
    rendered=true;
  });
  form.addEventListener('input',function(e){
    var n=e.target&&e.target.name;
    if(n==='project_slug'||n==='commit_message'||n==='visibility')return;
    changed();
  });
  form.addEventListener('change',function(e){
    var n=e.target&&e.target.name;
    if(n==='project_slug'||n==='commit_message'||n==='visibility')return;
    changed();
  });

  // Fallback naming only when the shared auto-name helper is unavailable.
  if(!document.querySelector('.autoname-row')){
    var nameEl=form.querySelector('[name="project_slug"]'),msgEl=form.querySelector('[name="commit_message"]'),anSeq=0,anTimer=null;
    [nameEl,msgEl].forEach(function(e){e.addEventListener('input',function(){e.setAttribute('data-auto','0');});});
    form.addEventListener('change',function(e){
      if(e.target===nameEl||e.target===msgEl)return;
      clearTimeout(anTimer);
      anTimer=setTimeout(function(){
        var mine=++anSeq,fd=new FormData(form);fd.set('action','autoname');
        fetch(form.getAttribute('action')||window.location.pathname,{method:'POST',body:fd,credentials:'same-origin'})
        .then(function(r){return r.json();}).then(function(o){
          if(mine!==anSeq||!o.autoname)return;
          if(nameEl.getAttribute('data-auto')==='1')nameEl.value=o.autoname.slug;
          if(msgEl.getAttribute('data-auto')==='1')msgEl.value=o.autoname.message;
        }).catch(function(){});
      },300);
    });
    form.addEventListener('input',function(e){
      if(e.target===nameEl||e.target===msgEl)return;
      e.target.dispatchEvent(new Event('th-noop',{bubbles:true}));
    });
  }
  setTools(data.tools);
  notes(data.errors,data.warnings);
  refresh();
})();
</script>
JS;
}

// Standalone regeneration of a saved project.
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (($argc ?? 0) < 3) {
        fwrite(STDERR, "Usage: php generate_tool_holder.php generator-params.json output.json\n");
        exit(1);
    }
    $input=json_decode((string)file_get_contents($argv[1]),true);
    if(!is_array($input)){fwrite(STDERR,"Could not read parameters.\n");exit(1);}
    $result=cad_th_resolve($input);
    if(!$result['ok']){fwrite(STDERR,implode("\n",$result['errors'])."\n");exit(1);}
    if(file_put_contents($argv[2],cad_th_json($result['spec']))===false){fwrite(STDERR,"Could not write output.\n");exit(1);}
    echo cad_th_description($result['spec']),"\n";
}
