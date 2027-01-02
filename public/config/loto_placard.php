<?php
/**
 * LOTO Placard Generator (/cad/loto-placard).
 * Lockout/tagout danger tag modelled on the Master Lock 497A "DANGER - DO NOT OPERATE"
 * tag (5-3/4 in x 3-1/8 in, 146 x 79 mm). The face prints down on the bed; the top end
 * turns 90 degrees up into a tab with two holes for the padlock shackle.
 *
 * Usage: php generate_loto_placard.php generator-params.json output.json
 */
function cad_loto_dep(string $file, string $check): void {
    if (function_exists($check)) return;
    foreach ([__DIR__ . '/' . $file, '/var/www/html/config/' . $file, dirname(__DIR__, 2) . '/public/config/' . $file] as $p) {
        if (is_file($p)) {
            require_once $p;
            if (function_exists($check)) return;
        }
    }
    throw new RuntimeException('Required generator file ' . $file . ' was not found.');
}
cad_loto_dep('size_labels.php', 'cad_label_commands');

function cad_loto_mm(float $v): string { return cad_label_mm($v); }
function cad_loto_fmt(float $v, int $d = 2): string {
    $s = number_format($v, $d, '.', '');
    if (str_contains($s, '.')) $s = rtrim(rtrim($s, '0'), '.');
    return ($s === '-0' || $s === '') ? '0' : $s;
}
function cad_loto_bool(array $in, string $key, bool $default): bool {
    if (!array_key_exists($key, $in)) return $default;
    $v = $in[$key];
    if (is_array($v)) $v = end($v);
    if (is_bool($v)) return $v;
    return !in_array((string)$v, ['0', '', 'false', 'off'], true);
}

function cad_loto_defaults(): array {
    return [
        'tag_w' => 79.0, 'tag_h' => 146.0, 'thickness' => 2.2,
        'corner_clip' => 13.0, 'corner_r' => 4.0,
        'top_corner_r' => 2.5, 'back_edge_r' => 0.8, 'bed_chamfer' => 0.3,
        'inlay_depth' => 0.5, 'color_mode' => 'multicolor', 'single_style' => 'debossed',
        'shank_d' => 6.35, 'hole_d' => 7.2, 'hole_spacing' => 25.5,
        'tab_w' => 48.0, 'tab_t' => 0.0, 'hole_clear' => 2.5, 'tab_edge' => 3.5,
        'gusset' => 6.0, 'bend_fillet' => 1.2,
        'tab_corner_r' => 3.0, 'tab_edge_r' => 0.8, 'hole_chamfer' => 0.4,
        'legend' => 'DO NOT OPERATE',
        'removed_by' => "This lock/tag may\nonly be removed by:",
        'field_name' => '', 'field_company' => '', 'field_phone' => '', 'field_dept' => '',
        'show_dept' => false, 'show_expected' => true,
        'footer' => '',
        'stripes' => true,
    ];
}

/** Public placeholder text shown when a field is empty. */
function cad_loto_placeholders(): array {
    return ['field_name' => 'Your name', 'field_company' => 'Company', 'field_phone' => '(000) 000-0000', 'field_dept' => 'Department'];
}

function cad_loto_resolve(array $in): array {
    $p = cad_loto_defaults();
    $errors = []; $warnings = [];
    $nums = [
        'tag_w' => [40, 200, 'Tag width'], 'tag_h' => [60, 250, 'Tag height'],
        'thickness' => [1.2, 6, 'Plate thickness'], 'corner_clip' => [0, 40, 'Top corner clip'],
        'corner_r' => [0, 20, 'Bottom corner radius'],
        'top_corner_r' => [0, 10, 'Top corner radius'],
        'back_edge_r' => [0, 2, 'Back perimeter fillet'], 'bed_chamfer' => [0, 0.4, 'Bed-side chamfer'],
        'tab_corner_r' => [0, 10, 'Lock tab corner radius'],
        'tab_edge_r' => [0, 2, 'Lock tab edge fillet'], 'hole_chamfer' => [0, 1, 'Shackle hole chamfer'], 'inlay_depth' => [0.2, 1.2, 'Inlay depth'],
        'shank_d' => [2, 15, 'Shank diameter'], 'hole_d' => [2.5, 18, 'Hole diameter'],
        'hole_spacing' => [8, 80, 'Hole spacing'], 'tab_w' => [15, 200, 'Tab width'],
        'tab_t' => [0, 8, 'Tab thickness'], 'hole_clear' => [0.5, 15, 'Hole clearance above plate'],
        'tab_edge' => [1.5, 15, 'Tab edge margin'], 'gusset' => [0, 20, 'Gusset size'],
        'bend_fillet' => [0, 5, 'Bend fillet'],
    ];
    foreach ($nums as $k => [$lo, $hi, $name]) {
        if (!array_key_exists($k, $in) || $in[$k] === '' || $in[$k] === null) continue;
        $v = $in[$k];
        if (!is_scalar($v) || !is_numeric($v) || !is_finite((float)$v)) { $errors[] = $name . ' must be a number.'; continue; }
        $v = (float)$v;
        if ($v < $lo || $v > $hi) {
            $errors[] = $name . ' must be between ' . cad_loto_fmt((float)$lo) . ' and ' . cad_loto_fmt((float)$hi) . '.';
            $v = max($lo, min($hi, $v));
        }
        $p[$k] = $v;
    }
    if (isset($in['color_mode']) && in_array($in['color_mode'], ['multicolor', 'single'], true)) $p['color_mode'] = $in['color_mode'];
    if (isset($in['single_style']) && in_array($in['single_style'], ['debossed', 'embossed'], true)) $p['single_style'] = $in['single_style'];
    foreach (['show_dept', 'show_expected', 'stripes'] as $k) $p[$k] = cad_loto_bool($in, $k, (bool)$p[$k]);
    foreach (['legend', 'removed_by', 'field_name', 'field_company', 'field_phone', 'field_dept', 'footer'] as $k) {
        if (array_key_exists($k, $in) && is_scalar($in[$k])) {
            $v = str_replace(["\r\n", "\r"], "\n", trim((string)$in[$k]));
            $v = preg_replace('/[^\P{C}\n]+/u', '', $v) ?? '';
            $max = $k === 'removed_by' ? 120 : 60;
            if (mb_strlen($v) > $max) { $warnings[] = ucfirst(str_replace('_', ' ', $k)) . ' was shortened to ' . $max . ' characters.'; $v = mb_substr($v, 0, $max); }
            $p[$k] = $v;
        }
    }
    if ($p['legend'] === '') $p['legend'] = 'DO NOT OPERATE';

    $T = (float)$p['thickness'];
    $tabT = (float)$p['tab_t'] > 0 ? (float)$p['tab_t'] : $T;
    $p['tab_t_eff'] = $tabT;
    if ((float)$p['hole_d'] < (float)$p['shank_d'] + 0.2) $warnings[] = 'The hole diameter is less than 0.2 mm larger than the shank; the shackle may not pass through.';
    if ((float)$p['hole_spacing'] <= (float)$p['hole_d']) $errors[] = 'The hole spacing must be larger than the hole diameter.';
    $needW = (float)$p['hole_spacing'] + (float)$p['hole_d'] + 2 * (float)$p['tab_edge'];
    if ((float)$p['tab_w'] < $needW - 1e-6) {
        $warnings[] = 'The tab was widened to ' . cad_loto_fmt($needW, 1) . ' mm to fit both holes with the edge margin.';
        $p['tab_w'] = $needW;
    }
    if ((float)$p['tab_w'] > (float)$p['tag_w'] - 2 * (float)$p['corner_clip'] + 1e-6 && (float)$p['corner_clip'] > 0) {
        if ((float)$p['tab_w'] > (float)$p['tag_w']) $errors[] = 'The tab is wider than the tag.';
    }
    if ((float)$p['inlay_depth'] > $T - 0.6) {
        $errors[] = 'The inlay depth must leave at least 0.6 mm of plate behind it.';
    }
    if ((float)$p['corner_clip'] * 2 >= (float)$p['tag_w']) $errors[] = 'The top corner clips are too large for the tag width.';
    $p['hole_z'] = $T + (float)$p['hole_clear'] + (float)$p['hole_d'] / 2;
    $p['tab_h'] = $p['hole_z'] + (float)$p['hole_d'] / 2 + (float)$p['tab_edge'];
    if ($p['bend_fillet'] > 0 && $T + $p['bend_fillet'] > $p['hole_z'] - (float)$p['hole_d'] / 2 - 0.4) {
        $p['bend_fillet'] = max(0.0, $p['hole_z'] - (float)$p['hole_d'] / 2 - 0.4 - $T);
    }

    // Keep edge treatments from consuming the thin plate or tab.
    $limits = [
        'tab_edge_r' => max(0.0, ($tabT - 0.3) / 2),
        'hole_chamfer' => max(0.0, ($tabT - 0.3) / 2),
        'back_edge_r' => max(0.0, $T - (float)$p['inlay_depth'] - 0.2),
        'tab_corner_r' => max(0.0, min((float)$p['tab_w'] / 4, (float)$p['tab_h'] - $T - 0.5)),
    ];
    foreach ($limits as $k => $maxAllowed) {
        if ((float)$p[$k] > $maxAllowed + 1e-9) {
            $warnings[] = $nums[$k][2] . ' was reduced to ' . cad_loto_fmt($maxAllowed) . ' mm to fit the plate and tab.';
            $p[$k] = floor($maxAllowed * 100 + 1e-6) / 100;
        }
    }

    // Text layout (face coordinates, mm from the bottom-left of the tag).
    $p['layout'] = cad_loto_layout($p);
    $spec = $p;
    return ['ok' => !$errors, 'errors' => array_values(array_unique($errors)), 'warnings' => $warnings, 'spec' => $spec];
}

/** Width estimate for the placard's bold sketch text, in mm. */
function cad_loto_text_width(string $text, float $h): float {
    $w = 0.0;
    foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
        if ($ch === ' ') $w += 0.50;
        elseif (str_contains('il.,:;!|\'', $ch)) $w += 0.34;
        elseif (str_contains('frt()[]/-jI', $ch)) $w += 0.48;
        elseif (str_contains('mw', $ch)) $w += 1.18;
        elseif (str_contains('MW', $ch)) $w += 1.35;
        elseif (ctype_upper($ch)) {
            $upper = ['D' => 1.06, 'O' => 1.20, 'T' => 1.04, 'P' => 1.03, 'E' => 1.03, 'R' => 1.05, 'A' => 1.08, 'N' => 1.08, 'F' => 0.95, 'J' => 0.80];
            $w += $upper[$ch] ?? 1.06;
        } elseif (ctype_digit($ch)) $w += 0.81;
        else $w += 0.80;
    }
    return $w * $h;
}

