<?php
/**
 * Nozzle-setup downloads for Bambu Studio .3mf print files.
 *
 * Stored print files target Howie's Bambu Lab X2D: 0.8 mm High Flow left (main)
 * nozzle and 0.8 mm Standard right (aux) nozzle. A download can ask for another
 * nozzle setup; the stored file is then rewritten on the fly (only
 * Metadata/project_settings.config changes, every other ZIP entry is copied
 * byte for byte) and cached under exports/.nozzle-cache.
 *
 * Preset names and defaults come from Bambu Studio 02.09.02.65 system profiles
 * (resources/profiles/BBL, machine/process/filament "X2D" presets).
 */


// Downloads of stored print files under this setup send the stored file unchanged.
// Keep it so existing project downloads continue to return the file as saved.
const CAD_NOZZLE_DEFAULT = '08hf';
// Default for fresh generator pages: 0.6 mm High Flow left (main), 0.6 mm Standard right (aux).
const CAD_NOZZLE_GENERATOR_DEFAULT = '06hf';
const CAD_NOZZLE_CACHE_VERSION = 4;

/**
 * Nozzle setups offered in the download selector.
 * diameter: nozzle size in mm for both extruders. flow: [main, aux] flow type.
 */
function cad_nozzle_setups(): array {
    return [
        '08hf' => ['label' => '0.8 HF main + 0.8 Std aux', 'diameter' => '0.8', 'flow' => ['High Flow', 'Standard'], 'suffix' => ''],
        '08std' => ['label' => '0.8 Std main + 0.8 Std aux', 'diameter' => '0.8', 'flow' => ['Standard', 'Standard'], 'suffix' => '-0.8std'],
        '06hf' => ['label' => '0.6 HF main + 0.6 Std aux (default)', 'diameter' => '0.6', 'flow' => ['High Flow', 'Standard'], 'suffix' => '-0.6hf'],
        '06std' => ['label' => '0.6 Std main + 0.6 Std aux', 'diameter' => '0.6', 'flow' => ['Standard', 'Standard'], 'suffix' => '-0.6std'],
        '04hf' => ['label' => '0.4 HF main + 0.4 Std aux', 'diameter' => '0.4', 'flow' => ['High Flow', 'Standard'], 'suffix' => '-0.4hf'],
        '04std' => ['label' => '0.4 Std main + 0.4 Std aux', 'diameter' => '0.4', 'flow' => ['Standard', 'Standard'], 'suffix' => '-0.4std'],
    ];
}

/** Per-nozzle Bambu X2D system defaults. */
function cad_nozzle_profiles(): array {
    return [
        '0.8' => [
            'printer' => 'Bambu Lab X2D 0.8 nozzle',
            'default_print' => '0.40mm Standard @BBL X2D 0.8 nozzle',
            'default_filament' => 'Bambu PLA Basic @BBL X2D 0.8 nozzle',
            'max_layer_height' => '0.56',
            'min_layer_height' => '0.16',
        ],
        '0.6' => [
            'printer' => 'Bambu Lab X2D 0.6 nozzle',
            'default_print' => '0.30mm Standard @BBL X2D 0.6 nozzle',
            'default_filament' => 'Bambu PLA Basic @BBL X2D 0.6 nozzle',
            'max_layer_height' => '0.42',
            'min_layer_height' => '0.12',
            // 0.30mm Standard @BBL X2D 0.6 nozzle (all line widths 0.62)
            'line_widths' => [
                'line_width' => '0.62', 'outer_wall_line_width' => '0.62', 'inner_wall_line_width' => '0.62',
                'top_surface_line_width' => '0.62', 'sparse_infill_line_width' => '0.62', 'internal_solid_infill_line_width' => '0.62',
                'initial_layer_line_width' => '0.62', 'initial_layer_infill_line_width' => '0.62', 'support_line_width' => '0.62',
                'skeleton_infill_line_width' => '0.62', 'skin_infill_line_width' => '0.62',
            ],
            'outer_wall' => 0.62,
        ],
        '0.4' => [
            'printer' => 'Bambu Lab X2D 0.4 nozzle',
            'default_print' => '0.20mm Standard @BBL X2D',
            'default_filament' => 'Bambu PLA Basic @BBL X2D 0.4 nozzle',
            'max_layer_height' => '0.28',
            'min_layer_height' => '0.08',
            // 0.24mm Standard @BBL X2D
            'line_widths' => [
                'line_width' => '0.42', 'outer_wall_line_width' => '0.42', 'inner_wall_line_width' => '0.45',
                'top_surface_line_width' => '0.45', 'sparse_infill_line_width' => '0.45', 'internal_solid_infill_line_width' => '0.42',
                'initial_layer_line_width' => '0.5', 'initial_layer_infill_line_width' => '0.5', 'support_line_width' => '0.42',
                'skeleton_infill_line_width' => '0.45', 'skin_infill_line_width' => '0.45',
            ],
            'outer_wall' => 0.42,
        ],
    ];
}

