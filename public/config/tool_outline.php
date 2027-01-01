<?php
/**
 * Tool Outline Generator (/cad/tool-outline).
 *
 * Builds a Gridfinity bin with a pocket that follows the outline of a tool.
 * The outline comes from a photo of the tool lying on a sheet of paper
 * (US Letter, A4 or Tabloid). The browser finds the paper corners, flattens the
 * photo to a true top-down view, traces the tool and lets the user edit the
 * points. The final outline (mm, paper coordinates) is posted here.
 *
 * The bin body, Gridfinity feet and stacking lip come from the Gridfinity Bin
 * Generator (bins.php). The bin cavity is filled solid up to the rim, then the
 * outline, grown by the clearance offset and merged with any finger scoops, is
 * cut down from the rim to the pocket depth.
 *
 * Standalone regeneration of a saved project:
 *     php generate_tool_outline.php generator-params.json out.json
 * bins.php is looked up next to this file, in the CAD Repo app, or in the
 * checkout that holds the designs folder.
 */

require_once __DIR__ . '/tool_outline_multi.php';
require_once __DIR__ . '/tool_outline_magnets.php';

function cad_to_require_bins(): void {
    if (function_exists('cad_bin_script')) {
        return;
    }
    foreach ([__DIR__ . '/bins.php', '/var/www/html/config/bins.php', dirname(__DIR__, 2) . '/public/config/bins.php'] as $p) {
        if (is_file($p)) {
            require_once $p;
            if (function_exists('cad_bin_script')) {
                return;
            }
        }
    }
    throw new RuntimeException('The Gridfinity Bin Generator script (bins.php) was not found.');
}

function cad_to_papers(): array {
    return [
        'letter' => ['US Letter (8.5 × 11 in)', 215.9, 279.4],
        'a4' => ['A4 (210 × 297 mm)', 210.0, 297.0],
        'tabloid' => ['Tabloid (11 × 17 in)', 279.4, 431.8],
    ];
}

function cad_to_defaults(): array {
    return [
        'paper' => 'letter',
        'outline' => [],
        'scoops' => [],
        'clearance' => 1.5,
        'pocket_depth' => 10.0,
        'rotation_mode' => 'auto',
        'rotation' => 0.0,
        'grid_mode' => 'auto',
        'grid_x' => 2,
        'grid_y' => 3,
        'height_mode' => 'u',
        'height_u' => 4.0,
        'height_mm' => 28.0,
        'lip' => true,
        'wall_margin' => 3.0,
        'tool_name' => '',
        'detail' => 50,
        'fill_gaps' => 0.0,
        'pocket_top_radius' => 1.5,
        'pocket_floor_radius' => 1.0,
        'scoop_shape' => 'filleted',
        'paper_corners' => [],
        'image' => '',
        'magnets' => [],
        'magnet_mode' => 'glue',
        'magnet_clearance' => 0.25,
    ];
}

function cad_to_fmt(float $v, int $d = 1): string {
    $s = number_format($v, $d, '.', '');
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return ($s === '-0' || $s === '') ? '0' : $s;
}

function cad_to_mm(float $v): string {
    return cad_bin_mm($v);
}

function cad_to_num(mixed $v, float $default): float {
    return cad_bin_num($v, $default);
}

function cad_to_bool(array $in, string $key, bool $default): bool {
    return cad_bin_bool($in, $key, $default);
}

function cad_to_str(array $in, string $key, string $default): string {
    $v = $in[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/** Decode a JSON list field (string or already-decoded array). */
function cad_to_json_field(mixed $v): ?array {
    if (is_array($v)) {
        return $v;
    }
    if (!is_string($v) || trim($v) === '') {
        return null;
    }
    $d = json_decode($v, true);
    return is_array($d) ? $d : null;
}

function cad_to_points(mixed $v, int $max = 400): ?array {
    $d = cad_to_json_field($v);
    if ($d === null) {
        return null;
    }
    $out = [];
    foreach ($d as $p) {
        if (!is_array($p) || count($p) < 2 || !is_numeric($p[0]) || !is_numeric($p[1])) {
            return null;
        }
        $x = (float)$p[0];
        $y = (float)$p[1];
        if (!is_finite($x) || !is_finite($y) || abs($x) > 2000 || abs($y) > 2000) {
            return null;
        }
        $out[] = [round($x, 3), round($y, 3)];
    }
    return count($out) > $max ? null : $out;
}

function cad_to_area(array $poly): float {
    $a = 0.0;
    $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        [$x1, $y1] = $poly[$i];
        [$x2, $y2] = $poly[($i + 1) % $n];
        $a += $x1 * $y2 - $x2 * $y1;
    }
    return $a / 2.0;
}

function cad_to_segments_cross(array $a, array $b, array $c, array $d): bool {
    $o = static function (array $p, array $q, array $r): float {
        return ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]);
    };
    $d1 = $o($c, $d, $a);
    $d2 = $o($c, $d, $b);
    $d3 = $o($a, $b, $c);
    $d4 = $o($a, $b, $d);
    return (($d1 > 1e-9 && $d2 < -1e-9) || ($d1 < -1e-9 && $d2 > 1e-9))
        && (($d3 > 1e-9 && $d4 < -1e-9) || ($d3 < -1e-9 && $d4 > 1e-9));
}

function cad_to_self_intersects(array $poly): bool {
    $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            if ($j === $i + 1 || ($i === 0 && $j === $n - 1)) {
                continue;
            }
            if (cad_to_segments_cross($poly[$i], $poly[($i + 1) % $n], $poly[$j], $poly[($j + 1) % $n])) {
                return true;
            }
        }
    }
    return false;
}

function cad_to_point_in(array $poly, float $x, float $y): bool {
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

// ---------------------------------------------------------------- raster pocket

/**
 * Rasterise the outline, grow it by the clearance (round offset) and merge the
 * finger scoops, then trace the outer boundary back to a polygon in mm.
 * Works for concave outlines. $outline and $scoops are in the same mm frame.
 * Returns ['poly' => [...], 'res' => float] or null.
 */

/** Separable square morphology on a byte mask string, O(w*h) via sliding window. */
function cad_to_mask_morph(string $mask, int $w, int $h, int $r, bool $dilate): string {
    if ($r < 1) return $mask;
    $win = 2 * $r + 1;
    $tmp = str_repeat("\0", $w * $h);
    for ($y = 0; $y < $h; $y++) {
        $row = $y * $w;
        $cnt = 0;
        $hi0 = min($w - 1, $r);
        for ($xx = 0; $xx <= $hi0; $xx++) {
            if ($mask[$row + $xx] === "\1") $cnt++;
        }
        for ($x = 0; $x < $w; $x++) {
            if ($x > 0) {
                $rem = $x - $r - 1;
                if ($rem >= 0 && $mask[$row + $rem] === "\1") $cnt--;
                $add = $x + $r;
                if ($add < $w && $mask[$row + $add] === "\1") $cnt++;
            }
            if ($dilate) {
                if ($cnt > 0) $tmp[$row + $x] = "\1";
            } else {
                if ($cnt === $win) $tmp[$row + $x] = "\1";
            }
        }
    }
    $out = str_repeat("\0", $w * $h);
    for ($x = 0; $x < $w; $x++) {
        $cnt = 0;
        $hi0 = min($h - 1, $r);
        for ($yy = 0; $yy <= $hi0; $yy++) {
            if ($tmp[$yy * $w + $x] === "\1") $cnt++;
        }
        for ($y = 0; $y < $h; $y++) {
            if ($y > 0) {
                $rem = $y - $r - 1;
                if ($rem >= 0 && $tmp[$rem * $w + $x] === "\1") $cnt--;
                $add = $y + $r;
                if ($add < $h && $tmp[$add * $w + $x] === "\1") $cnt++;
            }
            if ($dilate) {
                if ($cnt > 0) $out[$y * $w + $x] = "\1";
            } else {
                if ($cnt === $win) $out[$y * $w + $x] = "\1";
            }
        }
    }
    return $out;
}

function cad_to_pocket_polygon(array $outline, float $clearance, array $scoops, float $fillGaps = 0.0): ?array {
    $res = 0.1; // mm per pixel
    $minX = INF; $minY = INF; $maxX = -INF; $maxY = -INF;
    foreach ($outline as [$x, $y]) {
        $minX = min($minX, $x); $maxX = max($maxX, $x);
        $minY = min($minY, $y); $maxY = max($maxY, $y);
    }
    foreach ($scoops as $c) {
        $minX = min($minX, $c['x'] - $c['r']); $maxX = max($maxX, $c['x'] + $c['r']);
        $minY = min($minY, $c['y'] - $c['r']); $maxY = max($maxY, $c['y'] + $c['r']);
    }
    $pad = $clearance + 3.0;
    $ox = $minX - $pad;
    $oy = $minY - $pad;
    $w = (int)ceil(($maxX - $minX + 2 * $pad) / $res) + 1;
    $h = (int)ceil(($maxY - $minY + 2 * $pad) / $res) + 1;
    if ($w * $h > 24000000) {
        $res = 0.2;
        $w = (int)ceil(($maxX - $minX + 2 * $pad) / $res) + 1;
        $h = (int)ceil(($maxY - $minY + 2 * $pad) / $res) + 1;
    }
    $mask = str_repeat("\0", $w * $h);
    // Scanline fill of the outline (even-odd).
    $n = count($outline);
    for ($py = 0; $py < $h; $py++) {
        $yc = $oy + ($py + 0.5) * $res;
        $xs = [];
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $outline[$i];
            [$xj, $yj] = $outline[$j];
            if (($yi > $yc) !== ($yj > $yc)) {
                $xs[] = $xi + ($yc - $yi) * ($xj - $xi) / ($yj - $yi);
            }
        }
        sort($xs);
        for ($k = 0; $k + 1 < count($xs); $k += 2) {
            $a = (int)ceil(($xs[$k] - $ox) / $res - 0.5);
            $b = (int)floor(($xs[$k + 1] - $ox) / $res - 0.5);
            $a = max(0, $a);
            $b = min($w - 1, $b);
            if ($b >= $a) {
                $len = $b - $a + 1;
                $mask = substr_replace($mask, str_repeat("\1", $len), $py * $w + $a, $len);
            }
        }
    }
    // Grow by the clearance with a two-pass chamfer distance transform (5-7-11).
    if ($clearance > 0.001) {
        $big = 1 << 28;
        $d = array_fill(0, $w * $h, 0);
        for ($i = 0, $len = $w * $h; $i < $len; $i++) {
            $d[$i] = $mask[$i] === "\1" ? 0 : $big;
        }
        $a5 = 5; $a7 = 7; $a11 = 11;
        for ($y = 0; $y < $h; $y++) {
            $row = $y * $w;
            for ($x = 0; $x < $w; $x++) {
                $i = $row + $x;
                $v = $d[$i];
                if ($v === 0) continue;
                if ($x > 0) $v = min($v, $d[$i - 1] + $a5);
                if ($y > 0) {
                    $v = min($v, $d[$i - $w] + $a5);
                    if ($x > 0) $v = min($v, $d[$i - $w - 1] + $a7);
                    if ($x < $w - 1) $v = min($v, $d[$i - $w + 1] + $a7);
                    if ($y > 1) {
                        if ($x > 1) $v = min($v, $d[$i - 2 * $w - 1] + $a11);
                        if ($x < $w - 2) $v = min($v, $d[$i - 2 * $w + 1] + $a11);
                    }
                    if ($y > 0) {
                        if ($x > 1 && $y > 1) { /* covered */ }
                    }
                }
                if ($y > 1) {
                    if ($x > 0) $v = min($v, $d[$i - 2 * $w - 1] + $a11);
                    if ($x < $w - 1) $v = min($v, $d[$i - 2 * $w + 1] + $a11);
                }
                $d[$i] = $v;
            }
        }
        for ($y = $h - 1; $y >= 0; $y--) {
            $row = $y * $w;
            for ($x = $w - 1; $x >= 0; $x--) {
                $i = $row + $x;
                $v = $d[$i];
                if ($v === 0) continue;
                if ($x < $w - 1) $v = min($v, $d[$i + 1] + $a5);
                if ($y < $h - 1) {
                    $v = min($v, $d[$i + $w] + $a5);
                    if ($x < $w - 1) $v = min($v, $d[$i + $w + 1] + $a7);
                    if ($x > 0) $v = min($v, $d[$i + $w - 1] + $a7);
                }
                if ($y < $h - 2) {
                    if ($x < $w - 1) $v = min($v, $d[$i + 2 * $w + 1] + $a11);
                    if ($x > 0) $v = min($v, $d[$i + 2 * $w - 1] + $a11);
                }
                $d[$i] = $v;
            }
        }
        $lim = $clearance / $res * 5.0 + 0.6;
        for ($i = 0, $len = $w * $h; $i < $len; $i++) {
            if ($d[$i] <= $lim) {
                $mask[$i] = "\1";
            }
        }
        unset($d);
    }
    // Morphological close on the offset outline: fill gaps narrower than $fillGaps.
    if ($fillGaps > 0.05) {
        $rad = max(1, (int)round(($fillGaps / 2.0) / $res));
        $mask = cad_to_mask_morph($mask, $w, $h, $rad, true);
        $mask = cad_to_mask_morph($mask, $w, $h, $rad, false);
    }
    foreach ($scoops as $c) {
        $cx = ($c['x'] - $ox) / $res;
        $cy = ($c['y'] - $oy) / $res;
        $rr = $c['r'] / $res;
        $y0 = max(0, (int)floor($cy - $rr)); $y1 = min($h - 1, (int)ceil($cy + $rr));
        for ($py = $y0; $py <= $y1; $py++) {
            $dy = $py + 0.5 - $cy;
            $dx = $rr * $rr - $dy * $dy;
            if ($dx <= 0) continue;
            $dx = sqrt($dx);
            $a = max(0, (int)ceil($cx - $dx - 0.5));
            $b = min($w - 1, (int)floor($cx + $dx - 0.5));
            if ($b >= $a) {
                $mask = substr_replace($mask, str_repeat("\1", $b - $a + 1), $py * $w + $a, $b - $a + 1);
            }
        }
    }
    $contour = cad_to_trace($mask, $w, $h);
    if ($contour === null) {
        return null;
    }
    $pts = [];
    foreach ($contour as [$gx, $gy]) {
        $pts[] = [$ox + $gx * $res, $oy + $gy * $res];
    }
    $simp = cad_to_simplify_closed($pts, 0.25);
    return ['poly' => $simp, 'res' => $res];
}

/** Moore-neighbour tracing of the outer boundary of the largest blob. Returns crack-free pixel-corner polygon. */
function cad_to_trace(string $mask, int $w, int $h): ?array {
    $start = -1;
    for ($i = 0, $len = $w * $h; $i < $len; $i++) {
        if ($mask[$i] === "\1") { $start = $i; break; }
    }
    if ($start < 0) {
        return null;
    }
    $sx = $start % $w;
    $sy = intdiv($start, $w);
    $at = static function (int $x, int $y) use ($mask, $w, $h): bool {
        return $x >= 0 && $y >= 0 && $x < $w && $y < $h && $mask[$y * $w + $x] === "\1";
    };
    // Walk the boundary along pixel edges (crack following), keeping filled pixels on the right? 
    // Simpler: boundary pixels via Moore tracing, then use pixel centres. At 0.1 mm the centre offset is negligible
    // after simplification, but shift is systematic. Use crack following for accuracy.
    // Start at the top-left corner of the start pixel. Direction: right along the top edge.
    $dirs = [[1, 0], [0, 1], [-1, 0], [0, -1]];
    $cx = $sx; $cy = $sy; $dir = 0;
    $out = [];
    $guard = 0;
    do {
        $out[] = [$cx, $cy];
        // Determine the two pixels adjacent to the edge ahead: decide turn based on filled neighbours.
        // Pixels: for direction d, look at pixel on left and right of the next corner.
        // Use rule: keep the filled region on the right of the walking direction.
        // Check pixel ahead-right and ahead-left relative to dir.
        [$dx, $dy] = $dirs[$dir];
        // pixel to the right of directed edge from (cx,cy) to next
        // right normal of (dx,dy) in y-down coords is (-dy, dx)? Screen y down: right of direction (1,0) is (0,-1)?? 
        // We'll compute both candidate pixels explicitly.
        $rightPix = null; $leftPix = null;
        if ($dir === 0) { $leftPix = [$cx, $cy - 1]; $rightPix = [$cx, $cy]; }
        elseif ($dir === 1) { $leftPix = [$cx, $cy]; $rightPix = [$cx - 1, $cy]; }
        elseif ($dir === 2) { $leftPix = [$cx - 1, $cy]; $rightPix = [$cx - 1, $cy - 1]; }
        else { $leftPix = [$cx - 1, $cy - 1]; $rightPix = [$cx, $cy - 1]; }
        // Move to next corner
        $cx += $dx; $cy += $dy;
        // At the new corner, choose the next direction that keeps filled on the right.
        // Evaluate candidates: turn right, straight, turn left, turn back.
        $order = [($dir + 1) % 4, $dir, ($dir + 3) % 4, ($dir + 2) % 4];
        $next = null;
        foreach ($order as $cand) {
            // edge from corner along cand: filled on right and empty on left => boundary
            if ($cand === 0) { $l = [$cx, $cy - 1]; $r = [$cx, $cy]; }
            elseif ($cand === 1) { $l = [$cx, $cy]; $r = [$cx - 1, $cy]; }
            elseif ($cand === 2) { $l = [$cx - 1, $cy]; $r = [$cx - 1, $cy - 1]; }
            else { $l = [$cx - 1, $cy - 1]; $r = [$cx, $cy - 1]; }
            if ($at($r[0], $r[1]) && !$at($l[0], $l[1])) { $next = $cand; break; }
        }
        if ($next === null) {
            return null;
        }
        $dir = $next;
        $guard++;
    } while (!($cx === $sx && $cy === $sy && $dir === 0) && $guard < 4 * $w * $h);
    return count($out) >= 4 ? $out : null;
}