function cad_loto_fit(string $text, float $h, float $maxW, float $minH = 2.2): array {
    $w = cad_loto_text_width($text, $h);
    if ($w <= $maxW || $text === '') return [$h, false];
    $scaled = $h * $maxW / max(0.01, $w);
    return [max($minH, $scaled), true];
}

function cad_loto_rect(float $x0, float $y0, float $x1, float $y1): array {
    return [[$x0, $y0], [$x1, $y0], [$x1, $y1], [$x0, $y1]];
}

/**
 * Face layout. Returns drawing items in face coordinates (x right, y up, origin bottom-left of tag),
 * as seen when looking at the finished face.
 * Item: ['kind'=>'poly'|'text', 'color'=>'red'|'black', 'pts'=>..., 'text'=>..., 'x','y','h','align']
 */
function cad_loto_layout(array $p): array {
    $W = (float)$p['tag_w']; $H = (float)$p['tag_h'];
    $items = []; $notes = [];
    $cx = $W / 2;
    $showExpected = (bool)$p['show_expected'];
    $hasFooter = (string)$p['footer'] !== '';

    // The upper artwork is framed by a striped border. Both the DANGER band and
    // the legend sit inside one solid white panel.
    $sm = min(4.0, $W * 0.06);
    $frame = max(2.5, min(5.0, $W * 0.063));
    $pl = $sm + $frame; $pr = $W - $sm - $frame;
    $panelW = $pr - $pl;
    $topStripes = min(21.0, $H * 0.145);
    $panelTop = $H - $topStripes;

    // Header: black stadium band, red stadium, white DANGER.
    $bandW = min(59.0, $panelW - 4.0);
    $bandH = min(17.0, max(10.0, $bandW * 17.0 / 59.0));
    $bandTop = $panelTop - 2.0;
    $bandCy = $bandTop - $bandH / 2;
    $items[] = ['kind' => 'stadium', 'color' => 'black', 'cx' => $cx, 'cy' => $bandCy, 'w' => $bandW, 'h' => $bandH];
    // Inner stadium in the same black sketch makes the band a ring, so the red oval inside survives.
    $items[] = ['kind' => 'stadium', 'color' => 'black', 'cx' => $cx, 'cy' => $bandCy, 'w' => $bandW - 4.6, 'h' => $bandH - 4.6, 'hole' => true];
    $items[] = ['kind' => 'stadium', 'color' => 'red', 'cx' => $cx, 'cy' => $bandCy, 'w' => $bandW - 4.6, 'h' => $bandH - 4.6];
    [$dangerH] = cad_loto_fit('DANGER', min(7.6, $bandH - 8.6), $bandW - 5.0, 3.5);
    $items[] = ['kind' => 'text', 'color' => 'white', 'text' => 'DANGER', 'x' => $cx, 'y' => $bandCy, 'h' => $dangerH, 'bold' => true];

    // Legend, up to two lines, split at spaces when long.
    $legend = trim((string)$p['legend']);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $legend)), static fn($l) => $l !== ''));
    if (count($lines) === 1 && mb_strlen($lines[0]) > 9 && str_contains($lines[0], ' ')) {
        $words = preg_split('/\s+/', $lines[0]) ?: [$lines[0]];
        if (count($words) >= 2) {
            $best = null;
            for ($i = 1; $i < count($words); $i++) {
                $a = implode(' ', array_slice($words, 0, $i)); $b = implode(' ', array_slice($words, $i));
                $score = max(mb_strlen($a), mb_strlen($b));
                if ($best === null || $score < $best[0]) $best = [$score, [$a, $b]];
            }
            $lines = $best[1];
        }
    }
    $legH = 8.5;
    foreach ($lines as $ln) {
        [$h] = cad_loto_fit($ln, 8.5, $panelW - 4.0, 3.5);
        $legH = min($legH, $h);
    }
    if ($legH < 8.5 - 0.05) {
        foreach ($lines as $ln) {
            if (cad_loto_text_width($ln, 8.5) > $panelW - 4.0 && $legend !== 'DO NOT OPERATE') {
                $notes[] = 'Legend line "' . $ln . '" shrunk to ' . cad_loto_fmt($legH, 1) . ' mm.';
            }
        }
    }
    $y = $bandCy - $bandH / 2 - 3.0;
    foreach ($lines as $ln) {
        $items[] = ['kind' => 'text', 'color' => 'black', 'text' => $ln, 'x' => $cx, 'y' => $y - $legH / 2, 'h' => $legH, 'bold' => true];
        $y -= $legH + 2.2;
    }
    $legendBottom = $y + 2.2;
    $panelBottom = $legendBottom - 2.5;
    $stripeBottom = $panelBottom - $frame;
    if ($p['stripes']) {
        $panel = [$pl, $panelBottom, $pr, $panelTop];
        foreach (cad_loto_stripes($p, $stripeBottom, $panel) as $poly) $items[] = ['kind' => 'poly', 'color' => 'red', 'pts' => $poly];
    }

    // Lower block: printed fields are plain "Label: value" lines with no rules.
    $left = min(5.5, $W * 0.08); $right = $W - $left;
    $width = $right - $left;
    $ph = cad_loto_placeholders();
    $blocks = [];
    $rb = array_values(array_filter(array_map('trim', explode("\n", (string)$p['removed_by'])), static fn($l) => $l !== ''));
    foreach ($rb as $i => $ln) {
        [$h] = cad_loto_fit($ln, 4.3, $width, 3.5);
        $blocks[] = ['type' => 'center', 'text' => $ln, 'h' => $h, 'gap' => $i === 0 ? 1.0 : 0.65];
    }
    $fields = [['Name:', 'field_name'], ['Company:', 'field_company']];
    if ($p['show_dept']) $fields[] = ['Dept.:', 'field_dept'];
    $fields[] = ['Phone:', 'field_phone'];
    $fieldItems = [];
    foreach ($fields as [$label, $key]) {
        $val = (string)$p[$key];
        $placeholder = $val === '';
        if ($placeholder) $val = $ph[$key];
        $fieldItems[] = [$label, $label . ' ' . $val, $placeholder];
    }
    // One common size keeps the printed fields uniform.
    $fieldH = 4.8;
    foreach ($fieldItems as [$label, $line, $placeholder]) {
        [$h] = cad_loto_fit($line, 4.8, $width, 3.5);
        $fieldH = min($fieldH, $h);
    }
    foreach ($fieldItems as $i => [$label, $line, $placeholder]) {
        [$h] = cad_loto_fit($line, $fieldH, $width, 3.0);
        if ($h < 4.0 && cad_loto_text_width($line, 4.8) > $width) $notes[] = $label . ' line shrunk to ' . cad_loto_fmt($h, 1) . ' mm.';
        $blocks[] = ['type' => 'left', 'text' => $line, 'h' => $h, 'gap' => $i === 0 ? 1.25 : 1.0, 'placeholder' => $placeholder, 'hand' => true];
    }
    if ($showExpected) {
        [$h] = cad_loto_fit('Expected Completion:', 3.8, $width, 3.5);
        $blocks[] = ['type' => 'left', 'text' => 'Expected Completion:', 'h' => $h, 'gap' => 1.25];
        // Flat, flush white area for a handwritten date or a 1 in strip of tape.
        $boxH = min(26.0, max(12.0, $H * 0.20));
        if ($H >= 140.0) $boxH = 27.0;
        $blocks[] = ['type' => 'box', 'h' => $boxH, 'gap' => 0.55];
    }

    $top = $stripeBottom; 
    $bottom = $hasFooter ? 8.5 : 5.5;
    $content = 0.0; $weights = 1.0;
    foreach ($blocks as $b) { $content += $b['h']; $weights += $b['gap']; }
    $gap = (($top - $bottom) - $content) / $weights;
    if ($gap < 1.2) {
        $notes[] = 'The lower text area is tight. Reduce the legend or removal note, or make the tag taller.';
    }
    // Keep spacing even; do not spread a short layout across the whole tag.
    $gap = min(5.0, max(0.8, $gap));
    $y = $top;
    foreach ($blocks as $b) {
        $y -= $gap * $b['gap'];
        $cy = $y - $b['h'] / 2;
        if ($b['type'] === 'box') {
            $lw = 0.7;
            // Thin flush outline around the clear white write-on area.
            $items[] = ['kind' => 'poly', 'color' => 'black', 'pts' => cad_loto_rect($left, $y - $b['h'], $right, $y)];
            $items[] = ['kind' => 'poly', 'color' => 'black', 'pts' => cad_loto_rect($left + $lw, $y - $b['h'] + $lw, $right - $lw, $y - $lw), 'hole' => true];
        } else {
            $x = $b['type'] === 'center' ? $cx : $left + cad_loto_text_width($b['text'], $b['h']) / 2;
            $it = ['kind' => 'text', 'color' => 'black', 'text' => $b['text'], 'x' => $x, 'y' => $cy, 'h' => $b['h'], 'bold' => false, 'align' => 'center'];
            if (!empty($b['hand'])) { $it['hand'] = true; $it['placeholder'] = $b['placeholder']; }
            $items[] = $it;
        }
        $y -= $b['h'];
    }
    if ($hasFooter) {
        [$h] = cad_loto_fit((string)$p['footer'], 2.6, $width, 2.0);
        $items[] = ['kind' => 'text', 'color' => 'black', 'text' => (string)$p['footer'], 'x' => $right - cad_loto_text_width((string)$p['footer'], $h) / 2, 'y' => 4.5, 'h' => $h, 'bold' => false, 'align' => 'center'];
    }
    return ['items' => $items, 'notes' => $notes, 'stripe_bottom' => $stripeBottom];
}

