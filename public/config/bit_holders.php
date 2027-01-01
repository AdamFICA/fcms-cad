<?php
/**
 * Gridfinity angled 1/4" hex bit holder generator.
 *
 * Parametric SolidCraft JSON builder. Bits lean back, away from the user, so
 * long bits fit in short drawers. Each row sits on its own seat perpendicular
 * to the bit axis. The holder uses the standard Gridfinity foot profile
 * (0.8 + 1.8 + 2.15 mm, 4.75 mm feet, 42 mm pitch).
 *
 * Optional magnetic retention: one low-carbon steel strip per row, slid in from
 * the left side, with a disc magnet in a channel behind the strip.
 */

function cad_bit_defaults(): array {
    return [
        'grid_x' => 2, 'grid_y' => 2, 'angle' => 45.0, 'bit_preset' => '50', 'bit_length' => 50.0,
        'hex_af' => 6.35, 'fit_clearance' => 0.40, 'pocket_depth' => 12.0,
        'columns' => 0, 'rows' => 0, 'pitch_x' => 10.5, 'pitch_row' => 0.0, 'margin' => 3.0, 'staggered' => false,
        'wall' => 1.6, 'min_floor' => 1.6, 'end_wall' => 2.0,
        'magnetic' => true, 'strip_w' => 12.7, 'strip_t' => 1.5875, 'strip_clear' => 0.30,
        'magnet_d' => 6.35, 'magnet_t' => 3.175, 'magnet_clear' => 0.25, 'magnet_spacing' => 42.0, 'magnets_per_strip' => 0,
        'lip' => false, 'magnet_holes' => false, 'label' => true, 'label_text' => '1/4 HEX', 'label_depth' => 0.64,
        'height_units' => 0,
    ];
}

function cad_bit_presets(): array {
    return [
        '25' => ['label' => '25 mm insert bits', 'length' => 25.0],
        '50' => ['label' => '50 mm power bits', 'length' => 50.0],
        '65' => ['label' => '65 mm power bits', 'length' => 65.0],
        '90' => ['label' => '90 mm power bits', 'length' => 90.0],
        '150' => ['label' => '150 mm power bits', 'length' => 150.0],
        'custom' => ['label' => 'Custom length', 'length' => 50.0],
    ];
}

function cad_bit_num(mixed $v, float $default): float {
    if (is_string($v)) {
        $v = trim($v);
    }
    if ($v === null || $v === '' || !is_numeric($v)) {
        return $default;
    }
    return (float)$v;
}

function cad_bit_bool(array $in, string $key, bool $default): bool {
    if (!array_key_exists($key, $in)) {
        return $default;
    }
    $v = $in[$key];
    if (is_array($v)) {
        $v = end($v);
    }
    return !in_array((string)$v, ['0', '', 'false', 'off'], true);
}

function cad_bit_mm(float $v): string {
    $s = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    if ($s === '' || $s === '-0') {
        $s = '0';
    }
    return $s . ' mm';
}

function cad_bit_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

/**
 * @return array{ok:bool, errors:list<string>, warnings:list<string>, spec:array}
 */
/**
 * 2D convex polygon helpers in the YZ lean plane for exact inter-row clearance checks.
 */
function cad_bit_rect_local(float $my, float $mz, float $c, float $sn, float $a0, float $a1, float $t0, float $t1): array {
    return [
        [$my + $a0 * $c - $t0 * $sn, $mz - $a0 * $sn - $t0 * $c],
        [$my + $a1 * $c - $t0 * $sn, $mz - $a1 * $sn - $t0 * $c],
        [$my + $a1 * $c - $t1 * $sn, $mz - $a1 * $sn - $t1 * $c],
        [$my + $a0 * $c - $t1 * $sn, $mz - $a0 * $sn - $t1 * $c],
    ];
}

function cad_bit_poly_signed_area(array $p): float {
    $n = count($p);
    $a = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $j = ($i + 1) % $n;
        $a += $p[$i][0] * $p[$j][1] - $p[$j][0] * $p[$i][1];
    }
    return $a / 2.0;
}

function cad_bit_poly_overlap_area(array $subj, array $clip): float {
    $out = cad_bit_poly_signed_area($subj) < 0 ? array_reverse($subj) : $subj;
    $c = cad_bit_poly_signed_area($clip) < 0 ? array_reverse($clip) : $clip;
    $nc = count($c);
    for ($i = 0; $i < $nc && count($out) > 0; $i++) {
        [$ax, $ay] = $c[$i];
        [$bx, $by] = $c[($i + 1) % $nc];
        $ex = $bx - $ax;
        $ey = $by - $ay;
        $next = [];
        $no = count($out);
        for ($j = 0; $j < $no; $j++) {
            $cur = $out[$j];
            $prev = $out[($j + $no - 1) % $no];
            $cin = ($ex * ($cur[1] - $ay) - $ey * ($cur[0] - $ax)) >= -1e-12;
            $pin = ($ex * ($prev[1] - $ay) - $ey * ($prev[0] - $ax)) >= -1e-12;
            $intersect = function (array $p1, array $p2) use ($ax, $ay, $ex, $ey): array {
                $dx = $p2[0] - $p1[0];
                $dy = $p2[1] - $p1[1];
                $denom = $ex * $dy - $ey * $dx;
                if (abs($denom) < 1e-15) {
                    return $p1;
                }
                $t = ($ex * ($p1[1] - $ay) - $ey * ($p1[0] - $ax)) / -$denom;
                return [$p1[0] + $t * $dx, $p1[1] + $t * $dy];
            };
            if ($cin) {
                if (!$pin) {
                    $next[] = $intersect($prev, $cur);
                }
                $next[] = $cur;
            } elseif ($pin) {
                $next[] = $intersect($prev, $cur);
            }
        }
        $out = $next;
    }
    return count($out) >= 3 ? abs(cad_bit_poly_signed_area($out)) : 0.0;
}

function cad_bit_pt_seg_dist(array $p, array $a, array $b): float {
    $dx = $b[0] - $a[0];
    $dy = $b[1] - $a[1];
    $l2 = $dx * $dx + $dy * $dy;
    if ($l2 < 1e-15) {
        return hypot($p[0] - $a[0], $p[1] - $a[1]);
    }
    $t = max(0.0, min(1.0, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / $l2));
    return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
}

function cad_bit_poly_dist(array $p1, array $p2): float {
    if (cad_bit_poly_overlap_area($p1, $p2) > 1e-9) {
        return 0.0;
    }
    $d = INF;
    $n1 = count($p1);
    $n2 = count($p2);
    for ($i = 0; $i < $n1; $i++) {
        for ($j = 0; $j < $n2; $j++) {
            $dd = cad_bit_pt_seg_dist($p1[$i], $p2[$j], $p2[($j + 1) % $n2]);
            if ($dd < $d) {
                $d = $dd;
            }
        }
    }
    for ($i = 0; $i < $n2; $i++) {
        for ($j = 0; $j < $n1; $j++) {
            $dd = cad_bit_pt_seg_dist($p2[$i], $p1[$j], $p1[($j + 1) % $n1]);
            if ($dd < $d) {
                $d = $dd;
            }
        }
    }
    return $d;
}

/**
 * Compute the minimum horizontal row spacing (delta Y) so that:
 * - Every cavity (socket, strip slot, magnet pocket) stays at least $wall from
 *   every cavity of every other row (no overlap and full printable wall).
 * - Every strip slot and magnet pocket has zero intersection with every other
 *   row's full-length bit volume (with +0.3 mm radial clearance).
 */
function cad_bit_min_row_dy(
    float $c,
    float $sn,
    float $R,
    float $pd,
    float $bitLen,
    float $wall,
    bool $mag,
    float $slotA0,
    float $slotA1,
    float $slotT,
    float $magA,
    float $magPassW,
    float $magPassT
): float {
    $ok = function (float $dy) use ($c, $sn, $R, $pd, $bitLen, $wall, $mag, $slotA0, $slotA1, $slotT, $magA, $magPassW, $magPassT): bool {
        $mz = 30.0;
        $make = function (int $row) use ($dy, $mz, $c, $sn, $R, $pd, $bitLen, $mag, $slotA0, $slotA1, $slotT, $magA, $magPassW, $magPassT): array {
            $my = $row * $dy;
            $sock = cad_bit_rect_local($my, $mz, $c, $sn, -$R, $R, 0.0, $pd);
            $bit = cad_bit_rect_local($my, $mz, $c, $sn, -($R + 0.3), $R + 0.3, $pd - $bitLen, $pd);
            $cav = [$sock];
            $mags = [];
            if ($mag) {
                $slot = cad_bit_rect_local($my, $mz, $c, $sn, $slotA0, $slotA1, $pd, $pd + $slotT);
                $mp = cad_bit_rect_local($my, $mz, $c, $sn, $magA - $magPassW / 2.0, $magA + $magPassW / 2.0, $pd + $slotT, $pd + $slotT + $magPassT);
                $cav[] = $slot;
                $cav[] = $mp;
                $mags[] = $slot;
                $mags[] = $mp;
            }
            return ['bit' => $bit, 'cav' => $cav, 'mags' => $mags];
        };
        $f0 = $make(0);
        for ($k = 1; $k <= 4; $k++) {
            $fk = $make($k);
            foreach ($f0['cav'] as $p0) {
                foreach ($fk['cav'] as $pk) {
                    if (cad_bit_poly_dist($p0, $pk) < $wall - 1e-6) {
                        return false;
                    }
                }
            }
            foreach ($fk['mags'] as $pk) {
                if (cad_bit_poly_overlap_area($f0['bit'], $pk) > 1e-6) {
                    return false;
                }
            }
            foreach ($f0['mags'] as $p0) {
                if (cad_bit_poly_overlap_area($fk['bit'], $p0) > 1e-6) {
                    return false;
                }
            }
        }
        return true;
    };

    $lo = 2.0;
    $hi = 10.0;
    while (!$ok($hi) && $hi < 200.0) {
        $hi *= 1.5;
    }
    for ($it = 0; $it < 36; $it++) {
        $mid = ($lo + $hi) / 2.0;
        if ($ok($mid)) {
            $hi = $mid;
        } else {
            $lo = $mid;
        }
    }
    return ceil($hi * 100.0) / 100.0;
}