/** Normalise a requested setup id; unknown or missing means the default. */
function cad_nozzle_request(mixed $raw): string {
    if (!is_string($raw)) {
        return CAD_NOZZLE_DEFAULT;
    }
    $raw = strtolower(trim($raw));
    return isset(cad_nozzle_setups()[$raw]) ? $raw : CAD_NOZZLE_DEFAULT;
}

/** Generator nozzle setup; unknown or missing means the generator default. */
function cad_nozzle_generator_request(mixed $raw): string {
    if (!is_string($raw)) {
        return CAD_NOZZLE_GENERATOR_DEFAULT;
    }
    $raw = strtolower(trim($raw));
    return isset(cad_nozzle_setups()[$raw]) ? $raw : CAD_NOZZLE_GENERATOR_DEFAULT;
}

function cad_nozzle_is_default(string $setup): bool {
    return $setup === CAD_NOZZLE_DEFAULT;
}

/** Download name for a setup, e.g. box-x2d-petg.3mf -> box-x2d-petg-0.4std.3mf. */
function cad_nozzle_download_name(string $name, string $setup): string {
    $suffix = cad_nozzle_setups()[$setup]['suffix'] ?? '';
    if ($suffix === '') {
        return $name;
    }
    return preg_replace('/\.3mf$/i', '', $name) . $suffix . '.3mf';
}

/** Selector shown next to a print-file download link. $hidden: query fields for /download. */
function cad_nozzle_selector(array $hidden, string $id): string {
    $h = '<form class="inline nozzle-form" method="get" action="' . cad_h(cad_url('/download')) . '">';
    foreach ($hidden as $k => $v) {
        $h .= '<input type="hidden" name="' . cad_h((string)$k) . '" value="' . cad_h((string)$v) . '">';
    }
    $h .= '<label class="small" for="' . cad_h($id) . '">Nozzles</label> ';
    $h .= '<select name="nozzle" id="' . cad_h($id) . '" class="nozzle-select">';
    foreach (cad_nozzle_setups() as $sid => $s) {
        $h .= '<option value="' . cad_h($sid) . '"' . ($sid === CAD_NOZZLE_DEFAULT ? ' selected' : '') . '>' . cad_h($s['label']) . '</option>';
    }
    $h .= '</select> <button type="submit" class="secondary small">Download</button></form>';
    return $h;
}

/** Selector for a generator form (posted as nozzle with the Download .3MF action).
 *  $projectDialog: the .3mf dialog of an existing project keeps its previous default. */
function cad_nozzle_generator_field(array $in = [], bool $projectDialog = false): string {
    $selected = $projectDialog
        ? cad_nozzle_request($in['nozzle'] ?? null)
        : cad_nozzle_generator_request($in['nozzle'] ?? null);
    $h = '<label class="small nozzle-gen" for="gen-nozzle">Nozzles <select name="nozzle" id="gen-nozzle">';
    foreach (cad_nozzle_setups() as $sid => $s) {
        $h .= '<option value="' . cad_h($sid) . '"' . ($sid === $selected ? ' selected' : '') . '>' . cad_h($s['label']) . '</option>';
    }
    $h .= '</select></label> ';
    return $h;
}

// ---------------------------------------------------------------- JSON text editing

/**
 * Find the value span of a top-level key in Bambu project_settings JSON text.
 * @return array{0:int,1:int}|null [start, end) of the value
 */