/** Arc rounding a convex corner of a counter-clockwise outline. */
function cad_loto_round_corner(array $prev, array $p, array $next, float $r): array {
    if ($r <= 0.05) return [$p];
    $u = [$prev[0] - $p[0], $prev[1] - $p[1]];
    $v = [$next[0] - $p[0], $next[1] - $p[1]];
    $lu = hypot($u[0], $u[1]); $lv = hypot($v[0], $v[1]);
    if ($lu < 1e-6 || $lv < 1e-6) return [$p];
    $u = [$u[0] / $lu, $u[1] / $lu]; $v = [$v[0] / $lv, $v[1] / $lv];
    $theta = acos(max(-1.0, min(1.0, $u[0] * $v[0] + $u[1] * $v[1])));
    if ($theta < 0.01 || $theta > M_PI - 0.01) return [$p];
    $d = $r / tan($theta / 2);
    $maxD = min($lu, $lv) * 0.45;
    if ($d > $maxD) { $r *= $maxD / $d; $d = $maxD; }
    $b = [$u[0] + $v[0], $u[1] + $v[1]];
    $lb = hypot($b[0], $b[1]);
    $dist = $r / sin($theta / 2);
    $cx = $p[0] + $b[0] / $lb * $dist; $cy = $p[1] + $b[1] / $lb * $dist;
    $a0 = atan2($p[1] + $u[1] * $d - $cy, $p[0] + $u[0] * $d - $cx);
    $a1 = atan2($p[1] + $v[1] * $d - $cy, $p[0] + $v[0] * $d - $cx);
    $sweep = $a1 - $a0;
    while ($sweep < 0) $sweep += 2 * M_PI;
    while ($sweep >= 2 * M_PI) $sweep -= 2 * M_PI;
    $out = []; $n = 6;
    for ($i = 0; $i <= $n; $i++) {
        $a = $a0 + $sweep * $i / $n;
        $out[] = [$cx + $r * cos($a), $cy + $r * sin($a)];
    }
    return $out;
}

/** Rounded transitions where the clipped top corners meet the sides and top edge. */
function cad_loto_top_arcs(array $p): array {
    $W = (float)$p['tag_w']; $H = (float)$p['tag_h'];
    $clip = (float)$p['corner_clip']; $r = (float)($p['top_corner_r'] ?? 0.0);
    if ($clip <= 0.05) {
        return [cad_loto_round_corner([$W, 0], [$W, $H], [0, $H], $r), cad_loto_round_corner([$W, $H], [0, $H], [0, 0], $r)];
    }
    return [
        cad_loto_round_corner([$W, 0], [$W, $H - $clip], [$W - $clip, $H], $r),
        cad_loto_round_corner([$W, $H - $clip], [$W - $clip, $H], [$clip, $H], $r),
        cad_loto_round_corner([$W - $clip, $H], [$clip, $H], [0, $H - $clip], $r),
        cad_loto_round_corner([$clip, $H], [0, $H - $clip], [0, 0], $r),
    ];
}

/** Tag outline polygon, clockwise or ccw, face coordinates. */
function cad_loto_outline(array $p, float $inset = 0.0): array {
    $W = (float)$p['tag_w']; $H = (float)$p['tag_h'];
    $clip = (float)$p['corner_clip']; $r = (float)$p['corner_r'];
    $x0 = $inset; $y0 = $inset; $x1 = $W - $inset; $y1 = $H - $inset;
    $pts = [];
    $arc = static function (float $cx, float $cy, float $rr, float $a0, float $a1) use (&$pts): void {
        $n = 8;
        for ($i = 0; $i <= $n; $i++) {
            $a = deg2rad($a0 + ($a1 - $a0) * $i / $n);
            $pts[] = [$cx + $rr * cos($a), $cy + $rr * sin($a)];
        }
    };
    $rr = max(0.0, $r - $inset * 0.0);
    // bottom-left corner
    if ($rr > 0.05) $arc($x0 + $rr, $y0 + $rr, $rr, 180, 270); else $pts[] = [$x0, $y0];
    if ($rr > 0.05) $arc($x1 - $rr, $y0 + $rr, $rr, 270, 360); else $pts[] = [$x1, $y0];
    if ($inset == 0.0 && (float)($p['top_corner_r'] ?? 0.0) > 0.05) {
        foreach (cad_loto_top_arcs($p) as $a) $pts = array_merge($pts, $a);
        return $pts;
    }
    if ($clip > 0.05) { $pts[] = [$x1, $y1 - $clip]; $pts[] = [$x1 - $clip, $y1]; }
    else $pts[] = [$x1, $y1];
    if ($clip > 0.05) { $pts[] = [$x0 + $clip, $y1]; $pts[] = [$x0, $y1 - $clip]; }
    else $pts[] = [$x0, $y1];
    return $pts;
}

function cad_loto_clip_half(array $poly, callable $inside, callable $intersect): array {
    $out = [];
    $n = count($poly);
    for ($i = 0; $i < $n; $i++) {
        $a = $poly[$i]; $b = $poly[($i + 1) % $n];
        $ia = $inside($a); $ib = $inside($b);
        if ($ia) $out[] = $a;
        if ($ia !== $ib) $out[] = $intersect($a, $b);
    }
    return $out;
}

function cad_loto_clip_poly(array $subject, array $clip): array {
    // Sutherland-Hodgman, clip polygon convex and CCW.
    $n = count($clip);
    $out = $subject;
    for ($i = 0; $i < $n && $out; $i++) {
        $a = $clip[$i]; $b = $clip[($i + 1) % $n];
        $inside = static fn($p) => ($b[0] - $a[0]) * ($p[1] - $a[1]) - ($b[1] - $a[1]) * ($p[0] - $a[0]) >= -1e-9;
        $inter = static function ($p, $q) use ($a, $b) {
            $dx1 = $q[0] - $p[0]; $dy1 = $q[1] - $p[1];
            $dx2 = $b[0] - $a[0]; $dy2 = $b[1] - $a[1];
            $den = $dx1 * $dy2 - $dy1 * $dx2;
            if (abs($den) < 1e-12) return $p;
            $t = (($a[0] - $p[0]) * $dy2 - ($a[1] - $p[1]) * $dx2) / $den;
            return [$p[0] + $t * $dx1, $p[1] + $t * $dy1];
        };
        $out = cad_loto_clip_half($out, $inside, $inter);
    }
    return $out;
}

function cad_loto_area(array $poly): float {
    $a = 0.0; $n = count($poly);
    for ($i = 0; $i < $n; $i++) { $j = ($i + 1) % $n; $a += $poly[$i][0] * $poly[$j][1] - $poly[$j][0] * $poly[$i][1]; }
    return $a / 2;
}

/** Keep the part of a polygon where a*x + b*y + c >= 0. */
function cad_loto_half(array $poly, float $a, float $b, float $c): array {
    if (!$poly) return [];
    $out = cad_loto_clip_half(
        $poly,
        static fn($q) => $a * $q[0] + $b * $q[1] + $c >= -1e-9,
        static function ($p, $q) use ($a, $b, $c) {
            $dp = $a * $p[0] + $b * $p[1] + $c;
            $dq = $a * $q[0] + $b * $q[1] + $c;
            $t = abs($dp - $dq) < 1e-12 ? 0.0 : $dp / ($dp - $dq);
            return [$p[0] + $t * ($q[0] - $p[0]), $p[1] + $t * ($q[1] - $p[1])];
        }
    );
    $clean = [];
    foreach ($out as $q) {
        $n = count($clean);
        if ($n && hypot($clean[$n - 1][0] - $q[0], $clean[$n - 1][1] - $q[1]) < 0.001) continue;
        $clean[] = $q;
    }
    $n = count($clean);
    if ($n > 1 && hypot($clean[0][0] - $clean[$n - 1][0], $clean[0][1] - $clean[$n - 1][1]) < 0.001) array_pop($clean);
    return count($clean) >= 3 ? $clean : [];
}

/** Diagonal hazard stripes clipped to a uniform inset above $bottom, excluding the white panel. */
function cad_loto_stripes(array $p, float $bottom, ?array $panel = null): array {
    $W = (float)$p['tag_w']; $H = (float)$p['tag_h'];
    $clip = (float)$p['corner_clip'];
    $m = min(4.0, $W * 0.06);
    $region = cad_loto_rect($m, $bottom, $W - $m, $H - $m);
    if ($clip > 0.05) {
        // Offset the clipped corners by the same perpendicular distance as the straight edges.
        $d = $m * M_SQRT2;
        $region = cad_loto_half($region, -1.0, -1.0, $W + $H - $clip - $d);
        $region = cad_loto_half($region, 1.0, -1.0, $H - $clip - $d);
    }
    // Keep the stripe margin from the rounded top corners as well.
    if ((float)($p['top_corner_r'] ?? 0.0) > 0.05) {
        foreach (cad_loto_top_arcs($p) as $a) {
            if (count($a) < 2) continue;
            for ($i = 0; $i < count($a) - 1; $i++) {
                $p0 = $a[$i]; $p1 = $a[$i + 1];
                $dx = $p1[0] - $p0[0]; $dy = $p1[1] - $p0[1]; $len = hypot($dx, $dy);
                if ($len < 1e-6) continue;
                // CCW outline: inward normal is (-dy, dx).
                $nx = -$dy / $len; $ny = $dx / $len;
                $region = cad_loto_half($region, $nx, $ny, -($nx * $p0[0] + $ny * $p0[1]) - $m);
                if (count($region) < 3) return [];
            }
        }
    }
    if (count($region) < 3) return [];
    $period = 12.0; $stripe = 5.0;
    $out = [];
    $cs = $stripe * M_SQRT2;
    // Start symmetrically around the center line.
    $start = floor((-$H - $period) / $period) * $period + 3.0;
    for ($c = $start; $c < $W + $H + $period; $c += $period) {
        // Stripes rise toward the right: constant x... y - x.
        $band = cad_loto_half($region, 1.0, -1.0, -$c);
        $band = cad_loto_half($band, -1.0, 1.0, $c + $cs);
        if (count($band) < 3) continue;
        $pieces = [$band];
        if ($panel !== null) {
            [$x0, $y0, $x1, $y1] = $panel;
            $middle = cad_loto_half(cad_loto_half($band, 1.0, 0.0, -$x0), -1.0, 0.0, $x1);
            $pieces = [
                cad_loto_half($band, -1.0, 0.0, $x0),
                cad_loto_half($band, 1.0, 0.0, -$x1),
                cad_loto_half($middle, 0.0, 1.0, -$y1),
                cad_loto_half($middle, 0.0, -1.0, $y0),
            ];
        }
        foreach ($pieces as $poly) {
            if (count($poly) >= 3 && abs(cad_loto_area($poly)) > 1.5) $out[] = $poly;
        }
    }
    return $out;
}

function cad_loto_stadium(float $cx, float $cy, float $w, float $h): array {
    $r = $h / 2; $dx = $w / 2 - $r;
    $pts = [];
    $n = 14;
    for ($i = 0; $i <= $n; $i++) { $a = deg2rad(-90 + 180 * $i / $n); $pts[] = [$cx + $dx + $r * cos($a), $cy + $r * sin($a)]; }
    for ($i = 0; $i <= $n; $i++) { $a = deg2rad(90 + 180 * $i / $n); $pts[] = [$cx - $dx + $r * cos($a), $cy + $r * sin($a)]; }
    return $pts;
}

