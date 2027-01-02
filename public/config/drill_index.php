<?php
/**
 * Drill Bit Index Generator (/cad/drill-index).
 * Gridfinity holder with stepped rows of angled holes, bold size labels and
 * crush ribs. Drill bits are held mechanically; no magnets are used at the bits.
 *
 * Default lengths: DIN 338 jobber drills, Guhring catalogue dimensions
 * https://guhring.com/media/support/DIN-338.pdf
 *
 * Usage: php generate_drill_index.php generator-params.json output.json
 */
function cad_di_dep(string $file, string $check): void {
    if (function_exists($check)) return;
    foreach ([__DIR__ . '/' . $file, '/var/www/html/config/' . $file, dirname(__DIR__, 2) . '/public/config/' . $file] as $p) {
        if (is_file($p)) {
            require_once $p;
            if (function_exists($check)) return;
        }
    }
    throw new RuntimeException('Required generator file ' . $file . ' was not found.');
}
cad_di_dep('size_labels.php', 'cad_label_commands');

function cad_di_mm(float $v): string { return cad_label_mm($v); }
function cad_di_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    if (str_contains($s, '.')) $s = rtrim(rtrim($s, '0'), '.');
    return ($s === '-0' || $s === '') ? '0' : $s;
}
function cad_di_bool(array $in, string $key, bool $default): bool {
    if (!array_key_exists($key, $in)) return $default;
    $v = $in[$key];
    if (is_array($v)) $v = end($v);
    if (is_bool($v)) return $v;
    return !in_array((string)$v, ['0', '', 'false', 'off'], true);
}

/** DIN 338: [diameter up to and including, overall length, flute length]. */
function cad_di_din338(): array {
    return [
        [0.95,32,11],[1.06,34,12],[1.18,36,14],[1.32,38,16],[1.50,40,18],
        [1.70,43,20],[1.90,46,22],[2.12,49,24],[2.36,53,27],[2.65,57,30],
        [3.00,61,33],[3.35,65,36],[3.75,70,39],[4.25,75,43],[4.75,80,47],
        [5.30,86,52],[6.00,93,57],[6.70,101,63],[7.50,109,69],[8.50,117,75],
        [9.50,125,81],[10.60,133,87],[11.80,142,94],[13.20,151,101],
        [14.00,160,108],[15.00,169,114],
    ];
}
function cad_di_lengths(float $d): array {
    $t = cad_di_din338();
    foreach ($t as $r) if ($d <= $r[0] + 1e-9) return [(float)$r[1], (float)$r[2]];
    $r = $t[count($t) - 1];
    return [(float)$r[1], (float)$r[2]];
}
function cad_di_default_bits(): array {
    $out = [];
    for ($i = 0; $i < 25; $i++) {
        $d = 1.0 + 0.5 * $i;
        [$l, $f] = cad_di_lengths($d);
        $out[] = ['d' => $d, 'length' => $l, 'flute' => $f, 'comp' => 0.0];
    }
    return $out;
}

function cad_di_defaults(): array {
    return [
        'grid_x' => 0, 'grid_y' => 0, 'row_split' => '9,8,8', 'grouping' => 'compact',
        'lean' => 20.0, 'clearance' => 0.3, 'small_comp' => 0.1,
        'depth_pct' => 35.0, 'depth_basis' => 'overall',
        'chamfer' => 0.4, 'bottom' => 'flat', 'point_angle' => 135.0,
        'ribs' => true, 'rib_interference' => 0.15,
        'web' => 1.6, 'margin' => 2.0, 'step_min' => 7.0, 'collision_gap' => 1.0,
        'label_style' => 'embossed', 'label_position' => 'top', 'label_orient' => 'rotated',
        'label_height' => 4.5, 'label_depth' => 0.6, 'label_separate' => true,
        'lip' => false, 'magnets' => 'none', 'screws' => false,
    ];
}

/** Automatic compensation tapers from the full value at 3 mm to zero at 8 mm. */
function cad_di_auto_comp(float $d, float $small): float {
    if ($d <= 3.0) return $small;
    if ($d >= 8.0) return 0.0;
    return $small * (8.0 - $d) / 5.0;
}

function cad_di_greedy(array $bits, float $limit): array {
    $rows = []; $cur = []; $w = 0.0;
    foreach ($bits as $i => $b) {
        $bw = 2 * $b['hx'];
        if ($bw > $limit + 1e-8) return [];
        if ($cur && $w + $bw > $limit + 1e-8) {
            $rows[] = $cur; $cur = []; $w = 0.0;
        }
        $cur[] = $i; $w += $bw;
    }
    if ($cur) $rows[] = $cur;
    return $rows;
}

function cad_di_partitions(array $bits, array $p, float $usable): array {
    $n = count($bits);
    $split = trim((string)$p['row_split']);
    if ($split !== '' && strtolower($split) !== 'auto') {
        $parts = array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $split) ?: []), static fn($x) => $x !== ''));
        $sum = array_sum(array_map('intval', $parts));
        if ($sum === $n) {
            $rows = []; $idx = 0;
            foreach ($parts as $part) {
                $k = (int)$part;
                if ($k < 1) return [];
                $row = range($idx, $idx + $k - 1);
                $w = 0.0; foreach ($row as $i) $w += 2 * $bits[$i]['hx'];
                if ($w > $usable + 1e-8) return [];
                $rows[] = $row; $idx += $k;
            }
            return [$rows];
        }
        // A changed bit count falls back to automatic rows (reported as a warning).
    }
    $out = [];
    $add = static function (array $r) use (&$out): void {
        if (!$r) return;
        foreach ($out as $o) if ($o === $r) return;
        $out[] = $r;
    };
    $greedy = cad_di_greedy($bits, $usable);
    if (!$greedy) return [];
    if ($p['grouping'] === 'similar') {
        // Similar-length groups: split where the overall length is evenly divided.
        $base = cad_di_greedy($bits, $usable);
        $k = count($base);
        $rows = []; $cur = [];
        $lo = (float)$bits[0]['length']; $hi = (float)$bits[$n - 1]['length'];
        $w = 0.0;
        foreach ($bits as $i => $b) {
            $group = $k <= 1 ? 0 : min($k - 1, (int)floor(($b['length'] - $lo) / max(0.001, $hi - $lo + 0.001) * $k));
            if ($cur && ($group !== $curGroup || $w + 2 * $b['hx'] > $usable + 1e-8)) {
                $rows[] = $cur; $cur = []; $w = 0.0;
            }
            $cur[] = $i; $w += 2 * $b['hx']; $curGroup = $group;
        }
        if ($cur) $rows[] = $cur;
        $add($rows);
    }
    $add($greedy);
    // Back-to-front greedy gives large bits more even rows.
    $rev = array_reverse($bits, true);
    $keys = array_keys($rev);
    $rr = cad_di_greedy(array_values($rev), $usable);
    if ($rr) {
        $rows = [];
        foreach (array_reverse($rr) as $r) {
            $row = [];
            foreach (array_reverse($r) as $j) $row[] = $keys[$j];
            $rows[] = $row;
        }
        $add($rows);
    }
    // Balanced partitions with the minimum row count and one extra row.
    $k0 = count($greedy);
    foreach ([$k0, $k0 + 1] as $k) {
        if ($k > $n) continue;
        $dp = array_fill(0, $k + 1, array_fill(0, $n + 1, INF));
        $prev = array_fill(0, $k + 1, array_fill(0, $n + 1, 0));
        $dp[0][0] = 0.0;
        for ($r = 1; $r <= $k; $r++) {
            for ($e = 1; $e <= $n; $e++) {
                $w = 0.0;
                for ($st = $e - 1; $st >= $r - 1; $st--) {
                    $w += 2 * $bits[$st]['hx'];
                    if ($w > $usable + 1e-8) break;
                    if (!is_finite($dp[$r - 1][$st])) continue;
                    // Favour contiguous rows of similar lengths.
                    $lenSpread = abs((float)$bits[$e - 1]['length'] - (float)$bits[$st]['length']);
                    $cost = $dp[$r - 1][$st] + $w * $w + 0.15 * $lenSpread * $lenSpread;
                    if ($cost < $dp[$r][$e]) { $dp[$r][$e] = $cost; $prev[$r][$e] = $st; }
                }
            }
        }
        if (is_finite($dp[$k][$n])) {
            $rows = []; $e = $n;
            for ($r = $k; $r >= 1; $r--) {
                $st = $prev[$r][$e];
                $rows[] = range($st, $e - 1);
                $e = $st;
            }
            $add(array_reverse($rows));
        }
    }
    return $out;
}