function cad_json_value_span(string $json, string $key): ?array {
    $needle = '"' . $key . '"';
    $pos = 0;
    $len = strlen($json);
    while (($p = strpos($json, $needle, $pos)) !== false) {
        $pos = $p + strlen($needle);
        // Key must be at the start of a line (top-level keys are indented by 4 spaces).
        $lineStart = strrpos(substr($json, 0, $p), "\n");
        $before = substr($json, $lineStart === false ? 0 : $lineStart + 1, $p - ($lineStart === false ? 0 : $lineStart + 1));
        if (trim($before) !== '') {
            continue;
        }
        $q = $pos;
        while ($q < $len && ctype_space($json[$q])) {
            $q++;
        }
        if ($q >= $len || $json[$q] !== ':') {
            continue;
        }
        $q++;
        while ($q < $len && ctype_space($json[$q])) {
            $q++;
        }
        $start = $q;
        if ($json[$q] === '[' || $json[$q] === '{') {
            $depth = 0;
            $inStr = false;
            for (; $q < $len; $q++) {
                $c = $json[$q];
                if ($inStr) {
                    if ($c === '\\') {
                        $q++;
                    } elseif ($c === '"') {
                        $inStr = false;
                    }
                    continue;
                }
                if ($c === '"') {
                    $inStr = true;
                } elseif ($c === '[' || $c === '{') {
                    $depth++;
                } elseif ($c === ']' || $c === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return [$start, $q + 1];
                    }
                }
            }
            return null;
        }
        if ($json[$q] === '"') {
            for ($q++; $q < $len; $q++) {
                if ($json[$q] === '\\') {
                    $q++;
                } elseif ($json[$q] === '"') {
                    return [$start, $q + 1];
                }
            }
            return null;
        }
        while ($q < $len && !in_array($json[$q], [',', "\n", "\r"], true)) {
            $q++;
        }
        return [$start, $q];
    }
    return null;
}

function cad_json_get(string $json, string $key): mixed {
    $span = cad_json_value_span($json, $key);
    if ($span === null) {
        return null;
    }
    return json_decode(substr($json, $span[0], $span[1] - $span[0]), true);
}