function cad_to_dp(array $pts, float $eps): array {
    $n = count($pts);
    if ($n < 3) return $pts;
    $keep = array_fill(0, $n, false);
    $keep[0] = true; $keep[$n - 1] = true;
    $stack = [[0, $n - 1]];
    while ($stack) {
        [$a, $b] = array_pop($stack);
        $maxD = 0.0; $idx = -1;
        [$x1, $y1] = $pts[$a]; [$x2, $y2] = $pts[$b];
        $dx = $x2 - $x1; $dy = $y2 - $y1;
        $len = hypot($dx, $dy);
        for ($i = $a + 1; $i < $b; $i++) {
            [$x, $y] = $pts[$i];
            $dist = $len < 1e-12 ? hypot($x - $x1, $y - $y1) : abs($dy * $x - $dx * $y + $x2 * $y1 - $y2 * $x1) / $len;
            if ($dist > $maxD) { $maxD = $dist; $idx = $i; }
        }
        if ($idx >= 0 && $maxD > $eps) {
            $keep[$idx] = true;
            $stack[] = [$a, $idx];
            $stack[] = [$idx, $b];
        }
    }
    $out = [];
    for ($i = 0; $i < $n; $i++) if ($keep[$i]) $out[] = $pts[$i];
    return $out;
}

function cad_to_simplify_closed(array $pts, float $eps): array {
    $n = count($pts);
    if ($n < 4) return $pts;
    // split at the point farthest from point 0
    $far = 0; $fd = -1;
    for ($i = 1; $i < $n; $i++) {
        $d = hypot($pts[$i][0] - $pts[0][0], $pts[$i][1] - $pts[0][1]);
        if ($d > $fd) { $fd = $d; $far = $i; }
    }
    $a = cad_to_dp(array_slice($pts, 0, $far + 1), $eps);
    $b = cad_to_dp(array_merge(array_slice($pts, $far), [$pts[0]]), $eps);
    $out = array_merge(array_slice($a, 0, -1), array_slice($b, 0, -1));
    return count($out) >= 3 ? $out : $pts;
}

// ---------------------------------------------------------------- placement

function cad_to_rotate(array $pts, float $deg): array {
    $r = deg2rad($deg);
    $c = cos($r); $s = sin($r);
    $out = [];
    foreach ($pts as [$x, $y]) {
        $out[] = [$x * $c - $y * $s, $x * $s + $y * $c];
    }
    return $out;
}

function cad_to_bbox(array $pts): array {
    $minX = INF; $minY = INF; $maxX = -INF; $maxY = -INF;
    foreach ($pts as [$x, $y]) {
        $minX = min($minX, $x); $maxX = max($maxX, $x);
        $minY = min($minY, $y); $maxY = max($maxY, $y);
    }
    return [$minX, $minY, $maxX, $maxY];
}

/** Distance from a point to a rounded rectangle centred at the origin (negative inside). */
function cad_to_rrect_sd(float $x, float $y, float $hx, float $hy, float $r): float {
    $qx = abs($x) - ($hx - $r);
    $qy = abs($y) - ($hy - $r);
    return hypot(max($qx, 0.0), max($qy, 0.0)) + min(max($qx, $qy), 0.0) - $r;
}

/** True when every pocket edge stays at least $margin inside the bin's outer rounded rectangle. */
function cad_to_fits(array $pocket, int $gx, int $gy, float $margin): bool {
    $W = $gx * 42.0 - 0.5;
    $D = $gy * 42.0 - 0.5;
    $n = count($pocket);
    for ($i = 0; $i < $n; $i++) {
        [$x1, $y1] = $pocket[$i];
        [$x2, $y2] = $pocket[($i + 1) % $n];
        $len = hypot($x2 - $x1, $y2 - $y1);
        $steps = max(1, (int)ceil($len / 0.5));
        for ($k = 0; $k <= $steps; $k++) {
            $t = $k / $steps;
            $x = $x1 + ($x2 - $x1) * $t;
            $y = $y1 + ($y2 - $y1) * $t;
            if (cad_to_rrect_sd($x, $y, $W / 2, $D / 2, 3.75) > -$margin + 1e-6) {
                return false;
            }
        }
    }
    return true;
}

function cad_to_smallest_grid(array $pocket, float $margin): ?array {
    $best = null;
    for ($gx = 1; $gx <= 6; $gx++) {
        for ($gy = 1; $gy <= 6; $gy++) {
            if (!cad_to_fits($pocket, $gx, $gy, $margin)) continue;
            $key = [$gx * $gy, max($gx, $gy), $gx];
            if ($best === null || $key < $best[0]) {
                $best = [$key, $gx, $gy];
            }
        }
    }
    return $best === null ? null : [$best[1], $best[2]];
}

/** Centre a polygon on its bounding box. */
function cad_to_center(array $pts): array {
    [$x0, $y0, $x1, $y1] = cad_to_bbox($pts);
    $cx = ($x0 + $x1) / 2; $cy = ($y0 + $y1) / 2;
    return array_map(static fn($p) => [$p[0] - $cx, $p[1] - $cy], $pts);
}

function cad_to_resolve(array $in): array {
    cad_to_require_bins();
    if (cad_to_is_multi($in)) {
        return cad_to_resolve_multi($in);
    }
    $d = cad_to_defaults();
    $errors = [];
    $warnings = [];
    $s = [];
    $paper = cad_to_str($in, 'paper', 'letter');
    if (!isset(cad_to_papers()[$paper])) {
        $paper = 'letter';
    }
    $s['paper'] = $paper;
    $outline = cad_to_points($in['outline'] ?? null);
    if ($outline === null) {
        $outline = [];
        if (!empty($in['outline'])) {
            $errors[] = 'The outline data could not be read.';
        }
    }
    // drop consecutive duplicates and closing duplicate
    $clean = [];
    foreach ($outline as $p) {
        $last = end($clean);
        if ($last !== false && hypot($last[0] - $p[0], $last[1] - $p[1]) < 0.01) continue;
        $clean[] = $p;
    }
    if (count($clean) > 1 && hypot($clean[0][0] - $clean[count($clean) - 1][0], $clean[0][1] - $clean[count($clean) - 1][1]) < 0.01) {
        array_pop($clean);
    }
    $outline = $clean;
    if (count($outline) < 3) {
        $errors[] = 'Upload a photo and trace the tool outline first (at least 3 points).';
    } elseif (abs(cad_to_area($outline)) < 4.0) {
        $errors[] = 'The outline is too small (under 4 mm²).';
    } elseif (cad_to_self_intersects($outline)) {
        $errors[] = 'The outline crosses itself. Move or delete points so the edges do not cross.';
    }
    $s['outline'] = $outline;

    $scoops = [];
    $rawScoops = cad_to_json_field($in['scoops'] ?? null) ?? [];
    foreach ($rawScoops as $c) {
        if (!is_array($c) || !is_numeric($c['x'] ?? null) || !is_numeric($c['y'] ?? null) || !is_numeric($c['r'] ?? null)) {
            $errors[] = 'A finger scoop could not be read.';
            continue;
        }
        $r = (float)$c['r'];
        if ($r < 2.0 || $r > 30.0) {
            $errors[] = 'Finger scoop radius must be 2 to 30 mm.';
            $r = max(2.0, min(30.0, $r));
        }
        $scoops[] = ['x' => round((float)$c['x'], 3), 'y' => round((float)$c['y'], 3), 'r' => round($r, 3)];
    }
    if (count($scoops) > 12) {
        $errors[] = 'Use at most 12 finger scoops.';
        $scoops = array_slice($scoops, 0, 12);
    }
    $s['scoops'] = $scoops;

    $clear = cad_to_num($in['clearance'] ?? null, $d['clearance']);
    if ($clear < 0.0 || $clear > 10.0) {
        $errors[] = 'Clearance offset must be 0 to 10 mm.';
        $clear = max(0.0, min(10.0, $clear));
    }
    $s['clearance'] = $clear;
    $fill = cad_to_num($in['fill_gaps'] ?? null, (float)($d['fill_gaps'] ?? 0));
    if ($fill < 0.0 || $fill > 40.0) {
        $errors[] = 'Fill gaps must be 0 to 40 mm.';
        $fill = max(0.0, min(40.0, $fill));
    }
    $s['fill_gaps'] = $fill;
    cad_to_fillet_inputs($in, $s, $errors);
    $s['scoop_shape'] = cad_to_scoop_shape_input($in, $errors);
    $depth = cad_to_num($in['pocket_depth'] ?? null, $d['pocket_depth']);
    if ($depth < 1.0 || $depth > 200.0) {
        $errors[] = 'Pocket depth must be 1 to 200 mm.';
        $depth = max(1.0, min(200.0, $depth));
    }
    $s['pocket_depth'] = $depth;
    $margin = cad_to_num($in['wall_margin'] ?? null, $d['wall_margin']);
    if ($margin < 1.6 || $margin > 20.0) {
        $errors[] = 'Minimum wall around the pocket must be 1.6 to 20 mm.';
        $margin = max(1.6, min(20.0, $margin));
    }
    $s['wall_margin'] = $margin;

    $mode = cad_to_str($in, 'height_mode', 'u');
    if (!in_array($mode, ['u', 'mm'], true)) $mode = 'u';
    $hu = cad_to_num($in['height_u'] ?? null, $d['height_u']);
    $hmm = cad_to_num($in['height_mm'] ?? null, $d['height_mm']);
    $H = $mode === 'mm' ? $hmm : $hu * 7.0;
    if ($H < 7.0 || $H > 210.0) {
        $errors[] = 'Height must be between 7 mm (1U) and 210 mm (30U).';
        $H = max(7.0, min(210.0, $H));
    }
    $s['height_mode'] = $mode;
    $s['height_u'] = $H / 7.0;
    $s['height_mm'] = $H;
    $s['H'] = $H;
    $s['lip'] = cad_to_bool($in, 'lip', true);
    $s['lip_h'] = $s['lip'] ? 4.4 : 0.0;
    $s['top'] = $H + $s['lip_h'];
    $s['foot'] = 4.75;
    $under = $H - $depth - 4.75;
    $s['floor_under'] = $under;
    if ($under < 2.0 - 1e-6) {
        $need = $depth + 4.75 + 2.0;
        $errors[] = 'A ' . cad_to_fmt($depth) . ' mm deep pocket needs a bin height of at least ' . cad_to_fmt($need) . ' mm (' . cad_to_fmt(ceil($need / 7.0 * 2) / 2) . 'U) to leave 2 mm under the pocket, above the 4.75 mm feet. Increase the height or reduce the pocket depth.';
    }
    $s['pocket_bottom_z'] = $H - $depth;

    $rotMode = cad_to_str($in, 'rotation_mode', 'auto');
    if (!in_array($rotMode, ['auto', 'manual'], true)) $rotMode = 'auto';
    $rot = cad_to_num($in['rotation'] ?? null, 0.0);
    if ($rot < -360 || $rot > 360) $rot = fmod($rot, 360.0);
    $s['rotation_mode'] = $rotMode;
    $s['rotation'] = $rot;
    $gridMode = cad_to_str($in, 'grid_mode', 'auto');
    if (!in_array($gridMode, ['auto', 'manual'], true)) $gridMode = 'auto';
    $s['grid_mode'] = $gridMode;
    $gxIn = (int)round(cad_to_num($in['grid_x'] ?? null, 2));
    $gyIn = (int)round(cad_to_num($in['grid_y'] ?? null, 3));
    if ($gridMode === 'manual' && ($gxIn < 1 || $gxIn > 6 || $gyIn < 1 || $gyIn > 6)) {
        $errors[] = 'Grid width and depth must be 1 to 6 units.';
    }
    $gxIn = max(1, min(6, $gxIn));
    $gyIn = max(1, min(6, $gyIn));

    $s['tool_name'] = mb_substr(cad_to_str($in, 'tool_name', ''), 0, 60);
    $s['detail'] = (int)round(cad_to_num($in['detail'] ?? null, 50));
    $corners = cad_to_points($in['paper_corners'] ?? null, 4) ?? [];
    $s['paper_corners'] = count($corners) === 4 ? $corners : [];
    $img = $in['image'] ?? '';
    if (is_string($img) && preg_match('#^data:image/(jpeg|png);base64,[A-Za-z0-9+/=\s]+$#', $img) && strlen($img) < 6000000) {
        $s['image'] = preg_replace('/\s+/', '', $img);
    } else {
        $s['image'] = '';
    }

    // Pocket geometry in the paper frame: x right, y down -> flip to CAD y up.
    $s['pocket'] = [];
    $s['outline_placed'] = [];
    $s['scoops_placed'] = [];
    $s['grid_x'] = $gxIn;
    $s['grid_y'] = $gyIn;
    $s['rotation_used'] = $rot;
    $s['fits'] = false;
    if (count($outline) >= 3 && abs(cad_to_area($outline)) >= 4.0) {
        $flip = array_map(static fn($p) => [$p[0], -$p[1]], $outline);
        $flipScoops = array_map(static fn($c) => ['x' => $c['x'], 'y' => -$c['y'], 'r' => $c['r']], $scoops);
        $pk = cad_to_pocket_polygon($flip, $clear, $flipScoops, (float)($s['fill_gaps'] ?? 0));
        if ($pk === null) {
            $errors[] = 'The pocket outline could not be computed.';
        } else {
            $pocket = $pk['poly'];
            $angles = [];
            if ($rotMode === 'manual') {
                $angles = [$rot];
            } else {
                // Candidate angles: align each hull edge, plus 0.
                $angles = [0.0];
                $hull = cad_to_hull($pocket);
                $hn = count($hull);
                for ($i = 0; $i < $hn; $i++) {
                    [$x1, $y1] = $hull[$i];
                    [$x2, $y2] = $hull[($i + 1) % $hn];
                    $a = -rad2deg(atan2($y2 - $y1, $x2 - $x1));
                    $a = fmod($a, 90.0);
                    $angles[] = round($a, 2);
                }
                $angles = array_values(array_unique($angles));
            }
            $best = null;
            foreach ($angles as $a) {
                $rp = cad_to_center(cad_to_rotate($pocket, $a));
                if ($gridMode === 'manual') {
                    $g = cad_to_fits($rp, $gxIn, $gyIn, $margin) ? [$gxIn, $gyIn] : null;
                    $fits = $g !== null;
                    $g = $g ?? [$gxIn, $gyIn];
                } else {
                    $g = cad_to_smallest_grid($rp, $margin);
                    $fits = $g !== null;
                    if ($g === null) {
                        $g = [6, 6];
                    }
                }
                [$x0, $y0, $x1, $y1] = cad_to_bbox($rp);
                $score = [$fits ? 0 : 1, $g[0] * $g[1], max($g[0], $g[1]), round(($x1 - $x0) * ($y1 - $y0), 1)];
                if ($best === null || $score < $best['score']) {
                    $best = ['score' => $score, 'angle' => $a, 'pocket' => $rp, 'grid' => $g, 'fits' => $fits];
                }
            }
            $s['rotation_used'] = $best['angle'];
            $s['pocket'] = $best['pocket'];
            $s['grid_x'] = $best['grid'][0];
            $s['grid_y'] = $best['grid'][1];
            $s['fits'] = $best['fits'];
            // Same transform for the outline and scoops (rotation about origin, then centre by pocket bbox).
            [$bx0, $by0, $bx1, $by1] = cad_to_bbox(cad_to_rotate($pocket, $best['angle']));
            $cx = ($bx0 + $bx1) / 2; $cy = ($by0 + $by1) / 2;
            $place = static function (array $pts) use ($best, $cx, $cy): array {
                return array_map(static fn($p) => [$p[0] - $cx, $p[1] - $cy], cad_to_rotate($pts, $best['angle']));
            };
            $s['outline_placed'] = $place($flip);
            $s['scoops_placed'] = array_map(static function ($c) use ($place) {
                $p = $place([[$c['x'], $c['y']]])[0];
                return ['x' => $p[0], 'y' => $p[1], 'r' => $c['r']];
            }, $flipScoops);
            $s['pocket_noscoop'] = [];
            if ($flipScoops) {
                $pk0 = cad_to_pocket_polygon($flip, $clear, [], (float)($s['fill_gaps'] ?? 0));
                if ($pk0 !== null) $s['pocket_noscoop'] = $place($pk0['poly']);
            }
            if (!$best['fits']) {
                if ($gridMode === 'manual') {
                    $errors[] = 'The pocket does not fit a ' . $gxIn . ' × ' . $gyIn . ' grid with ' . cad_to_fmt($margin) . ' mm walls. Use a larger grid, Auto grid, or rotate the outline.';
                } else {
                    $errors[] = 'The outline is too large for a 6 × 6 Gridfinity bin (the largest that fits the X2D bed).';
                }
            }
        }
    }
    $s['W'] = $s['grid_x'] * 42.0 - 0.5;
    $s['D'] = $s['grid_y'] * 42.0 - 0.5;
    if ($s['pocket']) {
        [$x0, $y0, $x1, $y1] = cad_to_bbox($s['pocket']);
        $s['pocket_w'] = $x1 - $x0;
        $s['pocket_d'] = $y1 - $y0;
        $s['pocket_area'] = abs(cad_to_area($s['pocket']));
    } else {
        $s['pocket_w'] = $s['pocket_d'] = $s['pocket_area'] = 0.0;
    }
    if ($outline) {
        [$x0, $y0, $x1, $y1] = cad_to_bbox($outline);
        $s['outline_w'] = $x1 - $x0;
        $s['outline_h'] = $y1 - $y0;
    } else {
        $s['outline_w'] = $s['outline_h'] = 0.0;
    }
    cad_to_fillet_clamp_single($s, $warnings);
    cad_to_magnets_single($in, $s, $errors, $warnings);
    return ['ok' => !$errors, 'errors' => array_values(array_unique($errors)), 'warnings' => $warnings, 'spec' => $s];
}