/** Pack one partition onto one grid. Returns null when it does not fit. */
function cad_di_pack(array $bits, array $part, array $p, int $gx, int $gy): ?array {
    $th = deg2rad((float)$p['lean']); $c = cos($th); $s = sin($th);
    $W = $gx * 42.0 - 0.5; $D = $gy * 42.0 - 0.5;
    $edge = $p['lip'] ? max((float)$p['margin'], 3.2) : (float)$p['margin'];
    $floor = 4.75 + 2.0;
    if ($p['screws']) $floor = max($floor, 7.0);

    $rows = []; $holes = $bits;
    $cursor = -$D / 2;
    $nr = count($part);
    foreach ($part as $ri => $idx) {
        $frontEntry = 0.0; $frontBottom = 0.0; $rear = 0.0; $land = 0.0; $width = 0.0; $zNeed = 0.0;
        foreach ($idx as $i) {
            $b = $bits[$i];
            $frontEntry = max($frontEntry, $b['entry']);
            $frontBottom = max($frontBottom, $b['bottom_front']);
            $rear = max($rear, $b['entry']);
            $land = max($land, $b['land']);
            $width += 2 * $b['hx'];
            $zNeed = max($zNeed, $floor + $b['below']);
        }
        if ($width > $W - 2 * $edge + 1e-8) return null;
        $z = ceil(($zNeed - 1e-8) * 10) / 10;
        $minStep = (float)$p['step_min'];
        if ($p['label_style'] !== 'none' && $p['label_position'] === 'riser') $minStep = max($minStep, (float)$p['label_height'] + 2.0);
        if ($ri === 0) $z = max($z, 4.75 + $minStep);
        else $z = max($z, $rows[$ri - 1]['z'] + $minStep);

        // Spread extra width slightly, keeping the row centred.
        $extra = max(0.0, ($W - 2 * $edge) - $width);
        $spread = count($idx) > 1 ? min(2.0, $extra / (count($idx) + 1)) : 0.0;
        $total = $width + $spread * (count($idx) - 1);
        $x = -$total / 2;
        foreach ($idx as $i) {
            $holes[$i]['x'] = $x + $bits[$i]['hx'];
            $holes[$i]['row'] = $ri;
            $holes[$i]['z'] = $z;
            $x += 2 * $bits[$i]['hx'] + $spread;
        }
        $frontMargin = $ri === 0 ? $edge : 0.8;
        $labelGap = $land > 0 ? 0.9 : 0.0;
        $yc = $cursor + $frontMargin + $land + $labelGap + $frontEntry;
        if ($ri === 0) {
            // The first row cannot extend through the front wall.
            $yc = max($yc, $cursor + $edge + $frontBottom);
        } else {
            // Later holes may run underneath the preceding tread, provided the
            // parallel bores remain separated from the preceding row's bores.
            $prev = $rows[$ri - 1];
            foreach ($idx as $i) {
                foreach ($prev['bits'] as $j) {
                    $a = $bits[$i]; $b = $bits[$j];
                    $dx = abs($holes[$i]['x'] - $holes[$j]['x']);
                    $need = $a['R'] + $b['R'] + (float)$p['web'];
                    if ($dx >= $need) continue;
                    $perp = sqrt($need * $need - $dx * $dx);
                    $req = $prev['y'] + ($perp + ($z - $prev['z']) * $s) / $c;
                    if ($req > $yc) $yc = $req;
                }
            }
        }
        $end = $yc + $rear + ($ri === $nr - 1 ? $edge : 1.2);

        $rows[] = [
            'index' => $ri, 'bits' => array_values($idx), 'front' => $cursor, 'end' => $end,
            'y' => $yc, 'z' => (float)$z, 'land' => $land, 'front_margin' => $frontMargin, 'width' => $width,
        ];
        $cursor = $end;
        if ($cursor > $D / 2 + 1e-8) return null;
    }

    // Move later rows back when a bit would come too close to a step behind it.
    $labelRise = $p['label_style'] === 'embossed' && $p['label_position'] === 'top' ? (float)$p['label_depth'] : 0.0;
    for ($j = 1; $j < $nr; $j++) {
        $shift = 0.0;
        for ($iRow = 0; $iRow < $j; $iRow++) {
            foreach ($rows[$iRow]['bits'] as $i) {
                $b = $holes[$i];
                $q = $b['d'] / 2 + (float)$p['collision_gap'];
                $exposed = max(0.0, $b['length'] - $b['depth']);
                $samples = max(8, (int)ceil($exposed / 2.5));
                $top = $rows[$j]['z'] + $labelRise;
                for ($k = 0; $k <= $samples; $k++) {
                    $t = $exposed * $k / $samples;
                    $y = $rows[$iRow]['y'] + $t * $s;
                    $z = $rows[$iRow]['z'] + $t * $c;
                    if ($z >= $top + $q) break;
                    $need = $z > $top ? sqrt(max(0.0, $q * $q - ($z - $top) * ($z - $top))) : $q;
                    // The bit and the rear step: keep the whole exposed bit in front of this riser.
                    $req = $y + $need - $rows[$j]['front'];
                    if ($req > $shift) $shift = $req;
                }
            }
        }
        if ($shift > 1e-8) {
            for ($m = $j; $m < $nr; $m++) {
                $rows[$m]['front'] += $shift;
                $rows[$m]['end'] += $shift;
                $rows[$m]['y'] += $shift;
            }
        }
        // Extend the previous tread up to this riser.
        $rows[$j - 1]['end'] = $rows[$j]['front'];
        if ($rows[$j]['end'] > $D / 2 + 1e-8) return null;
    }

    // Centre the stepped layout in the remaining depth.
    $used = $rows[$nr - 1]['end'] + $D / 2;
    $shiftY = ($D - $used) / 2;
    foreach ($rows as $ri => $r) {
        $rows[$ri]['y'] += $shiftY;
        $rows[$ri]['front'] = $ri === 0 ? -$D / 2 : $r['front'] + $shiftY;
        $rows[$ri]['end'] = $ri === $nr - 1 ? $D / 2 : $r['end'] + $shiftY;
    }

    $maxTop = 0.0; $back = -$D / 2;
    foreach ($rows as $ri => $r) {
        $maxEntry = 0.0;
        foreach ($r['bits'] as $i) $maxEntry = max($maxEntry, $holes[$i]['entry']);
        foreach ($r['bits'] as $i) {
            $b = &$holes[$i];
            $b['y'] = $r['y'];
            $b['label_x'] = $b['x'];
            // Align all labels of a row; each label uses its rear edge nearest the holes.
            $b['label_y'] = $r['y'] - $maxEntry - 0.9 - $r['land'] / 2;
            $exposed = max(0.0, $b['length'] - $b['depth']);
            $b['tip_y'] = $b['y'] + $exposed * $s;
            $b['tip_z'] = $b['z'] + $exposed * $c;
            $maxTop = max($maxTop, $b['tip_z'] + $b['d'] / 2 * $s);
            $back = max($back, $b['tip_y'] + $b['d'] / 2 * $c);
            unset($b);
        }
    }
    $H = (float)$rows[$nr - 1]['z'];
    return [
        'grid_x' => $gx, 'grid_y' => $gy, 'W' => $W, 'D' => $D, 'H' => $H,
        'rows' => $rows, 'holes' => array_values($holes), 'used_depth' => $used,
        'total_top' => $maxTop, 'tip_back' => $back,
    ];
}