/** Replace a top-level value, keeping the file's own layout for arrays. */
function cad_json_set(string $json, string $key, mixed $value): string {
    $span = cad_json_value_span($json, $key);
    if ($span === null) {
        return $json;
    }
    $old = substr($json, $span[0], $span[1] - $span[0]);
    if (is_array($value)) {
        $items = array_map(fn($v) => json_encode((string)$v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array_values($value));
        if (str_contains($old, "\n")) {
            $nl = str_contains($old, "\r\n") ? "\r\n" : "\n";
            // Use the indentation of the first element line.
            $indent = '        ';
            if (preg_match('/\n([ \t]+)\S/', $old, $m)) {
                $indent = $m[1];
            }
            $closeIndent = substr($indent, 0, max(0, strlen($indent) - 4));
            $enc = '[' . $nl . implode(',' . $nl, array_map(fn($i) => $indent . $i, $items)) . ($items ? $nl : '') . $closeIndent . ']';
        } else {
            $enc = '[' . implode(', ', $items) . ']';
        }
    } elseif (is_string($value) && str_starts_with($old, '"')) {
        $enc = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } else {
        $enc = (string)$value;
    }
    return substr($json, 0, $span[0]) . $enc . substr($json, $span[1]);
}

// ---------------------------------------------------------------- transform

function cad_nozzle_fmt(float $v): string {
    $s = number_format($v, 2, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '' ? '0' : $s;
}

/** Map a filament preset name from the 0.8 mm X2D to another nozzle size. */
function cad_nozzle_filament_name(string $name, string $dia): string {
    if ($name === '' || $dia === '0.8') {
        return $name;
    }
    if (str_ends_with($name, ' @BBL X2D 0.8 nozzle')) {
        $base = substr($name, 0, -strlen(' 0.8 nozzle'));
    } elseif (str_ends_with($name, ' @BBL X2D')) {
        $base = $name;
    } else {
        return $name; // not an X2D system preset name; leave it
    }
    return $dia === '0.4' ? $base . ' 0.4 nozzle' : $base;
}

/** System process preset for a nozzle size and layer height. */
function cad_nozzle_process_name(string $dia, float $layer): string {
    if ($dia === '0.4') {
        return $layer <= 0.2001 ? '0.20mm Standard @BBL X2D' : '0.24mm Standard @BBL X2D';
    }
    if ($dia === '0.6') {
        if ($layer <= 0.1801) {
            return '0.18mm Balanced Quality @BBL X2D 0.6 nozzle';
        }
        if ($layer <= 0.2401) {
            return '0.24mm Balanced Quality @BBL X2D 0.6 nozzle';
        }
        return '0.30mm Standard @BBL X2D 0.6 nozzle';
    }
    return '';
}


/**
 * Native 0.6 mm preset for a stored print file, or '' when the file should keep
 * the scaled conversion. The source preset is recognised from the
 * " - CAD Repo ..." suffix of print_settings_id.
 */
function cad_nozzle_native_06_preset(array $doc, string $setup): string {
    $setups = cad_nozzle_setups();
    if ((string)($setups[$setup]['diameter'] ?? '') !== '0.6') {
        return '';
    }
    $srcDia = (string)($doc['printer_variant'] ?? '');
    if ($srcDia === '' && isset($doc['nozzle_diameter'][0])) {
        $srcDia = (string)$doc['nozzle_diameter'][0];
    }
    if ($srcDia !== '0.8') {
        return '';
    }
    $pid = (string)($doc['print_settings_id'] ?? '');
    $dash = strpos($pid, ' - CAD Repo ');
    if ($dash === false) {
        return '';
    }
    $tag = substr($pid, $dash + strlen(' - CAD Repo '));
    $byTag = [
        'ASA fast' => 'x2d-08-asa-fast',
        'ASA heavy' => 'x2d-08-asa-heavy',
        'PETG fast' => 'x2d-08-petg-fast',
        'PETG heavy' => 'x2d-08-petg-heavy',
    ];
    if (!isset($byTag[$tag])) {
        return '';
    }
    $native = cad_print_06_map()[$byTag[$tag]] ?? '';
    return $native !== '' && cad_print_preset_nozzle($native) === '0.6' ? $native : '';
}

/**
 * Rebuild a stored 0.8 mm project_settings.config with a native 0.6 mm preset.
 * Supports and generator surface patterns already in the file are kept.
 * @return array{ok:bool, config?:string, error?:string}
 */
function cad_nozzle_native_06_config(string $json, string $presetId): array {
    $before = json_decode($json, true);
    if (!is_array($before)) {
        return ['ok' => false, 'error' => 'The print file has no readable Bambu Studio project settings.'];
    }
    $resolved = cad_3mf_resolve_settings($presetId);
    if (!$resolved['ok']) {
        return ['ok' => false, 'error' => $resolved['error']];
    }
    $steps = [];
    $r = cad_3mf_apply_settings($json, $resolved['settings']);
    if (!$r['ok']) return $r;
    $json = $r['config'];
    $r = cad_3mf_apply_process_profile($json, $presetId);
    if (!$r['ok']) return $r;
    $json = $r['config'];
    $r = cad_3mf_apply_filament_profile($json, $presetId);
    if (!$r['ok']) return $r;
    $json = $r['config'];
    if ((string)($before['enable_support'] ?? '0') === '1') {
        $r = cad_3mf_apply_supports($json);
        if (!$r['ok']) return $r;
        $json = $r['config'];
    }
    $r = cad_3mf_apply_nozzle_flow($json);
    if (!$r['ok']) return $r;
    $json = $r['config'];
    $r = cad_3mf_apply_native_06($json);
    if (!$r['ok']) return $r;
    $json = $r['config'];
    // Keep generator surface choices (for example a monotonic bottom) from the stored file.
    $surf = [];
    foreach (['top_surface_pattern', 'bottom_surface_pattern'] as $k) {
        if (isset($before[$k]) && is_string($before[$k])) {
            $surf[$k] = $before[$k];
        }
    }
    if ($surf) {
        $r = cad_3mf_apply_generator_surfaces($json, $surf);
        if (!$r['ok']) return $r;
        $json = $r['config'];
    }
    return ['ok' => true, 'config' => $json];
}

/**
 * Rewrite project_settings.config text for a nozzle setup.
 * @return array{ok:bool, config?:string, error?:string, changes?:array<string,array{0:mixed,1:mixed}>}
 */
function cad_nozzle_transform_config(string $json, string $setup): array {
    $setups = cad_nozzle_setups();
    if (!isset($setups[$setup])) {
        return ['ok' => false, 'error' => 'Unknown nozzle setup.'];
    }
    $doc = json_decode($json, true);
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => 'The print file has no readable Bambu Studio project settings.'];
    }
    $dia = (string)$setups[$setup]['diameter'];
    $profiles = cad_nozzle_profiles();
    $prof = $profiles[$dia];
    // A 0.6 mm request for a stored 0.8 mm fast/heavy file uses the native 0.6 mm preset
    // instead of scaling the 0.8 mm settings. Other presets keep the scaled conversion.
    $native = cad_nozzle_native_06_preset($doc, $setup);
    if ($native !== '') {
        $built = cad_nozzle_native_06_config($json, $native);
        if (!$built['ok']) {
            return $built;
        }
        $json = $built['config'];
        $doc = json_decode($json, true);
        if (!is_array($doc)) {
            return ['ok' => false, 'error' => 'Writing the native 0.6 mm settings produced invalid JSON.'];
        }
    }
    $srcDia = (string)($doc['printer_variant'] ?? '');
    if ($srcDia === '' && isset($doc['nozzle_diameter'][0])) {
        $srcDia = (string)$doc['nozzle_diameter'][0];
    }
    if (!isset($profiles[$srcDia])) {
        return ['ok' => false, 'error' => 'This print file is not set up for a Bambu Lab X2D 0.4, 0.6 or 0.8 mm nozzle.'];
    }
    $set = [];

    if ($dia !== $srcDia) {
        $srcProf = $profiles[$srcDia];
        // Printer
        $pair = static function (string $v) use ($doc): array {
            $n = isset($doc['nozzle_diameter']) && is_array($doc['nozzle_diameter']) ? max(1, count($doc['nozzle_diameter'])) : 2;
            return array_fill(0, $n, $v);
        };
        $set['printer_settings_id'] = $prof['printer'];
        $set['printer_variant'] = $dia;
        $set['nozzle_diameter'] = $pair($dia);
        if (isset($doc['extruder_nozzle_diameter'])) {
            $set['extruder_nozzle_diameter'] = array_fill(0, count((array)$doc['extruder_nozzle_diameter']), $dia);
        }
        if (isset($doc['filament_diameter_map'])) {
            $set['filament_diameter_map'] = array_fill(0, count((array)$doc['filament_diameter_map']), $dia);
        }
        if (isset($doc['max_layer_height'])) {
            $set['max_layer_height'] = array_fill(0, count((array)$doc['max_layer_height']), $prof['max_layer_height']);
        }
        if (isset($doc['min_layer_height'])) {
            $set['min_layer_height'] = array_fill(0, count((array)$doc['min_layer_height']), $prof['min_layer_height']);
        }
        if (isset($doc['print_compatible_printers'])) {
            $set['print_compatible_printers'] = [$prof['printer']];
        }
        if (isset($doc['upward_compatible_machine']) && is_array($doc['upward_compatible_machine'])) {
            $set['upward_compatible_machine'] = array_map(fn($m) => str_replace(' ' . $srcDia . ' nozzle', ' ' . $dia . ' nozzle', (string)$m), $doc['upward_compatible_machine']);
        }
        if (isset($doc['default_print_profile'])) {
            $set['default_print_profile'] = $prof['default_print'];
        }
        if (isset($doc['default_filament_profile'])) {
            $set['default_filament_profile'] = array_fill(0, count((array)$doc['default_filament_profile']), $prof['default_filament']);
        }

        // Layer height: keep it when the target nozzle supports it, otherwise
        // use the largest preferred height that fits (0.4 mm: 0.24 instead of 0.32).
        $srcLayer = (float)($doc['layer_height'] ?? 0);
        $layer = $srcLayer;
        $maxL = (float)$prof['max_layer_height'];
        $minL = (float)$prof['min_layer_height'];
        if ($srcLayer > $maxL + 1e-9) {
            $layer = $dia === '0.4' ? 0.24 : min($maxL, 0.30);
        } elseif ($srcLayer > 0 && $srcLayer < $minL - 1e-9) {
            $layer = $minL;
        }
        if (abs($layer - $srcLayer) > 1e-9 && $srcLayer > 0) {
            $set['layer_height'] = cad_nozzle_fmt($layer);
            $first = (float)($doc['initial_layer_print_height'] ?? 0);
            if ($first > $maxL + 1e-9 || abs($first - $srcLayer) < 1e-9) {
                $set['initial_layer_print_height'] = cad_nozzle_fmt(min($layer, $maxL));
            }
        }
        $srcOuter = (float)($doc['outer_wall_line_width'] ?? 0);
        if ($srcOuter <= 0 || str_ends_with((string)($doc['outer_wall_line_width'] ?? ''), '%')) {
            $srcOuter = $srcDia === '0.8' ? 0.82 : ($srcDia === '0.6' ? 0.62 : 0.42);
        }
        foreach ($prof['line_widths'] as $k => $v) {
            if (isset($doc[$k]) && !str_ends_with((string)$doc[$k], '%')) {
                $set[$k] = $v;
            }
        }
        // Walls: keep the wall thickness in mm (loops x outer wall width).
        $walls = (int)($doc['wall_loops'] ?? 0);
        if ($walls > 0) {
            $set['wall_loops'] = (string)max(1, (int)round($walls * $srcOuter / (float)$prof['outer_wall']));
        }
        // Shells: keep the shell thickness in mm (layers x layer height).
        foreach (['top_shell_layers', 'bottom_shell_layers'] as $k) {
            $n = (int)($doc[$k] ?? 0);
            if ($n > 0 && $srcLayer > 0 && $layer > 0) {
                $set[$k] = (string)max(1, (int)round($n * $srcLayer / $layer));
            }
        }

        // Process preset name: keep a " - CAD Repo ..." suffix.
        $pid = (string)($doc['print_settings_id'] ?? '');
        $suffix = '';
        $dash = strpos($pid, ' - ');
        if ($dash !== false) {
            $suffix = substr($pid, $dash);
        }
        $newProc = cad_nozzle_process_name($dia, $layer);
        if ($newProc !== '') {
            $set['print_settings_id'] = $newProc . $suffix;
        }
        if (isset($doc['inherits_group']) && is_array($doc['inherits_group'])) {
            $g = $doc['inherits_group'];
            if (isset($g[0]) && (string)$g[0] !== '' && $newProc !== '') {
                $g[0] = $newProc;
            }
            foreach ($g as $i => $v) {
                if ($i > 0 && (string)$v !== '') {
                    $g[$i] = cad_nozzle_filament_name((string)$v, $dia);
                }
            }
            if ((string)($g[count($g) - 1] ?? '') === $srcProf['printer']) {
                $g[count($g) - 1] = $prof['printer'];
            }
            $set['inherits_group'] = array_values($g);
        }
        if (isset($doc['filament_settings_id']) && is_array($doc['filament_settings_id'])) {
            $set['filament_settings_id'] = array_map(fn($v) => cad_nozzle_filament_name((string)$v, $dia), $doc['filament_settings_id']);
        }
    }

    // Nozzle flow type per extruder (main first).
    $flow = $setups[$setup]['flow'];
    $stats = [$flow[0] . '#1', $flow[1] . '#1'];
    foreach (['nozzle_volume_type', 'extruder_nozzle_volume_type'] as $k) {
        if (isset($doc[$k]) && is_array($doc[$k]) && count($doc[$k]) >= 2) {
            $v = $doc[$k];
            $v[0] = $flow[0];
            $v[1] = $flow[1];
            $set[$k] = $v;
        }
    }
    foreach (['extruder_nozzle_stats', 'extruder_nozzle_stats_new'] as $k) {
        if (isset($doc[$k]) && is_array($doc[$k]) && count($doc[$k]) >= 2) {
            $v = $doc[$k];
            $v[0] = $stats[0];
            $v[1] = $stats[1];
            $set[$k] = $v;
        }
    }

    $changes = [];
    foreach ($set as $k => $v) {
        if (($doc[$k] ?? null) !== $v) {
            $changes[$k] = [$doc[$k] ?? null, $v];
            $json = cad_json_set($json, $k, $v);
        }
    }
    $check = json_decode($json, true);
    if (!is_array($check)) {
        return ['ok' => false, 'error' => 'Rewriting the print settings produced invalid JSON.'];
    }
    foreach ($changes as $k => [$old, $new]) {
        if ($check[$k] !== $new) {
            return ['ok' => false, 'error' => 'Could not write ' . $k . ' for the selected nozzle setup.'];
        }
    }
    return ['ok' => true, 'config' => $json, 'changes' => $changes];
}