function cad_bit_resolve(array $in): array {
    $d = cad_bit_defaults();
    $errors = [];
    $warnings = [];
    $s = $d;

    $s['grid_x'] = (int)round(cad_bit_num($in['grid_x'] ?? null, (float)$d['grid_x']));
    $s['grid_y'] = (int)round(cad_bit_num($in['grid_y'] ?? null, (float)$d['grid_y']));
    $s['angle'] = cad_bit_num($in['angle'] ?? null, $d['angle']);
    $presets = cad_bit_presets();
    $bp = is_string($in['bit_preset'] ?? null) ? $in['bit_preset'] : '50';
    if (!isset($presets[$bp])) {
        $bp = '50';
    }
    $s['bit_preset'] = $bp;
    if ($bp === 'custom') {
        $s['bit_length'] = cad_bit_num($in['bit_length'] ?? null, 50.0);
    } else {
        $s['bit_length'] = (float)$presets[$bp]['length'];
        if (isset($in['bit_length']) && $in['bit_length'] !== '' && is_numeric($in['bit_length']) && abs((float)$in['bit_length'] - $s['bit_length']) > 0.01 && !isset($in['preset_lock'])) {
            // explicit custom length overrides preset only when preset is custom
        }
    }
    foreach (['hex_af', 'fit_clearance', 'pocket_depth', 'pitch_x', 'pitch_row', 'margin', 'strip_w', 'strip_t', 'strip_clear', 'magnet_d', 'magnet_t', 'magnet_clear', 'magnet_spacing', 'label_depth'] as $k) {
        $s[$k] = cad_bit_num($in[$k] ?? null, (float)$d[$k]);
    }
    $s['columns'] = (int)round(cad_bit_num($in['columns'] ?? null, 0));
    $s['rows'] = (int)round(cad_bit_num($in['rows'] ?? null, 0));
    $s['height_units'] = (int)round(cad_bit_num($in['height_units'] ?? null, 0));
    $s['magnets_per_strip'] = (int)round(cad_bit_num($in['magnets_per_strip'] ?? null, 0));
    $s['staggered'] = cad_bit_bool($in, 'staggered', false);
    $s['magnetic'] = cad_bit_bool($in, 'magnetic', true);
    $s['lip'] = cad_bit_bool($in, 'lip', false);
    $s['magnet_holes'] = cad_bit_bool($in, 'magnet_holes', false);
    $s['label'] = cad_bit_bool($in, 'label', true);
    $label = is_string($in['label_text'] ?? null) ? trim($in['label_text']) : $d['label_text'];
    $s['label_text'] = mb_substr(preg_replace('/[^A-Za-z0-9 \-\/\.]/', '', $label) ?? '', 0, 18);

    $checks = [
        'Grid width' => [$s['grid_x'], 1, 6],
        'Grid depth' => [$s['grid_y'], 1, 6],
        'Tilt angle' => [$s['angle'], 0, 75],
        'Bit length' => [$s['bit_length'], 10, 200],
        'Hex across flats' => [$s['hex_af'], 5.5, 8.0],
        'Fit clearance' => [$s['fit_clearance'], 0.0, 1.5],
        'Pocket depth' => [$s['pocket_depth'], 4, 40],
        'Column pitch' => [$s['pitch_x'], 7.5, 30],
        'Edge margin' => [$s['margin'], 1.0, 15],
        'Label depth' => [$s['label_depth'], 0.2, 1.6],
        'Strip width' => [$s['strip_w'], 6, 30],
        'Strip thickness' => [$s['strip_t'], 0.6, 4],
        'Strip clearance' => [$s['strip_clear'], 0.1, 1.0],
        'Magnet diameter' => [$s['magnet_d'], 3, 20],
        'Magnet thickness' => [$s['magnet_t'], 1, 8],
        'Magnet clearance' => [$s['magnet_clear'], 0.05, 1.0],
        'Magnet spacing' => [$s['magnet_spacing'], 20, 100],
    ];
    foreach ($checks as $name => [$v, $lo, $hi]) {
        if ($v < $lo || $v > $hi) {
            $errors[] = $name . ' must be between ' . $lo . ' and ' . $hi . '.';
        }
    }
    if ($s['columns'] < 0 || $s['columns'] > 30) {
        $errors[] = 'Columns must be 0 (auto) or between 1 and 30.';
    }
    if ($s['rows'] < 0 || $s['rows'] > 20) {
        $errors[] = 'Rows must be 0 (auto) or between 1 and 20.';
    }
    if ($s['magnets_per_strip'] < 0 || $s['magnets_per_strip'] > 20) {
        $errors[] = 'Magnets per strip override must be 0 (auto) or between 1 and 20.';
    }
    if ($s['pitch_row'] < 0 || $s['pitch_row'] > 60) {
        $errors[] = 'Row pitch must be 0 (auto) or up to 60 mm.';
    }
    if ($s['magnetic'] && $s['magnet_d'] + 2 * $s['magnet_clear'] >= $s['strip_w'] + 2 * $s['strip_clear'] - 1.0) {
        $errors[] = 'The magnet channel must be narrower than the steel strip slot so the strip rests on the shoulders.';
    }
    if ($s['lip'] && abs($s['angle']) > 0.01) {
        $warnings[] = 'A stacking lip only stacks when the bits are vertical, so it is omitted while the tilt is not 0°.';
        $s['lip'] = false;
    }

    $th = deg2rad($s['angle']);
    $s['th'] = $th;
    $gx = max(1, $s['grid_x']);
    $gy = max(1, $s['grid_y']);
    $W = $gx * 42 - 0.5;
    $D = $gy * 42 - 0.5;
    $s['W'] = $W;
    $s['D'] = $D;
    $s['yf'] = -$D / 2;
    $s['yb'] = $D / 2;
    $af = $s['hex_af'] + $s['fit_clearance'];
    $s['af'] = $af;
    $R = $af / sqrt(3);
    $s['R'] = $R;
    $foot = 4.75;
    $s['foot'] = $foot;
    $mag = $s['magnetic'];
    $cs = $s['strip_clear'];
    $slotW = $s['strip_w'] + 2 * $cs;
    $slotT = $s['strip_t'] + $cs;
    $s['slot_w'] = $slotW;
    $s['slot_t'] = $slotT;
    $magPassW = $s['magnet_d'] + 2 * $s['magnet_clear'];
    $magPassT = $s['magnet_t'] + $s['magnet_clear'];
    $s['mag_pass_w'] = $magPassW;
    $s['mag_pass_t'] = $magPassT;
    $pd = $s['pocket_depth'];
    $stack = $pd + ($mag ? $slotT + $magPassT : 0.0);
    $s['stack'] = $stack;

    $c = cos($th);
    $sn = sin($th);
    $slopeLen = $D / max($c, 1e-6);
    $s['slope_len'] = $slopeLen;
    // Pick optimal steel-strip offset along the row seat (a-axis):
    // Centered by default; when tilted, test shifting the strip downhill (+a) so its
    // uphill edge still covers 100% of the hex socket (-R - 0.1) while keeping a
    // solid shoulder for the magnet. Use whichever gives the tighter safe row pitch.
    $slotA0 = -$slotW / 2.0;
    $slotA1 = $slotW / 2.0;
    $magA = 0.0;
    $dyMin = cad_bit_min_row_dy($c, $sn, $R, $pd, $s['bit_length'], $s['wall'], $mag, $slotA0, $slotA1, $slotT, $magA, $magPassW, $magPassT);
    if ($mag && $th > deg2rad(1)) {
        $candA0 = max(-$slotW / 2.0, -($R + 0.1));
        $candA1 = $candA0 + $slotW;
        $minShoulder = min(0.9, max(0.25, ($slotW - $magPassW) / 2.0));
        $candMagA = max(0.0, $candA0 + $minShoulder + $magPassW / 2.0);
        if ($candMagA + $magPassW / 2.0 > $candA1 - $minShoulder) {
            $candMagA = ($candA0 + $candA1) / 2.0;
        }
        $dyShifted = cad_bit_min_row_dy($c, $sn, $R, $pd, $s['bit_length'], $s['wall'], true, $candA0, $candA1, $slotT, $candMagA, $magPassW, $magPassT);
        if ($dyShifted < $dyMin - 0.05) {
            $slotA0 = $candA0;
            $slotA1 = $candA1;
            $magA = $candMagA;
            $dyMin = $dyShifted;
        }
    }
    $s['slot_a0'] = round($slotA0, 4);
    $s['slot_a1'] = round($slotA1, 4);
    $s['mag_a'] = round($magA, 4);

    $rowFeatureHalf = max($R, $mag ? max(abs($slotA0), abs($slotA1)) : 0.0);
    $pitchRowMin = $dyMin / max($c, 1e-6);
    if ($s['pitch_row'] > 0) {
        if ($s['pitch_row'] < $pitchRowMin - 0.01) {
            $warnings[] = 'Row pitch was increased from ' . cad_bit_fmt($s['pitch_row'], 2) . ' mm to ' . cad_bit_fmt($pitchRowMin, 2) . ' mm so neighboring sockets and steel-strip slots do not overlap.';
            $pitchRow = $pitchRowMin;
        } else {
            $pitchRow = $s['pitch_row'];
        }
    } else {
        $pitchRow = $pitchRowMin;
    }
    $s['pitch_row_used'] = $pitchRow;
    $s['dy_row_used'] = $pitchRow * $c;
    $m = $s['margin'];
    $pitchX = $s['pitch_x'];
    $hexHalfX = $af / 2;
    $availx = $W - 2 * $m - 2 * $hexHalfX;
    $maxCols = $availx >= -1e-6 ? 1 + (int)floor($availx / $pitchX + 1e-6) : 0;
    $cols = $s['columns'] > 0 ? $s['columns'] : $maxCols;
    $s['max_cols'] = $maxCols;

    // Exact front (-Y) and back (+Y) wall bounds for all cavities of the first/last row.
    $minYOff = -$R * $c - $pd * $sn;
    $maxYOff = $R * $c;
    if ($mag) {
        $minYOff = min(
            $minYOff,
            $slotA0 * $c - ($pd + $slotT) * $sn,
            ($magA - $magPassW / 2.0) * $c - $stack * $sn
        );
        $maxYOff = max(
            $maxYOff,
            $slotA1 * $c - $pd * $sn,
            ($magA + $magPassW / 2.0) * $c - ($pd + $slotT) * $sn
        );
    }
    $y0Min = max($s['yf'] + $s['wall'] - $minYOff, $s['yf'] + $m + $R * $c);
    $yMaxAllowed = min($s['yb'] - $m - $R * $c, $s['yb'] - $s['wall'] - $maxYOff);
    $sMin = ($y0Min - $s['yf']) / max($c, 1e-6);
    $sMax = ($yMaxAllowed - $s['yf']) / max($c, 1e-6);
    $maxRows = $sMax >= $sMin ? 1 + (int)floor(($sMax - $sMin) / $pitchRow + 1e-6) : 0;
    $rows = $s['rows'] > 0 ? $s['rows'] : $maxRows;
    $s['max_rows'] = $maxRows;
    $fitRows = $sMax >= $sMin ? 1 + (int)floor(($sMax - $sMin) / $pitchRow + 1e-6) : 0;
    $s['fit_rows'] = $fitRows;
    $s['s_min'] = $sMin;
    $s['s_max'] = $sMax;
    if ($s['rows'] <= 0) {
        $rows = min($rows, max($fitRows, 0));
    } elseif ($fitRows >= 1 && $rows > $fitRows && $s['rows'] > 0) {
        $warnings[] = 'Only ' . $fitRows . ' row' . ($fitRows === 1 ? '' : 's') . ' fit with the steel-strip slots inside the walls, so the row count was reduced from ' . $rows . '.';
        $rows = $fitRows;
    }
    if ($rows < 1 || $cols < 1) {
        $errors[] = 'This grid is too small for even one bit socket at the current angle, pocket and strip sizes.';
        $rows = max(1, $rows);
        $cols = max(1, $cols);
    }
    // Place the rows as far toward the front as the front wall and strip slot allow,
    // so the tilted bit tips stay as far inside the back of the footprint as possible.
    $s0 = $sMin;
    $rbTip = $s['hex_af'] / sqrt(3);
    $exposedTip = max(0.0, $s['bit_length'] - $pd);
    $tipBack = function (float $sr) use ($s, $c, $sn, $exposedTip, $rbTip): float {
        $my = $s['yf'] + $sr * $c;
        return $my + $exposedTip * $sn + $rbTip * $c;
    };
    $tipLimit = $s['yb'] - 0.2;
    $tipRows = 0;
    for ($i = 0; $i < max(1, $rows); $i++) {
        $sr = $s0 + $i * $pitchRow;
        if ($sr > $sMax + 0.05) {
            break;
        }
        if ($tipBack($sr) <= $tipLimit + 1e-6) {
            $tipRows = $i + 1;
        } else {
            break;
        }
    }
    $s['tip_rows'] = $tipRows;
    if ($tipRows >= 1 && $rows > $tipRows) {
        if ($s['rows'] > 0) {
            $warnings[] = 'The row count was reduced from ' . $rows . ' to ' . $tipRows . ' so the tilted bit tips stay inside the back of the footprint.';
        }
        $rows = $tipRows;
    }
    if ($tipRows < 1) {
        // Keep only the front row so the overhang past the back is as small as possible.
        $rows = 1;
        $advice = cad_bit_fit_advice($s, $sMin, $exposedTip, $rbTip);
        $warnings[] = 'Even the front row of bits extends past the back of the bin footprint.' . ($advice !== '' ? ' ' . $advice : '');
    }
    $rowS = [];
    for ($i = 0; $i < $rows; $i++) {
        $rowS[] = $s0 + $i * $pitchRow;
    }
    $s['row_s'] = $rowS;
    $s['rows_used'] = $rows;
    $s['cols_used'] = $cols;

    $floorMin = $foot + $s['min_floor'];
    $minZOff = -$R * $sn - $pd * $c;
    if ($mag) {
        $minZOff = min(
            $minZOff,
            -$slotA1 * $sn - ($pd + $slotT) * $c,
            -($magA + $magPassW / 2.0) * $sn - $stack * $c
        );
    }
    $zminC = $floorMin - $minZOff;
    $rbBit = $s['hex_af'] / sqrt(3);
    $gap = 1.0;
    $zc = [];
    foreach ($rowS as $j => $sr) {
        $z = $zminC;
        if ($j > 0) {
            $ds = $sr - $rowS[$j - 1];
            $half = $ds / 2;
            $axisRise = $th > 1e-6 ? ($half * $c) / tan($th) : 1e9;
            $allowed = $zc[$j - 1] + $axisRise - $half * $sn - $rbBit * $sn - $gap;
            $z = max($zminC, min($zc[$j - 1], $allowed));
        }
        $zc[] = $z;
    }
    $s['zc'] = $zc;

    $seatHalf = $rowFeatureHalf + 0.8;
    $prof = [];
    foreach ($rowS as $j => $sr) {
        $a0 = $j === 0 ? 0.0 : ($rowS[$j - 1] + $sr) / 2;
        $a1 = $j === $rows - 1 ? $slopeLen : ($th > deg2rad(45) ? min(($sr + $rowS[$j + 1]) / 2, $sr + $R + 0.4) : ($sr + $rowS[$j + 1]) / 2);
        foreach ([$a0, $a1] as $a) {
            $y = $s['yf'] + $a * $c;
            $z = $zc[$j] - ($a - $sr) * $sn;
            $prof[] = [$y, $z];
        }
    }
    if ($th > deg2rad(1) && count($rowS) > 1) {
        $pts = $prof;
        $out = [$pts[0]];
        $k = 1;
        $n = count($pts);
        while ($k < $n) {
            $out[] = $pts[$k];
            if ($k + 1 < $n) {
                [$yb0, $zb0] = $pts[$k];
                [$yn, $zn] = $pts[$k + 1];
                $done = false;
                if (abs($yn - $yb0) < 1e-6 && $zn > $zb0 + 1e-6 && $k + 2 < $n) {
                    [$y2, $z2] = $pts[$k + 2];
                    $dy = $y2 - $yn;
                    $dz = $z2 - $zn;
                    $det = $sn * $dz - $c * $dy;
                    if (abs($det) > 1e-9) {
                        $t = (($yn - $yb0) * $dz - ($zn - $zb0) * $dy) / $det;
                        $yi = $yb0 + $t * $sn;
                        $zi = $zb0 + $t * $c;
                        if ($t > 0 && $zi < $zn - 0.2) {
                            $out[] = [$yi, $zi];
                            $k += 2;
                            $done = true;
                        }
                    }
                }
                if (!$done) {
                    $out[] = $pts[$k + 1];
                    $k += 2;
                }
            } else {
                $k += 1;
            }
        }
        $prof = $out;
    }
    // Shape both ends relative to the bit lean direction (+Y):
    // - Front end (-Y): bits lean away from this wall, so cap Row 0 horizontally
    //   at the sawtooth peak height (or above Row 0's steel-strip slot + wall)
    //   instead of extending Row 0's slope up into a tall unused spike.
    // - Back end (+Y): bits lean toward this wall, so stop the last row's terrace
    //   just past its socket rim and rise parallel to the bit axis ([+sin, +cos])
    //   to form a backing wedge with a flat top landing at the back wall.
    $floorZ = $foot + $s['min_floor'];
    if ($th > deg2rad(1) && count($prof) >= 2) {
        // 1) Front end (-Y) cap
        $zFront = $zc[0];
        if ($mag) {
            $zSlotTop = $zc[0] - $slotA0 * $sn - $pd * $c;
            $zFront = max($zFront, $zSlotTop + $s['wall']);
        }
        $zFrontNatural = $prof[0][1];
        if ($zFront < $zFrontNatural - 0.05) {
            $aFront = max(0.0, $rowS[0] - ($zFront - $zc[0]) / max($sn, 1e-6));
            $yFrontMeet = $s['yf'] + $aFront * $c;
            if ($yFrontMeet > $s['yf'] + 0.05 && $yFrontMeet < $prof[1][0] - 0.05) {
                $prof[0] = [$yFrontMeet, $zFront];
                array_unshift($prof, [$s['yf'], $zFront]);
            } else {
                $prof[0] = [$s['yf'], $zFront];
            }
        }

        // 2) Back end (+Y) support wedge
        $lastIdx = $rows - 1;
        $srLast = $rowS[$lastIdx];
        $mzLast = $zc[$lastIdx];
        $aBackMax = $srLast + max(0.0, ($mzLast - $floorZ) / max($sn, 1e-6));
        $aBack = min($slopeLen, $aBackMax, $srLast + $R + 0.4);
        $yVal = $s['yf'] + $aBack * $c;
        $zVal = $mzLast - ($aBack - $srLast) * $sn;
        $prevPt = $prof[count($prof) - 2];
        if ($yVal > $prevPt[0] + 0.05 && $yVal < $s['yb'] - 0.5) {
            $availY = $s['yb'] - $yVal;
            $backFlat = min(2.0, $availY * 0.25);
            $yRampEnd = $s['yb'] - $backFlat;
            $zNatural = $zVal + max(0.0, $yRampEnd - $yVal) * ($c / max($sn, 1e-6));
            $exposedBack = max(0.0, $s['bit_length'] - $pd);
            $zCap = min(
                $mzLast + max(0.0, $exposedBack * $c * 0.65),
                $mzLast + max(0.0, $exposedBack * $c - 4.0),
                56.0
            );
            $zCap = max($zCap, $zVal);
            if ($zNatural > $zCap + 0.05) {
                $zTop = $zCap;
                $yTop = min($yRampEnd, $yVal + ($zTop - $zVal) * ($sn / max($c, 1e-6)));
            } else {
                $zTop = $zNatural;
                $yTop = $yRampEnd;
            }
            array_pop($prof);
            $prof[] = [$yVal, $zVal];
            if ($zTop > $zVal + 0.05 && $yTop > $yVal + 0.05) {
                $prof[] = [$yTop, $zTop];
            }
            $prof[] = [$s['yb'], $zTop];
        }
    }

    // Dropping rear rows can leave the last seat sloping below the base.
    // Stop that slope at the minimum floor and run flat to the back wall.
    if ($prof && $prof[count($prof) - 1][1] < $floorZ - 1e-6) {
        $clipped = [];
        $hit = false;
        for ($i = 0; $i < count($prof); $i++) {
            [$y, $z] = $prof[$i];
            if ($z >= $floorZ - 1e-6) {
                $clipped[] = [$y, $z];
                continue;
            }
            if ($i > 0) {
                [$yp, $zp] = $prof[$i - 1];
                if ($zp > $floorZ + 1e-6 && abs($z - $zp) > 1e-9) {
                    $u = ($zp - $floorZ) / ($zp - $z);
                    $clipped[] = [$yp + $u * ($y - $yp), $floorZ];
                }
            }
            $hit = true;
            break;
        }
        if ($hit) {
            $clipped[] = [$s['yb'], $floorZ];
            $prof = $clipped;
        }
    }
    // The sawtooth valley in front of every row behind the first follows the
    // bit-axis direction and cuts off that row's front lip. The pocket is cut
    // perpendicular to the seat, so the missing lip leaves only the lower part
    // of the front wall. Raise a lip in front of every row, including the first,
    // up to the seat plane at the front of the hex, plus a short flat so the
    // lip has thickness. The pocket mouth stays on the seat, so the set pocket
    // depth is the usable full-size hex depth on every row.
    if ($th > deg2rad(1) && $prof && count($rowS) >= 1) {
        $lipExtra = 1.6;
        $seatPt = function (float $sr, float $zcRow, float $a) use ($s, $c, $sn): array {
            return [$s['yf'] + $a * $c, $zcRow - ($a - $sr) * $sn];
        };
        $rebuilt = [];
        $frontLip0 = $seatPt($rowS[0], $zc[0], $rowS[0] - $R - $lipExtra);
        if ($frontLip0[0] < $s['yf'] + 0.2) {
            $frontLip0 = [$s['yf'], $frontLip0[1]];
        }
        $rebuilt[] = [$s['yf'], $frontLip0[1]];
        if ($frontLip0[0] > $s['yf'] + 0.05) {
            $rebuilt[] = $frontLip0;
        }
        $rebuilt[] = $seatPt($rowS[0], $zc[0], $rowS[0] - $R);
        $rebuilt[] = $seatPt($rowS[0], $zc[0], $rowS[0]);
        $lastIdx = count($rowS) - 1;
        for ($j = 1; $j <= $lastIdx; $j++) {
            $rebuilt[] = $seatPt($rowS[$j - 1], $zc[$j - 1], $rowS[$j - 1] + $R);
            $ext = $seatPt($rowS[$j], $zc[$j], $rowS[$j] - $R - $lipExtra);
            $prevBack = $rebuilt[count($rebuilt) - 1];
            if ($ext[0] > $prevBack[0] + 0.05) {
                $rebuilt[] = $ext;
            }
            $rebuilt[] = $seatPt($rowS[$j], $zc[$j], $rowS[$j] - $R);
            $rebuilt[] = $seatPt($rowS[$j], $zc[$j], $rowS[$j]);
        }
        $lastCenterY = $s['yf'] + $rowS[$lastIdx] * $c;
        $tail = [];
        $seen = false;
        foreach ($prof as $pt) {
            if (!$seen) {
                if (abs($pt[0] - $lastCenterY) < 0.05) {
                    $seen = true;
                }
                continue;
            }
            $tail[] = $pt;
        }
        if (!$tail) {
            $tail[] = $seatPt($rowS[$lastIdx], $zc[$lastIdx], $rowS[$lastIdx] + $R);
            $tail[] = [$s['yb'], $tail[0][1]];
        }
        foreach ($tail as $pt) {
            $rebuilt[] = $pt;
        }
        $prof = $rebuilt;
    }

    $s['prof'] = $prof;
    $s['zf'] = $prof ? $prof[0][1] : $foot + 10;
    $s['zb'] = $prof ? $prof[count($prof) - 1][1] : $foot + 10;

    $pockets = [];
    $colsEven = $cols;
    $colsOdd = $cols;
    $pitchXUsed = $pitchX;
    $staggerActive = false;
    $evenShift = 0.0;
    $oddShift = 0.0;
    if ($s['staggered'] && $rows > 1) {
        // Keep the full column count on every row with an exact half-pitch offset (+/-pitch/4):
        // 1) Try within the requested side margin at full pitch.
        // 2) Trim side margins down to the minimum printable wall (>= 1.6 mm) at full pitch.
        // 3) Slightly tighten column pitch down to >= af + 1.6 mm between pockets.
        // 4) Only drop odd rows to cols-1 if even minimum wall + minimum pitch cannot fit.
        $hexBoundX = max($hexHalfX, $R);
        $minSideWall = max(1.6, $s['wall']);
        $maxCenterMargin = $W / 2 - $m - $hexBoundX;
        $maxCenterTrim = $W / 2 - $minSideWall - $hexBoundX;
        $sameCountHalf = ($cols - 1) * $pitchX / 2 + $pitchX / 4;
        $minPitchStag = max(7.5, $af + 1.6);
        $stagUnits = $cols > 1 ? ($cols - 0.5) : 0.5;
        $maxPitchTrim = $maxCenterTrim > 0 ? (2.0 * $maxCenterTrim) / $stagUnits : 0.0;

        if ($sameCountHalf <= $maxCenterMargin + 1e-6) {
            $evenShift = -$pitchXUsed / 4;
            $oddShift = $pitchXUsed / 4;
            $staggerActive = true;
        } elseif ($sameCountHalf <= $maxCenterTrim + 1e-6) {
            $evenShift = -$pitchXUsed / 4;
            $oddShift = $pitchXUsed / 4;
            $staggerActive = true;
        } elseif ($maxPitchTrim >= $minPitchStag - 1e-6 && $maxPitchTrim < $pitchX) {
            $pitchXUsed = round($maxPitchTrim, 3);
            $evenShift = -$pitchXUsed / 4;
            $oddShift = $pitchXUsed / 4;
            $staggerActive = true;
            $warnings[] = 'Column pitch was tightened from ' . cad_bit_fmt($pitchX) . ' to ' . cad_bit_fmt($pitchXUsed) . ' mm (with trimmed side margins) so every staggered row keeps all ' . $cols . ' bits.';
        } elseif ($cols > 1) {
            $colsOdd = $cols - 1;
            $staggerActive = true;
            $warnings[] = 'Even with minimum side walls and ' . cad_bit_fmt($minPitchStag) . ' mm pitch, ' . $cols . ' staggered bits do not fit inside ' . cad_bit_fmt($W) . ' mm, so odd rows were reduced to ' . $colsOdd . ' bits.';
        } else {
            $warnings[] = 'Staggered rows would run into the side walls, so those rows are not shifted.';
        }
    }
    $s['pitch_x_used'] = $pitchXUsed;
    foreach ($rowS as $j => $sr) {
        $isOdd = ($j % 2 === 1);
        $ncol = $isOdd ? $colsOdd : $colsEven;
        $shift = $isOdd ? $oddShift : $evenShift;
        $spanx = ($ncol - 1) * $pitchXUsed;
        for ($i = 0; $i < $ncol; $i++) {
            $x = -$spanx / 2 + $i * $pitchXUsed + $shift;
            $pockets[] = [$x, $sr, $j];
        }
    }
    $s['cols_even_used'] = $colsEven;
    $s['cols_odd_used'] = $colsOdd;
    $s['stagger_active'] = $staggerActive;
    $s['pockets'] = $pockets;
    $s['count'] = count($pockets);

    $L = $s['bit_length'];
    $exposed = max(0.0, $L - $pd);
    if ($L <= $pd) {
        $warnings[] = 'The bit is not longer than the pocket, so it will not reach the bottom of the socket and may not touch the steel strip.';
    }
    $tipY = [];
    $tipZ = [];
    foreach ($pockets as [$x, $sr, $j]) {
        $my = $s['yf'] + $sr * $c;
        $mz = $zc[$j];
        $tipY[] = $my + $exposed * $sn;
        $tipZ[] = $mz + $exposed * $c;
    }
    $s['bit_top'] = $tipZ ? max($tipZ) + $rbBit * $sn : $s['zf'];
    $lipAdd = ($s['lip'] && abs($s['angle']) < 0.01) ? 3.8 : 0.0;
    $s['bin_top'] = ($prof ? max(array_map(fn($p) => $p[1], $prof)) : $s['zf']) + $lipAdd;
    if ($s['height_units'] > 0) {
        $want = $s['height_units'] * 7.0;
        if ($want > $s['bin_top']) {
            $warnings[] = 'Height units set a minimum bin height of ' . cad_bit_fmt($want) . ' mm, but the terraces are sized by the sockets. The computed bin height is ' . cad_bit_fmt($s['bin_top']) . ' mm.';
        }
    }
    $s['total_top'] = max($s['bit_top'], $s['bin_top']);
    $s['tip_overhang'] = $tipY ? max($tipY) - $s['yb'] : 0.0;
    $s['drawer_clear'] = 58.4 - $s['total_top'];
    $s['fits_drawer'] = $s['drawer_clear'] >= 0;
    if (!$s['fits_drawer']) {
        $warnings[] = 'With the bits seated, the holder reaches ' . cad_bit_fmt($s['total_top']) . ' mm, which is ' . cad_bit_fmt(-$s['drawer_clear']) . ' mm above the 58.4 mm PACKOUT 4-drawer interior.';
    }
    if ($s['tip_overhang'] > 0.05 && (int)($s['tip_rows'] ?? 0) >= 1) {
        $warnings[] = 'Bit tips extend ' . cad_bit_fmt($s['tip_overhang']) . ' mm past the back of the bin footprint.';
    }
    if ($s['angle'] > 50) {
        $warnings[] = 'Above about 50° the upper wall of each angled socket overhangs more than 45°, so it may need support or print rough with a 0.8 mm nozzle.';
    }
    if ($W > 256 || $D > 256) {
        $errors[] = 'The bin is larger than the 256 mm X2D bed.';
    }
    $s['strip_len'] = $W - $s['end_wall'] - 0.5;
    $stripX0 = -$W / 2 + 0.5;
    $stripX1 = $stripX0 + $s['strip_len'];
    $s['strip_x0'] = $stripX0;
    $s['strip_x1'] = $stripX1;
    $rowsWithBits = [];
    foreach ($pockets as [$px, $psr, $pj]) {
        $rowsWithBits[$pj][] = $px;
    }
    ksort($rowsWithBits);
    $magnetRows = [];
    $totalMagnets = 0;
    if ($mag) {
        $magR = $magPassW / 2;
        $minX = max(-$W / 2 + $s['end_wall'] + $magR, $stripX0 + 1.5 + $magR);
        $maxX = $stripX1 - 1.5 - $magR;
        $minPitch = $magPassW + 1.5;
        $override = (int)$s['magnets_per_strip'];
        foreach ($rowsWithBits as $rj => $rxs) {
            if ($maxX < $minX) {
                $mxs = [round(($stripX0 + $stripX1) / 2, 4)];
            } else {
                $xL = max($minX, min($maxX, min($rxs)));
                $xR = max($minX, min($maxX, max($rxs)));
                if ($xR < $xL) {
                    $mid = ($xL + $xR) / 2;
                    $xL = $mid;
                    $xR = $mid;
                }
                $span = $xR - $xL;
                if ($override === 1) {
                    $mxs = [round(($xL + $xR) / 2, 4)];
                } else {
                    $mxs = cad_bit_inset_magnets($rxs, (float)$pitchXUsed, (float)$s['magnet_spacing'], $override, (float)$minX, (float)$maxX, (float)$minPitch);
                }
            }
            $magnetRows[$rj] = $mxs;
            $totalMagnets += count($mxs);
        }
    }
    $s['magnet_rows'] = $magnetRows;
    $s['strip_count'] = $mag ? count($rowsWithBits) : 0;
    $s['magnet_count'] = $totalMagnets;
    $perRowCounts = array_map('count', $magnetRows);
    $s['magnets_per_row_min'] = $perRowCounts ? min($perRowCounts) : 0;
    $s['magnets_per_row_max'] = $perRowCounts ? max($perRowCounts) : 0;
    $s['exposed'] = $exposed;
    return ['ok' => !$errors, 'errors' => $errors, 'warnings' => array_values(array_unique($warnings)), 'spec' => $s];
}