/** Convert face coordinates to the mirrored bottom-face sketch (normal -Z). */
$GLOBALS['cad_loto_face_w'] = 79.0;
function cad_loto_sk(array $pts): array {
    $W = (float)$GLOBALS['cad_loto_face_w'];
    return array_map(static fn($q) => [round((float)$q[0] - $W, 4), round((float)$q[1], 4)], $pts);
}

function cad_loto_script(array $s): array {
    $cmds = [];
    $add = static function (string $c, array|stdClass $p) use (&$cmds): void {
        $cmds[] = ['command' => $c, 'params' => ($p === [] ? new stdClass() : $p)];
    };
    $mm = 'cad_loto_mm';
    $W = (float)$s['tag_w']; $H = (float)$s['tag_h']; $T = (float)$s['thickness'];
    $depth = (float)$s['inlay_depth'];
    $multi = $s['color_mode'] === 'multicolor';
    $emboss = !$multi && $s['single_style'] === 'embossed';
    $tabT = (float)$s['tab_t_eff']; $tabW = (float)$s['tab_w']; $tabH = (float)$s['tab_h'];
    $body = 'Placard';

    foreach ([
        'tag_width' => $mm($W), 'tag_height' => $mm($H), 'plate_thickness' => $mm($T),
        'hole_diameter' => $mm((float)$s['hole_d']), 'hole_spacing' => $mm((float)$s['hole_spacing']),
    ] as $k => $v) $add('parameters.add', ['name' => $k, 'expression' => $v, 'unit' => 'mm']);

    $GLOBALS['cad_loto_face_w'] = $W;
    $bottomPlane = ['origin' => ['0 mm', '0 mm', '0 mm'], 'x_dir' => [-1, 0, 0], 'y_dir' => [0, 1, 0]];

    // Plate.
    $add('sketch.create', ['plane' => 'XY', 'name' => 'TagOutline']);
    $add('sketch.line', ['points' => array_map(static fn($q) => [round($q[0], 4), round($q[1], 4)], cad_loto_outline($s)), 'closed' => true]);
    $add('sketch.finish', new stdClass());
    $add('solid.extrude', ['distance' => $mm($T), 'operation' => 'new', 'body_name' => $body, 'name' => 'TagPlate']);

    // Tab rising from the top edge.
    $add('solid.box', ['length' => $mm($tabW), 'width' => $mm($tabT), 'height' => $mm($tabH),
        'corner' => [$mm($W / 2 - $tabW / 2), $mm($H - $tabT), '0 mm'], 'operation' => 'join', 'targets' => [$body], 'name' => 'LockTab']);

    // Two shackle holes through the tab, along Y.
    $hz = (float)$s['hole_z']; $sp = (float)$s['hole_spacing'];
    foreach ([-1, 1] as $i => $sx) {
        $add('solid.cylinder', ['diameter' => $mm((float)$s['hole_d']), 'height' => $mm($tabT + 2),
            'base' => [$mm($W / 2 + $sx * $sp / 2), $mm($H + 1), $mm($hz)], 'axis' => [0, -1, 0],
            'operation' => 'cut', 'targets' => [$body], 'name' => 'ShackleHole' . ($i + 1)]);
    }

    // Gussets on the back (top side) of the plate, outside the holes.
    $g = (float)$s['gusset'];
    if ($g > 0.2) {
        $gw = 2.4;
        $gx = min($tabW / 2 - $gw - 0.5, $sp / 2 + (float)$s['hole_d'] / 2 + 2.0);
        $yTab = $H - $tabT;
        foreach ([-1, 1] as $i => $sx) {
            $x = $W / 2 + $sx * $gx - ($sx < 0 ? $gw : 0);
            $add('sketch.create', ['plane' => ['origin' => [$mm($x), '0 mm', '0 mm'], 'x_dir' => [0, 1, 0], 'y_dir' => [0, 0, 1]], 'name' => 'Gusset' . ($i + 1)]);
            $add('sketch.line', ['points' => [[round($yTab - $g, 4), round($T - 0.01, 4)], [round($yTab + 0.01, 4), round($T - 0.01, 4)], [round($yTab + 0.01, 4), round($T + $g, 4)]], 'closed' => true]);
            $add('sketch.finish', new stdClass());
            $add('solid.extrude', ['distance' => $mm($gw), 'operation' => 'join', 'targets' => [$body], 'name' => 'GussetJoin' . ($i + 1)]);
        }
    }

    // Soften exposed edges before adding the colored inlays. The bed-side edge
    // receives only a small chamfer so it does not create an overhang.
    $pt = static fn(float $x, float $y, float $z): array => [round($x, 3), round($y, 3), round($z, 3)];
    $xl = $W / 2 - $tabW / 2; $xr = $W / 2 + $tabW / 2;
    $yi = $H - $tabT;
    $tabCorner = (float)($s['tab_corner_r'] ?? 0.0);
    if ($tabCorner > 0.05) {
        $add('solid.fillet', ['edges' => [$pt($xl, $H - $tabT / 2, $tabH), $pt($xr, $H - $tabT / 2, $tabH)],
            'radius' => $mm($tabCorner), 'body' => $body, 'name' => 'TabCorners']);
    }
    $tabEdge = (float)($s['tab_edge_r'] ?? 0.0);
    if ($tabEdge > 0.05) {
        $add('solid.fillet', ['edges' => [$pt($W / 2, $H, $tabH), $pt($W / 2, $yi, $tabH)],
            'radius' => $mm($tabEdge), 'tangent_chain' => $tabCorner > 0.05, 'body' => $body, 'name' => 'TabEdges']);
        if ($tabCorner <= 0.05) {
            // Without rounded top corners, the side edges are separate from the top edge.
            $sideEdges = [];
            foreach ([$xl, $xr] as $x) foreach ([$H, $yi] as $yy) $sideEdges[] = $pt($x, $yy, $T + ($tabH - $T) / 2);
            $add('solid.fillet', ['edges' => $sideEdges, 'radius' => $mm($tabEdge), 'tangent_chain' => false, 'body' => $body, 'name' => 'TabSideEdges']);
        }
    } 
    $holeChamfer = (float)($s['hole_chamfer'] ?? 0.0);
    if ($holeChamfer > 0.05) {
        $holeEdges = [];
        foreach ([-1, 1] as $sx) foreach ([$H, $yi] as $yy) {
            $holeEdges[] = $pt($W / 2 + $sx * $sp / 2, $yy, $hz + (float)$s['hole_d'] / 2);
        }
        $add('solid.chamfer', ['edges' => $holeEdges, 'distance' => $mm($holeChamfer), 'body' => $body, 'name' => 'HoleChamfers']);
    }
    // The outline arcs are polylines, so select every segment of the perimeter.
    $outline = cad_loto_outline($s);
    $backEdges = []; $bedEdges = [];
    $count = count($outline);
    for ($i = 0; $i < $count; $i++) {
        $a = $outline[$i]; $b = $outline[($i + 1) % $count];
        if (hypot($b[0] - $a[0], $b[1] - $a[1]) < 0.01) continue;
        $mx = ($a[0] + $b[0]) / 2; $my = ($a[1] + $b[1]) / 2;
        $bedEdges[] = $pt($mx, $my, 0);
        if (abs($a[1] - $H) < 0.001 && abs($b[1] - $H) < 0.001) {
            // The lock tab interrupts the back perimeter along the top edge.
            $hi = max($a[0], $b[0]); $lo = min($a[0], $b[0]);
            if ($hi - $xr > 0.05) $backEdges[] = $pt(($hi + max($lo, $xr)) / 2, $H, $T);
            if ($xl - $lo > 0.05) $backEdges[] = $pt(($lo + min($hi, $xl)) / 2, $H, $T);
        } else {
            $backEdges[] = $pt($mx, $my, $T);
        }
    }
    $backEdge = (float)($s['back_edge_r'] ?? 0.0);
    if ($backEdge > 0.05 && $backEdges) {
        $add('solid.fillet', ['edges' => $backEdges, 'radius' => $mm($backEdge),
            'tangent_chain' => false, 'body' => $body, 'name' => 'BackPerimeter']);
    }
    $bedChamfer = (float)($s['bed_chamfer'] ?? 0.0);
    if ($bedChamfer > 0.05 && $bedEdges) {
        $add('solid.chamfer', ['edges' => $bedEdges, 'distance' => $mm($bedChamfer),
            'tangent_chain' => false, 'body' => $body, 'name' => 'BedChamfer']);
    }

    // Face artwork.
    $items = $s['layout']['items'];
    $groups = ['red' => [], 'black' => [], 'white' => []];
    foreach ($items as $it) $groups[$it['color']][] = $it;

    $draw = static function (string $name, array $list, array $plane) use ($add): void {
        $add('sketch.create', ['plane' => $plane, 'name' => $name]);
        foreach ($list as $it) {
            if ($it['kind'] === 'poly') {
                $add('sketch.line', ['points' => cad_loto_sk($it['pts']), 'closed' => true]);
            } elseif ($it['kind'] === 'stadium') {
                $add('sketch.line', ['points' => cad_loto_sk(cad_loto_stadium((float)$it['cx'], (float)$it['cy'], (float)$it['w'], (float)$it['h'])), 'closed' => true]);
            } else {
                $align = $it['align'] ?? 'center';
                $x = (float)$it['x'];
                $add('sketch.text', [
                    'text' => (string)$it['text'], 'at' => [round($x - (float)$GLOBALS['cad_loto_face_w'], 4), round((float)$it['y'], 4)],
                    'height' => cad_loto_mm((float)$it['h']), 'bold' => !empty($it['bold']),
                    // The bottom-face sketch is mirrored, so left and right alignment swap.
                    'align' => $align === 'left' ? 'right' : ($align === 'right' ? 'left' : 'center'),
                    'vertical_align' => 'middle',
                ]);
            }
        }
        $add('sketch.finish', new stdClass());
    };

    if ($emboss) {
        // Raised artwork on the back face so the printed face stays flat on the bed.
        $top = ['origin' => ['0 mm', '0 mm', $mm($T)], 'x_dir' => [1, 0, 0], 'y_dir' => [0, 1, 0]];
        $all = array_merge($groups['red'], $groups['black']);
        // top face is viewed from +Z, so text is not mirrored: use world coordinates directly.
        $add('sketch.create', ['plane' => $top, 'name' => 'BackArtwork']);
        foreach ($all as $it) {
            if ($it['kind'] === 'poly') $add('sketch.line', ['points' => array_map(static fn($q) => [round($q[0], 4), round($q[1], 4)], $it['pts']), 'closed' => true]);
            elseif ($it['kind'] === 'stadium') $add('sketch.line', ['points' => array_map(static fn($q) => [round($q[0], 4), round($q[1], 4)], cad_loto_stadium((float)$it['cx'], (float)$it['cy'], (float)$it['w'], (float)$it['h'])), 'closed' => true]);
            else {
                $align = $it['align'] ?? 'center';
                $add('sketch.text', ['text' => (string)$it['text'], 'at' => [round((float)$it['x'], 4), round((float)$it['y'], 4)], 'height' => cad_loto_mm((float)$it['h']), 'bold' => !empty($it['bold']), 'align' => $align, 'vertical_align' => 'middle']);
            }
        }
        $add('sketch.finish', new stdClass());
        $add('solid.extrude', ['distance' => $mm($depth), 'operation' => 'join', 'targets' => [$body], 'name' => 'BackArtworkRaise']);
    } else {
        $n = 0;
        foreach (['red', 'black'] as $color) {
            if (!$groups[$color]) continue;
            $n++;
            $draw(ucfirst($color) . 'Art', $groups[$color], $bottomPlane);
            if ($multi) {
                $add('solid.extrude', ['distance' => $mm($depth), 'direction' => 'negative', 'operation' => 'new', 'body_name' => ucfirst($color), 'name' => ucfirst($color) . 'Body']);
            } else {
                $add('solid.extrude', ['distance' => $mm($depth), 'direction' => 'negative', 'operation' => 'cut', 'targets' => [$body], 'name' => ucfirst($color) . 'Deboss']);
            }
        }
        if ($multi) {
            // White DANGER letters are cut out of the red oval so the white plate shows through.
            if ($groups['white']) {
                $draw('WhiteArt', $groups['white'], $bottomPlane);
                $add('solid.extrude', ['distance' => $mm($depth + 0.2), 'direction' => 'negative', 'operation' => 'cut', 'targets' => ['Red'], 'name' => 'WhiteLettersCut']);
            }
            if ($groups['red'] && $groups['black']) {
                $add('solid.combine', ['target' => 'Red', 'tools' => ['Black'], 'operation' => 'cut', 'keep_tools' => true, 'name' => 'RedMinusBlack']);
            }
            $tools = [];
            if ($groups['red']) $tools[] = 'Red';
            if ($groups['black']) $tools[] = 'Black';
            if ($tools) $add('solid.combine', ['target' => $body, 'tools' => $tools, 'operation' => 'cut', 'keep_tools' => true, 'name' => 'PlatePockets']);
            $add('appearance.assign', ['bodies' => [$body], 'color' => '#f5f5f5']);
            if ($groups['red']) $add('appearance.assign', ['bodies' => ['Red'], 'color' => '#d71920']);
            if ($groups['black']) $add('appearance.assign', ['bodies' => ['Black'], 'color' => '#111111']);
        }
    }

    // Bend fillet on the inside corner between the plate top and the tab.
    $bf = (float)$s['bend_fillet'];
    if ($bf > 0.05) {
        $add('solid.fillet', ['edges' => [[round($W / 2, 3), round($H - $tabT, 3), round($T, 3)]], 'radius' => $mm($bf), 'name' => 'BendFillet']);
    }

    $add('document.metadata.set', ['key' => 'com.fullcircle.cad_repo', 'value' => [
        'generator' => 'loto-placard', 'tag' => [$W, $H], 'thickness' => $T, 'color_mode' => $s['color_mode'],
    ]]);
    return $cmds;
}