// ---------------------------------------------------------------- ZIP copy

/** Inflate one raw ZIP entry located by cad_nozzle_rewrite_zip. */
function cad_nozzle_entry_contents(string $data, array $en): ?string {
    $local = $en['local'];
    $l = unpack('vnameLen/vextraLen', substr($local, 26, 4));
    $raw = substr($local, 30 + $l['nameLen'] + $l['extraLen'], $en['csize']);
    if ($en['method'] === 0) {
        return $raw;
    }
    if ($en['method'] === 8) {
        $c = @gzinflate($raw);
        return $c === false ? null : $c;
    }
    return null;
}


/**
 * Copy a .3mf, replacing Metadata/project_settings.config. Other entries are
 * copied as raw (still compressed) bytes, so they stay byte-identical.
 * @return array{ok:bool, error?:string}
 */
function cad_nozzle_rewrite_zip(string $src, string $dest, string $setup): array {
    $data = @file_get_contents($src);
    if ($data === false || strlen($data) < 22) {
        return ['ok' => false, 'error' => 'Could not read the print file.'];
    }
    $len = strlen($data);
    $eocd = -1;
    for ($i = $len - 22; $i >= max(0, $len - 22 - 65535); $i--) {
        if (substr($data, $i, 4) === "PK\x05\x06") {
            $eocd = $i;
            break;
        }
    }
    if ($eocd < 0) {
        return ['ok' => false, 'error' => 'The print file is not a valid 3MF package.'];
    }
    $e = unpack('vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocd + 4, 18));
    if ($e['entries'] === 0xFFFF || $e['cdOffset'] === 0xFFFFFFFF) {
        return ['ok' => false, 'error' => 'ZIP64 print files are not supported.'];
    }
    $entries = [];
    $off = $e['cdOffset'];
    for ($n = 0; $n < $e['entries']; $n++) {
        if (substr($data, $off, 4) !== "PK\x01\x02") {
            return ['ok' => false, 'error' => 'Corrupt 3MF central directory.'];
        }
        $c = unpack('vflag/vmethod/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/Vlocal', substr($data, $off + 8, 4) . substr($data, $off + 16, 18) . substr($data, $off + 42, 4));
        $name = substr($data, $off + 46, $c['nameLen']);
        $cdLen = 46 + $c['nameLen'] + $c['extraLen'] + $c['commentLen'];
        $cd = substr($data, $off, $cdLen);
        $off += $cdLen;
        $lo = $c['local'];
        if (substr($data, $lo, 4) !== "PK\x03\x04") {
            return ['ok' => false, 'error' => 'Corrupt 3MF entry.'];
        }
        $l = unpack('vnameLen/vextraLen', substr($data, $lo + 26, 4));
        $localLen = 30 + $l['nameLen'] + $l['extraLen'] + $c['csize'];
        if (($c['flag'] & 0x08) !== 0) {
            return ['ok' => false, 'error' => 'This 3MF uses ZIP data descriptors, which cannot be rewritten safely.'];
        }
        $entries[] = ['name' => $name, 'cd' => $cd, 'local' => substr($data, $lo, $localLen), 'method' => $c['method'], 'csize' => $c['csize']];
    }
    $comment = substr($data, $eocd + 22, $e['commentLen']);

    $out = '';
    $central = '';
    $count = 0;
    $replaced = false;
    foreach ($entries as $en) {
        $offset = strlen($out);
        if ($en['name'] === 'Metadata/project_settings.config') {
            $cfg = cad_nozzle_entry_contents($data, $en);
            if ($cfg === null) {
                return ['ok' => false, 'error' => 'Could not read the print settings.'];
            }
            $res = cad_nozzle_transform_config($cfg, $setup);
            if (!$res['ok']) {
                return ['ok' => false, 'error' => $res['error'] ?? 'Could not convert the print settings.'];
            }
            $content = $res['config'];
            $crc = crc32($content) & 0xFFFFFFFF;
            $usize = strlen($content);
            $comp = gzdeflate($content, 6);
            $method = 8;
            if ($comp === false || strlen($comp) >= $usize) {
                $comp = $content;
                $method = 0;
            }
            $csize = strlen($comp);
            $nameLen = strlen($en['name']);
            // Keep the original DOS timestamp.
            $time = substr($en['local'], 10, 4);
            $out .= "PK\x03\x04" . pack('vv', 20, 0) . pack('v', $method) . $time . pack('VVVvv', $crc, $csize, $usize, $nameLen, 0) . $en['name'] . $comp;
            $central .= "PK\x01\x02" . pack('vv', 20, 20) . pack('v', 0) . pack('v', $method) . $time . pack('VVVvv', $crc, $csize, $usize, $nameLen, 0) . pack('vvvVV', 0, 0, 0, 0, $offset) . $en['name'];
            $replaced = true;
        } else {
            $out .= $en['local'];
            $cd = $en['cd'];
            $central .= substr($cd, 0, 42) . pack('V', $offset) . substr($cd, 46);
        }
        $count++;
    }
    if (!$replaced) {
        return ['ok' => false, 'error' => 'The print file has no Bambu Studio project settings.'];
    }
    $cdOffset = strlen($out);
    $out .= $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), $cdOffset, strlen($comment)) . $comment;
    if (@file_put_contents($dest, $out) !== strlen($out)) {
        @unlink($dest);
        return ['ok' => false, 'error' => 'Could not write the converted print file.'];
    }
    $fz = cad_fuzzy_skin_refresh_ranges($dest);
    if (!$fz['ok']) {
        @unlink($dest);
        return ['ok' => false, 'error' => $fz['error'] ?? 'Could not update the fuzzy skin height range.'];
    }
    return ['ok' => true];
}