/** Center magnets in equal segments of a bit row, then snap them to interior bits. */
function cad_bit_inset_magnets(array $bits, float $pitch, float $spacing, int $override, float $minX, float $maxX, float $minPitch): array {
    $bits = array_values(array_map('floatval', $bits));
    sort($bits, SORT_NUMERIC);
    $nb = count($bits);
    $left = $bits[0] - $pitch / 2;
    $length = $nb * $pitch;

    // Keep magnets at least one bit in from either end whenever the row allows it.
    $allowed = $nb >= 3 ? array_slice($bits, 1, $nb - 2) : $bits;
    $candidates = [];
    foreach ($allowed as $x) {
        $cx = round(max($minX, min($maxX, $x)), 4);
        if (!$candidates || $cx > $candidates[count($candidates) - 1]) {
            $candidates[] = $cx;
        }
    }
    $m = count($candidates);

    // Largest set that keeps the minimum separation between magnet pockets.
    $capacity = 1;
    $last = $candidates[0];
    for ($i = 1; $i < $m; $i++) {
        if ($candidates[$i] - $last >= $minPitch - 1e-6) {
            $capacity++;
            $last = $candidates[$i];
        }
    }

    $ratio = ceil($length / max($spacing, 1.0) - 1e-6);
    $want = $override > 1 ? $override : max(1, (int)min($capacity, $ratio));
    // Drop magnets that cannot fit, and redistribute the remaining ones over the row.
    $n = max(1, min($want, $capacity));
    $ideal = [];
    for ($i = 0; $i < $n; $i++) {
        $ideal[] = $left + ($i + 0.5) * $length / $n;
    }

    // Choose distinct, ordered bits closest to the ideal positions. When two magnets
    // would land on the same bit (or too close together), this nudges them apart.
    $cost = [];
    $prev = [];
    for ($k = 0; $k < $n; $k++) {
        $cost[$k] = array_fill(0, $m, INF);
        $prev[$k] = array_fill(0, $m, -1);
        $scan = 0;
        $best = INF;
        $bestIndex = -1;
        for ($i = 0; $i < $m; $i++) {
            $delta = $candidates[$i] - $ideal[$k];
            if ($k === 0) {
                $cost[$k][$i] = $delta * $delta;
                continue;
            }
            while ($scan < $i && $candidates[$i] - $candidates[$scan] >= $minPitch - 1e-6) {
                if ($cost[$k - 1][$scan] < $best - 1e-9) {
                    $best = $cost[$k - 1][$scan];
                    $bestIndex = $scan;
                }
                $scan++;
            }
            if ($bestIndex >= 0) {
                $cost[$k][$i] = $best + $delta * $delta;
                $prev[$k][$i] = $bestIndex;
            }
        }
    }
    $end = 0;
    for ($i = 1; $i < $m; $i++) {
        if ($cost[$n - 1][$i] < $cost[$n - 1][$end] - 1e-9) {
            $end = $i;
        }
    }
    $out = [];
    for ($k = $n - 1; $k >= 0; $k--) {
        array_unshift($out, $candidates[$end]);
        $end = $prev[$k][$end];
    }
    return $out;
}