function cad_loto_json(array $s): string {
    return json_encode(cad_loto_script($s), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function cad_loto_params(array $s): array {
    $out = [];
    foreach (array_keys(cad_loto_defaults()) as $k) $out[$k] = $s[$k];
    return $out;
}

function cad_loto_names(array $s): array {
    $who = trim((string)$s['field_name']);
    $title = $who !== '' ? 'LOTO placard – ' . $who : 'LOTO placard – DANGER DO NOT OPERATE';
    $slug = $who !== '' ? 'loto-placard-' . strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $who) ?? '', '-')) : 'loto-placard-danger-do-not-operate';
    $slug = trim($slug, '-') ?: 'loto-placard';
    $msg = 'Generate LOTO placard: ' . cad_loto_fmt((float)$s['tag_w']) . ' x ' . cad_loto_fmt((float)$s['tag_h']) . ' mm, ' . ($s['color_mode'] === 'multicolor' ? 'white/red/black inlay' : 'single color ' . $s['single_style']);
    return ['slug' => $slug, 'title' => $title, 'message' => $msg];
}

function cad_loto_description(array $s): string {
    return 'Lockout/tagout danger placard ' . cad_loto_fmt((float)$s['tag_w']) . ' x ' . cad_loto_fmt((float)$s['tag_h']) . ' mm, '
        . cad_loto_fmt((float)$s['thickness']) . ' mm thick, face printed down. Top end turns up into a tab with two '
        . cad_loto_fmt((float)$s['hole_d']) . ' mm holes spaced ' . cad_loto_fmt((float)$s['hole_spacing']) . ' mm for the lock shackle. '
        . ($s['color_mode'] === 'multicolor' ? 'White, red and black inlay ' . cad_loto_fmt((float)$s['inlay_depth']) . ' mm deep.' : 'Single color, ' . $s['single_style'] . '.');
}

function cad_loto_rows(array $s): array {
    $f = 'cad_loto_fmt';
    return [
        ['Tag', $f((float)$s['tag_w']) . ' x ' . $f((float)$s['tag_h']) . ' mm, ' . $f((float)$s['thickness']) . ' mm thick'],
        ['Corners', 'Top clips ' . $f((float)$s['corner_clip']) . ' mm with ' . $f((float)($s['top_corner_r'] ?? 0)) . ' mm rounds; bottom radius ' . $f((float)$s['corner_r']) . ' mm'],
        ['Lock tab', $f((float)$s['tab_w']) . ' mm wide, ' . $f((float)$s['tab_t_eff']) . ' mm thick, ' . $f((float)$s['tab_h']) . ' mm tall'],
        ['Shackle holes', '2 holes, ' . $f((float)$s['hole_d']) . ' mm diameter, ' . $f((float)$s['hole_spacing']) . ' mm center spacing; shank ' . $f((float)$s['shank_d']) . ' mm'],
        ['Face', $s['color_mode'] === 'multicolor' ? 'White / red / black, inlaid ' . $f((float)$s['inlay_depth']) . ' mm, printed face down' : 'Single color, ' . $s['single_style'] . ', ' . $f((float)$s['inlay_depth']) . ' mm'],
        ['Legend', (string)$s['legend']],
        ['Name', (string)$s['field_name'] !== '' ? (string)$s['field_name'] : 'placeholder'],
        ['Company', (string)$s['field_company'] !== '' ? (string)$s['field_company'] : 'placeholder'],
        ['Phone', (string)$s['field_phone'] !== '' ? (string)$s['field_phone'] : 'placeholder'],
    ];
}

/**
 * Replace the single mesh in a Bambu 3MF with white, red and black parts taken
 * from the SolidCraft 3MF, and add white, red and black filament slots.
 */