function cad_nozzle_cache_dir(): string {
    return CAD_EXPORTS . '/.nozzle-cache';
}

/**
 * Path of the print file converted for a setup (cached).
 * @return array{ok:bool, path?:string, error?:string}
 */
function cad_nozzle_cached(string $src, string $setup): array {
    $dir = cad_nozzle_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create the nozzle cache folder.'];
    }
    $hash = hash_file('sha256', $src);
    if ($hash === false) {
        return ['ok' => false, 'error' => 'Could not read the print file.'];
    }
    $path = $dir . '/' . $hash . '-' . $setup . '-v' . CAD_NOZZLE_CACHE_VERSION . '.3mf';
    if (is_file($path) && filesize($path) > 0) {
        @touch($path);
        return ['ok' => true, 'path' => $path];
    }
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $res = cad_nozzle_rewrite_zip($src, $tmp, $setup);
    if (!$res['ok']) {
        @unlink($tmp);
        return $res;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not store the converted print file.'];
    }
    cad_nozzle_cache_sweep($dir);
    return ['ok' => true, 'path' => $path];
}

/** Drop cached conversions unused for 30 days, and stale temp files. */
function cad_nozzle_cache_sweep(string $dir): void {
    $now = time();
    foreach (glob($dir . '/*') ?: [] as $f) {
        $age = $now - (int)@filemtime($f);
        if ((str_ends_with($f, '.tmp') && $age > 3600) || $age > 30 * 86400) {
            @unlink($f);
        }
    }
}