function cad_di_resolve(array $in): array {
    $p = cad_di_defaults();
    $errors = []; $warnings = [];
    $nums = [
        'grid_x' => [0,6,'Grid width'], 'grid_y' => [0,6,'Grid depth'],
        'lean' => [0,40,'Lean angle'], 'clearance' => [0.05,2,'Hole clearance'],
        'small_comp' => [0,1,'Small-hole compensation'], 'depth_pct' => [10,70,'Hole depth'],
        'chamfer' => [0.1,2,'Entry chamfer'], 'point_angle' => [60,180,'Point angle'],
        'rib_interference' => [0,0.6,'Rib interference'], 'web' => [0.8,10,'Wall between holes'],
        'margin' => [1.2,10,'Edge margin'], 'step_min' => [1,30,'Minimum step'],
        'collision_gap' => [0.2,5,'Bit clearance to rear rows'],
        'label_height' => [4,12,'Label height'], 'label_depth' => [0.2,2,'Label depth'],
    ];
    foreach ($nums as $k => [$lo,$hi,$name]) {
        if (!array_key_exists($k,$in) || $in[$k] === '' || $in[$k] === null) continue;
        $v = $in[$k];
        if (!is_scalar($v) || !is_numeric($v) || !is_finite((float)$v)) {
            $errors[] = $name . ' must be a number.'; continue;
        }
        $v = (float)$v;
        if ($v < $lo || $v > $hi) {
            $errors[] = $name . ' must be between ' . cad_di_fmt((float)$lo) . ' and ' . cad_di_fmt((float)$hi) . '.';
            $v = max($lo, min($hi, $v));
        }
        $p[$k] = ($k === 'grid_x' || $k === 'grid_y') ? (int)round($v) : $v;
    }
    if (isset($in['grid']) && is_string($in['grid'])) {
        if ($in['grid'] === 'auto') { $p['grid_x'] = 0; $p['grid_y'] = 0; }
        elseif (preg_match('/^([1-6])x([1-6])$/', $in['grid'], $m)) { $p['grid_x'] = (int)$m[1]; $p['grid_y'] = (int)$m[2]; }
    }
    $choices = [
        'grouping' => ['compact','similar'],
        'depth_basis' => ['overall','shank'],
        'bottom' => ['flat','point'],
        'label_style' => ['embossed','recessed','none'],
        'label_position' => ['top','riser'],
        'label_orient' => ['rotated','horizontal'],
        'magnets' => ['none','four','corners'],
    ];
    foreach ($choices as $k => $opts) {
        if (isset($in[$k]) && is_string($in[$k]) && in_array($in[$k], $opts, true)) $p[$k] = $in[$k];
    }
    foreach (['ribs','label_separate','lip','screws'] as $k) $p[$k] = cad_di_bool($in, $k, (bool)$p[$k]);
    if (array_key_exists('row_split',$in) && is_scalar($in['row_split'])) {
        $v = trim((string)$in['row_split']);
        if ($v === '' || strtolower($v) === 'auto') $p['row_split'] = 'auto';
        elseif (preg_match('/^\s*[1-9][0-9]*(\s*,\s*[1-9][0-9]*)*\s*$/', $v)) {
            $p['row_split'] = implode(',', array_map('intval', explode(',', $v)));
        } else {
            $errors[] = 'Row split must be auto or comma-separated counts, for example 9,8,8.';
            $p['row_split'] = 'auto';
        }
    }

    $raw = $in['bits'] ?? null;
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) { $errors[] = 'Could not read the drill bit list.'; $raw = null; }
        else $raw = $decoded;
    }
    if (!is_array($raw)) $raw = cad_di_default_bits();
    if (!$raw || count($raw) > 60) {
        $errors[] = 'Enter between 1 and 60 drill bits.';
        $raw = $raw ? array_slice($raw, 0, 60, true) : cad_di_default_bits();
    }
    $bits = [];
    $n = 0;
    foreach ($raw as $r) {
        $n++;
        if (!is_array($r)) { $errors[] = 'Drill bit ' . $n . ' is invalid.'; continue; }
        $d = is_numeric($r['d'] ?? null) ? (float)$r['d'] : 0.0;
        if ($d < 0.5 || $d > 15) { $errors[] = 'Drill bit ' . $n . ': diameter must be between 0.5 and 15 mm.'; $d = max(0.5, min(15, $d)); }
        [$dl,$df] = cad_di_lengths($d);
        $l = (isset($r['length']) && $r['length'] !== '') ? (is_numeric($r['length']) ? (float)$r['length'] : -1) : $dl;
        $f = (isset($r['flute']) && $r['flute'] !== '') ? (is_numeric($r['flute']) ? (float)$r['flute'] : -1) : $df;
        $comp = (isset($r['comp']) && $r['comp'] !== '') ? (is_numeric($r['comp']) ? (float)$r['comp'] : 99) : 0.0;
        if ($l < 10 || $l > 300) { $errors[] = 'Drill bit ' . $n . ': overall length must be between 10 and 300 mm.'; $l = $dl; }
        if ($f < 0 || $f >= $l) { $errors[] = 'Drill bit ' . $n . ': flute length must be shorter than the overall length.'; $f = min($df, $l / 2); }
        if ($comp < -0.3 || $comp > 1.5) { $errors[] = 'Drill bit ' . $n . ': compensation must be between -0.3 and 1.5 mm.'; $comp = 0; }
        $bits[] = ['d'=>$d,'length'=>$l,'flute'=>$f,'comp'=>$comp];
    }
    if (!$bits) $bits = cad_di_default_bits();
    usort($bits, static fn($a,$b) => [$a['d'],$a['length']] <=> [$b['d'],$b['length']]);

    $th = deg2rad((float)$p['lean']); $c = cos($th); $s = sin($th);
    foreach ($bits as &$b) {
        $d = (float)$b['d'];
        $auto = cad_di_auto_comp($d, (float)$p['small_comp']);
        $hd = max(0.4, $d + (float)$p['clearance'] + $auto + (float)$b['comp']);
        $R = $hd / 2;
        // Scale the chamfer down on very small holes while keeping a visible lead-in.
        $ch = min((float)$p['chamfer'], max(0.2, $d * 0.25));
        $basis = $p['depth_basis'] === 'shank' ? (float)$b['length'] - (float)$b['flute'] : (float)$b['length'];
        $depth = max(3.0, $basis * (float)$p['depth_pct'] / 100.0);
        $depth = min($depth, (float)$b['length'] * 0.8);
        $cone = 0.0;
        if ($p['bottom'] === 'point' && (float)$p['point_angle'] < 179.9) {
            $cone = $R / tan(deg2rad((float)$p['point_angle'] / 2));
        }
        if ($cone > $depth * 0.6) { $cone = $depth * 0.6; }
        $below = $cone > 0
            ? max($depth * $c, ($depth - $cone) * $c + $R * $s)
            : $depth * $c + $R * $s;
        $label = cad_label_size($d);
        $lw = cad_label_width($label, (float)$p['label_height']);
        $land = 0.0; $across = 0.0;
        if ($p['label_style'] !== 'none') {
            if ($p['label_position'] === 'top' && $p['label_orient'] === 'rotated') {
                $land = $lw; $across = (float)$p['label_height'];
            } else {
                $land = $p['label_position'] === 'top' ? (float)$p['label_height'] : 0.0;
                $across = $lw;
            }
        }
        $hx = max($R + (float)$p['web'] / 2, $R / $c + $ch + 0.3);
        if ($across > 0) $hx = max($hx, $across / 2 + 0.5);
        $ribTip = ($d - (float)$p['rib_interference']) / 2;
        $ribH = $R - $ribTip;
        if ($p['ribs'] && ($ribTip <= 0.15 || $ribH <= 0)) {
            $errors[] = 'The crush ribs for the ' . $label . ' mm bit do not leave a usable hole.';
        }
        $b += [
            'hole_d'=>$hd, 'auto_comp'=>$auto, 'R'=>$R, 'ch'=>$ch, 'depth'=>$depth, 'cone'=>$cone,
            'below'=>$below, 'label'=>$label, 'land'=>$land, 'hx'=>$hx,
            'entry'=>$R / $c + $ch,
            'bottom_front'=>$depth * $s + $R * $c,
            'shank'=>(float)$b['length'] - (float)$b['flute'],
            'rib_h'=>$ribH, 'rib_tip'=>$ribTip,
        ];
        if ($depth - $cone < $ch + 1.0) $errors[] = 'The hole for the ' . $label . ' mm bit is too shallow for its chamfer.';
    }
    unset($b);

    $count = count($bits);
    $splitAuto = $p['row_split'] === 'auto';
    if (!$splitAuto && array_sum(array_map('intval', explode(',', $p['row_split']))) !== $count) {
        $warnings[] = 'The row split does not add up to ' . $count . ' bits, so rows were chosen automatically.';
    }

    $edge = $p['lip'] ? max((float)$p['margin'], 3.2) : (float)$p['margin'];
    $grids = [];
    for ($gx=1;$gx<=6;$gx++) for ($gy=1;$gy<=6;$gy++) {
        if ($p['grid_x'] > 0 && $gx !== $p['grid_x']) continue;
        if ($p['grid_y'] > 0 && $gy !== $p['grid_y']) continue;
        $grids[] = [$gx,$gy];
    }
    usort($grids, static fn($a,$b) => [$a[0]*$a[1], $a[1], $a[0]] <=> [$b[0]*$b[1], $b[1], $b[0]]);

    $chosen = null; $alts = []; $bestArea = null;
    $cache = [];
    foreach ($grids as [$gx,$gy]) {
        $area = $gx * $gy;
        if ($bestArea !== null && ($area > $bestArea + 3 || count($alts) >= 6)) break;
        if (!isset($cache[$gx])) $cache[$gx] = cad_di_partitions($bits, $p, $gx * 42.0 - 0.5 - 2 * $edge);
        $local = null;
        foreach ($cache[$gx] as $part) {
            $pack = cad_di_pack($bits, $part, $p, $gx, $gy);
            if ($pack === null) continue;
            if ($local === null || [$pack['H'], count($pack['rows']), $pack['used_depth']] < [$local['H'], count($local['rows']), $local['used_depth']]) $local = $pack;
        }
        if ($local !== null) {
            if ($chosen === null) { $chosen = $local; $bestArea = $area; }
            elseif ($area === $bestArea && [$local['H'], count($local['rows'])] < [$chosen['H'], count($chosen['rows'])]) $chosen = $local;
            $alts[] = [
                'grid_x'=>$gx,'grid_y'=>$gy,'area'=>$area,'H'=>$local['H'],
                'rows'=>array_map('count', array_column($local['rows'],'bits')),
            ];
        }
    }

    if ($chosen === null) {
        $errors[] = 'The drill bits do not fit the selected Gridfinity size or the maximum 6 × 6 grid. Use automatic grid size or automatic rows, or reduce the lean.';
        // Keep a drawable layout for the error page.
        $fb = cad_di_pack($bits, [array_keys($bits)], $p, 6, 6);
        if ($fb === null) {
            foreach ([3,4,5,6,2,1] as $k) {
                $part = []; $chunk = (int)ceil($count / $k);
                for ($i=0;$i<$count;$i+=$chunk) $part[] = range($i,min($count-1,$i+$chunk-1));
                $fb = cad_di_pack($bits, $part, $p, 6, 6);
                if ($fb !== null) break;
            }
        }
        if ($fb === null) {
            $fb = ['grid_x'=>max(1,$p['grid_x']),'grid_y'=>max(1,$p['grid_y']),'W'=>41.5,'D'=>41.5,'H'=>14.0,'rows'=>[],'holes'=>[],'used_depth'=>0,'total_top'=>14,'tip_back'=>0];
            $fb['W']=$fb['grid_x']*42-.5; $fb['D']=$fb['grid_y']*42-.5;
        }
        $chosen = $fb;
    }

    if ($chosen['H'] > 210) $errors[] = 'The holder would be taller than 210 mm. Reduce the hole depth or the number of rows.';
    $spec = $chosen;
    foreach ($p as $k=>$v) $spec[$k] = $v;
    $spec['grid_choice_x'] = (int)$p['grid_x'];
    $spec['grid_choice_y'] = (int)$p['grid_y'];
    $spec['grid_x'] = (int)$chosen['grid_x'];
    $spec['grid_y'] = (int)$chosen['grid_y'];
    $spec['bits'] = array_map(static fn($b) => ['d'=>$b['d'],'length'=>$b['length'],'flute'=>$b['flute'],'comp'=>$b['comp']], $bits);
    $spec['count'] = $count;
    $spec['alternatives'] = $alts;
    $spec['magnet_count'] = $p['magnets'] === 'four' ? 4*$spec['grid_x']*$spec['grid_y'] : ($p['magnets'] === 'corners' ? 4 : 0);
    return ['ok'=>!$errors,'errors'=>array_values(array_unique($errors)),'warnings'=>$warnings,'spec'=>$spec];
}

function cad_di_params(array $s): array {
    $out = [];
    foreach (array_keys(cad_di_defaults()) as $k) $out[$k] = $s[$k];
    $out['grid_x'] = (int)$s['grid_choice_x'];
    $out['grid_y'] = (int)$s['grid_choice_y'];
    $out['bits'] = $s['bits'];
    return $out;
}

/** Extract the body, feet, base magnet holes and rim from the Gridfinity Bin Generator. */
function cad_di_base_commands(array $s): array {
    cad_di_dep('bins.php', 'cad_bin_script');
    $bin = cad_bin_resolve([
        'grid_x'=>$s['grid_x'], 'grid_y'=>$s['grid_y'],
        'height_mode'=>'mm', 'height_mm'=>max(14.0,(float)$s['H']),
        'lip'=>'0', 'layout'=>'none', 'fillet'=>0, 'corner_r'=>0,
        'wall'=>1.6, 'floor'=>2.25, 'magnets'=>$s['magnets'],
    ]);
    if (!$bin['ok']) throw new RuntimeException('Could not generate the Gridfinity base: ' . implode(' ', $bin['errors']));
    $all = cad_bin_script($bin['spec']);
    $out = [];
    foreach ($all as $cmd) {
        $pr = (array)$cmd['params'];
        if ($cmd['command'] === 'sketch.create' && ($pr['name'] ?? '') === 'Cavity') break;
        $out[] = $cmd;
    }
    return $out;
}

/** Hole cross-section with three crush ribs, in the plane perpendicular to the hole axis. */
function cad_di_rib_profile(array $b): array {
    $R = (float)$b['R'];
    $tip = (float)$b['rib_tip'];
    $h = $R - $tip;
    $baseW = max(0.28, min(1.2, 2 * $h + 0.25));
    $tipW = $baseW * 0.55;
    $halfBase = min(0.42, $baseW / (2 * $R));
    $halfTip = min($halfBase * 0.8, $tipW / (2 * max($tip, 0.2)));
    $pts = [];
    $centers = [M_PI / 2, M_PI / 2 + 2 * M_PI / 3, M_PI / 2 + 4 * M_PI / 3];
    for ($k=0;$k<3;$k++) {
        $a = $centers[$k];
        foreach ([[$R,$a-$halfBase],[$tip,$a-$halfTip],[$tip,$a+$halfTip],[$R,$a+$halfBase]] as [$r,$ang]) {
            $pts[] = [round($r*cos($ang),4), round($r*sin($ang),4)];
        }
        $next = $k < 2 ? $centers[$k+1] : $centers[0] + 2*M_PI;
        $from = $a + $halfBase; $to = $next - $halfBase;
        $seg = max(4, (int)ceil(($to-$from) / (2*M_PI/36)));
        for ($j=1;$j<$seg;$j++) {
            $ang = $from + ($to-$from)*$j/$seg;
            $pts[] = [round($R*cos($ang),4), round($R*sin($ang),4)];
        }
    }
    return $pts;
}