/** Suggest the smallest change that keeps the front row of bit tips inside the footprint. */
function cad_bit_fit_advice(array $s, float $sMin, float $exposed, float $rbTip): string {
    $fits = function (int $gy, float $angle, float $length) use ($s): bool {
        $th = deg2rad($angle);
        $c = cos($th);
        $sn = sin($th);
        $D = $gy * 42 - 0.5;
        $mag = $s['magnetic'];
        $stack = $s['pocket_depth'] + ($mag ? $s['slot_t'] + $s['mag_pass_t'] : 0.0);
        $slotHalf = $mag ? $s['slot_w'] / 2 : $s['R'];
        $rowFeatureHalf = max($s['R'], $mag ? $s['slot_w'] / 2 : 0.0);
        $front = (($stack * $sn + $s['wall']) / max($c, 1e-6)) + $slotHalf;
        $front = max($front, $s['margin'] + $rowFeatureHalf);
        $slopeLen = $D / max($c, 1e-6);
        $back = $slopeLen - $s['margin'] - $rowFeatureHalf;
        if ($back < $front - 0.05) {
            return false;
        }
        $exposed = max(0.0, $length - $s['pocket_depth']);
        $rb = $s['hex_af'] / sqrt(3);
        $tip = -$D / 2 + $front * $c + $exposed * $sn + $rb * $c;
        return $tip <= $D / 2 - 0.2;
    };
    $parts = [];
    for ($gy = $s['grid_y'] + 1; $gy <= 6; $gy++) {
        if ($fits($gy, $s['angle'], $s['bit_length'])) {
            $parts[] = 'Increase depth to ' . $gy . ' units';
            break;
        }
    }
    $bestAngle = null;
    for ($a = $s['angle'] - 1; $a >= 0; $a -= 1) {
        if ($fits((int)$s['grid_y'], $a, $s['bit_length'])) {
            $bestAngle = $a;
            break;
        }
    }
    if ($bestAngle !== null) {
        $parts[] = 'reduce angle to ≤ ' . cad_bit_fmt($bestAngle, 0) . '°';
    }
    $bestLen = null;
    for ($L = $s['bit_length'] - 1; $L >= 10; $L -= 1) {
        if ($fits((int)$s['grid_y'], $s['angle'], $L)) {
            $bestLen = $L;
            break;
        }
    }
    if ($bestLen !== null) {
        $parts[] = 'use bits ≤ ' . cad_bit_fmt($bestLen, 0) . ' mm';
    }
    if (!$parts) {
        return 'Increase the grid depth, reduce the tilt, or use shorter bits.';
    }
    $text = implode(', or ', $parts);
    return ucfirst($text) . '.';
}