function cad_loto_color_3mf(string $bambu, string $sc3mf): array {
    cad_loto_dep('zip.php', 'cad_zip_read');
    $tmpModel = tempnam(sys_get_temp_dir(), 'lotomodel');
    if ($tmpModel === false) return ['ok' => false, 'error' => 'Could not create a temporary file.'];
    cad_loto_dep('zip.php', 'cad_zip_read');
    $srcZip = cad_zip_read($sc3mf);
    if (!isset($srcZip['3D/3dmodel.model'])) { @unlink($tmpModel); return ['ok' => false, 'error' => 'SolidCraft did not write a 3MF model.']; }
    file_put_contents($tmpModel, $srcZip['3D/3dmodel.model']);
    unset($srcZip);

    $vertsOut = ['white' => '', 'red' => '', 'black' => ''];
    $trisOut = ['white' => '', 'red' => '', 'black' => ''];
    $counts = ['white' => 0, 'red' => 0, 'black' => 0];
    $bases = ['white' => 0, 'red' => 0, 'black' => 0];
    $minx = $miny = $minz = INF;
    $maxx = $maxy = -INF;
    $reader = new XMLReader();
    if (!$reader->open($tmpModel)) { @unlink($tmpModel); return ['ok' => false, 'error' => 'Could not read the SolidCraft 3MF model.']; }
    $key = 'white';
    $localVerts = 0;
    $objVerts = '';
    $objTris = [];
    $flush = static function () use (&$key, &$localVerts, &$objVerts, &$objTris, &$vertsOut, &$trisOut, &$counts, &$bases): void {
        if ($objVerts === '' && !$objTris) return;
        $vertsOut[$key] .= $objVerts;
        foreach ($objTris as $t) {
            $trisOut[$key] .= '<triangle v1="' . ($t[0] + $bases[$key]) . '" v2="' . ($t[1] + $bases[$key]) . '" v3="' . ($t[2] + $bases[$key]) . '"/>' . "\n";
            $counts[$key]++;
        }
        $bases[$key] += $localVerts;
        $objVerts = '';
        $objTris = [];
        $localVerts = 0;
    };
    while ($reader->read()) {
        if ($reader->nodeType !== XMLReader::ELEMENT) continue;
        if ($reader->name === 'object') {
            $flush();
            $name = (string)$reader->getAttribute('name');
            $key = str_starts_with($name, 'Red') ? 'red' : (str_starts_with($name, 'Black') ? 'black' : 'white');
        } elseif ($reader->name === 'vertex') {
            $x = (float)$reader->getAttribute('x');
            $y = (float)$reader->getAttribute('y');
            $z = (float)$reader->getAttribute('z');
            $minx = min($minx, $x); $maxx = max($maxx, $x);
            $miny = min($miny, $y); $maxy = max($maxy, $y);
            $minz = min($minz, $z);
            $objVerts .= $x . ' ' . $y . ' ' . $z . "\n";
            $localVerts++;
        } elseif ($reader->name === 'triangle') {
            $objTris[] = [(int)$reader->getAttribute('v1'), (int)$reader->getAttribute('v2'), (int)$reader->getAttribute('v3')];
        }
    }
    $flush();
    $reader->close();
    @unlink($tmpModel);
    if (!is_finite($minx) || $bases['white'] === 0) return ['ok' => false, 'error' => 'The colored bodies were not found in the 3MF.'];
    $cx = ($minx + $maxx) / 2; $cy = ($miny + $maxy) / 2;

    $entries = cad_zip_read($bambu);
    $modelKey = '3D/Objects/object_1.model';
    if (!isset($entries[$modelKey], $entries['3D/3dmodel.model'], $entries['Metadata/model_settings.config'])) {
        return ['ok' => false, 'error' => 'Unexpected Bambu 3MF structure.'];
    }
    $old = $entries[$modelKey];
    $headEnd = strpos($old, '<resources>');
    if ($headEnd === false || !preg_match('/<object id="(\d+)"/', $old, $mo)) return ['ok' => false, 'error' => 'Unexpected Bambu mesh header.'];
    $header = substr($old, 0, $headEnd);
    $nextId = 1;
    preg_match_all('/objectid="(\d+)"/', $entries['3D/3dmodel.model'], $ids);
    foreach ($ids[1] as $id) $nextId = max($nextId, (int)$id);
    preg_match_all('/<object id="(\d+)"/', $old, $oids);
    foreach ($oids[1] as $id) $nextId = max($nextId, (int)$id);

    $partsXml = '';
    $components = '';
    $settingsParts = '';
    $labels = ['white' => ['White placard', '1'], 'red' => ['Red artwork', '2'], 'black' => ['Black artwork', '3']];
    $first = true;
    $used = [];
    foreach (['white', 'red', 'black'] as $key) {
        if ($counts[$key] === 0) continue;
        $id = $first ? (int)$mo[1] : ++$nextId;
        $first = false;
        $used[] = [$id, $key];
        $partsXml .= '  <object id="' . $id . '" p:UUID="' . cad_uuid() . '" type="model"><mesh><vertices>' . "\n";
        foreach (explode("\n", $vertsOut[$key]) as $line) {
            if ($line === '') continue;
            [$x, $y, $z] = array_map('floatval', explode(' ', $line));
            $partsXml .= '<vertex x="' . cad_fmt($x - $cx) . '" y="' . cad_fmt($y - $cy) . '" z="' . cad_fmt($z - $minz) . '"/>' . "\n";
        }
        $partsXml .= '</vertices><triangles>' . "\n" . $trisOut[$key] . "</triangles></mesh></object>\n";
        $components .= '    <component p:path="/' . $modelKey . '" objectid="' . $id . '" p:UUID="' . cad_uuid() . '" transform="1 0 0 0 1 0 0 0 1 0 0 0"/>' . "\n";
        $settingsParts .= '    <part id="' . $id . '" subtype="normal_part">' . "\n"
            . '      <metadata key="name" value="' . $labels[$key][0] . '"/>' . "\n"
            . '      <metadata key="extruder" value="' . $labels[$key][1] . '"/>' . "\n"
            . '      <metadata key="matrix" value="1 0 0 0 0 1 0 0 0 0 1 0 0 0 0 1"/>' . "\n"
            . '      <mesh_stat face_count="' . $counts[$key] . '" edges_fixed="0" degenerate_facets="0" facets_removed="0" facets_reversed="0" backwards_edges="0"/>' . "\n"
            . "    </part>\n";
    }
    $entries[$modelKey] = $header . "<resources>\n" . $partsXml . "</resources>\n<build/>\n</model>\n";

    $root = $entries['3D/3dmodel.model'];
    $root = preg_replace('/<components>.*?<\/components>/s', "<components>\n" . $components . "   </components>", $root, 1);
    $entries['3D/3dmodel.model'] = $root;

    $ms = $entries['Metadata/model_settings.config'];
    $ms = preg_replace('/<part\b.*?<\/part>\s*/s', '', $ms);
    $ms = preg_replace('/(<object id="\d+">)/', '$1' . "\n" . rtrim($settingsParts), $ms, 1);
    $entries['Metadata/model_settings.config'] = $ms;

    if (count($used) > 1 && isset($entries['Metadata/project_settings.config'])) {
        $doc = json_decode($entries['Metadata/project_settings.config'], true);
        if (is_array($doc)) {
            $colors = ['#F5F5F5', '#D71920', '#161616'];
            $n = count($used);
            foreach ($doc as $k => $v) {
                if (!is_array($v) || count($v) !== 1) continue;
                if (str_starts_with($k, 'filament_') || in_array($k, ['default_filament_colour'], true)) {
                    $doc[$k] = array_fill(0, $n, $v[0]);
                }
            }
            foreach (['filament_colour', 'filament_multi_colour'] as $ck) {
                if (isset($doc[$ck])) $doc[$ck] = array_slice($colors, 0, $n);
            }
            if (isset($doc['filament_self_index']) && is_array($doc['filament_self_index'])) {
                // leave variant arrays unchanged
            }
            $entries['Metadata/project_settings.config'] = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        }
    }
    cad_zip_write($bambu, $entries);
    return ['ok' => true, 'parts' => array_map(static fn($u) => $u[1], $used)];
}

function cad_loto_unstage(string $id): void {
    $GLOBALS['cad_staged_ids']['loto'] = null;
    if (!preg_match('/^\.loto-gen-[a-f0-9]{10}$/', $id)) return;
    cad_rmdir_tree(CAD_DESIGNS . '/' . $id);
    cad_rmdir_tree(CAD_EXPORTS . '/' . $id);
}

function cad_loto_build(string $json, string $stl, ?string $sc = null, ?string $mf = null): array {
    $dir = dirname($stl);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) return ['ok' => false, 'error' => 'Could not create the export folder.'];
    $argv = [CAD_CLI, 'run', $json, '--out', $stl];
    if ($sc !== null) array_push($argv, '--save', $sc);
    if ($mf !== null) array_push($argv, '--out', $mf);
    array_push($argv, '--validation', 'off');
    $run = cad_proc($argv, dirname($json), CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($stl) || filesize($stl) <= 84 || ($sc !== null && (!is_file($sc) || filesize($sc) < 16))) {
        if (!empty($run['timed_out'])) return ['ok' => false, 'error' => cad_job_timeout_message('loto-placard')];
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        return ['ok' => false, 'error' => 'SolidCraft could not build the LOTO placard.' . ($msg !== '' ? ' ' . cad_format_cli_error($msg) : '')];
    }
    return ['ok' => true];
}

function cad_loto_is_pla(string $presetId): bool {
    return str_contains($presetId, '-pla-');
}

/** LOTO placards use the existing 0.4 mm standard nozzle unless another setup is chosen. */
function cad_loto_nozzle(array $in): string {
    $raw = $in['nozzle'] ?? null;
    if (is_string($raw) && function_exists('cad_nozzle_setups')) {
        $raw = strtolower(trim($raw));
        if (isset(cad_nozzle_setups()[$raw])) return $raw;
    }
    return '04std';
}

/** PLA by default, PETG when selected. Maps the nozzle choice onto a PLA or PETG preset. */
function cad_loto_preset(array $in, string $presetId): string {
    $mat = (string)($in['print_material'] ?? '');
    if ($mat === '' && cad_print_preset_is_petg($presetId)) $mat = 'petg';
    if ($mat !== 'petg') $mat = 'pla';
    $setup = cad_loto_nozzle($in);
    $dia = function_exists('cad_nozzle_setups') ? (string)(cad_nozzle_setups()[$setup]['diameter'] ?? '0.6') : '0.6';
    $noz = $dia === '0.6' ? '06' : ($dia === '0.4' ? '04' : '08');
    $want = 'x2d-' . $noz . '-' . $mat . ($noz === '04' ? '-detail' : '-fast');
    $presets = cad_3mf_presets();
    if (isset($presets[$want])) return $want;
    $fallback = 'x2d-06-' . $mat . '-fast';
    return isset($presets[$fallback]) ? $fallback : $presetId;
}

function cad_loto_material_field(array $in, string $printId): string {
    $petg = (($in['print_material'] ?? '') === 'petg') || cad_print_preset_is_petg($printId);
    return '<label>Material<select name="print_material" id="loto-print-material">'
        . '<option value="pla"' . ($petg ? '' : ' selected') . '>PLA (default)</option>'
        . '<option value="petg"' . ($petg ? ' selected' : '') . '>PETG</option>'
        . '</select></label>';
}