function cad_to_hull(array $pts): array {
    $pts = array_values($pts);
    usort($pts, static fn($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
    $n = count($pts);
    if ($n < 3) return $pts;
    $cross = static fn($o, $a, $b) => ($a[0] - $o[0]) * ($b[1] - $o[1]) - ($a[1] - $o[1]) * ($b[0] - $o[0]);
    $lower = [];
    foreach ($pts as $p) {
        while (count($lower) >= 2 && $cross($lower[count($lower) - 2], $lower[count($lower) - 1], $p) <= 0) array_pop($lower);
        $lower[] = $p;
    }
    $upper = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $p = $pts[$i];
        while (count($upper) >= 2 && $cross($upper[count($upper) - 2], $upper[count($upper) - 1], $p) <= 0) array_pop($upper);
        $upper[] = $p;
    }
    array_pop($lower); array_pop($upper);
    return array_merge($lower, $upper);
}

function cad_to_params(array $s): array {
    if (($s['layout_mode'] ?? '') === 'multi') {
        return cad_to_multi_params($s);
    }
    $keys = array_keys(cad_to_defaults());
    $out = array_intersect_key($s, array_flip($keys));
    $out['grid_x'] = $s['grid_x'];
    $out['grid_y'] = $s['grid_y'];
    $out['rotation_used'] = $s['rotation_used'];
    $out['scoop_shape'] = $s['scoop_shape'] ?? 'straight';
    return $out;
}

function cad_to_bin_spec(array $s): array {
    cad_to_require_bins();
    $bin = cad_bin_resolve([
        'grid_x' => $s['grid_x'], 'grid_y' => $s['grid_y'],
        'height_mode' => 'mm', 'height_mm' => $s['H'],
        'lip' => $s['lip'] ? '1' : '0',
        'layout' => 'none', 'fillet' => 0, 'corner_r' => 0,
        'wall' => 1.6, 'floor' => 2.25, 'magnets' => 'none',
    ]);
    if (!$bin['ok']) {
        throw new RuntimeException('Could not generate the Gridfinity bin: ' . implode(' ', $bin['errors']));
    }
    return $bin['spec'];
}

function cad_to_script(array $s): array {
    if (($s['layout_mode'] ?? '') === 'multi') {
        return cad_to_multi_script($s);
    }
    $bin = cad_to_bin_spec($s);
    $cmds = cad_bin_script($bin);
    $mm = 'cad_bin_mm';
    $body = 'Bin';
    $add = static function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    foreach ([
        'outline_clearance' => $mm((float)$s['clearance']),
        'pocket_depth' => $mm((float)$s['pocket_depth']),
        'outline_rotation' => cad_to_fmt((float)$s['rotation_used'], 2) . ' deg',
    ] as $k => $v) {
        $add('parameters.add', ['name' => $k, 'expression' => $v, 'unit' => str_contains($v, 'deg') ? 'deg' : 'mm']);
    }
    // Fill the bin cavity solid from its floor up to the rim.
    $wall = (float)$bin['wall'];
    $floorZ = (float)$bin['floor_z'];
    $W = (float)$bin['W'];
    $D = (float)$bin['D'];
    $H = (float)$s['H'];
    $add('sketch.create', ['plane' => 'XY', 'name' => 'OutlineFill', 'offset' => $mm($floorZ - 0.01)]);
    $add('sketch.rectangle.rounded', [
        'p0' => [$mm(-$W / 2 + $wall - 0.01), $mm(-$D / 2 + $wall - 0.01)],
        'p1' => [$mm($W / 2 - $wall + 0.01), $mm($D / 2 - $wall + 0.01)],
        'radius' => $mm(max(0.4, 3.75 - $wall)),
    ]);
    $add('sketch.finish', new stdClass());
    $add('solid.extrude', ['distance' => $mm($H - $floorZ + 0.01), 'operation' => 'join', 'targets' => [$body], 'name' => 'OutlineFill']);

    // Pocket: outline + clearance + scoops, cut from the pocket floor up through the top,
    // with the optional top edge fillet and floor fillet as stacked offset layers.
    $zb = (float)$s['pocket_bottom_z'];
    $rt = (float)($s['pocket_top_radius_used'] ?? 0.0);
    $rf = (float)($s['pocket_floor_radius_used'] ?? 0.0);
    if ($rt > 0.01 || $rf > 0.01) {
        $add('parameters.add', ['name' => 'pocket_top_radius', 'expression' => $mm($rt), 'unit' => 'mm']);
        $add('parameters.add', ['name' => 'pocket_floor_radius', 'expression' => $mm($rf), 'unit' => 'mm']);
    }
    cad_to_scoop_pocket($s, $s['pocket_noscoop'] ?? [], $s['pocket'], $s['scoops_placed'] ?? [], $zb, $H - $zb, $rt, $rf, 'ToolPocket', $add);
    cad_to_magnet_cuts($s, $add);
    return $cmds;
}

function cad_to_json(array $s): string {
    return json_encode(cad_to_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function cad_to_names(array $s): array {
    if (($s['layout_mode'] ?? '') === 'multi') {
        return cad_to_multi_names($s);
    }
    $grid = $s['grid_x'] . 'x' . $s['grid_y'];
    $tool = trim((string)$s['tool_name']);
    $title = 'Tool Outline Bin ' . $grid . ($tool !== '' ? ' ' . $tool : '');
    $slug = function_exists('cad_autoname_slugify') ? cad_autoname_slugify($title) : trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
    $msg = 'Generate tool outline bin: ' . $grid . ' grid, ' . cad_to_fmt((float)$s['height_u']) . 'U (' . cad_to_fmt((float)$s['H']) . ' mm), '
        . cad_to_fmt((float)$s['pocket_depth']) . ' mm deep pocket, ' . cad_to_fmt((float)$s['clearance']) . ' mm clearance, '
        . count($s['outline']) . ' outline points' . ($s['scoops'] ? ', ' . count($s['scoops']) . ' finger scoop' . (count($s['scoops']) === 1 ? '' : 's') : '')
        . ', ' . ($s['lip'] ? 'stacking lip' : 'no stacking lip') . ($tool !== '' ? '; ' . $tool : '');
    return ['slug' => substr(trim($slug, '-'), 0, 63), 'title' => $title, 'message' => mb_substr($msg, 0, 200)];
}

function cad_to_description(array $s): string {
    if (($s['layout_mode'] ?? '') === 'multi') {
        return cad_to_multi_description($s);
    }
    return 'Gridfinity ' . $s['grid_x'] . ' × ' . $s['grid_y'] . ' bin with a pocket traced from a photo of a tool'
        . ($s['tool_name'] !== '' ? ' (' . $s['tool_name'] . ')' : '') . ', generated by the CAD Repo Tool Outline Generator. '
        . 'Pocket ' . cad_to_fmt((float)$s['pocket_w']) . ' × ' . cad_to_fmt((float)$s['pocket_d']) . ' mm, '
        . cad_to_fmt((float)$s['pocket_depth']) . ' mm deep, with ' . cad_to_fmt((float)$s['clearance']) . ' mm clearance around the traced outline'
        . ($s['scoops'] ? ' and ' . count($s['scoops']) . ' finger scoop' . (count($s['scoops']) === 1 ? '' : 's') : '') . '. '
        . 'Bin height ' . cad_to_fmt((float)$s['height_u']) . 'U (' . cad_to_fmt((float)$s['H']) . ' mm), ' . cad_to_fmt((float)$s['floor_under']) . ' mm of material under the pocket above the feet. '
        . ($s['lip'] ? 'Stacking lip.' : 'No stacking lip.');
}

function cad_to_rows(array $s): array {
    if (($s['layout_mode'] ?? '') === 'multi') {
        return cad_to_multi_rows($s);
    }
    $rows = [];
    $papers = cad_to_papers();
    $rows[] = ['Reference paper', $papers[$s['paper']][0]];
    $rows[] = ['Outline points', (string)count($s['outline'])];
    $rows[] = ['Traced outline size', cad_to_fmt((float)$s['outline_w']) . ' × ' . cad_to_fmt((float)$s['outline_h']) . ' mm (as photographed)'];
    $rows[] = ['Clearance offset', cad_to_fmt((float)$s['clearance'], 2) . ' mm'];
    $rows[] = ['Pocket size', cad_to_fmt((float)$s['pocket_w']) . ' × ' . cad_to_fmt((float)$s['pocket_d']) . ' mm'];
    $rows[] = ['Pocket depth', cad_to_fmt((float)$s['pocket_depth']) . ' mm'];
    $rows[] = ['Finger scoops', $s['scoops'] ? (string)count($s['scoops']) : 'none'];
    if ($s['scoops']) $rows[] = ['Scoop shape', cad_to_scoop_shape_row($s)];
    $rows[] = ['Pocket top edge radius', cad_to_fillet_row((float)($s['pocket_top_radius'] ?? 0), (float)($s['pocket_top_radius_used'] ?? 0))];
    $rows[] = ['Pocket floor fillet radius', (float)($s['pocket_floor_radius'] ?? 0) > 0 ? cad_to_fmt((float)$s['pocket_floor_radius'], 2) . ' mm' : 'off'];
    $rows[] = ['Rotation', cad_to_fmt((float)$s['rotation_used'], 1) . '°' . ($s['rotation_mode'] === 'auto' ? ' (auto)' : '')];
    $rows[] = ['Grid', $s['grid_x'] . ' × ' . $s['grid_y'] . ' (' . cad_to_fmt((float)$s['W']) . ' × ' . cad_to_fmt((float)$s['D']) . ' mm)' . ($s['grid_mode'] === 'auto' ? ', auto' : '')];
    $rows[] = ['Minimum wall', cad_to_fmt((float)$s['wall_margin']) . ' mm'];
    $rows[] = ['Height', cad_to_fmt((float)$s['height_u']) . 'U (' . cad_to_fmt((float)$s['H']) . ' mm)' . ($s['lip'] ? ' + 4.4 mm stacking lip' : ', no stacking lip')];
    $rows[] = ['Material under pocket', cad_to_fmt((float)$s['floor_under']) . ' mm above the feet'];
    foreach (cad_to_magnet_rows($s) as $row) $rows[] = $row;
    return $rows;
}

function cad_to_svg_magnets(array $mags): string {
    // Same high-contrast style as the editor: amber fill, white halo, dark brown outline.
    $h = '';
    foreach ($mags as $m) {
        $x = round((float)$m['x'], 3); $y = round((float)$m['y'], 3);
        if (($m['shape'] ?? 'disc') === 'disc') {
            $rr = round(((float)$m['d']) / 2, 3);
            $h .= '<circle cx="' . $x . '" cy="' . $y . '" r="' . $rr . '" fill="none" stroke="#ffffff" stroke-width="1.3" stroke-opacity="0.95"/>';
            $h .= '<circle cx="' . $x . '" cy="' . $y . '" r="' . $rr . '" fill="#f59e0b" fill-opacity="0.9" stroke="#7c2d12" stroke-width="0.6"/>';
        } else {
            $geo = ' x="' . round($x - $m['l'] / 2, 3) . '" y="' . round($y - $m['w'] / 2, 3) . '" width="' . round((float)$m['l'], 3) . '" height="' . round((float)$m['w'], 3) . '" transform="rotate(' . round((float)$m['rot'], 2) . ' ' . $x . ' ' . $y . ')"';
            $h .= '<rect' . $geo . ' fill="none" stroke="#ffffff" stroke-width="1.3" stroke-opacity="0.95"/>';
            $h .= '<rect' . $geo . ' fill="#f59e0b" fill-opacity="0.9" stroke="#7c2d12" stroke-width="0.6"/>';
        }
    }
    return $h;
}

function cad_to_svg(array $s): string {
    if (($s['layout_mode'] ?? '') === 'multi') {
        return cad_to_multi_svg($s);
    }
    $W = (float)$s['W']; $D = (float)$s['D'];
    $pad = 6;
    $vb = (-$W / 2 - $pad) . ' ' . (-$D / 2 - $pad) . ' ' . ($W + 2 * $pad) . ' ' . ($D + 2 * $pad);
    $h = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . $vb . '" style="width:100%;height:auto;background:#fff;border:1px solid #ddd" role="img" aria-label="Top view of the tool outline bin">';
    $h .= '<g transform="scale(1,-1)">';
    $r = 3.75;
    $x0 = -$W / 2; $y0 = -$D / 2; $x1 = $W / 2; $y1 = $D / 2;
    $h .= '<path d="M' . ($x0 + $r) . ',' . $y0 . ' H' . ($x1 - $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . $x1 . ',' . ($y0 + $r) . ' V' . ($y1 - $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . ($x1 - $r) . ',' . $y1 . ' H' . ($x0 + $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . $x0 . ',' . ($y1 - $r) . ' V' . ($y0 + $r) . ' A' . $r . ',' . $r . ' 0 0 0 ' . ($x0 + $r) . ',' . $y0 . ' Z" fill="#e5e7eb" stroke="#374151" stroke-width="0.5"/>';
    for ($i = 1; $i < $s['grid_x']; $i++) {
        $x = -$W / 2 + $i * 42 - 0.25 * 0;
        $x = -$s['grid_x'] * 21 + $i * 42;
        $h .= '<line x1="' . $x . '" y1="' . $y0 . '" x2="' . $x . '" y2="' . $y1 . '" stroke="#cbd5e1" stroke-width="0.3"/>';
    }
    for ($i = 1; $i < $s['grid_y']; $i++) {
        $y = -$s['grid_y'] * 21 + $i * 42;
        $h .= '<line x1="' . $x0 . '" y1="' . $y . '" x2="' . $x1 . '" y2="' . $y . '" stroke="#cbd5e1" stroke-width="0.3"/>';
    }
    $path = static function (array $pts): string {
        if (!$pts) return '';
        $d = '';
        foreach ($pts as $i => $p) $d .= ($i ? ' L' : 'M') . round($p[0], 3) . ',' . round($p[1], 3);
        return $d . ' Z';
    };
    if ($s['pocket']) {
        $h .= '<path d="' . $path($s['pocket']) . '" fill="#bfdbfe" stroke="#1d4ed8" stroke-width="0.5"/>';
        $h .= '<path d="' . $path($s['outline_placed']) . '" fill="none" stroke="#111827" stroke-width="0.4" stroke-dasharray="1.5 1"/>';
    } else {
        $h .= '<text x="0" y="0" transform="scale(1,-1)" font-size="5" text-anchor="middle" fill="#6b7280">No outline yet</text>';
    }
    $h .= cad_to_svg_magnets($s['magnets_placed'] ?? []);
    $h .= '</g></svg>';
    return $h;
}

function cad_to_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['outline'] = null;
    if (!preg_match('/^\.outline-gen-[a-f0-9]{10}$/', $id)) return;
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

/** If a SolidCraft error came from an optional scoop seam cut, strip it from $json and return a warning. */
function cad_to_strip_failing_seam(string $json, string $err, array &$scoopHits): ?string {
    if (!preg_match('/error:\s*step\s+(\d+)\b/i', $err, $m)) return null;
    $step = (int)$m[1];
    $cmds = json_decode((string)@file_get_contents($json), true);
    if (!is_array($cmds) || $step < 1 || $step > count($cmds)) return null;
    $cmd = $cmds[$step - 1];
    $params = is_array($cmd['params'] ?? null) ? $cmd['params'] : [];
    $name = (string)($params['name'] ?? '');
    if (($cmd['command'] ?? '') !== 'solid.extrude' || !preg_match('/^(.+S\d+)Seam(\d+)Cut$/', $name, $sm)) return null;
    $scoopKey = $sm[1];
    $seamSk = $sm[1] . 'Seam' . $sm[2];
    $scoopHits[$scoopKey] = ($scoopHits[$scoopKey] ?? 0) + 1;
    $dropAllForScoop = $scoopHits[$scoopKey] >= 2;
    $out = [];
    $n = count($cmds);
    for ($i = 0; $i < $n; $i++) {
        $c = $cmds[$i];
        $p = is_array($c['params'] ?? null) ? $c['params'] : [];
        $skName = (string)($p['name'] ?? '');
        $match = ($c['command'] ?? '') === 'sketch.create' && ($dropAllForScoop ? str_starts_with($skName, $scoopKey . 'Seam') : $skName === $seamSk);
        if ($match) {
            while ($i < $n && ($cmds[$i]['command'] ?? '') !== 'solid.extrude') $i++;
            continue;
        }
        if (isset($c['params']) && $c['params'] === []) $c['params'] = new stdClass();
        $out[] = $c;
    }
    if (count($out) === $n) return null;
    file_put_contents($json, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "
");
    return $dropAllForScoop
        ? 'Skipped remaining scoop seam rounding on ' . $scoopKey . ' because SolidCraft could not cut it.'
        : 'Skipped scoop seam slice ' . $seamSk . ' because SolidCraft could not cut it.';
}

function cad_to_build_with_fallback(string $json, string $out, bool $sc = false): array {
    cad_to_require_bins();
    $warnings = []; $scoopHits = [];
    for ($try = 0; $try < 6; $try++) {
        $b = cad_bin_build($json, $out, $sc, 'tool-outline');
        if ($b['ok']) return ['ok' => true, 'warnings' => $warnings];
        $w = cad_to_strip_failing_seam($json, (string)($b['error'] ?? ''), $scoopHits);
        if ($w === null) return ['ok' => false, 'error' => (string)($b['error'] ?? 'SolidCraft build failed.'), 'warnings' => $warnings];
        $warnings[] = $w;
    }
    return ['ok' => false, 'error' => 'SolidCraft could not build the tool outline bin after skipping failing seam cuts.', 'warnings' => $warnings];
}

function cad_to_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) return 'The form expired. Reload the page and try again.';
    $r = cad_to_resolve($_POST);
    if (!$r['ok']) return implode(' ', $r['errors']);
    $s = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['3mf', 'stl', 'save', 'render'], true)) return 'Unknown action.';
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : cad_print_generator_default_preset($_POST);
    if (!isset($presets[$presetId])) $presetId = cad_print_generator_default_preset($_POST);
    $presetId = cad_print_generator_preset($_POST, $presetId);
    $base = cad_to_names($s)['slug'];
    $id = '.outline-gen-' . bin2hex(random_bytes(5));
    $tmp = CAD_DESIGNS . '/' . $id;
    if (!mkdir($tmp, 0775, true) && !is_dir($tmp)) return 'Could not create a temporary folder.';
    $GLOBALS['cad_staged_ids']['outline'] = $id;
    register_shutdown_function(static function () use ($id): void { cad_to_unstage($id); });
    try {
        cad_job_stage_safe('Generating design', 5);
        $json = $tmp . '/' . $base . '.json';
        if (file_put_contents($json, cad_to_json($s)) === false) return 'Could not write the generated design.';
        $brim = cad_3mf_gridfinity_brim_enabled($_POST);
        cad_job_stage_safe('Building with solidcraft-cli', 10, $action === 'save' ? ['build', 'pack', 'save'] : ($action === '3mf' ? ['build', 'pack'] : ['build']));
        $buildWarnings = [];
        if ($action === 'render' || $action === 'stl') {
            $stl = $tmp . '/' . $base . '.stl';
            $b = cad_to_build_with_fallback($json, $stl, false);
            if (!$b['ok']) return str_replace('the bin', 'the tool outline bin', $b['error']);
            $buildWarnings = $b['warnings'] ?? [];
            if ($action === 'stl') { cad_job_deliver($stl, $base . '.stl', 'model/stl'); return ''; }
            cad_job_stage_safe('Rendering preview', 75, ['build']);
            $png = $tmp . '/' . $base . '.png';
            $shot = cad_thumb_render($stl, $png);
            if (!$shot['ok']) return $shot['error'];
            $jobId = cad_job_current();
            if ($jobId === null) {
                header('Content-Type: image/png'); header('Cache-Control: no-store');
                readfile($png); cad_to_unstage($id); exit;
            }
            if (!@copy($png, cad_job_dir($jobId) . '/preview.png')) return 'Could not store the preview image.';
            $doneStage = $buildWarnings ? 'Preview ready (Warning: ' . implode(' ', $buildWarnings) . ')' : 'Preview ready';
            cad_job_update($jobId, ['state' => 'done', 'stage' => $doneStage, 'percent' => 100, 'preview' => true, 'finished' => microtime(true)]);
            return '';
        }
        $dest = $tmp . '/' . $base . '.3mf';
        $scoopHits = []; $built = ['ok' => false, 'error' => 'unknown error'];
        for ($try = 0; $try < 6; $try++) {
            $built = cad_build_multiplate_3mf($id, [['rel' => $id . '/' . $base . '.json', 'name' => cad_to_names($s)['title'], 'gridfinity_base' => true]], $dest, ['preset' => $presetId, 'brim' => $brim, 'fuzzy_skin' => cad_fuzzy_skin_enabled($_POST)]);
            if ($built['ok'] && is_file($dest)) break;
            $w = cad_to_strip_failing_seam($json, (string)($built['error'] ?? ''), $scoopHits);
            if ($w === null) break;
            $buildWarnings[] = $w;
            cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
        }
        if (!$built['ok'] || !is_file($dest)) return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        $pz = cad_to_magnet_apply_pause($dest, $s);
        if (!$pz['ok']) return (string)$pz['error'];
        if ($action === '3mf') { cad_job_deliver($dest, cad_print_material_filename($base, $presetId), 'model/3mf'); return ''; }

        $auto = cad_to_names($s);
        $names = function_exists('cad_autoname_for_save') ? cad_autoname_for_save($auto, $_POST) : ['ok' => true, 'slug' => $auto['slug'], 'title' => $auto['title'], 'message' => $auto['message']];
        if (!$names['ok']) return $names['error'];
        $slug = $names['slug']; $dir = CAD_DESIGNS . '/' . $slug;
        if (file_exists($dir)) {
            if (!cad_can_view_project($slug, $user)) return 'That project name is not available. Choose another project name.';
            return 'A project named ' . $slug . ' already exists. Choose another project name.';
        }
        $visibility = cad_requested_visibility($_POST);
        if ($visibility === null) return 'Visibility must be public or private.';
        if (!mkdir($dir, 0775)) return 'Could not create the project folder.';
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($dir . '/print-files', 0775, true)) {
            cad_rmdir_tree($dir); return 'Could not create the project folder.';
        }
        $sc = $tmp . '/' . $base . '.sc';
        $b = cad_bin_build($json, $sc, true, 'tool-outline');
        $params = cad_fuzzy_skin_params(cad_to_params($s), $_POST);
        $params['print_preset'] = $presetId;
        $ok = copy($json, $dir . '/' . $base . '.json')
          && copy($dest, $dir . '/print-files/' . $base . '.3mf')
          && (!$b['ok'] || copy($sc, $dir . '/' . $base . '.sc'))
          && copy(__FILE__, $dir . '/generate_tool_outline.php')
          && copy(__DIR__ . '/tool_outline_multi.php', $dir . '/tool_outline_multi.php')
          && copy(__DIR__ . '/tool_outline_magnets.php', $dir . '/tool_outline_magnets.php')
          && file_put_contents($dir . '/generator-params.json', json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") !== false;
        if ($ok && $s['image'] !== '') {
            $comma = strpos($s['image'], ',');
            $bytes = base64_decode(substr($s['image'], $comma + 1), true);
            if ($bytes !== false) {
                @file_put_contents($dir . '/outline-photo.' . (str_starts_with($s['image'], 'data:image/png') ? 'png' : 'jpg'), $bytes);
            }
        }
        if ($ok) {
            $svg = cad_to_svg($s);
            @file_put_contents($dir . '/outline-top-view.svg', $svg);
        }
        if (!$ok) { cad_rmdir_tree($dir); return 'Could not write the project files.'; }
        $readme = '# ' . $names['title'] . "\n\n" . cad_to_description($s) . "\n\n## Specifications\n\n";
        foreach (cad_to_rows($s) as $row) $readme .= '- **' . $row[0] . ':** ' . $row[1] . "\n";
        $readme .= "\n## Printing and regenerating\n\nPrint preset: " . $presetId . ". " . ($brim ? 'Brim enabled.' : 'No brim on the Gridfinity base.') . " Prints upright without supports.\n\n"
          . "generator-params.json contains the traced outline (mm, paper coordinates), finger scoops and all options. Regenerate with:\n\n"
          . "    php generate_tool_outline.php generator-params.json " . $base . ".json\n\n"
          . "    solidcraft-cli run " . $base . ".json --out " . $base . ".stl --save " . $base . ".sc\n";
        file_put_contents($dir . '/README.md', $readme);
        $meta = cad_project_meta($slug);
        $meta['title'] = $names['title'];
        $meta['status'] = 'Draft';
        $meta['printer'] = 'Bambu Lab X2D';
        $petg = function_exists('cad_print_preset_is_petg') && cad_print_preset_is_petg($presetId);
        $meta['material'] = $petg ? 'PETG' : 'ASA';
        $meta['description'] = cad_to_description($s);
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', ['gridfinity', 'tool-outline', 'tool-holder', $petg ? 'petg' : 'asa', 'bambu-x2d']))));
        $meta['notes'] = "Generated by the CAD Repo Tool Outline Generator.\nGenerator: generate_tool_outline.php with generator-params.json.\nPrint preset: " . (string)($presets[$presetId]['label'] ?? $presetId) . '.';
        $meta['file_settings'] = cad_3mf_gridfinity_file_settings($dir, $base, $brim);
        $mbom = cad_to_magnet_bom($s);
        if ($mbom) $meta['bom'] = $mbom;
        $meta['generator'] = ['name' => 'tool-outline', 'script' => 'generate_tool_outline.php', 'print_preset' => $presetId, 'nozzle' => cad_nozzle_generator_request($_POST['nozzle'] ?? null), 'parameters' => $params];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_print_material_save($slug, $dir, $base, $presetId);
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);
        if (function_exists('cad_thumb_auto')) { cad_job_stage_safe('Rendering thumbnail', 92); cad_thumb_auto($slug); }
        $c = cad_git_commit_paths([$slug], mb_substr($names['message'], 0, 200), $user);
        if (function_exists('cad_revision_auto_initial')) cad_revision_auto_initial($slug, $user);
        cad_to_unstage($id);
        $saveNote = 'Saved ' . $slug . ' to CAD Repo and committed it.' . ($buildWarnings ? ' Warning: ' . implode(' ', $buildWarnings) : '');
        [$msg, $kind] = cad_commit_note($c, $saveNote);
        cad_flash($msg, $kind);
        cad_job_finish_redirect('/project/' . rawurlencode($slug), 'Saved ' . $slug . ' to CAD Repo.');
    } catch (Throwable $e) {
        return 'Could not build the tool outline bin: ' . $e->getMessage();
    } finally {
        cad_to_unstage($id);
    }
    return '';
}

function cad_to_page(array $user): void {
    require_once __DIR__ . '/autoname.php';
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $action = $method === 'POST' ? (string)($_POST['action'] ?? '') : '';
    $libAction = (string)(($method === 'POST' ? $_POST['action'] : $_GET['action']) ?? '');
    if (str_starts_with($libAction, 'library-')) {
        cad_to_library_api($user);
    }
    if ($action === 'preview' || $action === 'autoname') {
        header('Content-Type: application/json');
        if (!cad_csrf_ok()) {
            cad_session_release();
            http_response_code(400);
            echo json_encode(['ok' => false, 'errors' => ['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $r = cad_to_resolve($_POST);
        $auto = cad_to_names($r['spec']);
        $autoPayload = function_exists('cad_autoname_payload') ? cad_autoname_payload($auto) : $auto;
        if ($action === 'autoname') {
            echo json_encode(['autoname' => $autoPayload], JSON_UNESCAPED_SLASHES);
        } else {
            $s = $r['spec'];
            $rows = '';
            foreach (cad_to_rows($s) as $row) $rows .= '<tr><th>' . cad_h($row[0]) . '</th><td>' . cad_h($row[1]) . '</td></tr>';
            echo json_encode([
                'ok' => $r['ok'], 'errors' => $r['errors'], 'warnings' => $r['warnings'],
                'svg' => cad_to_svg($s), 'rows' => $rows,
                'grid_x' => $s['grid_x'], 'grid_y' => $s['grid_y'], 'rotation_used' => $s['rotation_used'],
                'pocket' => $s['pocket'], 'outline_placed' => $s['outline_placed'],
                'autoname' => $autoPayload,
            ], JSON_UNESCAPED_SLASHES);
        }
        exit;
    }
    cad_gen_sweep();
    $in = $_GET; $error = '';
    if ($method === 'POST') {
        $in = $_POST;
        $error = cad_job_handle_generator_post('tool-outline', $user) ?? '';
    }
    // Arrays restored from a project become JSON strings for the hidden fields.
    foreach (['outline', 'scoops', 'paper_corners', 'layout', 'magnets'] as $k) {
        if (isset($in[$k]) && is_array($in[$k])) {
            $in[$k] = json_encode($in[$k], JSON_UNESCAPED_SLASHES);
        }
    }
    $r = cad_to_resolve($in); $s = $r['spec'];
    $hasOutline = count($s['outline']) >= 3;
    if (!$r['ok'] && $error === '' && $hasOutline) $error = implode(' ', $r['errors']);
    $printPresets = cad_3mf_presets();
    $printId = is_string($in['print_preset'] ?? null) && isset($printPresets[$in['print_preset']]) ? $in['print_preset'] : cad_print_generator_default_preset($in);
    $printId = cad_print_generator_preset($in, $printId);

    $h = '<div class="bracket-page tool-outline-page"><h1>Tool Outline Generator</h1>' . cad_gensave_banner($user) . ''
      . '<p class="muted">Make a Gridfinity bin with a pocket shaped like a tool. Photograph the tool lying on a sheet of paper, check the paper corners, trace and adjust the outline, then build the bin.</p>';
    if ($error !== '') $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    $h .= '<style>
main.wrap:has(.tool-outline-page){max-width:1500px}
@media(min-width:1000px){.tool-outline-page .bracket-layout{grid-template-columns:minmax(0,5fr) minmax(0,6fr)}}
.to-canvas-wrap{position:relative;width:100%;background:#f3f4f6;border:1px solid #d1d5db;border-radius:6px;overflow:hidden;touch-action:none}
.to-canvas-wrap canvas{display:block;width:100%;height:auto}
.to-tools{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:8px 0}
.to-tools button{padding:5px 10px}
.to-status{margin:6px 0;display:block}
.to-status{clear:both;display:block}
.to-legend{clear:both;display:block;margin-top:8px;padding-top:6px;border-top:1px solid #e5e7eb}
/* The shared footer is position:fixed at the viewport corner, which floats over the tall outline editor. On this page keep it in normal flow at the page bottom. */
body:has(.tool-outline-page) footer.ver{position:static;display:block;text-align:right;padding:4px 18px 14px;margin:0}
.to-modes{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 12px}
.to-modes button[aria-pressed=true]{background:#1d4ed8;color:#fff;border-color:#1d4ed8}
#to-magnet-tool[aria-pressed=true]{background:#d97706;color:#fff;border-color:#b45309;font-weight:600}
.to-magnet-count{font-weight:600;color:#92400e;background:#fef3c7;border:1px solid #f59e0b;border-radius:4px;padding:2px 8px}
.to-magnet-status{display:block;margin:2px 0 6px;color:#1f2937}
.to-magnet-status.warn{color:#b45309;font-weight:600}
.to-lib{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;margin-top:8px}
.to-lib-card{border:1px solid #d1d5db;border-radius:6px;padding:6px;background:#fff;display:flex;flex-direction:column;gap:4px}
.to-lib-card img,.to-lib-card .to-lib-nothumb{width:100%;height:80px;object-fit:contain;background:#f3f4f6;border-radius:4px}
.to-lib-card .to-lib-name{font-weight:600;font-size:13px;overflow-wrap:anywhere}
.to-lib-card .to-tools{margin:2px 0 0}
.to-lib-card button{padding:3px 7px;font-size:12px}
.to-detected{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0}
.to-detected button{padding:4px 8px}
.to-detected button.active{outline:2px solid #1d4ed8}
.to-pick{width:100%;border-collapse:collapse;font-size:13px}
.to-pick td,.to-pick th{padding:3px 4px;border-bottom:1px solid #e5e7eb;text-align:left}
.to-pick input[type=number]{width:64px}
.tm-progress{height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;margin:6px 0}
.tm-progress div{height:100%;width:0;background:#1d4ed8;transition:width .15s}
.tool-outline-page [hidden]{display:none!important}
#tm-canvas{cursor:grab}
.to-legend span{display:inline-block;margin-right:12px}
.to-legend i{display:inline-block;width:18px;height:0;border-top:3px solid;vertical-align:middle;margin-right:4px}
</style>';
    $h .= '<form method="post" action="' . cad_h(cad_url('/tool-outline')) . '" id="tool-outline-form" enctype="multipart/form-data">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $h .= '<input type="hidden" name="outline" id="to-outline" value="' . cad_h(is_string($in['outline'] ?? null) ? $in['outline'] : '') . '">';
    $h .= '<input type="hidden" name="scoops" id="to-scoops" value="' . cad_h(is_string($in['scoops'] ?? null) ? $in['scoops'] : '[]') . '">';
    $magVal = $in['magnets'] ?? '[]';
    if (is_array($magVal)) $magVal = json_encode($magVal, JSON_UNESCAPED_SLASHES);
    if (!is_string($magVal) || $magVal === '') $magVal = '[]';
    $h .= '<input type="hidden" name="magnets" id="to-magnets" value="' . cad_h($magVal) . '">';
    $h .= '<input type="hidden" name="paper_corners" id="to-corners" value="' . cad_h(is_string($in['paper_corners'] ?? null) ? $in['paper_corners'] : '') . '">';
    $h .= '<input type="hidden" name="image" id="to-image" value="' . cad_h($s['image']) . '">';
    $h .= '<input type="hidden" name="detail" id="to-detail-field" value="' . (int)$s['detail'] . '">';
    $multi = cad_to_is_multi($in);
    $layoutVal = $in['layout'] ?? '';
    if (is_array($layoutVal)) $layoutVal = json_encode($layoutVal, JSON_UNESCAPED_SLASHES);
    if (!is_string($layoutVal)) $layoutVal = '';
    $h .= '<input type="hidden" name="layout_mode" id="to-layout-mode" value="' . ($multi ? 'multi' : 'single') . '">';
    $h .= '<input type="hidden" name="layout" id="to-layout" value="' . cad_h($layoutVal) . '">';
    $h .= '<div class="to-modes" role="group" aria-label="Layout mode">'
      . '<button type="button" class="btn secondary" id="to-mode-single" aria-pressed="' . ($multi ? 'false' : 'true') . '">Single tool</button>'
      . '<button type="button" class="btn secondary" id="to-mode-multi" aria-pressed="' . ($multi ? 'true' : 'false') . '">Multi-tool layout</button>'
      . '<span class="small muted" id="to-mode-hint">Single tool builds one pocket from the outline in the editor. Multi-tool packs tools from the library into one bin.</span></div>';
    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';

    $num = static function (string $key, string $label, float $min, float $max, string $step, string $hint = '') use ($s): string {
        return '<label>' . cad_h($label) . '<input type="number" name="' . $key . '" id="to-' . $key . '" min="' . $min . '" max="' . $max . '" step="' . $step . '" value="' . cad_h(cad_to_fmt((float)$s[$key], 2)) . '">'
          . ($hint !== '' ? '<span class="small muted">' . cad_h($hint) . '</span>' : '') . '</label>';
    };
    $sel = static function (string $key, string $label, array $opts, string $value, string $hint = ''): string {
        $o = '<label>' . cad_h($label) . '<select name="' . cad_h($key) . '" id="to-' . cad_h($key) . '">';
        foreach ($opts as $k => $v) $o .= '<option value="' . cad_h((string)$k) . '"' . ((string)$k === $value ? ' selected' : '') . '>' . cad_h($v) . '</option>';
        return $o . '</select>' . ($hint !== '' ? '<span class="small muted">' . cad_h($hint) . '</span>' : '') . '</label>';
    };

    $h .= '<section class="panel"><h2>1. Photo</h2><div class="bracket-fields">';
    $papers = [];
    foreach (cad_to_papers() as $k => $p) $papers[$k] = $p[0];
    $h .= $sel('paper', 'Reference paper', $papers, $s['paper'], 'The sheet the tool lies on. Its corners set the scale.');
    $h .= '<label>Tool name (optional)<input type="text" name="tool_name" id="to-tool_name" maxlength="60" value="' . cad_h($s['tool_name']) . '" placeholder="e.g. 10 mm wrench"><span class="small muted">Used in the automatic project name.</span></label>';
    $h .= '<div style="grid-column:1/-1"><label>Photo of the tool on the paper<input type="file" id="to-file" accept="image/*"></label>'
        . '<p class="small muted">Shoot from above in even light, with the whole sheet in view and a darker background around it. JPEG, PNG or iPhone photos your browser can open.</p></div>';
    $h .= '</div>';
    $h .= '<div class="to-tools"><button type="button" class="btn secondary" id="to-redetect">Detect paper corners again</button>'
        . '<button type="button" class="btn" id="to-flatten">Flatten and trace</button>'
        . '<span class="small muted">Drag the four corner handles onto the paper corners if needed.</span></div>';
    $h .= '<div class="to-canvas-wrap" id="to-photo-wrap"><canvas id="to-photo" width="800" height="600"></canvas></div>';
    $h .= '<p class="to-status small" id="to-photo-status">No photo loaded.</p>';
    $h .= '<div id="to-detected-box" hidden><p class="small" id="to-detected-status"></p><div class="to-detected" id="to-detected"></div>'
        . '<div class="to-tools"><label class="small">Minimum tool area (mm²) <input type="number" id="to-min-area" min="5" max="5000" step="any" value="40" style="width:80px"></label>'
        . '<label class="small">Merge gap (mm) <input type="number" id="to-merge-gap" min="0" max="30" step="any" value="3" style="width:70px"></label>'
        . '<label class="small">Edge margin (mm) <input type="number" id="to-edge-margin" min="0" max="20" step="any" value="4" style="width:70px"></label>'
        . '<button type="button" class="btn secondary" id="to-redetect-tools">Detect tools again</button>'
        . '<button type="button" class="btn secondary" id="to-merge-detected">Merge selected</button>'
        . '<button type="button" class="btn secondary" id="to-delete-detected">Delete selected</button></div></div>';
    $h .= '</section>';

    $h .= '<section class="panel"><h2>3. Pocket and bin</h2><div class="bracket-fields">';
    $h .= $num('clearance', 'Clearance offset (mm)', 0, 10, 'any', 'Added all around the outline. Default 1.5 mm.');
    $h .= $num('pocket_depth', 'Pocket depth (mm)', 1, 200, 'any', 'A photo cannot measure thickness. Enter how deep the tool should sit.');
    $h .= $sel('rotation_mode', 'Rotation', ['auto' => 'Auto: fit the smallest grid', 'manual' => 'Manual angle'], $s['rotation_mode']);
    $h .= $num('rotation', 'Manual rotation (degrees)', -360, 360, 'any', 'Counter-clockwise, seen from above.');
    $h .= $sel('grid_mode', 'Grid size', ['auto' => 'Auto: smallest Gridfinity footprint that fits', 'manual' => 'Manual'], $s['grid_mode']);
    $h .= $num('grid_x', 'Grid width (units)', 1, 6, '1', '42 mm per unit.');
    $h .= $num('grid_y', 'Grid depth (units)', 1, 6, '1');
    $h .= $num('pocket_top_radius', 'Pocket top edge radius (mm)', 0, 5, 'any', 'Rounds the rim where the pocket and finger scoops meet the bin top. 0 = off. Default 1.5 mm; limited to 40% of the wall beside the pocket.');
    $h .= $num('pocket_floor_radius', 'Pocket floor fillet radius (mm)', 0, 4, 'any', 'Rounds the corner where the pocket floor meets its walls and the scoop bottoms. 0 = off. Default 1 mm; shrinks in narrow pockets.');
    $h .= $num('wall_margin', 'Minimum wall around pocket (mm)', 1.6, 20, 'any', 'Default 3 mm.');
    $h .= $sel('height_mode', 'Height units', ['u' => 'Gridfinity units (7 mm)', 'mm' => 'Millimetres'], $s['height_mode']);
    $h .= $num('height_u', 'Height (U)', 1, 30, 'any', 'Without the stacking lip.');
    $h .= $num('height_mm', 'Height (mm)', 7, 210, 'any');
    $h .= '<label class="check"><input type="hidden" name="lip" value="0"><input type="checkbox" name="lip" value="1" id="to-lip"' . ($s['lip'] ? ' checked' : '') . '> Stacking lip</label>';
    $h .= '<p class="small muted" style="grid-column:1/-1">At least 2 mm of material stays under the pocket, above the 4.75 mm Gridfinity feet.</p>';
    $h .= '</div></section>';

    // Final steps are assembled here and rendered after the previews and summary.
    $beforeFinalPanels = $h;
    $h = '<section class="panel gen-print-panel" id="gen-print-settings"><h2>4. Print settings</h2><div class="bracket-fields">';
    $h .= cad_print_material_field($in, $printId);
    $po = [];
    foreach ($printPresets as $k => $p) $po[$k] = (string)$p['label'];
    $h .= $sel('print_preset', 'Print preset', $po, $printId);
    $h .= cad_3mf_gridfinity_brim_field($in);
    $h .= cad_fuzzy_skin_field($in);
    $h .= cad_nozzle_generator_field($in);
    $h .= '</div></section>';
    $h .= '<section class="panel gen-final-panel"><h2>5. Generate</h2>';
    $h .= '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h .= '<p class="small muted">Preview builds the bin and shows an isometric picture. Nothing is downloaded.</p>';
    $h .= '<div class="actions"><button class="btn" type="submit" name="action" value="3mf">Download .3MF</button><button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button></div>';
    $h .= cad_autoname_fields(cad_autoname_payload(cad_to_names($s)), $in);
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : CAD_DEFAULT_VISIBILITY));
    $h .= '' . cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h .= '<p class="small muted">Saving creates a project with the SolidCraft design, a Bambu Studio .3mf, the generator script and its parameters (including the outline and flattened photo), a thumbnail, and Rev A.</p></section>';
    $finalPanels = $h;
    $h = $beforeFinalPanels;

    $h .= '</div>';

    $rows = '';
    foreach (cad_to_rows($s) as $row) $rows .= '<tr><th>' . cad_h($row[0]) . '</th><td>' . cad_h($row[1]) . '</td></tr>';
    $h .= '<div class="bracket-side-col"><section class="panel"><h2>2. Outline</h2>'
      . '<p class="small muted">Drag points to adjust. Double-click an edge to add a point. Right-click or Alt-click a point to delete it. The dashed line is the traced tool; the solid blue line is the pocket after the clearance offset and finger scoops.</p>'
      . '<div class="to-tools"><label class="small">Detail <input type="range" id="to-detail" min="0" max="100" step="1" value="' . (int)$s['detail'] . '"></label>'
      . '<button type="button" class="btn secondary" id="to-undo">Undo</button>'
      . '<button type="button" class="btn secondary" id="to-reset">Reset to auto trace</button>'
      . '<button type="button" class="btn secondary" id="to-scoop-add">Add finger scoop</button>'
      . '<button type="button" class="btn secondary" id="to-scoop-auto">Auto scoop at widest point</button>'
      . '<button type="button" class="btn secondary" id="to-scoop-clear">Remove scoops</button>'
      . '<label class="small">Finger scoop diameter (mm) <input type="number" id="to-scoop-diameter" min="4" max="60" step="any" value="16" style="width:70px"></label>'
      . '<span class="small muted">New scoops use this size. Click a scoop to select it, then change the diameter or drag its square handle.</span></div>'
      . '<div class="to-tools"><label class="small">Scoop shape <select name="scoop_shape" id="to-scoop-shape">' . implode('', array_map(static fn($k, $v) => '<option value="' . cad_h($k) . '"' . ((($s['scoop_shape'] ?? 'filleted') === $k) ? ' selected' : '') . '>' . cad_h($v) . '</option>', array_keys(cad_to_scoop_shapes()), cad_to_scoop_shapes())) . '</select></label>'
      . '<span class="small muted">Filleted (default for new designs) rounds the corner where the scoop wall meets the scoop floor and rounds the top rim like the pocket. Bowl is a fully rounded dish down to the pocket depth. Straight is the original vertical cylinder. Filleted and Bowl also round the vertical seams where a scoop meets the pocket wall. Projects saved before 0.33.0 reopen as Straight.</span></div>'
      . '<div class="to-tools" id="to-magnet-tools"><button type="button" class="btn secondary" id="to-magnet-tool" aria-pressed="false">Magnet</button>'
      . '<span class="small to-magnet-count" id="to-magnet-count">Magnets: 0</span>'
      . '<label class="small">Type <select id="to-magnet-preset">' . implode('', array_map(static fn($k, $p) => '<option value="' . cad_h($k) . '">' . cad_h($p['label']) . '</option>', array_keys(cad_to_magnet_presets()), cad_to_magnet_presets())) . '</select></label>'
      . '<label class="small" id="to-magnet-custom-d-wrap" hidden>D <input type="number" id="to-magnet-custom-d" min="2" max="60" step="any" value="6" style="width:60px"></label>'
      . '<label class="small" id="to-magnet-custom-l-wrap" hidden>L <input type="number" id="to-magnet-custom-l" min="2" max="80" step="any" value="10" style="width:60px"></label>'
      . '<label class="small" id="to-magnet-custom-w-wrap" hidden>W <input type="number" id="to-magnet-custom-w" min="2" max="80" step="any" value="5" style="width:60px"></label>'
      . '<label class="small" id="to-magnet-custom-t-wrap" hidden>T <input type="number" id="to-magnet-custom-t" min="0.5" max="20" step="any" value="2" style="width:60px"></label>'
      . '<button type="button" class="btn secondary" id="to-magnet-rotate">Rotate selected 15°</button>'
      . '<button type="button" class="btn secondary" id="to-magnet-delete">Delete selected magnet</button>'
      . '<button type="button" class="btn secondary" id="to-magnet-apply">Set selected magnet to this type</button>'
      . '<span class="small muted">With Magnet on, click inside the pocket to drop a magnet. Drag to move. Right-click or Alt-click a magnet to delete it. Each magnet keeps its own type.</span></div>'
      . '<div class="small to-magnet-status" id="to-magnet-status" role="status" aria-live="polite"></div>'
      . '<div class="to-tools"><label class="small">Magnet install <select name="magnet_mode" id="to-magnet-mode">'
      . '<option value="press"' . ((($s['magnet_mode'] ?? 'glue') === 'press') ? ' selected' : '') . '>Press-fit</option>'
      . '<option value="glue"' . ((($s['magnet_mode'] ?? 'glue') === 'glue') ? ' selected' : '') . '>Glue-in (super glue)</option>'
      . '<option value="hidden"' . ((($s['magnet_mode'] ?? 'glue') === 'hidden') ? ' selected' : '') . '>Hidden (print pause)</option>'
      . '</select></label>'
      . '<label class="small">Magnet fit clearance (mm, radial) <input type="number" name="magnet_clearance" id="to-magnet-clearance" min="0" max="1" step="any" value="' . cad_h(cad_to_fmt((float)($s['magnet_clearance'] ?? 0.25), 2)) . '" style="width:70px"></label>'
      . '<span class="small muted" id="to-magnet-mode-hint"></span></div>'
      . '<div class="small muted"><div>Press-fit: tight recess, about 0.10 mm radial clearance; the magnet sits flush and friction holds it.</div><div>Glue-in (super glue): looser recess, about 0.25 mm radial clearance; seat depth equals the magnet thickness so it sits flush, and discs get a 0.4 mm deeper center dimple for glue.</div><div>Hidden (print pause): enclosed cavity under the pocket floor with a thin skin; the 3MF pauses so the magnets can be inserted. About 0.25 mm radial clearance.</div></div>'
      . '<div class="to-tools"><label class="small">Fill gaps narrower than (mm) <input type="number" name="fill_gaps" id="to-fill-gaps" min="0" max="40" step="any" value="' . cad_h(cad_to_fmt((float)($s['fill_gaps'] ?? 0), 2)) . '" style="width:70px"></label>'
      . '<span class="small muted">0 = off. Closes narrow gaps in the pocket, for example between the keys of a hex key set. Shown live in the editor.</span></div>'
      . '<div class="to-canvas-wrap" id="to-edit-wrap"><canvas id="to-edit" width="800" height="1000"></canvas></div>'
      . '<p class="to-status small" id="to-edit-status" style="clear:both">Flatten a photo to trace the tool, or reopen a saved project.</p>'
      . '<p class="small muted to-legend"><span><i style="border-color:#111827;border-top-style:dashed"></i>Traced outline</span><span><i style="border-color:#1d4ed8"></i>Pocket with clearance</span><span><i style="border-color:#dc2626"></i>Finger scoop</span><span><i style="border-color:#b45309;background:#f59e0b"></i>Magnet</span></p>'
      . '<div class="to-tools" id="to-lib-save-row"><label class="small">Library name <input type="text" id="to-lib-name" maxlength="60" placeholder="e.g. 10 mm wrench"></label>'
      . '<label class="small">Visibility <select id="to-lib-visibility"><option value="private">Private</option><option value="public">Public</option></select></label>'
      . '<button type="button" class="btn secondary" id="to-lib-save">Save outline to tool library</button>'
      . '<button type="button" class="btn secondary" id="to-lib-save-all" hidden>Save all detected tools</button>'
      . '<button type="button" class="btn secondary" id="to-lib-cancel-edit" hidden>Finish editing library tool</button>'
      . '<span class="small" id="to-lib-save-status"></span></div>'
      . '</section>'
      . '<section class="panel" id="to-library-panel"><h2>Tool library</h2>'
      . '<p class="small muted">Saved tool shapes. Your private tools are only visible to you and admins; public tools can be used by anyone signed in. Only the owner and admins can rename, edit or delete a tool.</p>'
      . '<div class="to-lib" id="to-library"><p class="small muted">Loading…</p></div></section>'
      . '<section class="panel to-multi-only" id="tm-panel"' . ($multi ? '' : ' hidden') . '><h2>Multi-tool layout</h2>'
      . '<p class="small muted">Pick tools from the library and set a quantity. Auto-pack places them largest first, trying rotations every 15° and keeping the smallest Gridfinity footprint that fits. Drag a tool to move it, use the round handle to rotate it, and pin tools to keep them in place when packing again.</p>'
      . '<table class="to-pick" id="tm-pick"><thead><tr><th>Tool</th><th>Qty</th><th>Depth (mm)</th><th>Clearance</th><th></th></tr></thead><tbody></tbody></table>'
      . '<div class="bracket-fields" style="margin-top:8px">'
      . '<label>Minimum wall between pockets (mm)<input type="number" name="pocket_gap" id="tm-gap" min="1.2" max="20" step="any" value="' . cad_h(cad_to_fmt((float)(is_numeric($in['pocket_gap'] ?? null) ? $in['pocket_gap'] : 2.5), 2)) . '"><span class="small muted">Default 2.5 mm. The wall to the bin edge uses the minimum wall around pocket setting.</span></label>'
      . '<label>Grid size<select id="tm-grid-mode"><option value="auto">Auto: smallest footprint that fits</option><option value="manual">Lock grid size</option></select></label>'
      . '<label>Locked grid width (units)<input type="number" id="tm-grid-x" min="1" max="6" step="1" value="3"></label>'
      . '<label>Locked grid depth (units)<input type="number" id="tm-grid-y" min="1" max="6" step="1" value="4"></label>'
      . '<label class="check"><input type="checkbox" id="tm-mirror" checked> Allow mirrored placements</label>'
      . '</div>'
      . '<div class="to-tools"><button type="button" class="btn" id="tm-pack">Auto-pack</button>'
      . '<button type="button" class="btn secondary" id="tm-repack">Re-pack around pinned tools</button>'
      . '<button type="button" class="btn secondary" id="tm-fit-grid">Fit grid to my layout</button>'
      . '<button type="button" class="btn secondary" id="tm-clear">Clear layout</button></div>'
      . '<div class="tm-progress" id="tm-progress" hidden><div></div></div>'
      . '<p class="small" id="tm-footprint" style="margin:6px 0 2px;font-weight:600"></p>'
      . '<p class="to-status small" id="tm-status">No tools placed yet.</p><p class="flash warn" id="tm-magnet-note" hidden></p>'
      . '<div class="to-canvas-wrap"><canvas id="tm-canvas" width="800" height="800"></canvas></div>'
      . '<div class="to-tools" id="tm-sel-tools"><span class="small" id="tm-sel-label">No tool selected.</span>'
      . '<button type="button" class="btn secondary" id="tm-rot-minus">−15°</button>'
      . '<button type="button" class="btn secondary" id="tm-rot-plus">+15°</button>'
      . '<label class="small">Angle <input type="number" id="tm-rot" step="any" style="width:70px"></label>'
      . '<button type="button" class="btn secondary" id="tm-flip">Flip</button>'
      . '<button type="button" class="btn secondary" id="tm-pin">Pin</button>'
      . '<label class="small">Depth (mm) <input type="number" id="tm-depth" min="1" max="200" step="any" style="width:70px"></label>'
      . '<button type="button" class="btn secondary" id="tm-remove">Remove</button></div>'
      . '<p class="small muted to-legend"><span><i style="border-color:#1d4ed8"></i>Pocket with clearance</span><span><i style="border-color:#111827;border-top-style:dashed"></i>Traced outline</span><span><i style="border-color:#dc2626"></i>Too close (below minimum wall)</span><span><i style="border-color:#7c3aed"></i>Pinned</span><span><i style="border-color:#7c2d12;background:#f59e0b;height:10px;border:2px solid #7c2d12;border-radius:50%;width:10px"></i>Magnet</span></p>'
      . '</section>'
      . '<section class="panel"><h2>Bin top view</h2><div id="to-svg">' . cad_to_svg($s) . '</div><p class="small muted to-legend"><span><i style="border-color:#1d4ed8"></i>Pocket with clearance</span><span><i style="border-color:#111827;border-top-style:dashed"></i>Traced outline</span><span><i style="border-color:#7c2d12;background:#f59e0b;height:10px;border:2px solid #7c2d12;border-radius:50%;width:10px"></i>Magnet</span></p><div id="to-live-notes">' . implode('', array_map(static fn($w) => '<p class="flash warn">' . cad_h($w) . '</p>', $r['warnings'])) . '</div>'
      . '<div id="to-render"><p class="small muted" id="to-render-hint">Click Preview to render an isometric picture of the bin.</p>'
      . '<img id="to-render-img" alt="Isometric preview of the tool outline bin" hidden style="max-width:100%;height:auto;border:1px solid #ddd;background:#fff">'
      . '<p id="to-render-stale" class="flash warn" hidden>Stale: the options changed after this preview. Click Preview again.</p></div></section>'
      . '<section class="panel"><h2>Spec summary</h2><table class="spec-table" id="to-spec"><tbody>' . $rows . '</tbody></table></section></div>' . $finalPanels . '</div></form></div>';
    $h .= '<script src="' . cad_h(cad_url('/js/tool-outline.js')) . '"></script><script src="' . cad_h(cad_url('/js/tool-outline-magnets.js')) . '"></script>';
    $h .= '<script src="' . cad_h(cad_url('/js/tool-outline-packer.js')) . '"></script><script src="' . cad_h(cad_url('/js/tool-outline-multi.js')) . '"></script>';
    $h .= cad_job_progress_js();
    cad_layout('Tool Outline Generator', $h, $user, '/tool-outline');
}

// Standalone regeneration of a saved project.
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (($argc ?? 0) < 3) {
        fwrite(STDERR, "Usage: php generate_tool_outline.php generator-params.json output.json\n");
        exit(1);
    }
    $input = json_decode((string)file_get_contents($argv[1]), true);
    if (!is_array($input)) { fwrite(STDERR, "Could not read parameters.\n"); exit(1); }
    $result = cad_to_resolve($input);
    if (!$result['ok']) { fwrite(STDERR, implode("\n", $result['errors']) . "\n"); exit(1); }
    if (file_put_contents($argv[2], cad_to_json($result['spec'])) === false) { fwrite(STDERR, "Could not write output.\n"); exit(1); }
    echo cad_to_description($result['spec']), "\n";
}
// ---------------------------------------------------------------- pocket fillets (0.29.0)
//
// Top edge fillet: the pocket widens toward the bin's top surface (z = H, inside
// the stacking lip) along a quarter circle of radius Rt.
// Floor fillet: material is added where the pocket floor meets the walls, along a
// quarter circle of radius Rf, shrunk locally where the pocket is narrow.
// Both are built as stacked offset layers (about 0.25 mm steps).

/**
 * Read a fillet radius. Fresh pages use the default; a saved project or CLI
 * regeneration whose parameters predate 0.29.0 has no key and restores as 0,
 * so its geometry is unchanged.
 */
function cad_to_fillet_param(array $in, string $key, float $default, float $max, array &$errors, string $label): float {
    if (!array_key_exists($key, $in) || $in[$key] === '' || $in[$key] === null) {
        $saved = PHP_SAPI === 'cli' || !empty($in['outline']) || !empty($in['layout']) || isset($in['from_project']);
        return $saved ? 0.0 : $default;
    }
    $v = cad_to_num($in[$key], $default);
    if ($v < 0.0 || $v > $max) {
        $errors[] = $label . ' must be 0 to ' . cad_to_fmt($max) . ' mm.';
        $v = max(0.0, min($max, $v));
    }
    return round($v, 3);
}

function cad_to_fillet_inputs(array $in, array &$s, array &$errors): void {
    $s['pocket_top_radius'] = cad_to_fillet_param($in, 'pocket_top_radius', 1.5, 5.0, $errors, 'Pocket top edge radius');
    $s['pocket_floor_radius'] = cad_to_fillet_param($in, 'pocket_floor_radius', 1.0, 4.0, $errors, 'Pocket floor fillet radius');
}

/**
 * Clamp the top edge radius: at most 40% of the wall between pockets or to the
 * bin edge, and no deeper than the pocket depth minus the floor fillet.
 * $pockets: list of ['name','depth','edge','gap'] (gap null when no neighbour).
 */
function cad_to_fillet_clamp(array &$s, array $pockets, array &$warnings): void {
    $rt = (float)$s['pocket_top_radius'];
    $rf = (float)$s['pocket_floor_radius'];
    $used = $rt;
    $why = [];
    foreach ($pockets as $p) {
        $wall = (float)$p['edge'];
        $between = false;
        if ($p['gap'] !== null && (float)$p['gap'] < $wall) { $wall = (float)$p['gap']; $between = true; }
        $capWall = max(0.0, 0.4 * $wall);
        $capDepth = max(0.0, (float)$p['depth'] - $rf);
        $cap = min($capWall, $capDepth);
        if ($rt > $cap + 1e-6) {
            $used = min($used, $cap);
            $why[] = ($p['name'] !== '' ? $p['name'] . ': ' : '') . ($capWall <= $capDepth
                ? '40% of the ' . cad_to_fmt($wall, 2) . ' mm wall ' . ($between ? 'between pockets' : 'to the bin edge')
                : 'the ' . cad_to_fmt((float)$p['depth']) . ' mm pocket depth minus the ' . cad_to_fmt($rf) . ' mm floor fillet');
        }
    }
    $used = round(max(0.0, $used), 2);
    $s['pocket_top_radius_used'] = $used;
    $s['pocket_floor_radius_used'] = $rf;
    if ($rt > 0 && $used < $rt - 1e-6) {
        $warnings[] = 'Pocket top edge radius reduced from ' . cad_to_fmt($rt, 2) . ' mm to ' . cad_to_fmt($used, 2) . ' mm (' . implode('; ', array_unique($why)) . ').';
    }
}

/** Single-tool clamp inputs: distance from the pocket to the bin edge. */
function cad_to_fillet_clamp_single(array &$s, array &$warnings): void {
    $pk = [];
    if (!empty($s['pocket'])) {
        $pk[] = ['name' => '', 'depth' => (float)$s['pocket_depth'], 'edge' => cad_to_edge_clearance($s['pocket'], (float)$s['W'], (float)$s['D']), 'gap' => null];
    }
    cad_to_fillet_clamp($s, $pk, $warnings);
}

/** Multi-tool clamp inputs: edge wall and nearest neighbouring pocket for each item. */
function cad_to_fillet_clamp_multi(array &$s, array &$warnings): void {
    $items = $s['items'] ?? [];
    $pk = [];
    $n = count($items);
    for ($i = 0; $i < $n; $i++) {
        $gap = null;
        for ($j = 0; $j < $n; $j++) {
            if ($i === $j) continue;
            $d = cad_to_poly_distance($items[$i]['pocket'], $items[$j]['pocket']);
            $gap = $gap === null ? $d : min($gap, $d);
        }
        $pk[] = ['name' => (string)$items[$i]['name'], 'depth' => (float)$items[$i]['depth'], 'edge' => (float)($items[$i]['edge'] ?? cad_to_edge_clearance($items[$i]['pocket'], (float)$s['W'], (float)$s['D'])), 'gap' => $gap];
    }
    cad_to_fillet_clamp($s, $pk, $warnings);
}

/** Rasterise closed polygons (even-odd) into a padded mask. */
function cad_to_fillet_raster(array $polys, float $pad, float $res): array {
    $minX = INF; $minY = INF; $maxX = -INF; $maxY = -INF;
    foreach ($polys as $poly) foreach ($poly as [$x, $y]) {
        $minX = min($minX, $x); $maxX = max($maxX, $x);
        $minY = min($minY, $y); $maxY = max($maxY, $y);
    }
    $ox = $minX - $pad; $oy = $minY - $pad;
    $w = (int)ceil(($maxX - $minX + 2 * $pad) / $res) + 2;
    $h = (int)ceil(($maxY - $minY + 2 * $pad) / $res) + 2;
    $mask = str_repeat("\0", $w * $h);
    foreach ($polys as $poly) {
        $n = count($poly);
        if ($n < 3) continue;
        for ($py = 0; $py < $h; $py++) {
            $yc = $oy + ($py + 0.5) * $res;
            $xs = [];
            for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
                [$xi, $yi] = $poly[$i]; [$xj, $yj] = $poly[$j];
                if (($yi > $yc) !== ($yj > $yc)) $xs[] = $xi + ($yc - $yi) * ($xj - $xi) / ($yj - $yi);
            }
            sort($xs);
            for ($k = 0; $k + 1 < count($xs); $k += 2) {
                $a = max(0, (int)ceil(($xs[$k] - $ox) / $res - 0.5));
                $b = min($w - 1, (int)floor(($xs[$k + 1] - $ox) / $res - 0.5));
                if ($b >= $a) $mask = substr_replace($mask, str_repeat("\1", $b - $a + 1), $py * $w + $a, $b - $a + 1);
            }
        }
    }
    return [$mask, $w, $h, $ox, $oy];
}

/**
 * Chamfer 5-7-11 distance transform. $toSet = true: distance from each pixel to
 * the nearest set pixel; false: to the nearest unset pixel. Returns ints (units of 5).
 */
function cad_to_fillet_chamfer(string $mask, int $w, int $h, bool $toSet): array {
    $big = 1 << 28;
    $d = array_fill(0, $w * $h, 0);
    for ($i = 0, $len = $w * $h; $i < $len; $i++) {
        $isSet = $mask[$i] === "\1";
        $d[$i] = ($isSet === $toSet) ? 0 : $big;
    }
    for ($y = 0; $y < $h; $y++) {
        $row = $y * $w;
        for ($x = 0; $x < $w; $x++) {
            $i = $row + $x;
            $v = $d[$i];
            if ($v === 0) continue;
            if ($x > 0) $v = min($v, $d[$i - 1] + 5);
            if ($y > 0) {
                $v = min($v, $d[$i - $w] + 5);
                if ($x > 0) $v = min($v, $d[$i - $w - 1] + 7);
                if ($x < $w - 1) $v = min($v, $d[$i - $w + 1] + 7);
            }
            if ($y > 1) {
                if ($x > 1) $v = min($v, $d[$i - 2 * $w - 1] + 11);
                if ($x < $w - 2) $v = min($v, $d[$i - 2 * $w + 1] + 11);
            }
            $d[$i] = $v;
        }
    }
    for ($y = $h - 1; $y >= 0; $y--) {
        $row = $y * $w;
        for ($x = $w - 1; $x >= 0; $x--) {
            $i = $row + $x;
            $v = $d[$i];
            if ($v === 0) continue;
            if ($x < $w - 1) $v = min($v, $d[$i + 1] + 5);
            if ($y < $h - 1) {
                $v = min($v, $d[$i + $w] + 5);
                if ($x < $w - 1) $v = min($v, $d[$i + $w + 1] + 7);
                if ($x > 0) $v = min($v, $d[$i + $w - 1] + 7);
            }
            if ($y < $h - 2) {
                if ($x < $w - 1) $v = min($v, $d[$i + 2 * $w + 1] + 11);
                if ($x > 0) $v = min($v, $d[$i + 2 * $w - 1] + 11);
            }
            $d[$i] = $v;
        }
    }
    return $d;
}

/** Separable sliding-window maximum (window 2r+1) over an int array. */
function cad_to_fillet_maxfilter(array $d, int $w, int $h, int $r): array {
    if ($r < 1) return $d;
    $tmp = $d;
    for ($y = 0; $y < $h; $y++) {
        $row = $y * $w;
        $q = []; $head = 0; // indices, values decreasing
        $next = 0;
        for ($x = 0; $x < $w; $x++) {
            $limit = min($w - 1, $x + $r);
            while ($next <= $limit) {
                $v = $d[$row + $next];
                while (count($q) > $head && $d[$row + $q[count($q) - 1]] <= $v) array_pop($q);
                $q[] = $next;
                $next++;
            }
            while ($q[$head] < $x - $r) $head++;
            $tmp[$row + $x] = $d[$row + $q[$head]];
            if ($head > 64) { $q = array_slice($q, $head); $head = 0; }
        }
    }
    $out = $tmp;
    for ($x = 0; $x < $w; $x++) {
        $q = []; $head = 0;
        $next = 0;
        for ($y = 0; $y < $h; $y++) {
            $limit = min($h - 1, $y + $r);
            while ($next <= $limit) {
                $v = $tmp[$next * $w + $x];
                while (count($q) > $head && $tmp[$q[count($q) - 1] * $w + $x] <= $v) array_pop($q);
                $q[] = $next;
                $next++;
            }
            while ($q[$head] < $y - $r) $head++;
            $out[$y * $w + $x] = $tmp[$q[$head] * $w + $x];
            if ($head > 64) { $q = array_slice($q, $head); $head = 0; }
        }
    }
    return $out;
}

/** Trace the outer boundary of every blob in a mask. */
function cad_to_fillet_contours(string $mask, int $w, int $h): array {
    $out = [];
    for ($guard = 0; $guard < 200; $guard++) {
        $start = strpos($mask, "\1");
        if ($start === false) break;
        $c = cad_to_trace($mask, $w, $h);
        if ($c === null) break;
        $out[] = $c;
        // Flood fill this blob (4-connected) to "\2" so the next pass finds the next blob.
        $sx = $start % $w; $sy = intdiv($start, $w);
        $stack = [$sy * $w + $sx];
        $mask[$sy * $w + $sx] = "\2";
        while ($stack) {
            $i = array_pop($stack);
            $x = $i % $w;
            if ($x > 0 && $mask[$i - 1] === "\1") { $mask[$i - 1] = "\2"; $stack[] = $i - 1; }
            if ($x < $w - 1 && $mask[$i + 1] === "\1") { $mask[$i + 1] = "\2"; $stack[] = $i + 1; }
            if ($i >= $w && $mask[$i - $w] === "\1") { $mask[$i - $w] = "\2"; $stack[] = $i - $w; }
            if ($i + $w < $w * $h && $mask[$i + $w] === "\1") { $mask[$i + $w] = "\2"; $stack[] = $i + $w; }
        }
    }
    return $out;
}

/**
 * Offset layers of one pocket.
 * Returns ['top' => [k => contours...], 'floor' => [k => contours...], 'steps_top'=>m, 'steps_floor'=>n, 'rf'=>Rf, 'rt'=>Rt]
 * top[k]: outward offset for top slice k (k = 0 bottom of the fillet ... ), floor[k]: opening at floor slice k.
 */
function cad_to_fillet_layers(array $pocket, float $rt, float $rf, float $step = 0.25): array {
    $res = 0.15;
    $pad = max($rt, 0.0) + 2.0;
    [$mask, $w, $h, $ox, $oy] = cad_to_fillet_raster([$pocket], $pad, $res);
    if ($w * $h > 9000000) {
        $res = 0.2;
        [$mask, $w, $h, $ox, $oy] = cad_to_fillet_raster([$pocket], $pad, $res);
    }
    $len = $w * $h;

    // 1-pass 4-neighbor spike smoother: removes 1-pixel staircase teeth from chamfer quantization
    // that otherwise escape Douglas-Peucker simplification and explode polygon vertex counts.
    $smooth = static function (string $mk) use ($w, $h): string {
        $out = $mk;
        for ($y = 1; $y < $h - 1; $y++) {
            $row = $y * $w;
            for ($x = 1; $x < $w - 1; $x++) {
                $i = $row + $x;
                $n4 = ($mk[$i - 1] === "\1" ? 1 : 0)
                    + ($mk[$i + 1] === "\1" ? 1 : 0)
                    + ($mk[$i - $w] === "\1" ? 1 : 0)
                    + ($mk[$i + $w] === "\1" ? 1 : 0);
                if ($mk[$i] === "\1" && $n4 <= 1) $out[$i] = "\0";
                elseif ($mk[$i] !== "\1" && $n4 >= 3) $out[$i] = "\1";
            }
        }
        return $out;
    };

    $toMm = static function (array $contours) use ($ox, $oy, $res): array {
        $polys = [];
        $eps = max(0.18, 1.2 * $res);
        foreach ($contours as $c) {
            $pts = [];
            foreach ($c as [$gx, $gy]) $pts[] = [$ox + $gx * $res, $oy + $gy * $res];
            $s = cad_to_simplify_closed($pts, $eps);
            if (count($s) >= 3 && abs(cad_to_area($s)) > 0.5) $polys[] = $s;
        }
        return $polys;
    };

    $result = ['top' => [], 'floor' => [], 'res' => $res];
    // Offsets smaller than ~1 pixel are visually identical to the straight wall and trigger
    // chamfer quantization zigzags; skip them and let the main straight cut cover their Z band.
    $minOff = max(0.12, 1.05 * $res);

    if ($rt > 0.01) {
        $dOut = cad_to_fillet_chamfer($mask, $w, $h, true); // distance to pocket, for outside pixels
        $m = max(3, min(6, (int)ceil($rt / 0.45) + 1));
        $bands = [];
        for ($k = 0; $k < $m; $k++) {
            // Equal-angle quarter-circle bands from rim (phi=pi/2) down to straight wall (phi=0)
            $phiHi = (M_PI / 2) * ($m - $k) / $m;
            $phiLo = (M_PI / 2) * ($m - $k - 1) / $m;
            $zHi = $rt * sin($phiHi);
            $zLo = $rt * sin($phiLo);
            $phiSample = ($k === 0) ? (M_PI / 2) : ($phiLo + 0.65 * ($phiHi - $phiLo));
            $e = $rt * (1.0 - cos($phiSample));
            if ($e < $minOff) continue;
            $lim = $e / $res * 5.0 + 2.5;
            $mk = $mask;
            for ($i = 0; $i < $len; $i++) {
                if ($mk[$i] !== "\1" && $dOut[$i] <= $lim) $mk[$i] = "\1";
            }
            $mk = $smooth($mk);
            $polys = $toMm(cad_to_fillet_contours($mk, $w, $h));
            if ($polys) $bands[] = ['z_lo' => $zLo, 'z_hi' => $zHi, 'polys' => $polys, 'is_rim' => ($k === 0)];
        }
        unset($dOut);
        $result['top'] = $bands;
    }

    if ($rf > 0.01) {
        $dIn = cad_to_fillet_chamfer($mask, $w, $h, false); // distance to outside, for inside pixels
        $n = max(3, min(6, (int)ceil($rf / 0.45) + 1));
        $keep = 0.3; // mm of half-width that always stays open in thin features
        $bands = [];
        // Top-down: from wall tangent (phi=0, z=zb+rf) down to floor (phi=pi/2, z=zb)
        for ($k = 0; $k < $n; $k++) {
            $phiLo = (M_PI / 2) * $k / $n;
            $phiHi = (M_PI / 2) * ($k + 1) / $n;
            $zHi = $rf * (1.0 - sin($phiLo));
            $zLo = $rf * (1.0 - sin($phiHi));
            $phiSample = ($k === $n - 1) ? (M_PI / 2) : ($phiLo + 0.65 * ($phiHi - $phiLo));
            $inset = $rf * (1.0 - cos($phiSample));
            if ($inset < $minOff) continue;
            $mk = str_repeat("\0", $len);
            $win = (int)ceil($inset / $res) + 1;
            $local = cad_to_fillet_maxfilter($dIn, $w, $h, $win);
            for ($i = 0; $i < $len; $i++) {
                if ($mask[$i] !== "\1") continue;
                $half = $local[$i] / 5.0 * $res;
                $allow = min($inset, max(0.0, $half - $keep));
                $dist = $dIn[$i] / 5.0 * $res;
                if ($dist > $allow + 0.5 * $res) $mk[$i] = "\1";
            }
            unset($local);
            $mk = $smooth($mk);
            $polys = $toMm(cad_to_fillet_contours($mk, $w, $h));
            if ($polys) $bands[] = ['z_lo' => $zLo, 'z_hi' => $zHi, 'polys' => $polys];
        }
        unset($dIn);
        $result['floor'] = $bands;
    }
    return $result;
}

/**
 * Emit sketch + extrude cut commands for one pocket with optional top and floor fillets.
 */
function cad_to_fillet_pocket_cuts(array $pocket, float $zb, float $H, float $top, float $rt, float $rf, string $name, callable $add): void {
    $mm = 'cad_bin_mm';
    $body = 'Bin';
    $polyCut = static function (string $nm, float $z, float $dist, array $polys) use ($add, $mm, $body): void {
        if (!$polys || $dist <= 0.001) return;
        $add('sketch.create', ['plane' => 'XY', 'name' => $nm, 'offset' => $mm(round($z, 3))]);
        foreach ($polys as $p) {
            $pts = cad_bin_ccw($p);
            $add('sketch.line', ['points' => array_map(static fn($q) => [$mm(round($q[0], 3)), $mm(round($q[1], 3))], $pts), 'closed' => true]);
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm(round($dist, 3)), 'operation' => 'cut', 'targets' => [$body], 'name' => $nm . 'Cut']);
    };
    $nominal = [cad_bin_ccw($pocket)];
    if ($rt <= 0.01 && $rf <= 0.01) {
        $polyCut($name, $zb, $top - $zb + 1.0, $nominal);
        return;
    }
    $L = cad_to_fillet_layers($pocket, $rt, $rf);
    $ov = 0.01;
    // Straight cut spans from top of highest floor band up to bottom of lowest top band.
    $z0 = !empty($L['floor']) ? ($zb + $L['floor'][0]['z_hi']) : $zb;
    $z1 = !empty($L['top']) ? (($H - $rt) + $L['top'][count($L['top']) - 1]['z_lo']) : ($top + 1.0);
    // Cut top bands first (top-down from the open rim), then main straight pocket, then floor bands top-down
    // so every boolean cut opens into an already-cut region and never creates a closed internal cavity.
    foreach ($L['top'] as $k => $b) {
        $zBot = ($H - $rt) + $b['z_lo'];
        $zTop = ($H - $rt) + $b['z_hi'];
        $up = $b['is_rim'] ? ($top + 1.0 - $H) : $ov;
        $polyCut($name . 'Top' . $k, $zBot - $ov, ($zTop - $zBot) + $ov + $up, $b['polys']);
    }
    if ($z1 > $z0 + 0.001) {
        $hasFloor = !empty($L['floor']);
        $hasTop = !empty($L['top']);
        $polyCut($name, $z0 - ($hasFloor ? $ov : 0.0), $z1 - $z0 + ($hasFloor ? $ov : 0.0) + ($hasTop ? $ov : 0.0), $nominal);
    }
    foreach ($L['floor'] as $k => $b) {
        $za = $zb + $b['z_lo'];
        $zbk = $zb + $b['z_hi'];
        $polyCut($name . 'Floor' . $k, $za, ($zbk - $za) + $ov, $b['polys']);
    }
}

function cad_to_fillet_row(float $req, float $used): string {
    if ($req <= 0) return 'off';
    $t = cad_to_fmt($used, 2) . ' mm';
    if ($used < $req - 1e-6) $t .= ' (limited from ' . cad_to_fmt($req, 2) . ' mm)';
    return $t;
}

// ---------------------------------------------------------------- scoop shapes (0.33.0)
//
// Straight: the finger scoop is part of the pocket outline and is cut straight down
// to the pocket floor (the original behaviour; saved projects without the option).
// Filleted (default for new designs): the pocket is cut without its scoops, then each
// scoop is cut as a revolved profile: a floor fillet where the scoop wall meets the
// scoop floor, a vertical wall, and a top rim rounded with the pocket top edge radius.
// Bowl: same, but the scoop is an elliptical dish from the pocket floor up to the rim.
// For Filleted and Bowl the vertical concave seams where the scoop meets the pocket
// wall are rounded in plan with stacked slice cuts.


function cad_to_scoop_shape_row(array $s): string {
    $shape = (string)($s['scoop_shape'] ?? 'straight');
    $names = ['filleted' => 'Filleted', 'bowl' => 'Bowl', 'straight' => 'Straight'];
    $t = $names[$shape] ?? $shape;
    if ($shape === 'filleted') $t .= ' (floor corner rounded, radius up to half the scoop radius; top rim uses the pocket top edge radius)';
    if ($shape === 'bowl') $t .= ' (elliptical dish down to the pocket floor)';
    if ($shape !== 'straight') $t .= '; seams with the pocket rounded in plan';
    return $t;
}

function cad_to_scoop_shapes(): array {
    return [
        'filleted' => 'Filleted: rounded floor corner and rounded top rim',
        'bowl' => 'Bowl: fully rounded dish, no flat floor',
        'straight' => 'Straight: vertical cylinder (original)',
    ];
}

/**
 * Fresh pages default to Filleted. A saved project, a CLI regeneration or a restored
 * form whose parameters predate 0.33.0 has no key and restores as Straight, so its
 * geometry is unchanged.
 */
function cad_to_scoop_shape_input(array $in, array &$errors): string {
    if (!array_key_exists('scoop_shape', $in) || $in['scoop_shape'] === '' || $in['scoop_shape'] === null) {
        $saved = PHP_SAPI === 'cli' || !empty($in['outline']) || !empty($in['layout']) || isset($in['from_project']);
        return $saved ? 'straight' : 'filleted';
    }
    $v = is_string($in['scoop_shape']) ? strtolower(trim($in['scoop_shape'])) : '';
    if (!isset(cad_to_scoop_shapes()[$v])) {
        $errors[] = 'Scoop shape must be Filleted, Bowl or Straight.';
        return 'filleted';
    }
    return $v;
}

/** Floor fillet radius of a filleted scoop: scales with the scoop radius and the pocket depth. */
function cad_to_scoop_floor_radius(float $R, float $depth, float $rt): float {
    $rs = min(0.5 * $R, 0.5 * max(0.0, $depth - $rt), $R - 0.4);
    return $rs >= 0.4 ? round($rs, 3) : 0.0;
}

/** Plan radius used to round the seam where a scoop meets the pocket wall. */
function cad_to_scoop_seam_radius(float $R): float {
    return round(min(2.0, 0.5 * $R), 3);
}

/** Horizontal radius of the scoop cavity at height $z (without the top rim rounding). */
function cad_to_scoop_radius_at(string $shape, float $R, float $rs, float $zb, float $z): float {
    $h = $z - $zb;
    if ($shape === 'bowl') {
        $depth = max(0.001, $GLOBALS['cad_to_scoop_depth'] ?? 1.0);
        $u = max(0.0, min(1.0, ($depth - $h) / $depth));
        return $R * sqrt(max(0.0, 1.0 - $u * $u));
    }
    if ($rs > 0.01 && $h < $rs) {
        $h = max(0.0, $h);
        return ($R - $rs) + sqrt(max(0.0, $rs * $rs - ($rs - $h) * ($rs - $h)));
    }
    return $R;
}

function cad_to_scoop_top_offset(float $rt, float $H, float $z): float {
    if ($rt <= 0.01) return 0.0;
    $u = $H - $z; // distance below the rim
    if ($u >= $rt) return 0.0;
    $u = max(0.0, $u);
    return $rt - sqrt(max(0.0, $rt * $rt - ($u - $rt) * ($u - $rt)));
}

/** Append the revolved cut for one scoop. */
function cad_to_scoop_revolve(string $shape, array $c, float $zb, float $depth, float $H, float $top, float $rt, float $rs, string $name, callable $add): void {
    $mm = static fn($v) => cad_bin_mm(round((float)$v, 3));
    $cx = (float)$c['x']; $cy = (float)$c['y']; $R = (float)$c['r'];
    $zt = $top + 1.0;
    $sk = $name . 'Prof';
    $add('sketch.create', ['plane' => ['origin' => [$mm($cx), $mm($cy), 0], 'x_dir' => [1, 0, 0], 'y_dir' => [0, 0, 1]], 'name' => $sk]);
    $line = static function (array $pts) use ($add, $sk, $mm): void {
        $add('sketch.line', ['sketch' => $sk, 'points' => array_map(static fn($p) => [$mm($p[0]), $mm($p[1])], $pts)]);
    };
    $rimZ = $rt > 0.01 ? $H - $rt : $H;
    if ($shape === 'bowl') {
        $pts = [];
        $n = 28;
        for ($i = 0; $i <= $n; $i++) {
            $z = $zb + ($rimZ - $zb) * $i / $n;
            $u = max(0.0, min(1.0, ($depth - ($z - $zb)) / max(0.001, $depth)));
            $rho = $R * sqrt(max(0.0, 1.0 - $u * $u));
            if ($i === 0) $rho = 0.0;
            $pts[] = [$rho, $z];
        }
        $line($pts);
        $rhoRim = $pts[count($pts) - 1][0];
    } else {
        if ($rs > 0.01) {
            $line([[0.0, $zb], [$R - $rs, $zb]]);
            $add('sketch.arc.center_point', ['sketch' => $sk, 'center' => [$mm($R - $rs), $mm($zb + $rs)], 'start' => [$mm($R - $rs), $mm($zb)], 'sweep' => 90]);
            $line([[$R, $zb + $rs], [$R, $rimZ]]);
        } else {
            $line([[0.0, $zb], [$R, $zb], [$R, $rimZ]]);
        }
        $rhoRim = $R;
    }
    if ($rt > 0.01) {
        $add('sketch.arc.center_point', ['sketch' => $sk, 'center' => [$mm($rhoRim + $rt), $mm($H - $rt)], 'start' => [$mm($rhoRim), $mm($rimZ)], 'sweep' => -90]);
        $line([[$rhoRim + $rt, $H], [$rhoRim + $rt, $zt], [0.0, $zt], [0.0, $zb]]);
    } else {
        $line([[$rhoRim, $zt], [0.0, $zt], [0.0, $zb]]);
    }
    $add('sketch.finish', new stdClass());
    $add('solid.revolve', ['sketch' => $sk, 'axis' => ['origin' => [$mm($cx), $mm($cy), 0], 'dir' => [0, 0, 1]], 'angle' => 360, 'operation' => 'cut', 'targets' => ['Bin'], 'name' => $name]);
}

/** Rasterise a polygon into an existing grid. */
function cad_to_scoop_fill(string &$mask, int $w, int $h, float $ox, float $oy, float $res, array $poly): void {
    $n = count($poly);
    if ($n < 3) return;
    for ($py = 0; $py < $h; $py++) {
        $yc = $oy + ($py + 0.5) * $res;
        $xs = [];
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $poly[$i]; [$xj, $yj] = $poly[$j];
            if (($yi > $yc) !== ($yj > $yc)) $xs[] = $xi + ($yc - $yi) * ($xj - $xi) / ($yj - $yi);
        }
        sort($xs);
        for ($k = 0; $k + 1 < count($xs); $k += 2) {
            $a = max(0, (int)ceil(($xs[$k] - $ox) / $res - 0.5));
            $b = min($w - 1, (int)floor(($xs[$k + 1] - $ox) / $res - 0.5));
            if ($b >= $a) $mask = substr_replace($mask, str_repeat("\1", $b - $a + 1), $py * $w + $a, $b - $a + 1);
        }
    }
}

function cad_to_scoop_disk(string &$mask, int $w, int $h, float $ox, float $oy, float $res, float $cx, float $cy, float $r): void {
    if ($r <= 0.05) return;
    $gx = ($cx - $ox) / $res; $gy = ($cy - $oy) / $res; $rr = $r / $res;
    $y0 = max(0, (int)floor($gy - $rr)); $y1 = min($h - 1, (int)ceil($gy + $rr));
    for ($py = $y0; $py <= $y1; $py++) {
        $dy = $py + 0.5 - $gy;
        $dx = $rr * $rr - $dy * $dy;
        if ($dx <= 0) continue;
        $dx = sqrt($dx);
        $a = max(0, (int)ceil($gx - $dx - 0.5));
        $b = min($w - 1, (int)floor($gx + $dx - 0.5));
        if ($b >= $a) $mask = substr_replace($mask, str_repeat("\1", $b - $a + 1), $py * $w + $a, $b - $a + 1);
    }
}

/**
 * Seam rounding cuts for one pocket. $pocket is the pocket without scoops.
 * Each slice removes the material that a plan rounding of radius $rc takes out of the
 * concave corners where a scoop meets the pocket wall (and fills a thin wall left
 * between a scoop and the pocket).
 */

function cad_to_scoop_seam_cuts(array $pocket, array $scoops, string $shape, float $zb, float $depth, float $H, float $top, float $rt, float $rf, string $name, callable $add): void {
    if (!$scoops || count($pocket) < 3) return;
    foreach (array_values($scoops) as $k => $c) {
        cad_to_scoop_seam_cuts_one($pocket, [$c], $shape, $zb, $depth, $H, $top, $rt, $rf, $name . 'S' . ($k + 1), $add);
    }
}

function cad_to_scoop_seam_cuts_one(array $pocket, array $scoops, string $shape, float $zb, float $depth, float $H, float $top, float $rt, float $rf, string $name, callable $add): void {
    if (!$scoops || count($pocket) < 3) return;
    $mm = static fn($v) => cad_bin_mm(round((float)$v, 3));
    $res = 0.15;
    $rcMax = 0.0;
    foreach ($scoops as $c) $rcMax = max($rcMax, cad_to_scoop_seam_radius((float)$c['r']));
    $minX = INF; $minY = INF; $maxX = -INF; $maxY = -INF;
    // Only the neighbourhood of this scoop can contain its seam corners.
    foreach ($scoops as $c) { $minX = min($minX, $c['x'] - $c['r']); $maxX = max($maxX, $c['x'] + $c['r']); $minY = min($minY, $c['y'] - $c['r']); $maxY = max($maxY, $c['y'] + $c['r']); }
    $pad = $rt + $rcMax + 2.0;
    $ox = $minX - $pad; $oy = $minY - $pad;
    $w = (int)ceil(($maxX - $minX + 2 * $pad) / $res) + 2;
    $h = (int)ceil(($maxY - $minY + 2 * $pad) / $res) + 2;
    $len = $w * $h;
    $P = str_repeat("\0", $len);
    cad_to_scoop_fill($P, $w, $h, $ox, $oy, $res, $pocket);
    $dOutP = cad_to_fillet_chamfer($P, $w, $h, true);
    $dOut = ($rt > 0.01) ? $dOutP : null;
    $dIn = ($rf > 0.01) ? cad_to_fillet_chamfer($P, $w, $h, false) : null;
    $rcPx = [];
    foreach ($scoops as $k => $c) $rcPx[$k] = cad_to_scoop_seam_radius((float)$c['r']);

    // Slice boundaries.
    $zTop = $top + 1.0;
    $zs = [$zb];
    $step = $shape === 'bowl' ? 3.0 : 1.5;
    $marks = [$zb + $rf, $H - $rt, $H];
    if ($shape === 'filleted') {
        foreach ($scoops as $c) $marks[] = $zb + cad_to_scoop_floor_radius((float)$c['r'], $depth, $rt);
    }
    $bounds = [];
    foreach ($marks as $m) if ($m > $zb + 0.01 && $m < $H - 0.01) $bounds[] = $m;
    $bounds[] = $H;
    sort($bounds);
    $prev = $zb;
    foreach ($bounds as $b) {
        if ($b <= $prev + 0.01) continue;
        $n = max(1, (int)ceil(($b - $prev) / $step - 1e-9));
        // Middle band of a filleted scoop has a constant profile: one slice is enough.
        if ($shape === 'filleted' && $prev >= $zb + $rf - 0.01 && $b <= $H - $rt + 0.01) {
            $allAbove = true;
            foreach ($scoops as $c) if ($prev < $zb + cad_to_scoop_floor_radius((float)$c['r'], $depth, $rt) - 0.01) $allAbove = false;
            if ($allAbove) $n = 1;
        }
        for ($k = 1; $k <= $n; $k++) $zs[] = $prev + ($b - $prev) * $k / $n;
        $prev = $b;
    }
    $slices = [];
    $cnt = count($zs) - 1;
    for ($i = 0; $i < $cnt; $i++) {
        $za = $zs[$i]; $zbk = $zs[$i + 1];
        // Sample near the bottom of the slice so U(z) is guaranteed empty air across [za, zbk].
        $z = $za + 0.05 * ($zbk - $za);
        // Pocket cross-section at z.
        $Pm = $P;
        $hh = $z - $zb;
        if ($rf > 0.01 && $hh < $rf) {
            $inset = $rf - sqrt(max(0.0, $rf * $rf - ($hh - $rf) * ($hh - $rf)));
            if ($inset > 0.005) {
                $lim = $inset / $res * 5.0 - 2.5;
                $Pm = str_repeat("\0", $len);
                for ($q = 0; $q < $len; $q++) if ($P[$q] === "\1" && $dIn[$q] >= $lim) $Pm[$q] = "\1";
            }
        } elseif ($rt > 0.01 && $z > $H - $rt) {
            $e = cad_to_scoop_top_offset($rt, $H, $z);
            if ($e > 0.005) {
                $lim = $e / $res * 5.0 + 2.5;
                for ($q = 0; $q < $len; $q++) if ($Pm[$q] !== "\1" && $dOut[$q] <= $lim) $Pm[$q] = "\1";
            }
        }
        $U = $Pm;
        $radii = [];
        foreach ($scoops as $k => $c) {
            $R = (float)$c['r'];
            $rs = $shape === 'filleted' ? cad_to_scoop_floor_radius($R, $depth, $rt) : 0.0;
            $GLOBALS['cad_to_scoop_depth'] = $depth;
            $rho = cad_to_scoop_radius_at($shape, $R, $rs, $zb, min($z, $H - $rt > $zb ? $H - $rt : $H));
            if ($z > $H - $rt) $rho = ($shape === 'bowl' ? $R * sqrt(max(0.0, 1.0 - pow(max(0.0, ($depth - ($H - $rt - $zb)) / max(0.001, $depth)), 2))) : $R);
            $rho += cad_to_scoop_top_offset($rt, $H, min($z, $H));
            $radii[$k] = $rho;
            cad_to_scoop_disk($U, $w, $h, $ox, $oy, $res, (float)$c['x'], (float)$c['y'], $rho);
        }
        // Closing with a disk of radius rc rounds concave corners.
        $rc = $rcMax;
        $dil = $U;
        if ($rc > 0.05) {
            $dU = cad_to_fillet_chamfer($U, $w, $h, true);
            // Same threshold for dilation and erosion so the closing does not grow the boundary.
            $lim = ($rc + 0.5 * $res) / $res * 5.0;
            for ($q = 0; $q < $len; $q++) if ($dil[$q] !== "\1" && $dU[$q] <= $lim) $dil[$q] = "\1";
            $dD = cad_to_fillet_chamfer($dil, $w, $h, false);
            $lim2 = ($rc - 0.5 * $res) / $res * 5.0;
            $C = str_repeat("\0", $len);
            for ($q = 0; $q < $len; $q++) if ($dil[$q] === "\1" && $dD[$q] >= $lim2) $C[$q] = "\1";
            unset($dU, $dD, $dil);
        } else {
            $C = $U;
        }
        // Keep only added pixels that lie outside the pocket and near a scoop.
        $S = str_repeat("\0", $len);
        $any = false;
        for ($q = 0; $q < $len; $q++) {
            if ($C[$q] !== "\1" || $U[$q] === "\1" || $Pm[$q] === "\1") continue;
            $px = $ox + (($q % $w) + 0.5) * $res;
            $py = $oy + (intdiv($q, $w) + 0.5) * $res;
            // Keep only pixels close to both the pocket boundary and a scoop boundary
            // (the concave seam corners, or a thin wall left between scoop and pocket).
            $dPocket = ($Pm[$q] === "\1") ? 0.0 : (($dOutP[$q] ?? 0) / 5.0 * $res);
            if ($dPocket > $rcMax + 0.8) continue;
            foreach ($scoops as $k => $c) {
                $d = abs(hypot($px - $c['x'], $py - $c['y']) - $radii[$k]);
                if ($d <= $rcPx[$k] + 0.8) { $S[$q] = "\1"; $any = true; break; }
            }
        }
        if (!$any) { $slices[] = null; continue; }
        // Drop 1-pixel quantization slivers so razor-thin ribbons never graze curved scoop walls.
        $dS = cad_to_fillet_chamfer($S, $w, $h, false);
        $hasCore = false;
        for ($q = 0; $q < $len; $q++) if ($S[$q] === "" && $dS[$q] >= 10) { $hasCore = true; break; }
        if (!$hasCore) { $slices[] = null; continue; }
        // Extend S inward into already-empty air U by 0.9 mm so extruded faces stay clear of curved walls.
        $dOutS = cad_to_fillet_chamfer($S, $w, $h, true);
        $extLim = (0.9 / $res) * 5.0;
        for ($q = 0; $q < $len; $q++) {
            if ($S[$q] !== "" && $U[$q] === "" && $dOutS[$q] <= $extLim) $S[$q] = "";
        }
        unset($dS, $dOutS);
        $polys = [];
        foreach (cad_to_fillet_contours($S, $w, $h) as $ct) {
            $pts = [];
            foreach ($ct as [$gx, $gy]) $pts[] = [$ox + $gx * $res, $oy + $gy * $res];
            $sp = cad_to_simplify_closed($pts, 0.25);
            if (count($sp) >= 3 && abs(cad_to_area($sp)) > 0.35) $polys[] = $sp;
        }
        $slices[] = $polys ?: null;
    }
    // Merge consecutive identical slices.
    $i = 0;
    $idx = 0;
    while ($i < $cnt) {
        if ($slices[$i] === null) { $i++; continue; }
        $j = $i;
        $key = json_encode($slices[$i]);
        while ($j + 1 < $cnt && $slices[$j + 1] !== null && json_encode($slices[$j + 1]) === $key) $j++;
        $za = $zs[$i]; $zbk = $zs[$j + 1];
        $up = ($j + 1 === $cnt) ? ($zTop - $H) : 0.0;
        $nm = $name . 'Seam' . $idx++;
        $add('sketch.create', ['plane' => 'XY', 'name' => $nm, 'offset' => $mm($za - 0.01)]);
        foreach ($slices[$i] as $p) {
            $pts = cad_bin_ccw($p);
            $add('sketch.line', ['points' => array_map(static fn($q) => [$mm($q[0]), $mm($q[1])], $pts), 'closed' => true]);
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($zbk - $za + 0.02 + $up), 'operation' => 'cut', 'targets' => ['Bin'], 'name' => $nm . 'Cut']);
        $i = $j + 1;
    }
}

/** Pocket cuts for Filleted / Bowl scoop shapes, plus the scoop and seam cuts. */
function cad_to_scoop_pocket(array $s, array $pocketNoScoop, array $pocketWithScoops, array $scoops, float $zb, float $depth, float $rt, float $rf, string $name, callable $add): void {
    $shape = (string)($s['scoop_shape'] ?? 'straight');
    $H = (float)$s['H']; $top = (float)$s['top'];
    if ($shape === 'straight' || !$scoops || count($pocketNoScoop) < 3) {
        cad_to_fillet_pocket_cuts($pocketWithScoops, $zb, $H, $top, $rt, $rf, $name, $add);
        return;
    }
    cad_to_fillet_pocket_cuts($pocketNoScoop, $zb, $H, $top, $rt, $rf, $name, $add);
    foreach ($scoops as $k => $c) {
        $rs = $shape === 'filleted' ? cad_to_scoop_floor_radius((float)$c['r'], $depth, $rt) : 0.0;
        cad_to_scoop_revolve($shape, $c, $zb, $depth, $H, $top, $rt, $rs, $name . 'Scoop' . ($k + 1), $add);
    }
    cad_to_scoop_seam_cuts($pocketNoScoop, $scoops, $shape, $zb, $depth, $H, $top, $rt, $rf, $name, $add);
}