function cad_bit_script(array $s): array {
    $cmds = [];
    $add = function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_bit_mm';
    $th = $s['th'];
    $W = $s['W'];
    $D = $s['D'];
    $foot = $s['foot'];
    $gx = $s['grid_x'];
    $gy = $s['grid_y'];
    $body = 'BitHolder';
    $yf = $s['yf'];
    $yb = $s['yb'];
    $zb = $s['zb'];
    $zf = $s['zf'];

    $params = [
        'grid_x' => (string)$gx,
        'grid_y' => (string)$gy,
        'tilt_angle' => cad_bit_fmt($s['angle'], 2) . ' deg',
        'bit_length' => $mm($s['bit_length']),
        'hex_across_flats' => $mm($s['af']),
        'pocket_depth' => $mm($s['pocket_depth']),
    ];
    foreach ($params as $k => $v) {
        $add('parameters.add', ['name' => $k, 'expression' => $v, 'unit' => str_contains((string)$v, 'deg') ? 'deg' : (str_contains((string)$v, 'mm') ? 'mm' : '')]);
    }

    $add('sketch.create', ['plane' => 'YZ', 'name' => 'BodyProfile']);
    $pts = [[$yf, $foot - 0.01], [$yb, $foot - 0.01], [$yb, $zb]];
    $rev = array_reverse($s['prof']);
    foreach ($rev as $p) {
        $pts[] = [$p[0], $p[1]];
    }
    $clean = [];
    foreach ($pts as $p) {
        if (!$clean || abs($clean[count($clean) - 1][0] - $p[0]) > 1e-6 || abs($clean[count($clean) - 1][1] - $p[1]) > 1e-6) {
            $clean[] = $p;
        }
    }
    if (count($clean) > 1 && abs($clean[0][0] - $clean[count($clean) - 1][0]) < 1e-6 && abs($clean[0][1] - $clean[count($clean) - 1][1]) < 1e-6) {
        array_pop($clean);
    }
    $n = count($clean);
    for ($i = 0; $i < $n; $i++) {
        $a = $clean[$i];
        $b = $clean[($i + 1) % $n];
        $add('sketch.line', ['points' => [[$mm($a[0]), $mm($a[1])], [$mm($b[0]), $mm($b[1])]]]);
    }
    $add('sketch.finish', new stdClass());
    $add('solid.extrude', ['distance' => $mm($W), 'direction' => 'symmetric', 'body_name' => $body, 'name' => 'Body']);

    $add('sketch.create', ['plane' => 'XY', 'name' => 'OuterRound', 'offset' => '0 mm']);
    $add('sketch.rectangle.rounded', ['p0' => [$mm(-$W / 2), $mm(-$D / 2)], 'p1' => [$mm($W / 2), $mm($D / 2)], 'radius' => '3.75 mm']);
    $add('sketch.finish', new stdClass());
    $roundH = max($zf, $zb, (float)$s['bin_top']) + 20;
    $add('solid.extrude', ['distance' => $mm($roundH), 'operation' => 'intersect', 'targets' => [$body], 'name' => 'RoundCorners']);

    $rect = function (string $name, float $z, float $size, float $r, float $cx, float $cy) use ($add, $mm): void {
        $add('sketch.create', ['plane' => 'XY', 'name' => $name, 'offset' => $mm($z)]);
        $add('sketch.rectangle.rounded', ['p0' => [$mm($cx - $size / 2), $mm($cy - $size / 2)], 'p1' => [$mm($cx + $size / 2), $mm($cy + $size / 2)], 'radius' => $mm($r)]);
        $add('sketch.finish', new stdClass());
    };
    $cx0 = -$gx * 42 / 2 + 21;
    $cy0 = -$gy * 42 / 2 + 21;
    $rect('ft_top0', 2.6, 37.2, 1.6, $cx0, $cy0);
    $rect('ft_top1', 4.75, 41.5, 3.75, $cx0, $cy0);
    $add('solid.loft', ['sections' => [['sketch' => 'ft_top0'], ['sketch' => 'ft_top1']], 'operation' => 'join', 'targets' => [$body], 'name' => 'GridFootTop']);
    $rect('ft_mid', 0.8, 37.2, 1.6, $cx0, $cy0);
    $add('solid.extrude', ['distance' => '1.8 mm', 'operation' => 'join', 'targets' => [$body], 'name' => 'GridFootMid']);
    $rect('ft_bot0', 0.0, 35.6, 0.8, $cx0, $cy0);
    $rect('ft_bot1', 0.8, 37.2, 1.6, $cx0, $cy0);
    $add('solid.loft', ['sections' => [['sketch' => 'ft_bot0'], ['sketch' => 'ft_bot1']], 'operation' => 'join', 'targets' => [$body], 'name' => 'GridFootBot']);
    $add('solid.pattern.rectangular', ['features' => ['GridFootTop', 'GridFootMid', 'GridFootBot'], 'dir1' => [1, 0, 0], 'count1' => $gx, 'spacing1' => '42 mm', 'dir2' => [0, 1, 0], 'count2' => $gy, 'spacing2' => '42 mm', 'name' => 'GridFootPattern']);

    if ($s['magnet_holes']) {
        // Optional Gridfinity foot magnet pockets, 6.5 mm dia x 2.4 mm, one near each corner of each foot.
        $k = 0;
        for ($ix = 0; $ix < $gx; $ix++) {
            for ($iy = 0; $iy < $gy; $iy++) {
                $fx = -$gx * 42 / 2 + 21 + $ix * 42;
                $fy = -$gy * 42 / 2 + 21 + $iy * 42;
                foreach ([[-1, -1], [-1, 1], [1, -1], [1, 1]] as [$sx, $sy]) {
                    $mx = $fx + $sx * 13.0;
                    $my = $fy + $sy * 13.0;
                    $add('solid.cylinder', [
                        'diameter' => '6.5 mm', 'height' => '2.4 mm',
                        'base' => [$mm($mx), $mm($my), '0 mm'],
                        'operation' => 'cut', 'targets' => [$body], 'name' => 'FootMagnet' . (++$k),
                    ]);
                }
            }
        }
    }

    $c = cos($th);
    $sn = sin($th);
    if ($s['label'] && $s['label_text'] !== '') {
        $zcLab = $foot + ($s['zf'] - $foot) * 0.42;
        // Viewed from outside the front face, +X is to the right and +Z is up.
        // The plane normal points outward (-Y), so cut into the face in the negative direction.
        $add('sketch.create', ['plane' => ['origin' => ['0 mm', $mm($yf), '0 mm'], 'x_dir' => [1, 0, 0], 'y_dir' => [0, 0, 1]], 'name' => 'FrontLabel']);
        $add('sketch.text', ['text' => $s['label_text'], 'at' => [0, round($zcLab, 3)], 'height' => $mm(min(8.0, ($s['zf'] - $foot) * 0.28)), 'align' => 'center', 'vertical_align' => 'middle']);
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($s['label_depth']), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => 'FrontLabelCut']);
    }

    $pd = $s['pocket_depth'];
    // Cut every socket of a row in one extrude: all sockets of a row share one
    // sketch plane (same origin Y/Z, same axes), so one sketch holds all of the
    // row's hexagons. One boolean per row instead of one per socket keeps large
    // grids fast (3x6: 220 separate cuts before).
    $rowsByJ = [];
    foreach ($s['pockets'] as $k => [$x, $sr, $j]) {
        $rowsByJ[$j][] = [$x, $sr];
    }
    ksort($rowsByJ);
    foreach ($rowsByJ as $j => $rowPockets) {
        $sr = $rowPockets[0][1];
        $my = $yf + $sr * $c;
        $mz = $s['zc'][$j];
        $eps = 0.5;
        $o = [0.0, $my + $eps * $sn, $mz + $eps * $c];
        $add('sketch.create', ['plane' => ['origin' => [$mm($o[0]), $mm($o[1]), $mm($o[2])], 'x_dir' => [1, 0, 0], 'y_dir' => [0, round($c, 6), round(-$sn, 6)]], 'name' => 'HexRow' . $j]);
        foreach ($rowPockets as [$x, $srk]) {
            $add('sketch.polygon.inscribed', ['center' => [round($x, 4), 0], 'radius' => round($s['R'], 4)]);
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($pd + $eps), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => 'PocketRow' . $j]);
    }

    if ($s['magnetic']) {
        $rows = [];
        foreach ($s['pockets'] as [$x, $sr, $j]) {
            $rows[$j] = $sr;
        }
        ksort($rows);
        $sw = $s['slot_w'];
        $st = $s['slot_t'];
        $mw = $s['mag_pass_w'];
        $mt = $s['mag_pass_t'];
        $xStart = -$W / 2 - 1;
        $xEnd = $W / 2 - $s['end_wall'];
        foreach ($rows as $j => $sr) {
            $my = $yf + $sr * $c;
            $mz = $s['zc'][$j];
            $P = function (float $a, float $t) use ($my, $mz, $c, $sn): array {
                return [$my + $a * $c - $t * $sn, $mz - $a * $sn - $t * $c];
            };
            $sa0 = (float)($s['slot_a0'] ?? -$sw / 2);
            $sa1 = (float)($s['slot_a1'] ?? $sw / 2);
            $quad = [$P($sa0, $pd), $P($sa1, $pd), $P($sa1, $pd + $st), $P($sa0, $pd + $st)];
            $add('sketch.create', ['plane' => 'YZ', 'name' => 'Slot' . $j, 'offset' => $mm($xStart)]);
            for ($i = 0; $i < 4; $i++) {
                $a = $quad[$i];
                $b = $quad[($i + 1) % 4];
                $add('sketch.line', ['points' => [[$mm($a[0]), $mm($a[1])], [$mm($b[0]), $mm($b[1])]]]);
            }
            $add('sketch.finish', new stdClass());
            $add('solid.extrude', ['distance' => $mm($xEnd - $xStart), 'operation' => 'cut', 'targets' => [$body], 'name' => 'StripSlot' . $j]);

            // Closed disc pockets behind the strip, batched into one sketch + extrude
            // per row. They open only into the strip slot so the strip traps each magnet.
            $mxs = $s['magnet_rows'][$j] ?? [];
            if ($mxs) {
                $ma = (float)($s['mag_a'] ?? 0.0);
                $tb = $pd + $st - 0.05;
                [$by, $bz] = $P($ma, $tb);
                $add('sketch.create', [
                    'plane' => [
                        'origin' => ['0 mm', $mm($by), $mm($bz)],
                        'x_dir' => [1, 0, 0],
                        'y_dir' => [0, round($c, 6), round(-$sn, 6)],
                    ],
                    'name' => 'MagRow' . $j,
                ]);
                foreach ($mxs as $mx) {
                    $add('sketch.circle.center', [
                        'center' => [round($mx, 4), 0],
                        'radius' => round($mw / 2, 4),
                    ]);
                }
                $add('sketch.finish', new stdClass());
                $add('solid.extrude', [
                    'distance' => $mm($mt + 0.05),
                    'direction' => 'negative',
                    'operation' => 'cut',
                    'targets' => [$body],
                    'name' => 'MagnetRow' . $j,
                ]);
            }
        }
    }

    if ($s['lip'] && abs($s['angle']) < 0.01) {
        // Standard Gridfinity stacking lip, 3.8 mm tall, only meaningful on a flat top.
        $top = $s['bin_top'] - 3.8;
        $add('sketch.create', ['plane' => 'XY', 'name' => 'LipOuter', 'offset' => $mm($top)]);
        $add('sketch.rectangle.rounded', ['p0' => [$mm(-$W / 2), $mm(-$D / 2)], 'p1' => [$mm($W / 2), $mm($D / 2)], 'radius' => '3.75 mm']);
        $add('sketch.rectangle.rounded', ['p0' => [$mm(-$W / 2 + 1.9), $mm(-$D / 2 + 1.9)], 'p1' => [$mm($W / 2 - 1.9), $mm($D / 2 - 1.9)], 'radius' => '1.85 mm']);
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => '3.8 mm', 'operation' => 'join', 'targets' => [$body], 'name' => 'StackingLip']);
    }

    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => [
        'generator' => 'bit-holder',
        'grid' => [$gx, $gy],
        'angle' => $s['angle'],
        'bit_length' => $s['bit_length'],
        'count' => $s['count'],
    ]]);
    return $cmds;
}