function cad_di_script(array $s): array {
    $cmds = cad_di_base_commands($s);
    $add = static function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command'=>$c,'params'=>($p===[] ? new stdClass() : $p)];
    };
    $mm = 'cad_di_mm';
    $body = 'Bin';
    $W=(float)$s['W']; $D=(float)$s['D']; $H=(float)$s['H'];
    $th=deg2rad((float)$s['lean']); $c=cos($th); $sn=sin($th);
    $u=[0.0,$sn,$c]; $down=[0.0,-$sn,-$c];
    foreach ([
        'lean_angle'=>[cad_di_fmt((float)$s['lean'],2).' deg','deg'],
        'hole_clearance'=>[$mm((float)$s['clearance']),'mm'],
        'rib_interference'=>[$mm((float)$s['rib_interference']),'mm'],
        'label_height'=>[$mm((float)$s['label_height']),'mm'],
    ] as $k=>[$v,$unit]) $add('parameters.add',['name'=>$k,'expression'=>$v,'unit'=>$unit]);

    $rows=$s['rows']; $nr=count($rows);
    if ($nr>1) {
        // Cut all steps in one side-profile extrusion.
        $poly=[[-$D/2-2,$rows[0]['z']]];
        for($i=1;$i<$nr;$i++){
            $poly[]=[$rows[$i]['front'],$rows[$i-1]['z']];
            if($i<$nr-1) $poly[]=[$rows[$i]['front'],$rows[$i]['z']];
        }
        $poly[]=[$rows[$nr-1]['front'],$H+2];
        $poly[]=[-$D/2-2,$H+2];
        $add('sketch.create',['plane'=>['origin'=>[$mm(-$W/2-2),'0 mm','0 mm'],'x_dir'=>[0,1,0],'y_dir'=>[0,0,1]],'name'=>'DrillSteps']);
        $add('sketch.line',['points'=>array_map(static fn($p)=>[round((float)$p[0],4),round((float)$p[1],4)],$poly),'closed'=>true]);
        $add('sketch.finish',new stdClass());
        $add('solid.extrude',['distance'=>$mm($W+4),'operation'=>'cut','targets'=>[$body],'name'=>'DrillStepsCut']);
    }

    if ($s['screws']) {
        $k=0;
        for($ix=0;$ix<$s['grid_x'];$ix++) for($iy=0;$iy<$s['grid_y'];$iy++) {
            $fx=-$s['grid_x']*42/2+21+$ix*42; $fy=-$s['grid_y']*42/2+21+$iy*42;
            foreach([[-1,-1],[-1,1],[1,-1],[1,1]] as [$sx,$sy]) {
                $add('solid.cylinder',['diameter'=>'3 mm','height'=>'6 mm','base'=>[$mm($fx+$sx*13),$mm($fy+$sy*13),'0 mm'],'operation'=>'cut','targets'=>[$body],'name'=>'FootScrew'.(++$k)]);
            }
        }
    }

    if ($s['lip']) {
        // Perimeter wall up to the highest row, followed by the standard Gridfinity lip profile.
        $ring = static function (string $name, float $z, float $inner, float $outer = 0.0) use ($add, $mm, $W, $D): void {
            $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
            foreach ([$outer, $inner] as $ins) {
                $add('sketch.rectangle.rounded', [
                    'p0' => [$mm(-$W / 2 + $ins), $mm(-$D / 2 + $ins)],
                    'p1' => [$mm($W / 2 - $ins), $mm($D / 2 - $ins)],
                    'radius' => $mm(max(0.2, 3.75 - $ins)),
                ]);
            }
            $add('sketch.finish', new stdClass());
        };
        $z0 = (float)$rows[0]['z'] - 0.2;
        $ring('DrillPerimeter', $z0, 2.6);
        $add('solid.extrude', ['distance' => $mm($H - $z0), 'operation' => 'join', 'targets' => [$body], 'name' => 'DrillPerimeter']);
        // Same profile as the Bin Generator: inner inset 2.6 at H, 1.9 at H+0.7 and H+2.5, then to the outer edge.
        $secs = [[$H - 0.01, 2.6], [$H + 0.7, 1.9], [$H + 2.5, 1.9], [$H + 4.4, 0.25]];
        foreach ($secs as $i => [$z, $ins]) $ring('DrillLip' . $i, $z, $ins);
        for ($i = 0; $i < count($secs) - 1; $i++) {
            $add('solid.loft', ['sections' => [['sketch' => 'DrillLip' . $i], ['sketch' => 'DrillLip' . ($i + 1)]], 'operation' => 'join', 'targets' => [$body], 'name' => 'DrillLipJoin' . $i]);
        }
    }

    foreach ($s['holes'] as $i => $b) {
        $n = 'Drill' . str_replace('.', '_', cad_di_fmt((float)$b['d'], 2)) . '_' . ($i + 1);
        $R = (float)$b['R'];
        $depth = (float)$b['depth'];
        $cone = (float)$b['cone'];
        $cyl = $depth - $cone;
        $E = [(float)$b['x'], (float)$b['y'], (float)$b['z']];
        $P = static fn(float $t): array => [$mm($E[0]), $mm($E[1] + $t * $sn), $mm($E[2] + $t * $c)];

        // Start above the surface so the whole opening is cleared.
        $above = ($R + (float)$b['ch']) * abs(tan($th)) + 1.0;
        $sk = $n . 'Sketch';
        $add('sketch.create', ['plane' => [
            'origin' => $P($above),
            'x_dir' => [1, 0, 0],
            'y_dir' => [0, round($c, 6), round(-$sn, 6)],
        ], 'name' => $sk]);
        if ($s['ribs']) {
            $add('sketch.line', ['points' => cad_di_rib_profile($b), 'closed' => true]);
        } else {
            $add('sketch.circle.center', ['center' => [0, 0], 'radius' => round($R, 4)]);
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($above + $cyl), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => $n . 'Hole']);

        if ($cone > 0.001) {
            $skp = $n . 'PointSketch';
            $add('sketch.create', ['plane' => [
                'origin' => $P(0.0),
                'x_dir' => [1, 0, 0],
                'y_dir' => [0, round($sn, 6), round($c, 6)],
            ], 'name' => $skp]);
            // A 0.01 mm smaller cutter avoids coincident walls, which the CAD kernel can reject.
            $pr = max(0.05, $R - min(0.01, $R * 0.02));
            $pts = [[0, -$cyl + 0.05], [$pr, -$cyl + 0.05], [$pr, -$cyl], [0, -$depth]];
            $add('sketch.line', ['points' => array_map(static fn($p) => [round($p[0], 4), round($p[1], 4)], $pts), 'closed' => true]);
            $add('sketch.finish', new stdClass());
            $add('solid.revolve', ['sketch' => $skp, 'axis' => ['origin' => $P(0.0), 'dir' => [0, round($sn, 6), round($c, 6)]], 'angle' => 360, 'operation' => 'cut', 'targets' => [$body], 'name' => $n . 'Point']);
        }

        // Revolved lead-in chamfer around the entry on the horizontal tread.
        // Its lower end lies inside the bore; it also tapers the tops of the crush ribs.
        $ch = (float)$b['ch'];
        $rs = $R / $c + $ch;
        $h = min($ch + 0.5, max(0.2, $depth * 0.35));
        $q = min($R * 0.85, $R / $c - $h * tan($th) - 0.02);
        if ($q < $R * 0.35) {
            // Keep the lower end inside the angled bore even on small holes.
            $q = $R * 0.35;
            if ($th > 1e-6) $h = min($h, max(0.1, ($R / $c - $q - 0.02) / tan($th)));
        }
        $q = max(0.05, $q);
        $slope = ($rs - $q) / $h;
        $topR = $rs + 0.5 * $slope;
        $skc = $n . 'ChamferSketch';
        $origin = [$mm($E[0]), $mm($E[1]), $mm($E[2])];
        $add('sketch.create', ['plane' => ['origin' => $origin, 'x_dir' => [1, 0, 0], 'y_dir' => [0, 0, 1]], 'name' => $skc]);
        $add('sketch.line', ['points' => array_map(static fn($p) => [round($p[0], 4), round($p[1], 4)], [
            [0, -$h], [$q, -$h], [$topR, 0.5], [0, 0.5],
        ]), 'closed' => true]);
        $add('sketch.finish', new stdClass());
        $add('solid.revolve', ['sketch' => $skc, 'axis' => ['origin' => $origin, 'dir' => [0, 0, 1]], 'angle' => 360, 'operation' => 'cut', 'targets' => [$body], 'name' => $n . 'Chamfer']);
    }

    $labels = [];
    foreach ($s['holes'] as $b) {
        $ri = (int)$b['row'];
        if ($s['label_position'] === 'riser') {
            $r = $rows[$ri];
            $lower = $ri === 0 ? 4.75 : (float)$rows[$ri - 1]['z'];
            $labels[] = [
                'text' => $b['label'],
                'center' => [(float)$b['x'], (float)$r['front'], ($lower + (float)$r['z']) / 2],
                'x_dir' => [1, 0, 0], 'y_dir' => [0, 0, 1],
            ];
        } elseif ($s['label_orient'] === 'rotated') {
            // Readable from the left side: the text runs from the hole toward the front? 
            // Choose the common orientation: reading upward from the front toward the rear.
            $labels[] = [
                'text' => $b['label'],
                'center' => [(float)$b['label_x'], (float)$b['label_y'], (float)$b['z']],
                'x_dir' => [0, 1, 0], 'y_dir' => [-1, 0, 0],
            ];
        } else {
            $labels[] = [
                'text' => $b['label'],
                'center' => [(float)$b['label_x'], (float)$b['label_y'], (float)$b['z']],
                'x_dir' => [1, 0, 0], 'y_dir' => [0, 1, 0],
            ];
        }
    }
    if ($s['label_style'] !== 'none') {
        foreach (cad_label_commands($labels, [
            'height' => (float)$s['label_height'], 'depth' => (float)$s['label_depth'],
            'style' => $s['label_style'], 'separate' => (bool)$s['label_separate'],
            'target' => $body, 'label_body' => 'SizeLabels', 'prefix' => 'DrillLabels',
        ]) as $cmd) $cmds[] = $cmd;
    }

    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => [
        'generator' => 'drill-index', 'grid' => [$s['grid_x'], $s['grid_y']],
        'angle' => $s['lean'], 'count' => $s['count'],
    ]]);
    return $cmds;
}