/** Convert bytes of a .3mf (revision snapshots) through the cache. */
function cad_nozzle_cached_bytes(string $bytes, string $setup): array {
    $dir = cad_nozzle_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create the nozzle cache folder.'];
    }
    $src = $dir . '/src-' . hash('sha256', $bytes) . '.3mf';
    if (!is_file($src) && @file_put_contents($src, $bytes) === false) {
        return ['ok' => false, 'error' => 'Could not stage the revision print file.'];
    }
    return cad_nozzle_cached($src, $setup);
}

/**
 * Serve a stored print file for a setup. Default setup sends the stored file unchanged.
 */
function cad_nozzle_send(string $src, string $name, string $setup): void {
    if (cad_nozzle_is_default($setup)) {
        cad_send_file($src, $name, true);
        return;
    }
    $res = cad_nozzle_cached($src, $setup);
    if (!$res['ok']) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Could not prepare this print file for that nozzle setup: ' . ($res['error'] ?? 'unknown error');
        return;
    }
    cad_send_file($res['path'], cad_nozzle_download_name($name, $setup), true);
}

/**
 * Generator output: convert a built .3mf in place for the posted nozzle setup.
 * Returns the download name to use.
 */
function cad_nozzle_apply_generated(string $path, string $name, bool $projectDialog = false): string {
    $setup = $projectDialog
        ? cad_nozzle_request($_POST['nozzle'] ?? null)
        : cad_nozzle_generator_request($_POST['nozzle'] ?? null);
    if (cad_nozzle_is_default($setup) || !is_file($path)) {
        return $name;
    }
    $tmp = $path . '.nozzle.tmp';
    $res = cad_nozzle_rewrite_zip($path, $tmp, $setup);
    if ($res['ok'] && @rename($tmp, $path)) {
        return cad_nozzle_download_name($name, $setup);
    }
    @unlink($tmp);
    return $name;
}