function cad_bit_json(array $s): string {
    return json_encode(cad_bit_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function cad_bit_basename(array $s): string {
    $ang = cad_bit_fmt($s['angle'], 0);
    return 'gridfinity-bit-holder-' . $s['grid_x'] . 'x' . $s['grid_y'] . '-' . $ang . 'deg-' . cad_bit_fmt($s['bit_length'], 0) . 'mm';
}

function cad_bit_stage(array $spec, string $base): array {
    $id = '.bit-gen-' . bin2hex(random_bytes(5));
    $dir = CAD_DESIGNS . '/' . $id;
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create a temporary folder.'];
    }
    $json = $dir . '/' . $base . '.json';
    if (file_put_contents($json, cad_bit_json($spec)) === false) {
        cad_rmdir_tree($dir);
        return ['ok' => false, 'error' => 'Could not write the generated design.'];
    }
    return ['ok' => true, 'id' => $id, 'dir' => $dir, 'json' => $json, 'rel' => $id . '/' . $base . '.json'];
}

function cad_bit_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['bit'] = null;
    if (!preg_match('/^\.bit-gen-[a-f0-9]{10}$/', $id)) {
        return;
    }
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

function cad_bit_send_file(string $path, string $name, string $type): void {
    header('Content-Type: ' . $type);
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
}

function cad_bit_build_stl(string $json, string $stl): array {
    $run = cad_proc([CAD_CLI, 'run', $json, '--out', $stl, '--validation', 'off'], dirname($json), CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($stl) || filesize($stl) <= 84) {
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        if (!empty($run['timed_out'])) {
            return ['ok' => false, 'error' => cad_job_timeout_message('bit-holder')];
        }
        return ['ok' => false, 'error' => 'SolidCraft could not build the bit holder.' . ($msg !== '' ? ' ' . mb_substr($msg, 0, 400) : '')];
    }
    return ['ok' => true];
}

function cad_bit_build_sc(string $json, string $sc): array {
    $run = cad_proc([CAD_CLI, 'run', $json, '--save', $sc, '--validation', 'off'], dirname($json), CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($sc) || filesize($sc) < 16) {
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        if (!empty($run['timed_out'])) {
            return ['ok' => false, 'error' => cad_job_timeout_message('bit-holder')];
        }
        return ['ok' => false, 'error' => 'SolidCraft could not save the .sc file.' . ($msg !== '' ? ' ' . mb_substr($msg, 0, 400) : '')];
    }
    return ['ok' => true];
}

function cad_bit_description(array $s): string {
    $perRow = ($s['magnets_per_row_min'] ?? 0) === ($s['magnets_per_row_max'] ?? 0)
        ? (string)(int)($s['magnets_per_row_max'] ?? 0)
        : ((int)($s['magnets_per_row_min'] ?? 0) . '–' . (int)($s['magnets_per_row_max'] ?? 0));
    $mag = $s['magnetic']
        ? ' Magnetic retention: one ' . cad_bit_fmt($s['strip_w']) . ' × ' . cad_bit_fmt($s['strip_t']) . ' mm low-carbon steel strip per row (' . cad_bit_fmt($s['strip_len']) . ' mm cut length), slid in from the left side, with ' . $perRow . ' disc magnet' . ($perRow === '1' ? '' : 's') . ' per strip (' . (int)$s['magnet_count'] . ' total, Ø' . cad_bit_fmt($s['magnet_d']) . ' × ' . cad_bit_fmt($s['magnet_t']) . ' mm) behind each strip.'
        : '';
    return 'Parametric ' . $s['grid_x'] . ' × ' . $s['grid_y'] . ' Gridfinity holder for 1/4 in hex bits, generated by the CAD Repo Bit Holder generator. '
        . $s['count'] . ' sockets in ' . $s['rows_used'] . ' ' . (!empty($s['stagger_active']) ? 'staggered ' : '') . 'row' . ($s['rows_used'] === 1 ? '' : 's') . (!empty($s['stagger_active']) && (int)($s['cols_odd_used'] ?? $s['cols_used']) !== (int)$s['cols_used'] ? ' (' . (int)$s['cols_used'] . '/' . (int)$s['cols_odd_used'] . ' per row)' : '') . ', tilted ' . cad_bit_fmt($s['angle'], 1) . '° back from vertical, away from the user, for ' . cad_bit_fmt($s['bit_length']) . ' mm bits. '
        . 'Hex socket ' . cad_bit_fmt($s['af']) . ' mm across flats (' . cad_bit_fmt($s['hex_af']) . ' mm nominal + ' . cad_bit_fmt($s['fit_clearance']) . ' mm), ' . cad_bit_fmt($s['pocket_depth']) . ' mm deep. '
        . 'Footprint ' . cad_bit_fmt($s['W']) . ' × ' . cad_bit_fmt($s['D']) . ' mm. Bin height ' . cad_bit_fmt($s['bin_top']) . ' mm; with bits seated ' . cad_bit_fmt($s['total_top']) . ' mm, '
        . ($s['fits_drawer'] ? cad_bit_fmt($s['drawer_clear']) . ' mm under' : cad_bit_fmt(-$s['drawer_clear']) . ' mm over') . ' the 58.4 mm PACKOUT 4-drawer interior.'
        . $mag;
}

function cad_bit_bom(array $s): array {
    if (!$s['magnetic']) {
        return [];
    }
    $bom = [[
        'qty' => (int)$s['strip_count'],
        'name' => 'Low-carbon steel flat bar, ' . cad_bit_fmt($s['strip_t']) . ' mm × ' . cad_bit_fmt($s['strip_w']) . ' mm (1/16 in × 1/2 in), cut to ' . cad_bit_fmt($s['strip_len'], 1) . ' mm',
        'spec' => '1018 low-carbon (mild) steel, ASTM A108. Use magnetic steel only: aluminum, brass and 300-series stainless will not hold the bits. McMaster-Carr 7702N126 is 1/16 in × 1/2 in × 6 ft.',
        'usage' => 'One strip per row, slid in from the left side slot so every bit tip seats on the steel',
        'links' => [
            ['label' => 'McMaster-Carr', 'url' => 'https://www.mcmaster.com/7702N126/'],
        ],
    ]];
    $magName = abs($s['magnet_d'] - 6.35) < 0.05 && abs($s['magnet_t'] - 3.175) < 0.05
        ? 'N52 neodymium disc magnet, 1/4 in OD × 1/8 in thick (6.35 × 3.175 mm), nickel plated'
        : 'N52 neodymium disc magnet, Ø' . cad_bit_fmt($s['magnet_d']) . ' × ' . cad_bit_fmt($s['magnet_t']) . ' mm';
    $mc = 'https://www.mcmaster.com/5862K103/';
    $magSpec = 'Magnetized through thickness. McMaster-Carr 5862K103 is the 1/4 in × 1/8 in N52 disc (max pull 2.8 lbf).';
    $magAmazon = 'https://www.amazon.com/s?k=1%2F4+x+1%2F8+N52+neodymium+disc+magnets';
    if (abs($s['magnet_d'] - 9.525) < 0.05 && abs($s['magnet_t'] - 3.175) < 0.05) {
        $magName = 'N52 neodymium disc magnet, 3/8 in OD × 1/8 in thick (9.525 × 3.175 mm), nickel plated';
        $mc = 'https://www.mcmaster.com/5862K104/';
        $magSpec = 'Magnetized through thickness. McMaster-Carr 5862K104 is the 3/8 in × 1/8 in N52 disc (max pull 5 lbf).';
        $magAmazon = 'https://www.amazon.com/s?k=3%2F8+x+1%2F8+N52+neodymium+disc+magnets';
    }
    $bom[] = [
        'qty' => (int)$s['magnet_count'],
        'name' => $magName,
        'spec' => $magSpec,
        'usage' => ($s['magnets_per_row_max'] ?? 0) <= 1
            ? 'One magnet per strip, centered behind the strip'
            : ((($s['magnets_per_row_min'] ?? 0) === ($s['magnets_per_row_max'] ?? 0) ? (int)$s['magnets_per_row_max'] : ((int)$s['magnets_per_row_min'] . '–' . (int)$s['magnets_per_row_max'])) . ' magnets per strip, centered in equal segments and snapped to interior bits behind the strip'),
        'links' => [
            ['label' => 'McMaster-Carr', 'url' => $mc],
            ['label' => 'Amazon', 'url' => $magAmazon],
        ],
    ];
    return $bom;
}

function cad_bit_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) {
        return 'The form expired. Reload the page and try again.';
    }
    $r = cad_bit_resolve($_POST);
    if (!$r['ok']) {
        return implode(' ', $r['errors']);
    }
    $spec = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['3mf', 'sc', 'stl', 'save'], true)) {
        return 'Unknown action.';
    }
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : cad_print_generator_default_preset($_POST);
    if (!isset($presets[$presetId])) {
        $presetId = cad_print_generator_default_preset($_POST);
    }
    $presetId = cad_print_generator_preset($_POST, $presetId);
    $base = cad_bit_basename($spec);
    $stage = cad_bit_stage($spec, $base);
    if (!$stage['ok']) {
        return $stage['error'];
    }
    $id = $stage['id'];
    $GLOBALS['cad_staged_ids']['bit'] = $id;
    cad_job_stage_safe('Generating design', 5);
    register_shutdown_function(static function () use ($id): void {
        cad_bit_unstage($id);
    });
    try {
        if ($action === 'sc') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $sc = $stage['dir'] . '/' . $base . '.sc';
            $b = cad_bit_build_sc($stage['json'], $sc);
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_deliver($sc, $base . '.sc', 'application/x-solidcraft');
            cad_bit_unstage($id);
            exit;
        }
        if ($action === 'stl') {
            cad_job_stage_safe('Building with solidcraft-cli', 10, ['build']);
            $stl = $stage['dir'] . '/' . $base . '.stl';
            $b = cad_bit_build_stl($stage['json'], $stl);
            if (!$b['ok']) {
                return $b['error'];
            }
            cad_job_deliver($stl, $base . '.stl', 'model/stl');
            cad_bit_unstage($id);
            exit;
        }
        cad_job_stage_safe('Building with solidcraft-cli', 10, ($action === '3mf' ? ['build', 'pack'] : ['build', 'pack', 'save']));
        $dest = $stage['dir'] . '/' . $base . '.3mf';
        $built = cad_build_multiplate_3mf($id, [['rel' => $stage['rel'], 'name' => 'Gridfinity bit holder', 'gridfinity_base' => true]], $dest, ['preset' => $presetId, 'brim' => cad_3mf_gridfinity_brim_enabled($_POST), 'fuzzy_skin' => cad_fuzzy_skin_enabled($_POST)]);
        if (!$built['ok'] || !is_file($dest)) {
            return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        }
        cad_job_stage_safe('Packing .3mf', 85, ['pack']);
        if ($action === '3mf') {
            cad_job_deliver($dest, cad_print_material_filename($base, $presetId), 'model/3mf');
            cad_bit_unstage($id);
            exit;
        }

        $naming = cad_autoname_for_save(cad_bit_autoname($spec), $_POST);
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
        // Record visibility before any design files are copied into the project.
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($dir . '/print-files', 0775, true)) {
            cad_rmdir_tree($dir);
            return 'Could not create the project folder.';
        }
        $sc = $stage['dir'] . '/' . $base . '.sc';
        $b = cad_bit_build_sc($stage['json'], $sc);
        $ok = copy($stage['json'], $dir . '/' . $base . '.json')
            && copy($dest, $dir . '/print-files/' . $base . '.3mf')
            && (!$b['ok'] || copy($sc, $dir . '/' . $base . '.sc'));
        if (!$ok) {
            cad_rmdir_tree($dir);
            return 'Could not write the project files.';
        }
        $meta = cad_project_meta($slug);
        $meta['title'] = $naming['title'];
        $meta['status'] = 'Draft';
        $meta['printer'] = 'Bambu Lab X2D';
        $meta['material'] = 'ASA';
        $meta['description'] = cad_bit_description($spec);
        $meta['tags'] = ['gridfinity', 'bit-holder', 'bit-holder-generator', 'packout', 'asa', 'bambu-x2d'];
        if ($spec['magnetic']) {
            $meta['tags'][] = 'magnetic';
        }
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', $meta['tags']))));
        $meta['notes'] = 'Generated by the CAD Repo Bit Holder generator.' . "\n"
            . 'Standard Gridfinity feet (0.8 + 1.8 + 2.15 mm, 4.75 mm tall).' . "\n"
            . 'Print preset: ' . (string)($presets[$presetId]['label'] ?? $presetId) . '.' . "\n"
            . 'Hex fit: modeled ' . cad_bit_fmt($spec['af']) . ' mm across flats = 6.35 mm nominal + ' . cad_bit_fmt($spec['fit_clearance']) . ' mm clearance, a starting snug fit for 0.8 mm ASA.';
        $bom = cad_bit_bom($spec);
        if ($bom) {
            $meta['bom'] = $bom;
        }
        $meta['file_settings'] = cad_3mf_gridfinity_file_settings($dir, $base, cad_3mf_gridfinity_brim_enabled($_POST));
        $meta['generator'] = [
            'name' => 'bit-holder',
            'print_preset' => $presetId,
            'nozzle' => cad_nozzle_generator_request($_POST['nozzle'] ?? null),
            'parameters' => cad_fuzzy_skin_params(array_intersect_key($spec, array_flip([
                'grid_x', 'grid_y', 'angle', 'bit_preset', 'bit_length', 'hex_af', 'fit_clearance', 'pocket_depth',
                'columns', 'rows', 'pitch_x', 'pitch_row', 'margin', 'staggered', 'magnetic', 'strip_w', 'strip_t',
                'strip_clear', 'magnet_d', 'magnet_t', 'magnet_clear', 'magnet_spacing', 'magnets_per_strip', 'strip_count', 'magnet_count', 'lip', 'magnet_holes',
                'label', 'label_text', 'label_depth', 'count', 'rows_used', 'cols_used',
            ])), $_POST),
        ];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_print_material_save($slug, $dir, $base, $presetId);
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);
        $message = $naming['message'];
        cad_job_stage_safe('Rendering thumbnail', 92);
        $thumb = cad_thumb_auto($slug);
        $c = cad_git_commit_paths([$slug], mb_substr($message, 0, 200), $user);
        cad_revision_auto_initial($slug, $user);
        cad_bit_unstage($id);
        [$msg, $kind] = cad_commit_note($c, 'Saved ' . $slug . ' to CAD Repo and committed it.');
        cad_flash($msg, $kind);
        cad_job_finish_redirect('/project/' . rawurlencode($slug), 'Saved ' . $slug . ' to CAD Repo.');
    } finally {
        cad_bit_unstage($id);
    }
    return '';
}