function cad_di_json(array $s): string {
    return json_encode(cad_di_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function cad_di_names(array $s): array {
    $grid=$s['grid_x'].'x'.$s['grid_y'];
    $bits=$s['bits'];
    $lo=cad_di_fmt((float)$bits[0]['d'],2); $hi=cad_di_fmt((float)$bits[count($bits)-1]['d'],2);
    $default=$bits==cad_di_default_bits();
    $title=$default ? 'Drill bit index – metric 1-13 mm cobalt' : 'Drill bit index – '.$s['count'].' bits '.$lo.'-'.$hi.' mm';
    $slug=$default ? 'drill-bit-index-metric-1-13-mm-cobalt' : 'drill-bit-index-'.$grid.'-'.$s['count'].'-bits';
    $msg='Generate drill bit index: '.$grid.' Gridfinity, '.$s['count'].' bits in '.count($s['rows']).' rows, '.cad_di_fmt((float)$s['lean'],1).'° lean';
    return ['slug'=>$slug,'title'=>$title,'message'=>$msg];
}

function cad_di_description(array $s): string {
    return 'Gridfinity '.$s['grid_x'].' × '.$s['grid_y'].' drill bit index for '.$s['count'].' bits in '.count($s['rows'])
        .' stepped rows, leaning '.cad_di_fmt((float)$s['lean'],1).'° back from vertical. '
        .($s['ribs']?'Three crush ribs hold each bit. ':'Plain clearance holes. ')
        .'Size labels: '.$s['label_style'].'.';
}

function cad_di_rows(array $s): array {
    $f='cad_di_fmt';
    $rows=[
        ['Grid',$s['grid_x'].' × '.$s['grid_y'].' ('.$f((float)$s['W']).' × '.$f((float)$s['D']).' mm)'],
        ['Holder height',$f((float)$s['H'],1).' mm; '.$f((float)$s['total_top'],1).' mm with bits'],
        ['Lean',$f((float)$s['lean'],1).'° back from vertical'],
        ['Bits',(string)$s['count']],
    ];
    foreach($s['rows'] as $ri=>$r){
        $idx=$r['bits']; $a=$s['holes'][$idx[0]]; $b=$s['holes'][$idx[count($idx)-1]];
        $rows[]=['Row '.($ri+1).($ri===0?' (front)':''),count($idx).' bits, '.$a['label'].'–'.$b['label'].' mm; step height '.$f((float)$r['z'],1).' mm'];
    }
    $depths=array_column($s['holes'],'depth');
    $rows[]=['Holes','Bit diameter + '.$f((float)$s['clearance']).' mm clearance + print compensation; depth '.$f((float)$s['depth_pct'],1).'% of '.($s['depth_basis']==='shank'?'shank':'overall length').($depths?' ('.$f((float)min($depths),1).'–'.$f((float)max($depths),1).' mm)':'')];
    $rows[]=['Hole bottom',$s['bottom']==='point'?'Point-shaped, '.$f((float)$s['point_angle'],1).'°':'Flat'];
    if($s['ribs'] && $s['holes']){
        $rh=array_column($s['holes'],'rib_h');
        $rows[]=['Retention','3 crush ribs per hole, '.$f((float)min($rh),2).'–'.$f((float)max($rh),2).' mm tall; '. $f((float)$s['rib_interference'],2).' mm interference across tips'];
    } else $rows[]=['Retention','No crush ribs'];
    $rows[]=['Labels',$s['label_style']==='none'?'None':ucfirst($s['label_style']).' bold '.$f((float)$s['label_height'],1).' mm text, '.$f((float)$s['label_depth'],2).' mm, '.($s['label_position']==='top'?'on top in front of each hole':'on the risers').($s['label_style']==='embossed' && $s['label_separate']?', separate part in .3mf':'')];
    $rows[]=['Base','Gridfinity feet; '.$s['magnet_count'].' magnet holes; '.($s['screws']?'screw holes':'no screw holes').'; '.($s['lip']?'stacking lip':'no stacking lip')];
    $over=(float)$s['tip_back']-(float)$s['D']/2;
    $rows[]=['Bits past back edge',$over>0?$f($over,1).' mm above the rear edge':'None'];
    return $rows;
}

function cad_di_svg(array $s): string {
    $W=(float)$s['W']; $D=(float)$s['D']; $pad=4;
    $f=static fn($v)=>cad_di_fmt((float)$v,3);
    $h='<svg xmlns="http://www.w3.org/2000/svg" viewBox="'.$f(-$W/2-$pad).' '.$f(-$D/2-$pad).' '.$f($W+2*$pad).' '.$f($D+2*$pad).'" style="width:100%;height:auto;background:#fff;border:1px solid #ddd" role="img" aria-label="Top view of the drill bit index">';
    $c=cos(deg2rad((float)$s['lean']));
    foreach($s['rows'] as $ri=>$r){
        $shade=['#e5e7eb','#dbeafe','#d1d5db','#e0e7ff','#dcfce7','#fef3c7'][$ri%6];
        $h.='<rect x="'.$f(-$W/2).'" y="'.$f(-$r['end']).'" width="'.$f($W).'" height="'.$f($r['end']-$r['front']).'" fill="'.$shade.'" stroke="#6b7280" stroke-width=".3"/>';
    }
    if($s['magnets']!=='none' || $s['screws']){
        for($ix=0;$ix<$s['grid_x'];$ix++) for($iy=0;$iy<$s['grid_y'];$iy++) foreach([[-1,-1],[-1,1],[1,-1],[1,1]] as [$sx,$sy]){
            $corner=(($sx<0&&$ix===0)||($sx>0&&$ix===$s['grid_x']-1)) && (($sy<0&&$iy===0)||($sy>0&&$iy===$s['grid_y']-1));
            if($s['screws'] || $s['magnets']==='four' || ($s['magnets']==='corners'&&$corner)){
                $mx=-$s['grid_x']*21+21+$ix*42+$sx*13; $my=-$s['grid_y']*21+21+$iy*42+$sy*13;
                $h.='<circle cx="'.$f($mx).'" cy="'.$f(-$my).'" r="'.($s['magnets']!=='none'&&($s['magnets']==='four'||$corner)?'3':'1.5').'" fill="none" stroke="#9ca3af" stroke-width=".3" stroke-dasharray="1,.8"/>';
            }
        }
    }
    foreach($s['holes'] as $b){
        $th=deg2rad((float)$s['lean']);
        $by=(float)$b['y']-(float)$b['depth']*sin($th);
        $h.='<line x1="'.$f($b['x']).'" y1="'.$f(-$b['y']).'" x2="'.$f($b['x']).'" y2="'.$f(-$by).'" stroke="#9ca3af" stroke-width=".4"/>';
        $rs=(float)$b['R']/$c+(float)$b['ch'];
        $h.='<circle cx="'.$f($b['x']).'" cy="'.$f(-$b['y']).'" r="'.$f($rs).'" fill="#9ca3af"/>';
        $h.='<ellipse cx="'.$f($b['x']).'" cy="'.$f(-$b['y']).'" rx="'.$f($b['R']).'" ry="'.$f((float)$b['R']/$c).'" fill="#1f2937"><title>'.cad_h($b['label']).' mm; hole '.cad_h(cad_di_fmt((float)$b['hole_d'],2)).' mm</title></ellipse>';
        if($s['label_style']!=='none'){
            $ly=$s['label_position']==='top'?(float)$b['label_y']:(float)$s['rows'][(int)$b['row']]['front']+1.5;
            $rot=$s['label_position']==='top'&&$s['label_orient']==='rotated';
            $size=$s['label_position']==='top'?(float)$s['label_height']:min(3.0,(float)$s['label_height']);
            $h.='<text transform="translate('.$f($b['label_x']).','.$f(-$ly).')'.($rot?' rotate(-90)':'').'" font-family="DejaVu Sans, Arial, sans-serif" font-size="'.$f($size).'" font-weight="700" text-anchor="middle" dominant-baseline="central" fill="#111827">'.cad_h($b['label']).'</text>';
        }
    }
    $h.='<rect x="'.$f(-$W/2).'" y="'.$f(-$D/2).'" width="'.$f($W).'" height="'.$f($D).'" rx="3.75" fill="none" stroke="#374151" stroke-width=".6"/></svg>';
    return $h;
}

function cad_di_side_svg(array $s): string {
    $D=(float)$s['D'];
    $H=max((float)$s['H'],(float)$s['total_top']);
    $f=static fn($v)=>cad_di_fmt((float)$v,3);
    $pad=4;
    $maxY=$D/2; $minY=-$D/2;
    foreach($s['holes'] as $b) $maxY=max($maxY,(float)$b['tip_y']+8);
    $h='<svg xmlns="http://www.w3.org/2000/svg" viewBox="'.$f($minY-$pad).' '.$f(-$H-$pad).' '.$f($maxY-$minY+2*$pad).' '.$f($H+2*$pad).'" style="width:100%;height:auto;max-height:320px;background:#fff;border:1px solid #ddd" role="img" aria-label="Side view showing drill bit clearance">';
    if($s['rows']){
        $pts=[[-$D/2,0],[$D/2,0]];
        for($i=count($s['rows'])-1;$i>=0;$i--){
            $r=$s['rows'][$i];
            $pts[]=[$r['end'],$r['z']]; $pts[]=[$r['front'],$r['z']];
        }
        $h.='<polygon points="'.implode(' ',array_map(static fn($p)=>$f($p[0]).','.$f(-$p[1]),$pts)).'" fill="#d1d5db" stroke="#374151" stroke-width=".6"/>';
    }
    $th=deg2rad((float)$s['lean']);
    // Draw the bit with the largest reach in each row and the smallest bit of that row.
    foreach($s['rows'] as $r){
        foreach($r['bits'] as $j=>$i){
            if($j!==0 && $j!==count($r['bits'])-1) continue;
            $b=$s['holes'][$i];
            $y0=(float)$b['y']-(float)$b['depth']*sin($th);
            $z0=(float)$b['z']-(float)$b['depth']*cos($th);
            $h.='<line x1="'.$f($y0).'" y1="'.$f(-$z0).'" x2="'.$f($b['tip_y']).'" y2="'.$f(-$b['tip_z']).'" stroke="#2563eb" stroke-opacity=".7" stroke-width="'.$f(max(.8,(float)$b['d'])).'" stroke-linecap="butt"/>';
        }
    }
    return $h.'</svg>';
}

function cad_di_payload(array $r): array {
    $s=$r['spec'];
    $rows='';
    foreach(cad_di_rows($s) as $row)$rows.='<tr><th>'.cad_h($row[0]).'</th><td>'.cad_h($row[1]).'</td></tr>';
    $alts='';
    foreach($s['alternatives'] as $a){
        $cur=$a['grid_x']===$s['grid_x'] && $a['grid_y']===$s['grid_y'];
        $alts.='<tr><td><button type="button" class="btn secondary di-alt" data-x="'.(int)$a['grid_x'].'" data-y="'.(int)$a['grid_y'].'">'.(int)$a['grid_x'].' × '.(int)$a['grid_y'].'</button>'.($cur?' <span class="small muted">selected</span>':'').'</td><td>'.implode(' / ',array_map('intval',$a['rows'])).'</td><td>'.cad_di_fmt((float)$a['H'],1).' mm</td></tr>';
    }
    if($alts==='')$alts='<tr><td colspan="3">No fitting layout.</td></tr>';
    $details=[];
    foreach($s['bits'] as $i=>$b){
        $hole=null;
        // Display details in the same sorted order used by the resolved holes.
        if(isset($s['holes'][$i]))$hole=$s['holes'][$i];
        $details[]=$hole?['hole'=>cad_di_fmt((float)$hole['hole_d'],2),'depth'=>cad_di_fmt((float)$hole['depth'],1)]:['hole'=>'—','depth'=>'—'];
    }
    return [
        'ok'=>$r['ok'],'errors'=>$r['errors'],'warnings'=>$r['warnings'],
        'svg'=>cad_di_svg($s),'side'=>cad_di_side_svg($s),'rows'=>$rows,'alts'=>$alts,
        'details'=>$details,
        'split'=>$s['row_split'],
        'used_split'=>implode(',',array_map('count',array_column($s['rows'],'bits'))),
    ];
}

function cad_di_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['drill']=null;
    if(!preg_match('/^\.drill-gen-[a-f0-9]{10}$/',$id))return;
    cad_rmdir_tree(CAD_DESIGNS.'/'.$id);
    cad_rmdir_tree(CAD_EXPORTS.'/'.$id);
}

/** One SolidCraft run writes the mesh and, when saving, the native design. */
function cad_di_build(string $json,string $stl,?string $sc=null): array {
    $dir=dirname($stl);
    if(!is_dir($dir)&&!mkdir($dir,0775,true)&&!is_dir($dir))return ['ok'=>false,'error'=>'Could not create the export folder.'];
    $argv=[CAD_CLI,'run',$json,'--out',$stl];
    if($sc!==null)array_push($argv,'--save',$sc);
    array_push($argv,'--validation','off');
    $run=cad_proc($argv,dirname($json),CAD_BUILD_TIMEOUT);
    if($run['code']!==0 || !is_file($stl) || filesize($stl)<=84 || ($sc!==null&&(!is_file($sc)||filesize($sc)<16))){
        if(!empty($run['timed_out']))return ['ok'=>false,'error'=>cad_job_timeout_message('drill-index')];
        $msg=trim($run['stderr']!==''?$run['stderr']:$run['stdout']);
        return ['ok'=>false,'error'=>'SolidCraft could not build the drill bit index.'.($msg!==''?' '.cad_format_cli_error($msg):'')];
    }
    return ['ok'=>true,'warnings'=>[]];
}

function cad_di_save_names(array $s,array $post): array {
    return cad_autoname_for_save(cad_di_names($s),$post);
}

function cad_di_handle_post(array $user): string {
    if(cad_job_current()===null&&!cad_csrf_ok())return 'The form expired. Reload the page and try again.';
    require_once __DIR__.'/autoname.php';
    $r=cad_di_resolve($_POST);
    if(!$r['ok'])return implode(' ',$r['errors']);
    $s=$r['spec'];
    $action=(string)($_POST['action']??'');
    if(!in_array($action,['3mf','stl','sc','save','render'],true))return 'Unknown action.';
    $presets=cad_3mf_presets();
    $presetId=is_string($_POST['print_preset']??null)?$_POST['print_preset']:cad_print_generator_default_preset($_POST);
    if(!isset($presets[$presetId]))$presetId=cad_print_generator_default_preset($_POST);
    $presetId=cad_print_generator_preset($_POST,$presetId);

    $names=null;$visibility=null;
    if($action==='save'){
        $names=cad_di_save_names($s,$_POST);
        if(!$names['ok'])return $names['error'];
        if(file_exists(CAD_DESIGNS.'/'.$names['slug'])){
            if(!cad_can_view_project($names['slug'],$user))return 'That project name is not available. Choose another project name.';
            return 'A project named '.$names['slug'].' already exists. Choose another project name.';
        }
        $visibility=cad_requested_visibility($_POST);
        if($visibility===null)return 'Visibility must be public or private.';
    }

    $base=cad_di_names($s)['slug'];
    $id='.drill-gen-'.bin2hex(random_bytes(5));
    $tmp=CAD_DESIGNS.'/'.$id;
    if(!mkdir($tmp,0775,true)&&!is_dir($tmp))return 'Could not create a temporary folder.';
    $GLOBALS['cad_staged_ids']['drill']=$id;
    register_shutdown_function(static function()use($id):void{cad_di_unstage($id);});
    try{
        cad_job_stage_safe('Generating design',5);
        $json=$tmp.'/'.$base.'.json';
        if(file_put_contents($json,cad_di_json($s))===false)return 'Could not write the generated design.';
        $brim=cad_3mf_gridfinity_brim_enabled($_POST);
        cad_job_stage_safe('Building with solidcraft-cli',10,$action==='save'?['build','pack','save']:($action==='3mf'?['build','pack']:['build']));
        $stl=CAD_EXPORTS.'/'.$id.'/'.$base.'/'.$base.'.stl';
        $sc=$tmp.'/'.$base.'.sc';
        $needSc=$action==='save'||$action==='sc';
        $b=cad_di_build($json,$stl,$needSc?$sc:null);
        if(!$b['ok'])return (string)$b['error'];
        clearstatcache();

        if($action==='stl'){cad_job_deliver($stl,$base.'.stl','model/stl');return '';}
        if($action==='sc'){cad_job_deliver($sc,$base.'.sc','application/octet-stream');return '';}
        if($action==='render'){
            cad_job_stage_safe('Rendering preview',75,['build']);
            $png=$tmp.'/'.$base.'.png';
            $shot=cad_thumb_render($stl,$png);
            if(!$shot['ok'])return $shot['error'];
            $jobId=cad_job_current();
            if($jobId===null){
                header('Content-Type: image/png');header('Cache-Control: no-store');
                readfile($png);cad_di_unstage($id);exit;
            }
            if(!@copy($png,cad_job_dir($jobId).'/preview.png'))return 'Could not store the preview image.';
            cad_job_update($jobId,['state'=>'done','stage'=>'Preview ready','percent'=>100,'preview'=>true,'finished'=>microtime(true)]);
            return '';
        }

        $dest=$tmp.'/'.$base.'.3mf';
        $built=cad_build_multiplate_3mf($id,[['rel'=>$id.'/'.$base.'.json','name'=>cad_di_names($s)['title'],'gridfinity_base'=>true]],$dest,['preset'=>$presetId,'brim'=>$brim,'fuzzy_skin'=>cad_fuzzy_skin_enabled($_POST)]);
        if(!$built['ok']||!is_file($dest))return 'Could not build the .3mf: '.(string)($built['error']??'unknown error');
        if($s['label_style']==='embossed'&&$s['label_separate']){
            $split=cad_label_split_3mf($dest,0.5);
            if(!$split['ok'])return (string)$split['error'].' Turn off Separate labels in .3MF to join them to the holder.';
        }
        if($action==='3mf'){cad_job_deliver($dest,cad_print_material_filename($base,$presetId),'model/3mf');return '';}

        $slug=$names['slug'];$dir=CAD_DESIGNS.'/'.$slug;
        if(file_exists($dir)||!mkdir($dir,0775))return 'Could not create the project folder.';
        if(!cad_initialize_project_access($slug,$user,$visibility)||!mkdir($dir.'/print-files',0775,true)){
            cad_rmdir_tree($dir);return 'Could not create the project folder.';
        }
        $params=cad_fuzzy_skin_params(cad_di_params($s),$_POST);
        $ok=copy($json,$dir.'/'.$base.'.json')
          &&copy($dest,$dir.'/print-files/'.$base.'.3mf')
          &&copy($sc,$dir.'/'.$base.'.sc')
          &&copy(__FILE__,$dir.'/generate_drill_index.php')
          &&copy(__DIR__.'/size_labels.php',$dir.'/size_labels.php')
          &&file_put_contents($dir.'/generator-params.json',json_encode($params,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n")!==false;
        if(!$ok){cad_rmdir_tree($dir);return 'Could not write the project files.';}

        $readme='# '.$names['title']."\n\n".cad_di_description($s)."\n\n## Layout\n\n";
        foreach(cad_di_rows($s) as $row)$readme.='- **'.$row[0].':** '.$row[1]."\n";
        $readme.="\n## Drill bits\n\nDefault lengths are DIN 338 jobber drill dimensions from Guhring: https://guhring.com/media/support/DIN-338.pdf. Defaults use a 135° point for the conical bottom option. Individual bits can override these lengths.\n\n"
          ."| Diameter (mm) | Overall length (mm) | Flute length (mm) | Shank length (mm) | Hole diameter (mm) | Hole depth (mm) |\n|---|---|---|---|---|---|\n";
        foreach($s['holes'] as $h){
            $readme.='| '.implode(' | ',array_map(static fn($v)=>cad_di_fmt((float)$v,2),[$h['d'],$h['length'],$h['flute'],$h['shank'],$h['hole_d'],$h['depth']]))." |\n";
        }
        $readme.="\n## Printing and regenerating\n\nPrint preset: ".$presetId.". ".($brim?'Brim enabled.':'No brim on the Gridfinity base.')." Print upright on the Gridfinity feet, with the labels facing up. No supports needed.\n\n"
          ."generator-params.json contains all dimensions and options. Regenerate inside the CAD Repo container with:\n\n"
          ."    php generate_drill_index.php generator-params.json ".$base.".json\n\n"
          ."    solidcraft-cli run ".$base.".json --out ".$base.".stl --save ".$base.".sc\n";
        file_put_contents($dir.'/README.md',$readme);
        $petg=cad_print_preset_is_petg($presetId);
        $meta=cad_project_meta($slug);
        $meta['title']=$names['title'];
        $meta['status']='Draft';
        $meta['printer']='Bambu Lab X2D';
        $meta['material']=$petg?'PETG':'ASA';
        $meta['description']=cad_di_description($s);
        $meta['tags']=array_values(array_unique(array_filter(array_map('cad_tag_slug',['gridfinity','drill-bits','drill-index','tool-holder',$petg?'petg':'asa','bambu-x2d']))));
        $meta['notes']="Generated by the CAD Repo Drill Bit Index Generator.\nGenerator: generate_drill_index.php with size_labels.php and generator-params.json.\nPrint preset: ".(string)($presets[$presetId]['label']??$presetId).'.';
        $meta['file_settings']=cad_3mf_gridfinity_file_settings($dir,$base,$brim);
        $meta['generator']=['name'=>'drill-index','script'=>'generate_drill_index.php','print_preset'=>$presetId,'nozzle'=>cad_nozzle_generator_request($_POST['nozzle']??null),'parameters'=>$params];
        $meta['visibility']=$visibility;
        $meta['owner']=cad_owner_identity($user);
        cad_project_meta_write($slug,$meta);
        cad_print_material_save($slug,$dir,$base,$presetId);
        cad_project_stamp_creator($slug,$user);
        cad_stamp_solidcraft_version($slug);

        // Reuse the single build for the saved project's exports and thumbnail.
        $projectExport=CAD_EXPORTS.'/'.$slug.'/'.$base;
        if(is_dir($projectExport)||mkdir($projectExport,0775,true)){
            @copy($stl,$projectExport.'/'.$base.'.stl');
            @touch($projectExport.'/'.$base.'.stl');
        }
        if(function_exists('cad_thumb_update')){
            cad_job_stage_safe('Rendering thumbnail',92);
            $thumbSource=cad_thumb_source($slug);
            $fresh=$thumbSource!==null?['_path_'.$thumbSource['path']=>$stl]:[];
            cad_thumb_update($slug,'auto',$fresh);
        }
        $c=cad_git_commit_paths([$slug],mb_substr($names['message'],0,200),$user);
        if(function_exists('cad_revision_auto_initial'))cad_revision_auto_initial($slug,$user);
        cad_di_unstage($id);
        [$msg,$kind]=cad_commit_note($c,'Saved '.$slug.' to CAD Repo and committed it.');
        cad_flash($msg,$kind);
        cad_job_finish_redirect('/project/'.rawurlencode($slug),'Saved '.$slug.' to CAD Repo.');
    } finally {
        cad_di_unstage($id);
    }
    return '';
}

function cad_di_page(array $user): void {
    require_once __DIR__.'/autoname.php';
    $method=(string)($_SERVER['REQUEST_METHOD']??'GET');
    $action=$method==='POST'?(string)($_POST['action']??''):'';
    if($action==='preview'||$action==='autoname'){
        header('Content-Type: application/json');
        if(!cad_csrf_ok()){
            cad_session_release();http_response_code(400);
            echo json_encode(['ok'=>false,'errors'=>['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $r=cad_di_resolve($_POST);
        if($action==='autoname'){
            $auto=cad_di_names($r['spec']);
            echo json_encode(['autoname'=>function_exists('cad_autoname_payload')?cad_autoname_payload($auto):$auto],JSON_UNESCAPED_SLASHES);
        }else{
            echo json_encode(cad_di_payload($r),JSON_UNESCAPED_SLASHES);
        }
        exit;
    }
    cad_gen_sweep();
    $in=$_GET;$error='';
    if($method==='POST'){
        $in=$_POST;
        $error=cad_job_handle_generator_post('drill-index',$user)??'';
    }
    $r=cad_di_resolve($in);$s=$r['spec'];
    if(!$r['ok']&&$error==='')$error=implode(' ',$r['errors']);
    $printPresets=cad_3mf_presets();
    $printId=is_string($in['print_preset']??null)&&isset($printPresets[$in['print_preset']])?$in['print_preset']:cad_print_generator_default_preset($in);
    $printId=cad_print_generator_preset($in,$printId);
    $payload=cad_di_payload($r);

    $h='<div class="bracket-page drill-index-page"><h1>Drill Bit Index Generator</h1>'.cad_gensave_banner($user)
      .'<p class="muted">A compact Gridfinity index for drill bits. Bits stand in stepped rows, smallest at the front, leaning back toward the rear. Three crush ribs hold each bit, and every hole has its own size label.</p>';
    if($error!=='')$h.='<p class="flash err">'.cad_h($error).'</p>';
    $h.='<style>
.di-table{width:100%;border-collapse:collapse;table-layout:fixed}
.di-table th{font-size:12px;text-align:left;padding:4px;font-weight:600;background:var(--panel-bg,#fff);position:sticky;top:0}
.di-table td{padding:3px;font-size:13px}
.di-table input{width:100%;min-width:0;box-sizing:border-box}
.di-table th:first-child{width:28px}.di-table th:last-child{width:36px}
.di-scroll{max-height:480px;overflow:auto;margin-bottom:10px}
.di-remove{cursor:pointer;padding:4px 8px;background:#fff;color:#b91c1c;border:1px solid #d1d5db;border-radius:4px;width:32px}
.di-wide{grid-column:1/-1}
.di-range{display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin:12px 0 4px}
.di-range input{width:90px}
.drill-index-page details>summary{cursor:pointer;margin-bottom:8px}
@media(min-width:900px){.drill-index-page .bracket-layout{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}}
</style>';
    $h.='<form method="post" action="'.cad_h(cad_url('/drill-index')).'" id="drill-index-form">';
    $h.='<input type="hidden" name="csrf" value="'.cad_h(cad_csrf()).'">';
    $select=static function(string $key,string $label,array $opts,string $hint='')use($s):string{
        $o='<label>'.cad_h($label).'<select name="'.cad_h($key).'">';
        foreach($opts as $k=>$v)$o.='<option value="'.cad_h((string)$k).'"'.((string)$k===(string)$s[$key]?' selected':'').'>'.cad_h($v).'</option>';
        return $o.'</select>'.($hint!==''?'<span class="small muted">'.cad_h($hint).'</span>':'').'</label>';
    };
    $number=static function(string $key,string $label,float $min,float $max,string $step,string $hint='')use($s):string{
        $v=($key==='grid_x'||$key==='grid_y')?$s['grid_choice_'.substr($key,5)]:$s[$key];
        return '<label>'.cad_h($label).'<input type="number" name="'.$key.'" min="'.$min.'" max="'.$max.'" step="'.$step.'" value="'.cad_h(cad_di_fmt((float)$v,2)).'">'
          .($hint!==''?'<span class="small muted">'.cad_h($hint).'</span>':'').'</label>';
    };
    $check=static function(string $key,string $label)use($s):string{
        return '<label class="check"><input type="hidden" name="'.$key.'" value="0"><input type="checkbox" name="'.$key.'" value="1"'.($s[$key]?' checked':'').'> '.cad_h($label).'</label>';
    };
    $h.='<div class="bracket-layout"><div class="bracket-form-col">';
    $h.='<section class="panel"><h2>1. Size and layout</h2><div class="bracket-fields">';
    $h.=$number('grid_x','Grid width (units)',0,6,'1','0 chooses it automatically. 42 mm per unit.');
    $h.=$number('grid_y','Grid depth (units)',0,6,'1','0 chooses it automatically.');
    $h.='<label>Row split, front to back<input type="text" name="row_split" maxlength="200" value="'.cad_h((string)$s['row_split']).'"><span class="small muted">Comma-separated bit counts, or auto.</span></label>';
    $h.=$number('lean','Lean angle (degrees from vertical)',0,40,'1','Recommended 15–25°. Bits lean toward the rear.');
    $h.=$select('grouping','Automatic row grouping',['compact'=>'Compact','similar'=>'Similar bit lengths']);
    $h.='<div class="di-wide actions"><button type="button" class="btn secondary" id="di-auto-grid">Use automatic grid</button><button type="button" class="btn secondary" id="di-auto-rows">Use automatic rows</button></div>';
    $h.='</div></section>';

    $h.='<section class="panel"><h2>2. Drill bits</h2><p class="small muted">All dimensions in mm. Bits are sorted from small to large. Default lengths: <a href="https://guhring.com/media/support/DIN-338.pdf" target="_blank" rel="noopener">DIN 338 jobber drills (Guhring)</a>. Edit any length to match your measured bits. Extra compensation changes only that hole.</p><div class="di-scroll"><table class="di-table"><thead><tr><th>#</th><th>Diameter</th><th>Overall length</th><th>Flute length</th><th>Extra comp.</th><th>Hole</th><th>Depth</th><th></th></tr></thead><tbody id="di-bits">';
    foreach($s['bits'] as $i=>$b){
        $h.='<tr><td>'.($i+1).'</td>';
        foreach(['d','length','flute','comp'] as $k)$h.='<td><input type="number" step="any" name="bits['.$i.']['.$k.']" value="'.cad_h(cad_di_fmt((float)$b[$k],2)).'"></td>';
        $h.='<td>'.cad_h($payload['details'][$i]['hole']).'</td><td>'.cad_h($payload['details'][$i]['depth']).'</td><td></td></tr>';
    }
    $h.='</tbody></table></div><div class="actions"><button type="button" class="btn secondary" id="di-add">Add bit</button><button type="button" class="btn secondary" id="di-din">Reset all lengths to DIN 338</button><button type="button" class="btn secondary" id="di-default">Restore 25-piece 1–13 mm set</button></div>';
    $h.='<div class="di-range"><label>From (mm)<input type="number" id="di-from" min="0.5" max="15" step="0.1" value="1"></label><label>To (mm)<input type="number" id="di-to" min="0.5" max="15" step="0.1" value="13"></label><label>Step (mm)<input type="number" id="di-step" min="0.1" max="15" step="0.1" value="0.5"></label><button type="button" class="btn secondary" id="di-fill">Replace with this range</button></div><p class="small muted" id="di-count">'.$s['count'].' bits. Maximum 60.</p></section>';

    $h.='<section class="panel"><h2>3. Holes and retention</h2><div class="bracket-fields">';
    $h.=$number('clearance','Hole clearance (mm)',.05,2,'.05','Added to the bit diameter.');
    $h.=$number('small_comp','Small-hole compensation (mm)',0,1,'.05','Full amount up to 3 mm, tapering to zero at 8 mm.');
    $h.=$number('depth_pct','Hole depth (%)',10,70,'1','Along the angled hole axis.');
    $h.=$select('depth_basis','Depth measured from',['overall'=>'Overall bit length','shank'=>'Shank length (overall minus flute)']);
    $h.=$number('chamfer','Entry chamfer (mm)',.1,2,'.05','Scaled down on very small holes.');
    $h.=$select('bottom','Hole bottom',['flat'=>'Flat, perpendicular to the hole','point'=>'Point-shaped']);
    $h.=$number('point_angle','Drill point angle (degrees)',60,180,'1','Used for point-shaped bottoms.');
    $h.='<div class="di-wide">'.$check('ribs','Hold bits with three crush ribs, 120° apart').'</div>';
    $h.=$number('rib_interference','Rib interference (mm)',0,.6,'.05','Distance across the rib tips = bit diameter minus this value.');
    $h.='<div class="di-wide"><details><summary>Walls and spacing</summary><div class="bracket-fields">';
    $h.=$number('web','Minimum wall between holes (mm)',.8,10,'.1');
    $h.=$number('margin','Outer edge margin (mm)',1.2,10,'.1');
    $h.=$number('step_min','Minimum step height (mm)',1,30,'.5');
    $h.=$number('collision_gap','Bit clearance to rear rows (mm)',.2,5,'.1');
    $h.='</div></details></div></div></section>';

    $h.='<section class="panel"><h2>4. Labels and base</h2><div class="bracket-fields">';
    $h.=$select('label_style','Size labels',['embossed'=>'Embossed (raised)','recessed'=>'Recessed','none'=>'None']);
    $h.=$select('label_position','Label position',['top'=>'Top, in front of each hole','riser'=>'Front riser of each row']);
    $h.=$select('label_orient','Top label direction',['rotated'=>'Rotated, front to back (compact)','horizontal'=>'Horizontal']);
    $h.=$number('label_height','Label text height (mm)',4,12,'.5','Bold text. At least 4 mm for a 0.6 mm nozzle.');
    $h.=$number('label_depth','Label relief (mm)',.2,2,'.1');
    $h.='<div class="di-wide">'.$check('label_separate','Separate labels in .3MF (allows a second filament)').'</div>';
    $h.=$select('magnets','Gridfinity base magnet holes',['none'=>'None','four'=>'Four per Gridfinity cell','corners'=>'Outer corners only']);
    $h.='<div class="di-wide">'.$check('screws','Gridfinity base screw holes').'<br>'.$check('lip','Stacking lip around the perimeter').'</div>';
    $h.='</div></section></div>';

    $h.='<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><h3>Isometric</h3><div id="di-render"><p class="small muted" id="di-render-hint">Click Preview to build and render the selected options.</p>'
      .'<img id="di-render-img" alt="Isometric preview of the drill bit index" hidden style="max-width:100%;height:auto;border:1px solid #ddd;background:#fff">'
      .'<p id="di-render-stale" class="flash warn" hidden>Stale: the options changed after this preview. Click Preview again.</p></div>'
      .'<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>'
      .'<h3>Top view</h3><div id="di-svg">'.$payload['svg'].'</div><div id="di-live-notes"></div>'
      .'<details style="margin-top:10px"><summary>Side view with bits inserted</summary><div id="di-side">'.$payload['side'].'</div></details></section>'
      .'<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="di-spec"><tbody>'.$payload['rows'].'</tbody></table>'
      .'<h3>Fitting grid sizes</h3><table class="spec-table"><thead><tr><th>Grid</th><th>Rows</th><th>Height</th></tr></thead><tbody id="di-alts">'.$payload['alts'].'</tbody></table></section></div>';

    $h.='<section class="panel gen-print-panel" id="gen-print-settings"><h2>5. Print settings</h2><div class="bracket-fields">';
    $h.=cad_print_material_field($in,$printId);
    $h.='<!--di-print-preset-->';
    $h.=cad_3mf_gridfinity_brim_field($in);
    $h.=cad_fuzzy_skin_field($in);
    $h.=cad_nozzle_generator_field($in);
    $h.='<p class="small muted di-wide">Print upright on the Gridfinity feet, labels facing up. No supports needed.</p></div></section>';
    // Replace the print preset selector with the resolved value.
    $pp='<label>Print preset<select name="print_preset">';
    foreach($printPresets as $k=>$p)$pp.='<option value="'.cad_h((string)$k).'"'.((string)$k===$printId?' selected':'').'>'.cad_h((string)$p['label']).'</option>';
    $pp.='</select></label>';
    $h=str_replace('<!--di-print-preset-->',$pp,$h);

    $h.='<section class="panel gen-final-panel"><h2>6. Generate / Save</h2>';
    $h.='<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h.='<div class="actions"><button class="btn" type="submit" name="action" value="3mf">Download .3MF</button><button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button><button class="btn secondary" type="submit" name="action" value="sc">Download SolidCraft .sc</button></div>';
    if(function_exists('cad_autoname_fields'))$h.=cad_autoname_fields(cad_autoname_payload(cad_di_names($s)),$in);
    $h.=cad_visibility_select((string)(is_string($in['visibility']??null)?$in['visibility']:'private'));
    $h.='' . cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h.='<p class="small muted">Saving creates a project with the SolidCraft design, a Bambu Studio .3mf, the generator script and its parameters, a thumbnail, and Rev A.</p></section></div></form></div>';
    $data=['bits'=>$s['bits'],'defaults'=>cad_di_default_bits(),'din'=>cad_di_din338(),'errors'=>$r['errors'],'warnings'=>$r['warnings'],'payload'=>$payload];
    $h.='<script type="application/json" id="di-data">'.json_encode($data,JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_UNESCAPED_UNICODE).'</script>';
    $h.=cad_di_page_js();
    if(function_exists('cad_autoname_js'))$h.=cad_autoname_js();
    $h.=cad_job_progress_js();
    cad_layout('Drill Bit Index Generator',$h,$user,'/drill-index');
}

function cad_di_page_js(): string {
return <<<'JS'
<script>
(function(){
  var form=document.getElementById('drill-index-form'),dataEl=document.getElementById('di-data');
  if(!form||!dataEl)return;
  var data=JSON.parse(dataEl.textContent),body=document.getElementById('di-bits');
  var timer=null,seq=0,rendered=false;
  function el(id){return document.getElementById(id);}
  function field(k){return form.elements.namedItem(k);}
  function din(d){for(var i=0;i<data.din.length;i++){if(d<=data.din[i][0]+1e-9)return data.din[i];}return data.din[data.din.length-1];}
  function bits(){
    return Array.from(body.querySelectorAll('tr')).map(function(tr){
      var b={};
      ['d','length','flute','comp'].forEach(function(k){b[k]=tr.querySelector('[data-k="'+k+'"]').value;});
      return b;
    });
  }
  function setBits(list){
    body.replaceChildren();
    list.forEach(function(b,i){
      var tr=document.createElement('tr'),n=document.createElement('td');
      n.textContent=String(i+1);tr.appendChild(n);
      var prev=Number(b.d);
      [['d','Diameter',.5,15],['length','Overall length',10,300],['flute','Flute length',0,300],['comp','Extra compensation',-.3,1.5]].forEach(function(f){
        var td=document.createElement('td'),e=document.createElement('input');
        e.type='number';e.step='any';e.required=true;e.min=f[2];e.max=f[3];
        e.name='bits['+i+']['+f[0]+']';e.setAttribute('data-k',f[0]);e.setAttribute('aria-label','Bit '+(i+1)+' '+f[1]);
        e.value=b[f[0]]===undefined?'':String(b[f[0]]);
        if(f[0]==='d')e.addEventListener('change',function(){
          var d=Number(e.value);if(!d)return;
          var old=din(prev),now=din(d),l=tr.querySelector('[data-k="length"]'),fl=tr.querySelector('[data-k="flute"]');
          if(Number(l.value)===old[1]&&Number(fl.value)===old[2]){l.value=String(now[1]);fl.value=String(now[2]);changed();}
          prev=d;
        });
        td.appendChild(e);tr.appendChild(td);
      });
      ['hole','depth'].forEach(function(k){var td=document.createElement('td');td.setAttribute('data-out',k);td.textContent='—';tr.appendChild(td);});
      var td=document.createElement('td'),rm=document.createElement('button');
      rm.type='button';rm.className='di-remove';rm.textContent='×';rm.title='Remove bit';rm.setAttribute('aria-label','Remove bit '+(i+1));
      rm.disabled=list.length<=1;
      rm.addEventListener('click',function(){var a=bits();a.splice(i,1);setBits(a);changed();});
      td.appendChild(rm);tr.appendChild(td);body.appendChild(tr);
    });
    el('di-add').disabled=list.length>=60;
    el('di-count').textContent=list.length+' bits. Maximum 60.';
  }
  function notes(errors,warnings){
    var n=el('di-live-notes');n.replaceChildren();
    [['err',errors],['warn',warnings]].forEach(function(pair){(pair[1]||[]).forEach(function(m){var p=document.createElement('p');p.className='flash '+pair[0];p.textContent=m;n.appendChild(p);});});
  }
  function show(p){
    notes(p.errors,p.warnings);
    if(p.svg)el('di-svg').innerHTML=p.svg;
    if(p.side)el('di-side').innerHTML=p.side;
    if(p.rows!==undefined)document.querySelector('#di-spec tbody').innerHTML=p.rows;
    if(p.alts!==undefined)el('di-alts').innerHTML=p.alts;
    if(p.details){
      var rows=Array.from(body.querySelectorAll('tr'));
      var order=rows.map(function(tr,i){return {tr:tr,i:i,d:Number(tr.querySelector('[data-k="d"]').value),l:Number(tr.querySelector('[data-k="length"]').value)};});
      order.sort(function(a,b){return (a.d-b.d)||(a.l-b.l)||(a.i-b.i);});
      order.forEach(function(o,i){
        var d=p.details[i];
        o.tr.querySelector('[data-out="hole"]').textContent=d&&p.ok?d.hole:'—';
        o.tr.querySelector('[data-out="depth"]').textContent=d&&p.ok?d.depth:'—';
      });
    }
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
    if(rendered){el('di-render-img').style.opacity='.45';el('di-render-stale').hidden=false;}
    clearTimeout(timer);timer=setTimeout(refresh,250);
  }
  el('di-add').addEventListener('click',function(){
    var a=bits();if(a.length>=60)return;
    var max=a.reduce(function(m,b){return Math.max(m,Number(b.d)||0);},0);
    var d=Math.min(15,Math.round((max+.5)*100)/100),t=din(d);
    a.push({d:d,length:t[1],flute:t[2],comp:0});setBits(a);changed();
  });
  el('di-din').addEventListener('click',function(){
    setBits(bits().map(function(b){var t=din(Number(b.d));b.length=t[1];b.flute=t[2];return b;}));changed();
  });
  el('di-default').addEventListener('click',function(){
    setBits(data.defaults);field('row_split').value='9,8,8';changed();
  });
  el('di-fill').addEventListener('click',function(){
    var from=Number(el('di-from').value),to=Number(el('di-to').value),step=Number(el('di-step').value);
    var count=Math.floor((to-from)/step+1e-8)+1;
    if(!(from>=.5&&to<=15&&to>=from&&step>0&&count>=1&&count<=60)){notes(['Choose a range from 0.5 to 15 mm containing between 1 and 60 bits.'],[]);return;}
    var a=[];for(var i=0;i<count;i++){var d=Math.round((from+i*step)*100)/100,t=din(d);a.push({d:d,length:t[1],flute:t[2],comp:0});}
    setBits(a);if(a.length!==25)field('row_split').value='auto';changed();
  });
  el('di-auto-grid').addEventListener('click',function(){field('grid_x').value='0';field('grid_y').value='0';changed();});
  el('di-auto-rows').addEventListener('click',function(){field('row_split').value='auto';changed();});
  el('di-alts').addEventListener('click',function(e){
    var b=e.target.closest('.di-alt');if(!b)return;
    field('grid_x').value=b.getAttribute('data-x');field('grid_y').value=b.getAttribute('data-y');changed();
  });
  window.addEventListener('cad-bin-preview',function(e){
    if(!e.detail||!e.detail.preview)return;
    var img=el('di-render-img');img.hidden=false;img.style.opacity='1';
    img.src=e.detail.preview+(e.detail.preview.indexOf('?')>=0?'&':'?')+'t='+Date.now();
    el('di-render-stale').hidden=true;el('di-render-hint').hidden=true;rendered=true;
  });
  ['input','change'].forEach(function(type){
    form.addEventListener(type,function(e){
      var n=e.target&&e.target.name;
      if(!n||['project_slug','commit_message','visibility','revision_summary'].indexOf(n)>=0)return;
      changed();
    });
  });
  setBits(data.bits);show(data.payload);
})();
</script>
JS;
}

// Standalone regeneration of a saved project.
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (($argc ?? 0) < 3) {
        fwrite(STDERR, "Usage: php generate_drill_index.php generator-params.json output.json\n");
        exit(1);
    }
    $input=json_decode((string)file_get_contents($argv[1]),true);
    if(!is_array($input)){fwrite(STDERR,"Could not read parameters.\n");exit(1);}
    $result=cad_di_resolve($input);
    if(!$result['ok']){fwrite(STDERR,implode("\n",$result['errors'])."\n");exit(1);}
    if(file_put_contents($argv[2],cad_di_json($result['spec']))===false){fwrite(STDERR,"Could not write output.\n");exit(1);}
    echo cad_di_description($result['spec']),"\n";
}