function cad_loto_handle_post(array $user): string {
    if (cad_job_current() === null && !cad_csrf_ok()) return 'The form expired. Reload the page and try again.';
    require_once __DIR__ . '/autoname.php';
    $r = cad_loto_resolve($_POST);
    if (!$r['ok']) return implode(' ', $r['errors']);
    $s = $r['spec'];
    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['3mf', 'stl', 'sc', 'save', 'render'], true)) return 'Unknown action.';
    $presets = cad_3mf_presets();
    $presetId = is_string($_POST['print_preset'] ?? null) ? $_POST['print_preset'] : '';
    $_POST['nozzle'] = cad_loto_nozzle($_POST);
    $presetId = cad_loto_preset($_POST, $presetId);

    $names = null; $visibility = null;
    if ($action === 'save') {
        $names = cad_autoname_for_save(cad_loto_names($s), $_POST);
        if (!$names['ok']) return $names['error'];
        if (file_exists(CAD_DESIGNS . '/' . $names['slug'])) {
            if (!cad_can_view_project($names['slug'], $user)) return 'That project name is not available. Choose another project name.';
            return 'A project named ' . $names['slug'] . ' already exists. Choose another project name.';
        }
        $visibility = cad_requested_visibility($_POST);
        if ($visibility === null) return 'Visibility must be public or private.';
    }

    $base = cad_loto_names($s)['slug'];
    $id = '.loto-gen-' . bin2hex(random_bytes(5));
    $tmp = CAD_DESIGNS . '/' . $id;
    if (!mkdir($tmp, 0775, true) && !is_dir($tmp)) return 'Could not create a temporary folder.';
    $GLOBALS['cad_staged_ids']['loto'] = $id;
    register_shutdown_function(static function () use ($id): void { cad_loto_unstage($id); });
    try {
        cad_job_stage_safe('Generating design', 5);
        $json = $tmp . '/' . $base . '.json';
        if (file_put_contents($json, cad_loto_json($s)) === false) return 'Could not write the generated design.';
        cad_job_stage_safe('Building with solidcraft-cli', 10, $action === 'save' ? ['build', 'pack', 'save'] : ($action === '3mf' ? ['build', 'pack'] : ['build']));
        $stl = CAD_EXPORTS . '/' . $id . '/' . $base . '/' . $base . '.stl';
        $sc = $tmp . '/' . $base . '.sc';
        $scm = $tmp . '/' . $base . '-bodies.3mf';
        $needSc = $action === 'save' || $action === 'sc';
        $needMf = $s['color_mode'] === 'multicolor' && in_array($action, ['3mf', 'save'], true);
        $b = cad_loto_build($json, $stl, $needSc ? $sc : null, $needMf ? $scm : null);
        if (!$b['ok']) return (string)$b['error'];

        if ($action === 'stl') { cad_job_deliver($stl, $base . '.stl', 'model/stl'); return ''; }
        if ($action === 'sc') { cad_job_deliver($sc, $base . '.sc', 'application/octet-stream'); return ''; }
        if ($action === 'render') {
            cad_job_stage_safe('Rendering preview', 75, ['build']);
            $png = $tmp . '/' . $base . '.png';
            $shot = cad_thumb_render($stl, $png);
            if (!$shot['ok']) return $shot['error'];
            $jobId = cad_job_current();
            if ($jobId === null) {
                header('Content-Type: image/png'); header('Cache-Control: no-store');
                readfile($png); cad_loto_unstage($id); exit;
            }
            if (!@copy($png, cad_job_dir($jobId) . '/preview.png')) return 'Could not store the preview image.';
            cad_job_update($jobId, ['state' => 'done', 'stage' => 'Preview ready', 'percent' => 100, 'preview' => true, 'finished' => microtime(true)]);
            return '';
        }

        $dest = $tmp . '/' . $base . '.3mf';
        $built = cad_build_multiplate_3mf($id, [['rel' => $id . '/' . $base . '.json', 'name' => cad_loto_names($s)['title']]], $dest, ['preset' => $presetId, 'fuzzy_skin' => cad_fuzzy_skin_enabled($_POST)]);
        if (!$built['ok'] || !is_file($dest)) return 'Could not build the .3mf: ' . (string)($built['error'] ?? 'unknown error');
        if ($needMf) {
            $col = cad_loto_color_3mf($dest, $scm);
            if (!$col['ok']) return (string)$col['error'];
        }
        if ($action === 'save' && cad_loto_nozzle($_POST) === '04std') {
            cad_loto_dep('nozzle.php', 'cad_nozzle_rewrite_zip');
            $nozzleTmp = $dest . '.nozzle.tmp';
            $converted = cad_nozzle_rewrite_zip($dest, $nozzleTmp, '04std');
            if (empty($converted['ok']) || !@rename($nozzleTmp, $dest)) {
                @unlink($nozzleTmp);
                return 'Could not apply the 0.4 mm nozzle settings: ' . (string)($converted['error'] ?? 'could not replace the print file');
            }
        }
        $dl = $base . (cad_loto_is_pla($presetId) ? '-pla' : (cad_print_preset_is_petg($presetId) ? '-petg' : '')) . '.3mf';
        if ($action === '3mf') { cad_job_deliver($dest, $dl, 'model/3mf'); return ''; }

        $slug = $names['slug']; $dir = CAD_DESIGNS . '/' . $slug;
        if (file_exists($dir) || !mkdir($dir, 0775)) return 'Could not create the project folder.';
        if (!cad_initialize_project_access($slug, $user, $visibility) || !mkdir($dir . '/print-files', 0775, true)) {
            cad_rmdir_tree($dir); return 'Could not create the project folder.';
        }
        $params = cad_fuzzy_skin_params(cad_loto_params($s), $_POST);
        $params['print_material'] = cad_loto_is_pla($presetId) ? 'pla' : (cad_print_preset_is_petg($presetId) ? 'petg' : 'pla');
        $ok = copy($json, $dir . '/' . $base . '.json')
          && copy($dest, $dir . '/print-files/' . $dl)
          && copy($sc, $dir . '/' . $base . '.sc')
          && copy(__FILE__, $dir . '/generate_loto_placard.php')
          && copy(__DIR__ . '/size_labels.php', $dir . '/size_labels.php')
          && file_put_contents($dir . '/generator-params.json', json_encode($params, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") !== false;
        if (!$ok) { cad_rmdir_tree($dir); return 'Could not write the project files.'; }

        $readme = '# ' . $names['title'] . "\n\n" . cad_loto_description($s) . "\n\n";
        foreach (cad_loto_rows($s) as $row) $readme .= '- **' . $row[0] . ':** ' . $row[1] . "\n";
        $readme .= "\n## Printing\n\nPrint preset: " . $presetId . ". Print with the face down on the bed so the lettering is bed-smooth. The lock tab rises from the top edge. No supports needed. Brim stays on.\n\n"
          . "In the multicolor .3mf the white placard, red artwork and black artwork are separate parts of one object, assigned to filament slots 1 (white), 2 (red) and 3 (black).\n\n"
          . "Regenerate with:\n\n    php generate_loto_placard.php generator-params.json " . $base . ".json\n\n    solidcraft-cli run " . $base . ".json --out " . $base . ".stl --save " . $base . ".sc\n";
        file_put_contents($dir . '/README.md', $readme);

        $mat = cad_loto_is_pla($presetId) ? 'PLA' : (cad_print_preset_is_petg($presetId) ? 'PETG' : 'PLA');
        $meta = cad_project_meta($slug);
        $meta['title'] = $names['title'];
        $meta['status'] = 'Draft';
        $meta['printer'] = 'Bambu Lab X2D';
        $meta['material'] = $mat;
        $meta['description'] = cad_loto_description($s);
        $meta['tags'] = array_values(array_unique(array_filter(array_map('cad_tag_slug', ['loto', 'lockout-tagout', 'placard', strtolower($mat), 'bambu-x2d']))));
        $meta['notes'] = "Generated by the CAD Repo LOTO Placard Generator.\nGenerator: generate_loto_placard.php with size_labels.php and generator-params.json.\nPrint preset: " . (string)($presets[$presetId]['label'] ?? $presetId) . '.';
        $meta['generator'] = ['name' => 'loto-placard', 'script' => 'generate_loto_placard.php', 'print_preset' => $presetId, 'print_material' => strtolower($mat), 'nozzle' => cad_loto_nozzle($_POST), 'parameters' => $params];
        $meta['visibility'] = $visibility;
        $meta['owner'] = cad_owner_identity($user);
        cad_project_meta_write($slug, $meta);
        cad_project_stamp_creator($slug, $user);
        cad_stamp_solidcraft_version($slug);

        $projectExport = CAD_EXPORTS . '/' . $slug . '/' . $base;
        if (is_dir($projectExport) || mkdir($projectExport, 0775, true)) {
            @copy($stl, $projectExport . '/' . $base . '.stl');
        }
        if (function_exists('cad_thumb_update')) {
            cad_job_stage_safe('Rendering thumbnail', 92);
            $thumbSource = cad_thumb_source($slug);
            $fresh = $thumbSource !== null ? ['_path_' . $thumbSource['path'] => $stl] : [];
            cad_thumb_update($slug, 'auto', $fresh);
        }
        $c = cad_git_commit_paths([$slug], mb_substr($names['message'], 0, 200), $user);
        if (function_exists('cad_revision_auto_initial')) cad_revision_auto_initial($slug, $user);
        cad_loto_unstage($id);
        [$msg, $kind] = cad_commit_note($c, 'Saved ' . $slug . ' to CAD Repo and committed it.');
        cad_flash($msg, $kind);
        cad_job_finish_redirect('/project/' . rawurlencode($slug), 'Saved ' . $slug . ' to CAD Repo.');
    } finally {
        cad_loto_unstage($id);
    }
    return '';
}


function cad_loto_svg(array $s): string {
    $W = (float)$s['tag_w']; $H = (float)$s['tag_h'];
    $items = $s['layout']['items'];
    $out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-4 -4 ' . ($W + 8) . ' ' . ($H + 8) . '" style="width:100%;max-width:360px;height:auto;background:#ddd">';
    $pts = static function (array $poly) use ($H): string {
        return implode(' ', array_map(static fn($q) => round($q[0], 2) . ',' . round($H - $q[1], 2), $poly));
    };
    $out .= '<polygon points="' . $pts(cad_loto_outline($s)) . '" fill="#f7f7f7" stroke="#999"/>';
    foreach (['red', 'black'] as $color) {
        foreach ($items as $it) {
            if ($it['color'] !== $color || $it['kind'] === 'text') continue;
            $poly = $it['kind'] === 'stadium' ? cad_loto_stadium((float)$it['cx'], (float)$it['cy'], (float)$it['w'], (float)$it['h']) : $it['pts'];
            $fill = !empty($it['hole']) ? '#f7f7f7' : ($color === 'red' ? '#d71920' : '#111');
            $out .= '<polygon points="' . $pts($poly) . '" fill="' . $fill . '"/>';
        }
    }
    foreach ($items as $it) {
        if ($it['kind'] !== 'text') continue;
        $fill = $it['color'] === 'white' ? '#fff' : ($it['color'] === 'red' ? '#d71920' : '#111');
        $anchor = ($it['align'] ?? 'center') === 'left' ? 'start' : (($it['align'] ?? '') === 'right' ? 'end' : 'middle');
        $out .= '<text x="' . round((float)$it['x'], 2) . '" y="' . round($H - (float)$it['y'], 2) . '" font-size="' . round((float)$it['h'] * 1.25, 2) . '" font-family="Arial, sans-serif" font-weight="' . (!empty($it['bold']) ? '700' : '400') . '" text-anchor="' . $anchor . '" dominant-baseline="middle" fill="' . $fill . '">' . cad_h((string)$it['text']) . '</text>';
    }
    return $out . '</svg>';
}

function cad_loto_page(array $user): void {
    require_once __DIR__ . '/autoname.php';
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $action = $method === 'POST' ? (string)($_POST['action'] ?? '') : '';
    if ($action === 'autoname') {
        header('Content-Type: application/json');
        if (!cad_csrf_ok()) {
            cad_session_release(); http_response_code(400);
            echo json_encode(['ok' => false, 'errors' => ['The form expired. Reload the page and try again.']]);
            exit;
        }
        cad_session_release();
        $r = cad_loto_resolve($_POST);
        $auto = cad_loto_names($r['spec']);
        echo json_encode(['autoname' => function_exists('cad_autoname_payload') ? cad_autoname_payload($auto) : $auto], JSON_UNESCAPED_SLASHES);
        exit;
    }
    cad_gen_sweep();
    $in = $_GET; $error = '';
    if ($method === 'POST') {
        $in = $_POST;
        $error = cad_job_handle_generator_post('loto-placard', $user) ?? '';
    }
    $r = cad_loto_resolve($in); $s = $r['spec'];
    if (!$r['ok'] && $error === '') $error = implode(' ', $r['errors']);
    $printPresets = cad_3mf_presets();
    $printId = cad_loto_preset($in, is_string($in['print_preset'] ?? null) ? $in['print_preset'] : '');

    $h = '<div class="bracket-page loto-page"><h1>LOTO Placard Generator</h1>' . cad_gensave_banner($user)
      . '<p class="muted">A lockout/tagout danger placard based on the Master Lock 497A tag. The face prints down on the bed, and the top end turns up 90&deg; into a tab with two holes for the padlock shackle.</p>'
      . '<p class="small muted">OSHA 1910.147(c)(5): tags must be durable, standardized within the facility (color, shape or size, print and format), identify the employee who applied them, and, when used without a lock, be attached with a non-reusable, hand-attachable, self-locking device rated at least 50 lb. 1910.145(f) and ANSI Z535 set the DANGER header colors. A tag hung on the lock shackle is secured by the lock. Your employer\'s LOTO program must accept the design.</p>';
    if ($error !== '') $h .= '<p class="flash err">' . cad_h($error) . '</p>';
    foreach ($r['warnings'] as $w) $h .= '<p class="flash warn">' . cad_h($w) . '</p>';
    foreach ($s['layout']['notes'] as $w) $h .= '<p class="flash warn">' . cad_h($w) . '</p>';
    $h .= '<form method="post" action="' . cad_h(cad_url('/loto-placard')) . '" id="loto-placard-form">';
    $h .= '<input type="hidden" name="csrf" value="' . cad_h(cad_csrf()) . '">';
    $number = static function (string $key, string $label, float $min, float $max, string $step, string $hint = '') use ($s): string {
        return '<label>' . cad_h($label) . '<input type="number" name="' . $key . '" min="' . $min . '" max="' . $max . '" step="' . $step . '" value="' . cad_h(cad_loto_fmt((float)$s[$key], 2)) . '">'
          . ($hint !== '' ? '<span class="small muted">' . cad_h($hint) . '</span>' : '') . '</label>';
    };
    $select = static function (string $key, string $label, array $opts, string $hint = '') use ($s): string {
        $o = '<label>' . cad_h($label) . '<select name="' . cad_h($key) . '">';
        foreach ($opts as $k => $v) $o .= '<option value="' . cad_h((string)$k) . '"' . ((string)$k === (string)$s[$key] ? ' selected' : '') . '>' . cad_h($v) . '</option>';
        return $o . '</select>' . ($hint !== '' ? '<span class="small muted">' . cad_h($hint) . '</span>' : '') . '</label>';
    };
    $check = static function (string $key, string $label) use ($s): string {
        return '<label class="check"><input type="hidden" name="' . $key . '" value="0"><input type="checkbox" name="' . $key . '" value="1"' . ($s[$key] ? ' checked' : '') . '> ' . cad_h($label) . '</label>';
    };
    $text = static function (string $key, string $label, string $ph = '') use ($s): string {
        return '<label>' . cad_h($label) . '<input type="text" name="' . $key . '" maxlength="120" placeholder="' . cad_h($ph) . '" value="' . cad_h((string)$s[$key]) . '"></label>';
    };

    $h .= '<div class="bracket-layout"><div class="bracket-form-col">';
    $h .= '<section class="panel"><h2>1. Dimensions</h2><div class="bracket-fields">';
    $h .= $number('tag_w', 'Tag width (mm)', 40, 200, '0.5', 'Master Lock 497A: 3-1/8 in (79 mm).');
    $h .= $number('tag_h', 'Tag height (mm)', 60, 250, '0.5', 'Master Lock 497A: 5-3/4 in (146 mm).');
    $h .= $number('thickness', 'Plate thickness (mm)', 1.2, 6, '0.1', 'Default 2.2 mm.');
    $h .= $number('corner_clip', 'Top corner clip (mm)', 0, 40, '0.5');
    $h .= $number('corner_r', 'Bottom corner radius (mm)', 0, 20, '0.5');
    $h .= $number('top_corner_r', 'Top corner radius (mm)', 0, 10, '0.1', 'Rounds the ends of the clipped top corners.');
    $h .= $number('back_edge_r', 'Back perimeter fillet (mm)', 0, 2, '0.1', 'Softens the perimeter edge on the back, which faces up during printing.');
    $h .= $number('bed_chamfer', 'Bed-side chamfer (mm)', 0, 0.4, '0.1', 'Small chamfer on the printed face edge for elephant\'s foot. 0 leaves it square.');
    $h .= $number('inlay_depth', 'Inlay / relief depth (mm)', 0.2, 1.2, '0.1', 'Color depth in the face. Default 0.5 mm.');
    $h .= $select('color_mode', 'Colors', ['multicolor' => 'White, red and black (separate parts)', 'single' => 'Single color']);
    $h .= $select('single_style', 'Single-color style', ['debossed' => 'Debossed into the face', 'embossed' => 'Embossed on the back (face stays flat)']);
    $h .= '<div>' . $check('stripes', 'Diagonal hazard stripes') . '</div>';
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>2. Lock tab</h2><div class="bracket-fields">';
    $h .= $number('shank_d', 'Shackle diameter (mm)', 2, 15, '0.05', 'Master Lock 410: 1/4 in (6.35 mm).');
    $h .= $number('hole_d', 'Hole diameter (mm)', 2.5, 18, '0.1', 'Default 7.2 mm.');
    $h .= $number('hole_spacing', 'Hole center spacing (mm)', 8, 80, '0.1', 'Inside shackle width plus one shackle diameter. Default 25.5 mm.');
    $h .= $number('tab_w', 'Tab width (mm)', 15, 200, '0.5');
    $h .= $number('tab_t', 'Tab thickness (mm)', 0, 8, '0.1', '0 uses the plate thickness.');
    $h .= $number('hole_clear', 'Clearance from plate to hole (mm)', 0.5, 15, '0.1');
    $h .= $number('tab_edge', 'Material above holes (mm)', 1.5, 15, '0.1');
    $h .= $number('gusset', 'Gusset size (mm)', 0, 20, '0.5', '0 removes the gussets.');
    $h .= $number('bend_fillet', 'Bend fillet (mm)', 0, 5, '0.1');
    $h .= $number('tab_corner_r', 'Lock tab corner radius (mm)', 0, 10, '0.1', 'Rounds the two upper corners of the lock tab.');
    $h .= $number('tab_edge_r', 'Lock tab edge fillet (mm)', 0, 2, '0.1', 'Softens the top and side edges on both faces of the tab.');
    $h .= $number('hole_chamfer', 'Shackle hole chamfer (mm)', 0, 1, '0.1', 'Chamfers both ends of each shackle hole.');
    $h .= '</div></section>';

    $h .= '<section class="panel"><h2>3. Text fields</h2><div class="bracket-fields">';
    $h .= $text('legend', 'Legend', 'DO NOT OPERATE');
    $h .= '<label>Removal note<textarea name="removed_by" rows="2" maxlength="120">' . cad_h((string)$s['removed_by']) . '</textarea></label>';
    $h .= $text('field_name', 'Name', 'Your name');
    $h .= $text('field_company', 'Company', 'Company');
    $h .= $text('field_phone', 'Phone', '(000) 000-0000');
    $h .= $text('field_dept', 'Department', 'Department');
    $h .= '<div>' . $check('show_dept', 'Department line') . '<br>' . $check('show_expected', 'Expected completion line') . '</div>';
    $h .= $text('footer', 'Footer text (optional)', '');
    $h .= '<p class="small muted">Empty name, company, phone and department fields print placeholder text. Long text shrinks to fit.</p>';
    $h .= '</div></section></div>';

    $rows = '';
    foreach (cad_loto_rows($s) as $row) $rows .= '<tr><th>' . cad_h($row[0]) . '</th><td>' . cad_h($row[1]) . '</td></tr>';
    $h .= '<div class="bracket-side-col"><section class="panel"><h2>Preview</h2><h3>Face</h3>' . cad_loto_svg($s)
      . '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview 3D</button></div></section>'
      . '<section class="panel"><h2>Spec summary</h2><table class="spec-table"><tbody>' . $rows . '</tbody></table></section></div>';

    $h .= '<section class="panel gen-print-panel" id="gen-print-settings"><h2>4. Print settings</h2><div class="bracket-fields">';
    $h .= cad_loto_material_field($in, $printId);
    $pp = '<label>Print preset<select name="print_preset">';
    foreach ($printPresets as $k => $p) {
        if (!str_contains((string)$k, '-pla-') && !str_contains((string)$k, '-petg-')) continue;
        $pp .= '<option value="' . cad_h((string)$k) . '"' . ((string)$k === $printId ? ' selected' : '') . '>' . cad_h((string)$p['label']) . '</option>';
    }
    $pp .= '</select></label>';
    $h .= $pp;
    $h .= cad_fuzzy_skin_field($in);
    $nozzleIn = ['nozzle' => cad_loto_nozzle($in)];
    $h .= str_replace(
        ['0.6 HF main + 0.6 Std aux (default)', '0.4 Std main + 0.4 Std aux'],
        ['0.6 HF main + 0.6 Std aux', '0.4 Std main + 0.4 Std aux (default)'],
        cad_nozzle_generator_field($nozzleIn)
    );
    $h .= '<p class="small muted">For crisp text, print with a 0.4 mm or 0.2 mm nozzle (set in your slicer).</p>';
    $h .= '<p class="small muted">Brim stays on (preset brim). Print face down. No supports needed. Fuzzy skin is off by default.</p></div></section>';

    $h .= '<section class="panel gen-final-panel"><h2>5. Generate / Save</h2>';
    $h .= '<div class="actions preview-actions"><button class="btn secondary" type="submit" name="action" value="render">Preview</button></div>';
    $h .= '<div class="actions"><button class="btn" type="submit" name="action" value="3mf">Download .3MF</button><button class="btn secondary" type="submit" name="action" value="stl">Download .STL</button><button class="btn secondary" type="submit" name="action" value="sc">Download SolidCraft .sc</button></div>';
    if (function_exists('cad_autoname_fields')) $h .= cad_autoname_fields(cad_autoname_payload(cad_loto_names($s)), $in);
    $h .= cad_visibility_select((string)(is_string($in['visibility'] ?? null) ? $in['visibility'] : 'private'));
    $h .= cad_gensave_buttons('<button class="btn" type="submit" name="action" value="save">Save to CAD Repo as Project</button>', $user) . '</div>';
    $h .= '<p class="small muted">Saving creates a project with the SolidCraft design, a Bambu Studio .3mf, the generator script and its parameters, a thumbnail, and Rev A.</p></section></div></form></div>';
    if (function_exists('cad_autoname_js')) $h .= cad_autoname_js();
    $h .= cad_job_progress_js();
    cad_layout('LOTO Placard Generator', $h, $user, '/loto-placard');
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (($argc ?? 0) < 3) { fwrite(STDERR, "Usage: php generate_loto_placard.php generator-params.json output.json\n"); exit(1); }
    $input = json_decode((string)file_get_contents($argv[1]), true);
    if (!is_array($input)) { fwrite(STDERR, "Could not read parameters.\n"); exit(1); }
    $result = cad_loto_resolve($input);
    if (!$result['ok']) { fwrite(STDERR, implode("\n", $result['errors']) . "\n"); exit(1); }
    file_put_contents($argv[2], cad_loto_json($result['spec']));
    echo "ok\n";
}