function cad_bit_page(array $user): void {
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
        echo json_encode(['ok' => true, 'autoname' => cad_autoname_payload(cad_bit_autoname(cad_bit_resolve($_POST)['spec']))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        $pr = cad_bit_resolve($_POST);
        $payload = $pr['spec'];
        unset($payload['th']);
        echo json_encode(['ok' => $pr['ok'], 'errors' => $pr['errors'], 'warnings' => $pr['warnings'], 'spec' => $payload, 'autoname' => cad_autoname_payload(cad_bit_autoname($pr['spec']))], JSON_UNESCAPED_SLASHES);
        exit;
    }
    cad_gen_sweep();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $in = $_POST;
        $err = cad_job_handle_generator_post('bit-holder', $user);
        $error = $err ?? '';
    }
    $r = cad_bit_resolve($in);
    $spec = $r['spec'];
    if (!$r['ok'] && $error === '') {
        $error = implode(' ', $r['errors']);
    }
    $printPresets = cad_3mf_presets();
    $printId = is_string($in['print_preset'] ?? null) && isset($printPresets[$in['print_preset']]) ? $in['print_preset'] : cad_print_generator_default_preset($in);
    $printId = cad_print_generator_preset($in, $printId);
    $f = static fn(string $k, int $d = 2): string => cad_h(cad_bit_fmt((float)$spec[$k], $d));
    $presets = cad_bit_presets();

    $h = '<div class="bracket-page bit-page">';
    $h .= '<h1>Bit Holder</h1>' . cad_gensave_banner($user) . '';
    $h .= '<p class="muted">Parametric Gridfinity holder for 1/4 in hex bits. The bits lean back, away from you, so long bits fit in short drawers. Each row sits on a seat perpendicular to the bit. Optional steel strips and disc magnets hold the bits when the PACKOUT is moved.</p>';
    if ($error !== '') {
        $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    }
    foreach ($r['warnings'] as $w) {
        $h .= '<p class="flash warn">' . cad_h($w) . '</p>';
    }
    $h .= '<form method="post" action="' . cad_h(cad_url('/bit-holder')) . '" id="bit-form">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';

    $h .= '<section class="panel"><h2>1. Grid and angle</h2><div class="bracket-fields">';
    $h .= '<label>Grid width (units)<input type="number" step="1" min="1" max="6" name="grid_x" data-field="grid_x" value="' . (int)$spec['grid_x'] . '"><span class="small muted">42 mm pitch. Default 2.</span></label>';
    $h .= '<label>Grid depth (units)<input type="number" step="1" min="1" max="6" name="grid_y" data-field="grid_y" value="' . (int)$spec['grid_y'] . '"><span class="small muted">Front to back. Default 2.</span></label>';
    $h .= '<label>Tilt away from user (deg)<input type="number" step="1" min="0" max="75" name="angle" data-field="angle" value="' . $f('angle', 1) . '"><span class="small muted">0° is vertical. Default 45°.</span></label>';
    $h .= '<label>Height units (optional)<input type="number" step="1" min="0" max="12" name="height_units" data-field="height_units" value="' . (int)$spec['height_units'] . '"><span class="small muted">0 = computed from the sockets. 1 unit = 7 mm.</span></label>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>2. Bits</h2><div class="bracket-fields">';
    $h .= '<label>Bit length preset<select name="bit_preset" id="bit_preset" data-field="bit_preset">';
    foreach ($presets as $id => $p) {
        $h .= '<option value="' . cad_h($id) . '"' . ($id === $spec['bit_preset'] ? ' selected' : '') . '>' . cad_h($p['label']) . '</option>';
    }
    $h .= '</select></label>';
    $h .= '<label>Bit length (mm)<input type="number" step="0.5" name="bit_length" data-field="bit_length" value="' . $f('bit_length') . '"></label>';
    $h .= '<label>Hex across flats, nominal (mm)<input type="number" step="0.01" name="hex_af" data-field="hex_af" value="' . $f('hex_af') . '"><span class="small muted">1/4 in hex is 6.35 mm.</span></label>';
    $h .= '<label>Fit clearance (mm)<input type="number" step="0.05" name="fit_clearance" data-field="fit_clearance" value="' . $f('fit_clearance') . '"><span class="small muted">Added across flats. Default 0.40 mm for a snug 0.8 mm ASA fit.</span></label>';
    $h .= '<label>Pocket depth (mm)<input type="number" step="0.5" name="pocket_depth" data-field="pocket_depth" value="' . $f('pocket_depth') . '"><span class="small muted">Usable full-size hex depth along the bit, on every row. Default 12 mm.</span></label>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>3. Layout</h2><div class="bracket-fields">';
    $h .= '<label>Columns (0 = auto)<input type="number" step="1" min="0" max="30" name="columns" data-field="columns" value="' . (int)$spec['columns'] . '"></label>';
    $h .= '<label>Rows (0 = auto)<input type="number" step="1" min="0" max="20" name="rows" data-field="rows" value="' . (int)$spec['rows'] . '"></label>';
    $h .= '<label>Column pitch (mm)<input type="number" step="0.1" name="pitch_x" data-field="pitch_x" value="' . $f('pitch_x') . '"></label>';
    $h .= '<label>Row pitch along the seat (mm, 0 = auto)<input type="number" step="0.1" name="pitch_row" data-field="pitch_row" value="' . $f('pitch_row') . '"></label>';
    $h .= '<label>Edge margin (mm)<input type="number" step="0.1" name="margin" data-field="margin" value="' . $f('margin') . '"></label>';
    $h .= '<label class="check"><input type="hidden" name="staggered" value="0"><input type="checkbox" name="staggered" value="1"' . ($spec['staggered'] ? ' checked' : '') . '> Stagger alternate rows</label>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>4. Magnetic retention</h2><div class="bracket-fields">';
    $h .= '<label class="check"><input type="hidden" name="magnetic" value="0"><input type="checkbox" name="magnetic" value="1" data-field="magnetic"' . ($spec['magnetic'] ? ' checked' : '') . '> Magnetic retention: steel strip + magnet</label>';
    $h .= '<label>Strip width (mm)<input type="number" step="0.01" name="strip_w" data-field="strip_w" value="' . $f('strip_w') . '"><span class="small muted">Default 12.70 mm (1/2 in) 1018 low-carbon steel.</span></label>';
    $h .= '<label>Strip thickness (mm)<input type="number" step="0.01" name="strip_t" data-field="strip_t" value="' . $f('strip_t', 4) . '"><span class="small muted">Default 1.5875 mm (1/16 in).</span></label>';
    $h .= '<label>Strip clearance per side (mm)<input type="number" step="0.05" name="strip_clear" data-field="strip_clear" value="' . $f('strip_clear') . '"></label>';
    $h .= '<label>Magnet diameter (mm)<input type="number" step="0.01" name="magnet_d" data-field="magnet_d" value="' . $f('magnet_d') . '"><span class="small muted">Default 6.35 mm (1/4 in) N52 disc.</span></label>';
    $h .= '<label>Magnet thickness (mm)<input type="number" step="0.01" name="magnet_t" data-field="magnet_t" value="' . $f('magnet_t', 3) . '"><span class="small muted">Default 3.175 mm (1/8 in).</span></label>';
    $h .= '<label>Magnet clearance (mm)<input type="number" step="0.05" name="magnet_clear" data-field="magnet_clear" value="' . $f('magnet_clear') . '"></label>';
    $h .= '<label>Magnet spacing (mm)<input type="number" step="1" min="20" max="100" name="magnet_spacing" data-field="magnet_spacing" value="' . $f('magnet_spacing', 1) . '"><span class="small muted">Default 42 mm (1 Gridfinity unit); typical 25–84 mm. Splits each row into equal segments and centers a magnet in each, snapped to a bit at least one in from either end (for example, bits 2 and 6 on a 2-wide holder).</span></label>';
    $h .= '<label>Magnets per strip override (0 = auto)<input type="number" step="1" min="0" max="20" name="magnets_per_strip" data-field="magnets_per_strip" value="' . (int)$spec['magnets_per_strip'] . '"><span class="small muted">0 = auto from spacing; 1 = single centered magnet; 2+ = fixed count per strip, inset from the end bits in the same way.</span></label>';
    $h .= '<p class="small muted">Use low-carbon steel, not 300-series stainless. The strip slides in from the left side and traps the magnet behind it, so no glue is needed. Bit tips seat directly on the steel.</p>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>5. Options</h2><div class="bracket-fields">';
    $h .= '<label class="check"><input type="hidden" name="lip" value="0"><input type="checkbox" name="lip" value="1"' . ($spec['lip'] ? ' checked' : '') . '> Stacking lip (only when tilt is 0°)</label>';
    $h .= '<label class="check"><input type="hidden" name="magnet_holes" value="0"><input type="checkbox" name="magnet_holes" value="1"' . ($spec['magnet_holes'] ? ' checked' : '') . '> Gridfinity foot magnet holes (existing bins do not use them)</label>';
    $h .= '<label class="check"><input type="hidden" name="label" value="0"><input type="checkbox" name="label" value="1"' . ($spec['label'] ? ' checked' : '') . '> Debossed front label</label>';
    $h .= '<label>Label text<input type="text" name="label_text" maxlength="18" value="' . cad_h($spec['label_text']) . '"></label>';
    $h .= '<label>Label depth (mm)<input type="number" step="0.01" name="label_depth" data-field="label_depth" value="' . $f('label_depth') . '"></label>';
    $h .= '</div></section>';

    // Final steps are assembled here and rendered after the previews and summary.
    $beforeFinalPanels = $h;
    $h = '<section class="panel gen-print-panel" id="gen-print-settings"><h2>6. Print settings</h2><div class="bracket-fields">';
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
    $h .= '<section class="panel gen-final-panel"><h2>7. Generate</h2><div class="actions">';
    $h .= '<button class="btn" type="submit" name="action" value="3mf">Download .3MF</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="sc">Download .SC (SolidCraft)</button>';
    $h .= '<button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button>';
    $h .= '</div>';
    $h .= cad_autoname_fields(cad_autoname_payload(cad_bit_autoname($spec)), is_array($in) ? $in : []);
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : CAD_DEFAULT_VISIBILITY));
    $h .= '' . cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h .= '<p class="small muted">Saving creates a project with the SolidCraft design, a Bambu Studio .3mf, project info, and a hardware BOM when magnetic retention is on, then commits it to the local designs history.</p>';
    $h .= '</section>';
    $finalPanels = $h;
    $h = $beforeFinalPanels;
    $h .= '</div>';


    $h .= '<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><div id="bit-svg"></div><p class="small muted">Top view (gray steel strips, red magnets, blue hex sockets) and side section (tilt, seated bits, steel strip and magnet). The dashed line is the 58.4 mm drawer ceiling.</p></section>';
    $h .= '<div id="bit-live-notes"></div>';
    $h .= '<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="spec-table"><tbody>';
    $rows = [
        ['Grid', (int)$spec['grid_x'] . ' × ' . (int)$spec['grid_y']],
        ['Footprint', $f('W') . ' × ' . $f('D') . ' mm'],
        ['Tilt', $f('angle', 1) . '° from vertical'],
        ['Bits', (int)$spec['count'] . ' (' . (!empty($spec['stagger_active']) ? (((int)($spec['cols_odd_used'] ?? $spec['cols_used']) !== (int)$spec['cols_used'] ? ((int)$spec['cols_used'] . ' / ' . (int)$spec['cols_odd_used']) : (string)(int)$spec['cols_used']) . ' columns × ' . (int)$spec['rows_used'] . ' rows, staggered') : ((int)$spec['cols_used'] . ' columns × ' . (int)$spec['rows_used'] . ' rows')) . ')'],
        ['Bit length', $f('bit_length') . ' mm'],
        ['Socket across flats', $f('af') . ' mm'],
        ['Bin height', $f('bin_top') . ' mm'],
        ['Height with bits', $f('total_top') . ' mm'],
        ['PACKOUT drawer clearance', $f('drawer_clear') . ' mm' . ($spec['fits_drawer'] ? '' : ' — does not fit')],
        ['Tip overhang past back', $f('tip_overhang') . ' mm'],
        ['Steel strips', $spec['magnetic'] ? ((int)$spec['strip_count'] . ' × ' . $f('strip_len', 1) . ' mm') : 'off'],
        ['Magnets', $spec['magnetic'] ? ((int)$spec['magnet_count'] . ' (' . (($spec['magnets_per_row_min'] === $spec['magnets_per_row_max']) ? (int)$spec['magnets_per_row_max'] : ((int)$spec['magnets_per_row_min'] . '–' . (int)$spec['magnets_per_row_max'])) . '/row)') : 'off'],
    ];
    foreach ($rows as [$k, $v]) {
        $h .= '<tr><th>' . cad_h($k) . '</th><td>' . cad_h($v) . '</td></tr>';
    }
    $h .= '</tbody></table><div id="drawer-note"></div></section></div>' . $finalPanels . '</div></form></div>';

    $payload = $spec;
    unset($payload['th']);
    $h .= '<script type="application/json" id="bit-data">' . json_encode(['spec' => $payload, 'presets' => $presets], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    $h .= cad_bit_page_js();
    $h .= cad_autoname_js();
    $h .= cad_job_progress_js();
    cad_layout('Bit Holder', $h, $user, '/bit-holder');
}

function cad_bit_page_js(): string {
    return <<<'JS'
<script>
(function () {
  var form = document.getElementById('bit-form');
  if (!form) return;
  var data = JSON.parse(document.getElementById('bit-data').textContent);
  var preset = document.getElementById('bit_preset');
  function field(name) { return form.querySelector('[data-field="' + name + '"]'); }
  preset.addEventListener('change', function () {
    var p = data.presets[preset.value];
    if (p && preset.value !== 'custom') field('bit_length').value = p.length;
  });
  field('bit_length').addEventListener('input', function () { preset.value = 'custom'; });

  function draw(spec) {
    var W = spec.W, D = spec.D;
    var pad = 28;
    var topW = 360, topH = 220;
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 760 520" width="100%">';
    var k = Math.min((topW - 2 * pad) / W, (topH - 2 * pad) / D);
    var ox = pad + (topW - 2 * pad - W * k) / 2;
    var oy = pad + (topH - 2 * pad - D * k) / 2;
    function TX(x) { return ox + (x + W / 2) * k; }
    function TY(y) { return oy + (D / 2 - y) * k; }
    svg += '<text x="16" y="18" font-size="13" fill="#333">Top view (front at bottom)</text>';
    svg += '<rect x="' + TX(-W/2) + '" y="' + TY(D/2) + '" width="' + (W*k) + '" height="' + (D*k) + '" rx="' + (3.75*k) + '" fill="#e8eaee" stroke="#444"/>';
    var c = Math.cos(spec.angle * Math.PI / 180), sn = Math.sin(spec.angle * Math.PI / 180);
    var rowsTop = {};
    (spec.pockets || []).forEach(function (p) { rowsTop[p[2]] = p[1]; });
    if (spec.magnetic) {
      var tStrip = spec.pocket_depth + spec.strip_clear + spec.strip_t / 2;
      var tMag = spec.pocket_depth + spec.strip_clear + spec.strip_t + spec.magnet_t / 2;
      var stripHalfY = (spec.strip_w / 2) * c;
      var sxLeft = spec.strip_x0 !== undefined ? spec.strip_x0 : (-W / 2 + 0.5);
      var sxRight = spec.strip_x1 !== undefined ? spec.strip_x1 : (sxLeft + spec.strip_len);
      var stripCenterA = (spec.slot_a0 !== undefined && spec.slot_a1 !== undefined) ? (spec.slot_a0 + spec.slot_a1) / 2 : 0;
      Object.keys(rowsTop).forEach(function (j) {
        var sr = rowsTop[j];
        var my = spec.yf + sr * c;
        var yStrip = my + stripCenterA * c - tStrip * sn;
        var yTop = TY(yStrip + stripHalfY);
        var yBot = TY(yStrip - stripHalfY);
        svg += '<rect x="' + TX(sxLeft) + '" y="' + yTop + '" width="' + ((sxRight - sxLeft) * k) + '" height="' + Math.max(2, yBot - yTop) + '" fill="#6b7c93" fill-opacity="0.28" stroke="#445" stroke-width="0.8"/>';
      });
    }
    (spec.pockets || []).forEach(function (p) {
      var x = p[0], sr = p[1];
      var my = spec.yf + sr * c;
      var af = spec.af;
      svg += '<circle cx="' + TX(x) + '" cy="' + TY(my) + '" r="' + (af / 2 * k) + '" fill="#fff" fill-opacity="0.85" stroke="#1d4e89"/>';
    });
    if (spec.magnetic && spec.magnet_rows) {
      var tMag2 = spec.pocket_depth + spec.strip_clear + spec.strip_t + spec.magnet_t / 2;
      Object.keys(rowsTop).forEach(function (j) {
        var sr = rowsTop[j];
        var my = spec.yf + sr * c;
        var magCenterA = spec.mag_a !== undefined ? spec.mag_a : 0;
        var yMag = my + magCenterA * c - tMag2 * sn;
        var mxs = spec.magnet_rows[j] || [];
        mxs.forEach(function (mx) {
          svg += '<circle cx="' + TX(mx) + '" cy="' + TY(yMag) + '" r="' + Math.max(2, spec.magnet_d / 2 * k) + '" fill="#c0392b" fill-opacity="0.85" stroke="#711" stroke-width="1"/>';
        });
      });
    }
    svg += '<text x="' + TX(0) + '" y="' + (TY(-D/2) + 16) + '" text-anchor="middle" font-size="11" fill="#555">front (user) · gray strip, red magnets</text>';

    // side section
    var sx0 = 400;
    svg += '<text x="' + sx0 + '" y="18" font-size="13" fill="#333">Side section (front left, back right)</text>';
    var prof = spec.prof || [];
    var maxZ = Math.max(spec.total_top, 58.4, spec.bin_top) + 4;
    var minY = -D / 2 - 4, maxY = D / 2 + Math.max(0, spec.tip_overhang) + 8;
    var ks = Math.min(320 / (maxY - minY), 460 / maxZ);
    var base = 500;
    function SY(y) { return sx0 + 20 + (y - minY) * ks; }
    function SZ(z) { return base - z * ks; }
    var d = 'M ' + SY(-D/2) + ' ' + SZ(0) + ' L ' + SY(D/2) + ' ' + SZ(0) + ' L ' + SY(D/2) + ' ' + SZ(spec.zb);
    for (var i = prof.length - 1; i >= 0; i--) d += ' L ' + SY(prof[i][0]) + ' ' + SZ(prof[i][1]);
    d += ' Z';
    svg += '<path d="' + d + '" fill="#d5d8de" stroke="#333"/>';
    // drawer line
    svg += '<line x1="' + SY(minY) + '" y1="' + SZ(58.4) + '" x2="' + SY(maxY) + '" y2="' + SZ(58.4) + '" stroke="#c8102e" stroke-dasharray="5 4"/>';
    svg += '<text x="' + (SY(maxY) - 4) + '" y="' + (SZ(58.4) - 4) + '" text-anchor="end" font-size="11" fill="#c8102e">58.4 mm drawer</text>';
    // bits and hardware for rows, using first column x ignored
    var rows = {};
    (spec.pockets || []).forEach(function (p) { rows[p[2]] = p[1]; });
    Object.keys(rows).forEach(function (j) {
      var sr = rows[j];
      var my = spec.yf + sr * c;
      var mz = spec.zc[j];
      var L = spec.bit_length;
      var pd = spec.pocket_depth;
      var tipY = my + (L - pd) * sn;
      var tipZ = mz + (L - pd) * c;
      var botY = my - pd * sn;
      var botZ = mz - pd * c;
      svg += '<line x1="' + SY(botY) + '" y1="' + SZ(botZ) + '" x2="' + SY(tipY) + '" y2="' + SZ(tipZ) + '" stroke="#222" stroke-width="' + Math.max(2, 6.35 * ks) + '" stroke-linecap="butt" opacity="0.85"/>';
      if (spec.magnetic) {
        var sw = spec.strip_w, st = spec.strip_t;
        function P(a, t) { return [my + a * c - t * sn, mz - a * sn - t * c]; }
        var sa0 = spec.slot_a0 !== undefined ? (spec.slot_a0 + spec.strip_clear) : (-sw/2);
        var sa1 = spec.slot_a1 !== undefined ? (spec.slot_a1 - spec.strip_clear) : (sw/2);
        var ma = spec.mag_a !== undefined ? spec.mag_a : 0;
        var t0 = pd + spec.strip_clear / 2, t1 = t0 + st;
        var q = [P(sa0, t0), P(sa1, t0), P(sa1, t1), P(sa0, t1)];
        svg += '<polygon points="' + q.map(function (p) { return SY(p[0]) + ',' + SZ(p[1]); }).join(' ') + '" fill="#6b7c93" stroke="#334"/>';
        var md = spec.magnet_d, mt = spec.magnet_t;
        var tb0 = pd + spec.slot_t, tb1 = tb0 + mt;
        var qm = [P(ma - md/2, tb0), P(ma + md/2, tb0), P(ma + md/2, tb1), P(ma - md/2, tb1)];
        svg += '<polygon points="' + qm.map(function (p) { return SY(p[0]) + ',' + SZ(p[1]); }).join(' ') + '" fill="#c0392b" stroke="#711"/>';
      }
    });
    svg += '<text x="' + sx0 + '" y="512" font-size="11" fill="#555">Angle ' + spec.angle + '° from vertical. Gray strip, red magnet.</text>';
    svg += '</svg>';
    document.getElementById('bit-svg').innerHTML = svg;
    var note = document.getElementById('drawer-note');
    if (spec.fits_drawer) {
      note.innerHTML = '<p class="small">Fits the 58.4 mm PACKOUT 4-drawer with ' + spec.drawer_clear.toFixed(1) + ' mm to spare.</p>';
    } else {
      note.innerHTML = '<p class="flash err">Does not fit the 58.4 mm PACKOUT 4-drawer: ' + (-spec.drawer_clear).toFixed(1) + ' mm too tall with bits seated.</p>';
    }
  }
  draw(data.spec);

  var timer = null;
  function refresh() {
    var fd = new FormData(form);
    fd.set('action', 'preview');
    fetch(form.getAttribute('action') || window.location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (res) { return res.json(); })
      .then(function (out) {
        if (!out || !out.spec) return;
        draw(out.spec);
        updateSpec(out);
      })
      .catch(function () {});
  }
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(refresh, 250);
  }
  form.addEventListener('input', schedule);
  form.addEventListener('change', schedule);

  function updateSpec(out) {
    var spec = out.spec;
    var table = document.getElementById('spec-table');
    if (table) {
      var rows = [
        ['Grid', spec.grid_x + ' × ' + spec.grid_y],
        ['Footprint', spec.W.toFixed(2) + ' × ' + spec.D.toFixed(2) + ' mm'],
        ['Tilt', Number(spec.angle).toFixed(1) + '° from vertical'],
        ['Bits', spec.count + ' (' + (spec.stagger_active ? (((spec.cols_odd_used !== undefined && spec.cols_odd_used !== spec.cols_used) ? (spec.cols_used + ' / ' + spec.cols_odd_used) : String(spec.cols_used)) + ' columns × ' + spec.rows_used + ' rows, staggered') : (spec.cols_used + ' columns × ' + spec.rows_used + ' rows')) + ')'],
        ['Bit length', Number(spec.bit_length).toFixed(2) + ' mm'],
        ['Socket across flats', Number(spec.af).toFixed(2) + ' mm'],
        ['Bin height', Number(spec.bin_top).toFixed(2) + ' mm'],
        ['Height with bits', Number(spec.total_top).toFixed(2) + ' mm'],
        ['Drawer clearance', Number(spec.drawer_clear).toFixed(2) + ' mm'],
        ['Steel strips', spec.magnetic ? (spec.strip_count + ' × ' + Number(spec.strip_len).toFixed(1) + ' mm') : 'off'],
        ['Magnets', spec.magnetic ? (spec.magnet_count + ' (' + (spec.magnets_per_row_min === spec.magnets_per_row_max ? spec.magnets_per_row_max : (spec.magnets_per_row_min + '–' + spec.magnets_per_row_max)) + '/row)') : 'off']
      ];
      var body = table.querySelector('tbody') || table;
      var html = '';
      rows.forEach(function (r) { html += '<tr><th>' + r[0] + '</th><td>' + r[1] + '</td></tr>'; });
      body.innerHTML = html;
    }
    var box = document.getElementById('bit-live-notes');
    if (box) {
      var html2 = '';
      (out.errors || []).concat(out.warnings || []).forEach(function (w) {
        html2 += '<p class="' + ((out.errors || []).indexOf(w) >= 0 ? 'flash err' : 'flash warn') + '">' + String(w).replace(/[&<>]/g, function (ch) { return ({'&':'&amp;','<':'&lt;','>':'&gt;'})[ch]; }) + '</p>';
      });
      box.innerHTML = html2;
    }
  }
})();
</script>
JS;
}
