<?php
/**
 * Multi-plate Bambu Studio .3mf generator.
 *
 * Starts from a Bambu Studio project template (Howie's Bambu Lab X2D + Generic ASA
 * project) and keeps its Metadata/project_settings.config, [Content_Types].xml and
 * header metadata, so the result opens as a Bambu project with that profile.
 * Each selected design becomes one object on its own plate.
 */

require_once __DIR__ . '/zip.php';

require_once __DIR__ . '/presets.php';

/**
 * Replace a scalar string value ("key": "value") in a Bambu project_settings JSON text,
 * leaving every other byte (including CRLF line endings) untouched.
 */
function cad_3mf_patch_scalar(string $json, string $key, string $value, bool &$found): string {
    $pattern = '/("' . preg_quote($key, '/') . '"\\s*:\\s*)"(?:[^"\\\\]|\\\\.)*"/';
    $enc = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $count = 0;
    $out = preg_replace_callback($pattern, fn($m) => $m[1] . $enc, $json, 1, $count);
    $found = $count > 0;
    return $out ?? $json;
}

/**
 * Set a filament value. Bambu stores filament settings as arrays of strings
 * (one per filament); every element is set. Falls back to a scalar string.
 */
function cad_3mf_patch_filament(string $json, string $key, string $value, bool &$found): string {
    $enc = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $pattern = '/("' . preg_quote($key, '/') . '"\\s*:\\s*)\\[((?:[^\\]"\\\\]|"(?:[^"\\\\]|\\\\.)*"|\\\\.)*)\\]/s';
    $count = 0;
    $out = preg_replace_callback($pattern, function ($m) use ($enc) {
        $inner = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', str_replace(['\\', '$'], ['\\\\', '\\$'], $enc), $m[2]);
        if ($inner === null || !preg_match('/"/', $inner)) {
            $inner = "\n        " . $enc . "\n    ";
        }
        return $m[1] . '[' . $inner . ']';
    }, $json, 1, $count);
    if ($count > 0) {
        $found = true;
        return $out ?? $json;
    }
    return cad_3mf_patch_scalar($json, $key, $value, $found);
}

/**
 * Merge keys into the 3-element different_settings_to_system array:
 * [0] print settings, [1] filament settings, [2] printer settings (left intact).
 * Existing entries are kept, duplicates dropped, and the array is created if missing.
 */
function cad_3mf_patch_different(string $json, array $printKeys, array $filamentKeys): string {
    $pattern = '/"different_settings_to_system"\\s*:\\s*\\[(.*?)\\]/s';
    $slots = ['', '', ''];
    $exists = preg_match($pattern, $json, $m) === 1;
    if ($exists) {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $m[1], $vals);
        foreach ($vals[1] as $i => $v) {
            if ($i < 3) {
                $slots[$i] = stripcslashes($v);
            }
        }
    }
    foreach ([0 => $printKeys, 1 => $filamentKeys] as $idx => $keys) {
        $list = $slots[$idx] === '' ? [] : explode(';', $slots[$idx]);
        $list = array_values(array_filter(array_map('trim', $list), fn($k) => $k !== ''));
        foreach ($keys as $k) {
            if (!in_array($k, $list, true)) {
                $list[] = $k;
            }
        }
        $slots[$idx] = implode(';', $list);
    }
    $nl = str_contains($json, "\r\n") ? "\r\n" : "\n";
    $enc = fn($s) => json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = $nl . '        ' . $enc($slots[0]) . ',' . $nl . '        ' . $enc($slots[1]) . ',' . $nl . '        ' . $enc($slots[2]) . $nl . '    ';
    if ($exists) {
        return preg_replace_callback($pattern, fn($m) => '"different_settings_to_system": [' . $body . ']', $json, 1) ?? $json;
    }
    // Insert before the final closing brace of the top-level object.
    $pos = strrpos($json, '}');
    if ($pos === false) {
        return $json;
    }
    $head = rtrim(substr($json, 0, $pos));
    $tail = substr($json, $pos);
    if (!str_ends_with($head, '{') && !str_ends_with($head, ',')) {
        $head .= ',';
    }
    return $head . $nl . '    "different_settings_to_system": [' . $body . ']' . $nl . $tail;
}

/**
 * Apply resolved slicer settings to a project_settings.config text.
 * @param array<string,string> $settings
 * @return array{ok:bool, config?:string, error?:string}
 */
function cad_3mf_apply_settings(string $json, array $settings): array {
    $specs = cad_3mf_setting_specs();
    $printKeys = [];
    $filamentKeys = [];
    $before = json_decode($json, true);
    foreach ($settings as $key => $value) {
        if (!isset($specs[$key])) {
            return ['ok' => false, 'error' => 'Unknown slicer setting: ' . $key . '.'];
        }
        $spec = $specs[$key];
        $found = false;
        if ($spec['scope'] === 'filament') {
            $json = cad_3mf_patch_filament($json, $spec['bambu'], (string)$value, $found);
            $filamentKeys[] = $spec['bambu'];
        } else {
            $json = cad_3mf_patch_scalar($json, $spec['bambu'], (string)$value, $found);
            $printKeys[] = $spec['bambu'];
        }
        if (!$found) {
            return ['ok' => false, 'error' => 'The Bambu Studio template has no ' . $spec['bambu'] . ' setting.'];
        }
    }
    // Keep the first layer in step with the layer height when the template ties them together.
    if (isset($settings['layer_height'])) {
        // Compare the template's own values, before layer_height was patched above.
        if (is_array($before) && isset($before['layer_height'], $before['initial_layer_print_height'])
            && is_string($before['initial_layer_print_height']) && is_numeric($before['layer_height'])
            && is_numeric($before['initial_layer_print_height'])
            && abs((float)$before['initial_layer_print_height'] - (float)$before['layer_height']) < 0.0001) {
            $found = false;
            $json = cad_3mf_patch_scalar($json, 'initial_layer_print_height', (string)$settings['layer_height'], $found);
            if ($found) {
                $printKeys[] = 'initial_layer_print_height';
            }
        }
    }
    $json = cad_3mf_patch_different($json, $printKeys, $filamentKeys);
    if (!is_array(json_decode($json, true))) {
        return ['ok' => false, 'error' => 'Patching the Bambu Studio project settings produced invalid JSON.'];
    }
    return ['ok' => true, 'config' => $json];
}

/**
 * Turn support generation on in a project_settings.config text.
 * Each support key is written as a string and listed in different_settings_to_system[0],
 * which is how Bambu Studio stores modified process values.
 * @return array{ok:bool, config?:string, error?:string}
 */
function cad_3mf_apply_supports(string $json): array {
    $keys = [];
    foreach (cad_3mf_support_settings() as $key => $value) {
        $found = false;
        $json = cad_3mf_patch_scalar($json, $key, $value, $found);
        if (!$found) {
            return ['ok' => false, 'error' => 'The Bambu Studio template has no ' . $key . ' setting.'];
        }
        $keys[] = $key;
    }
    $json = cad_3mf_patch_different($json, $keys, []);
    if (!is_array(json_decode($json, true))) {
        return ['ok' => false, 'error' => 'Writing the support settings produced invalid JSON.'];
    }
    return ['ok' => true, 'config' => $json];
}

/**
 * Apply generator-specific surface patterns and mark changed values in
 * different_settings_to_system[0]. The chosen process name and inheritance stay intact.
 * @param array<string,string> $settings
 * @return array{ok:bool, config?:string, error?:string}
 */
function cad_3mf_apply_generator_surfaces(string $json, array $settings): array {
    $doc = json_decode($json, true);
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => 'The Bambu Studio project settings are not valid JSON.'];
    }
    $keys = [];
    foreach ($settings as $key => $value) {
        if (!isset($doc[$key]) || !is_string($doc[$key])) {
            return ['ok' => false, 'error' => 'The Bambu Studio template has no ' . $key . ' setting.'];
        }
        // The bottom face normally already matches the Bambu default; leave it untouched then.
        if ($key === 'bottom_surface_pattern' && $doc[$key] === $value) {
            continue;
        }
        $found = false;
        $json = cad_3mf_patch_scalar($json, $key, (string)$value, $found);
        if (!$found) {
            return ['ok' => false, 'error' => 'The Bambu Studio template has no ' . $key . ' setting.'];
        }
        $keys[] = $key;
    }
    if ($keys) {
        $json = cad_3mf_patch_different($json, $keys, []);
    }
    if (!is_array(json_decode($json, true))) {
        return ['ok' => false, 'error' => 'Writing the surface pattern settings produced invalid JSON.'];
    }
    return ['ok' => true, 'config' => $json];
}

/**
 * Point the project at the Bambu system process the preset is based on.
 *
 * The X2D 0.8 mm template was saved by Bambu Studio with the process preset
 * "0.40mm Standard @BBL X2D 0.8 nozzle", even though its layer height was changed
 * to 0.32 mm. Studio shows that name, so generated projects looked like the
 * 0.40 mm Standard process. Bambu project files record a user/modified process as
 * print_settings_id = its name and inherits_group[0] = the system process it
 * inherits from (inherits_group = [process, filaments..., printer]).
 * Values that differ from that system process stay in the file and are listed in
 * different_settings_to_system, which is how Studio keeps them as modified values.
 */
function cad_3mf_apply_process_profile(string $json, string $presetId): array {
    $presets = cad_3mf_presets();
    if ($presetId === '' || !isset($presets[$presetId])) {
        $presetId = CAD_3MF_DEFAULT_PRESET;
    }
    $preset = $presets[$presetId] ?? [];
    $inherits = (string)($preset['process_inherits'] ?? '');
    $name = (string)($preset['process_name'] ?? '');
    if ($inherits === '' || $name === '') {
        return ['ok' => true, 'config' => $json];
    }
    $doc = json_decode($json, true);
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => 'The Bambu Studio project settings are not valid JSON.'];
    }
    $found = false;
    $json = cad_3mf_patch_scalar($json, 'print_settings_id', $name, $found);
    if (!$found) {
        return ['ok' => false, 'error' => 'The Bambu Studio template has no print_settings_id.'];
    }
    $filaments = $doc['filament_settings_id'] ?? [];
    $count = is_array($filaments) ? max(1, count($filaments)) : 1;
    $group = array_merge([$inherits], array_fill(0, $count, ''), ['']);
    $nl = str_contains($json, "\r\n") ? "\r\n" : "\n";
    $enc = fn($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = $nl . implode(',' . $nl, array_map(fn($v) => '        ' . $enc($v), $group)) . $nl . '    ';
    $pattern = '/"inherits_group"\s*:\s*\[(.*?)\]/s';
    if (preg_match($pattern, $json) === 1) {
        $json = preg_replace_callback($pattern, fn($m) => '"inherits_group": [' . $body . ']', $json, 1) ?? $json;
    } else {
        $pos = strrpos($json, '}');
        if ($pos === false) {
            return ['ok' => false, 'error' => 'The Bambu Studio project settings are not valid JSON.'];
        }
        $head = rtrim(substr($json, 0, $pos));
        $tail = substr($json, $pos);
        if (!str_ends_with($head, '{') && !str_ends_with($head, ',')) {
            $head .= ',';
        }
        $json = $head . $nl . '    "inherits_group": [' . $body . ']' . $nl . $tail;
    }
    if (!is_array(json_decode($json, true))) {
        return ['ok' => false, 'error' => 'Writing the Bambu process preset produced invalid JSON.'];
    }
    return ['ok' => true, 'config' => $json];
}

/**
 * Switch the project's filament to the system filament profile named by the preset
 * (preset key 'filament_profile'), writing that profile's values, and apply any
 * preset 'print_arrays' (array-valued process settings such as outer_wall_speed).
 * inherits_group becomes [process, filament profile..., printer] so Bambu Studio
 * recognises the filament preset. Values equal to the system profile are removed
 * from different_settings_to_system[1]; changed process arrays are listed in [0].
 */
function cad_3mf_apply_filament_profile(string $json, string $presetId): array {
    $presets = cad_3mf_presets();
    $preset = $presets[$presetId] ?? [];
    $profile = (string)($preset['filament_profile'] ?? '');
    $fil = isset($preset['filament_settings']) && is_array($preset['filament_settings']) ? $preset['filament_settings'] : [];
    $arrays = isset($preset['print_arrays']) && is_array($preset['print_arrays']) ? $preset['print_arrays'] : [];
    if ($profile === '' && !$arrays) {
        return ['ok' => true, 'config' => $json];
    }
    $doc = json_decode($json, true);
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => 'The Bambu Studio project settings are not valid JSON.'];
    }
    $changedPrint = [];
    foreach ($arrays as $key => $vals) {
        if (!isset($doc[$key]) || !is_array($doc[$key])) {
            return ['ok' => false, 'error' => 'The Bambu Studio template has no ' . $key . ' array.'];
        }
        $n = count($doc[$key]);
        $vals = array_values($vals);
        if (count($vals) !== $n) {
            $vals = array_slice(array_pad($vals, $n, end($vals)), 0, $n);
        }
        $doc[$key] = array_map('strval', $vals);
        $changedPrint[] = $key;
    }
    if ($profile !== '') {
        foreach ($fil as $key => $vals) {
            if (!isset($doc[$key])) {
                continue;
            }
            $vals = array_values((array)$vals);
            if (is_array($doc[$key])) {
                $n = count($doc[$key]);
                if (count($vals) === 1) {
                    $vals = array_fill(0, $n, $vals[0]);
                } elseif (count($vals) !== $n) {
                    $vals = array_slice(array_pad($vals, $n, end($vals)), 0, $n);
                }
                $doc[$key] = array_map('strval', $vals);
            } else {
                $doc[$key] = (string)$vals[0];
            }
        }
        $count = isset($doc['filament_settings_id']) && is_array($doc['filament_settings_id']) ? max(1, count($doc['filament_settings_id'])) : 1;
        $group = isset($doc['inherits_group']) && is_array($doc['inherits_group']) ? $doc['inherits_group'] : [];
        $proc = $group[0] ?? (string)($preset['process_inherits'] ?? '');
        $printer = count($group) ? $group[count($group) - 1] : '';
        $doc['inherits_group'] = array_merge([$proc], array_fill(0, $count, $profile), [$printer]);
        if (isset($doc['different_settings_to_system']) && is_array($doc['different_settings_to_system'])) {
            // Filament values now come from the PETG system profile.
            $doc['different_settings_to_system'][1] = '';
            if (!empty($preset['filament_overrides']) && is_array($preset['filament_overrides'])) {
                $doc['different_settings_to_system'][1] = implode(';', $preset['filament_overrides']);
            }
        }
    }
    if ($changedPrint && isset($doc['different_settings_to_system'][0])) {
        $list = array_values(array_filter(array_map('trim', explode(';', (string)$doc['different_settings_to_system'][0])), fn($k) => $k !== ''));
        foreach ($changedPrint as $k) {
            if (!in_array($k, $list, true)) {
                $list[] = $k;
            }
        }
        $doc['different_settings_to_system'][0] = implode(';', $list);
    }
    $nl = str_contains($json, "\r\n") ? "\r\n" : "\n";
    $out = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($out)) {
        return ['ok' => false, 'error' => 'Writing the filament profile produced invalid JSON.'];
    }
    if ($nl === "\r\n") {
        $out = str_replace("\n", "\r\n", $out);
    }
    return ['ok' => true, 'config' => $out . (str_ends_with($json, "\n") ? $nl : '')];
}

/**
 * Declare Howie's Bambu Lab X2D nozzles: left (main) 0.8 mm High Flow, right (aux)
 * 0.8 mm Standard. Bambu Studio stores the flow type per extruder, main first, in
 * nozzle_volume_type and extruder_nozzle_volume_type, plus matching
 * extruder_nozzle_stats / extruder_nozzle_stats_new entries ("High Flow#1").
 * The templates were saved with both nozzles Standard. Only these four arrays
 * change; default_nozzle_volume_type and every other setting stay as they were.
 */
function cad_3mf_apply_nozzle_flow(string $json, array $flow = ['High Flow', 'Standard']): array {
    // $flow is [main (left), aux (right)]. Flow type does not depend on nozzle diameter,
    // so the same values describe 0.8, 0.6 and 0.4 mm High Flow / Standard nozzles.
    $flow = array_values($flow);
    if (count($flow) < 2) {
        $flow = ['High Flow', 'Standard'];
    }
    $stats = [(string)$flow[0] . '#1', (string)$flow[1] . '#1'];
    $want = [
        'nozzle_volume_type' => [(string)$flow[0], (string)$flow[1]],
        'extruder_nozzle_volume_type' => [(string)$flow[0], (string)$flow[1]],
        'extruder_nozzle_stats' => $stats,
        'extruder_nozzle_stats_new' => $stats,
    ];
    foreach ($want as $key => $values) {
        $pattern = '/("' . preg_quote($key, '/') . '"\s*:\s*\[)(.*?)(\])/s';
        $count = 0;
        $out = preg_replace_callback($pattern, function ($m) use ($values) {
            $i = 0;
            $inner = preg_replace_callback('/"(?:[^"\\\\]|\\\\.)*"/', function ($s) use (&$i, $values) {
                $v = $values[$i] ?? null;
                $i++;
                return $v === null ? $s[0] : json_encode($v, JSON_UNESCAPED_SLASHES);
            }, $m[2]);
            if (!is_string($inner) || $i < count($values)) {
                return $m[0];
            }
            return $m[1] . $inner . $m[3];
        }, $json, 1, $count);
        if ($count === 0 || !is_string($out)) {
            return ['ok' => false, 'error' => 'The Bambu Studio template has no ' . $key . ' setting.'];
        }
        $json = $out;
    }
    $doc = json_decode($json, true);
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => 'Writing the nozzle flow settings produced invalid JSON.'];
    }
    foreach ($want as $key => $values) {
        if (($doc[$key] ?? null) !== $values) {
            return ['ok' => false, 'error' => 'Could not set the nozzle flow in ' . $key . '.'];
        }
    }
    return ['ok' => true, 'config' => $json];
}


/**
 * Turn a project built from the 0.8 mm template into a native 0.6 mm nozzle project.
 *
 * Printer identity, nozzle diameter, layer limits and default profiles come from the
 * Bambu Studio 02.09 "Bambu Lab X2D 0.6 nozzle" machine profile; line widths (0.62)
 * and the 0.3 mm first layer come from the "0.24mm Balanced Quality @BBL X2D 0.6 nozzle"
 * process. Nozzle flow (High Flow main, Standard aux) is set separately by
 * cad_3mf_apply_nozzle_flow and does not depend on the diameter.
 */
function cad_3mf_apply_native_06(string $json): array {
    $doc = json_decode($json, true);
    if (!is_array($doc)) {
        return ['ok' => false, 'error' => 'The Bambu Studio project settings are not valid JSON.'];
    }
    $prof = function_exists('cad_nozzle_profiles') ? (cad_nozzle_profiles()['0.6'] ?? null) : null;
    if (!is_array($prof)) {
        return ['ok' => false, 'error' => 'The 0.6 mm nozzle profile table is not available.'];
    }
    $set = [];
    $set['printer_settings_id'] = $prof['printer'];
    $set['printer_variant'] = '0.6';
    $pair = static function (string $key, string $v) use ($doc): array {
        $n = isset($doc[$key]) && is_array($doc[$key]) ? max(1, count($doc[$key])) : 2;
        return array_fill(0, $n, $v);
    };
    if (isset($doc['nozzle_diameter'])) {
        $set['nozzle_diameter'] = $pair('nozzle_diameter', '0.6');
    }
    if (isset($doc['extruder_nozzle_diameter'])) {
        $set['extruder_nozzle_diameter'] = $pair('extruder_nozzle_diameter', '0.6');
    }
    if (isset($doc['filament_diameter_map'])) {
        $set['filament_diameter_map'] = $pair('filament_diameter_map', '0.6');
    }
    if (isset($doc['max_layer_height'])) {
        $set['max_layer_height'] = $pair('max_layer_height', $prof['max_layer_height']);
    }
    if (isset($doc['min_layer_height'])) {
        $set['min_layer_height'] = $pair('min_layer_height', $prof['min_layer_height']);
    }
    if (isset($doc['print_compatible_printers'])) {
        $set['print_compatible_printers'] = [$prof['printer']];
    }
    if (isset($doc['upward_compatible_machine']) && is_array($doc['upward_compatible_machine'])) {
        $set['upward_compatible_machine'] = array_map(fn($m) => str_replace(' 0.8 nozzle', ' 0.6 nozzle', (string)$m), $doc['upward_compatible_machine']);
    }
    if (isset($doc['default_print_profile'])) {
        $set['default_print_profile'] = $prof['default_print'];
    }
    if (isset($doc['default_filament_profile'])) {
        $set['default_filament_profile'] = $pair('default_filament_profile', $prof['default_filament']);
    }
    foreach ($prof['line_widths'] as $k => $v) {
        if (isset($doc[$k]) && !str_ends_with((string)$doc[$k], '%')) {
            $set[$k] = $v;
        }
    }
    // Bambu 0.6 mm processes use a 0.3 mm first layer.
    if (isset($doc['initial_layer_print_height'])) {
        $set['initial_layer_print_height'] = '0.3';
    }
    $layer = (float)($doc['layer_height'] ?? 0.24);
    if (isset($doc['top_shell_thickness'])) {
        $set['top_shell_thickness'] = cad_3mf_fmt_float((int)($doc['top_shell_layers'] ?? 0) * $layer);
    }
    if (isset($doc['bottom_shell_thickness'])) {
        $set['bottom_shell_thickness'] = cad_3mf_fmt_float((int)($doc['bottom_shell_layers'] ?? 0) * $layer);
    }
    if (isset($doc['inherits_group']) && is_array($doc['inherits_group'])) {
        $g = $doc['inherits_group'];
        $last = count($g) - 1;
        if ($last > 0 && (string)$g[$last] === 'Bambu Lab X2D 0.8 nozzle') {
            $g[$last] = $prof['printer'];
            $set['inherits_group'] = array_values($g);
        }
    }
    foreach ($set as $k => $v) {
        if (($doc[$k] ?? null) !== $v) {
            $json = cad_json_set($json, $k, $v);
        }
    }
    // Record the changed printer/process values as modified, the way Studio stores them.
    $check = json_decode($json, true);
    if (!is_array($check)) {
        return ['ok' => false, 'error' => 'Writing the 0.6 mm nozzle settings produced invalid JSON.'];
    }
    if (isset($check['different_settings_to_system'][0])) {
        $list = array_values(array_filter(array_map('trim', explode(';', (string)$check['different_settings_to_system'][0])), fn($k) => $k !== ''));
        foreach (array_merge(array_keys($prof['line_widths']), ['initial_layer_print_height', 'top_shell_thickness', 'bottom_shell_thickness']) as $k) {
            if (isset($set[$k]) && !in_array($k, $list, true)) {
                $list[] = $k;
            }
        }
        $diff = $check['different_settings_to_system'];
        $diff[0] = implode(';', $list);
        $json = cad_json_set($json, 'different_settings_to_system', $diff);
    }
    $check = json_decode($json, true);
    if (!is_array($check) || ($check['nozzle_diameter'][0] ?? '') !== '0.6' || ($check['printer_variant'] ?? '') !== '0.6') {
        return ['ok' => false, 'error' => 'Could not set the 0.6 mm nozzle in the print settings.'];
    }
    return ['ok' => true, 'config' => $json];
}

const CAD_3MF_TEMPLATE = __DIR__ . '/templates/bambu-x2d-asa.3mf';
const CAD_3MF_BED = 256.0;
const CAD_3MF_DUAL_X = 235.5;

function cad_3mf_name_ok(string $name): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.3mf$/i', $name);
}

function cad_xml_attr(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
}

function cad_uuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}

function cad_fmt(float $v): string {
    if (abs($v) < 0.0000005) {
        return '0';
    }
    $s = number_format($v, 6, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/**
 * Make sure exports/<slug>/<base>/<base>.stl exists and is at least as new as the design.
 * @return array{ok:bool, path?:string, error?:string, built?:bool}
 */
function cad_ensure_stl(string $slug, string $designRel): array {
    $src = cad_under(CAD_DESIGNS, $designRel);
    if ($src === null || !is_file($src) || !preg_match('/\.(json|sc)$/i', $src)) {
        return ['ok' => false, 'error' => 'Design file was not found: ' . $designRel];
    }
    $base = pathinfo($src, PATHINFO_FILENAME);
    $outDir = CAD_EXPORTS . '/' . $slug . '/' . $base;
    $stl = $outDir . '/' . $base . '.stl';
    if (is_file($stl) && filesize($stl) > 84 && filemtime($stl) >= filemtime($src)) {
        return ['ok' => true, 'path' => $stl, 'built' => false];
    }
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        return ['ok' => false, 'error' => 'Could not create the export folder for ' . $base . '.'];
    }
    $argv = [CAD_CLI, 'run', $src, '--out', $stl];
    // Generator staging folders (.bit-gen-*, .bracket-gen-*).
    if (str_starts_with($slug, '.bit-gen-') || str_starts_with($slug, '.bracket-gen-') || str_starts_with($slug, '.bin-gen-') || str_starts_with($slug, '.outline-gen-') || str_starts_with($slug, '.drill-gen-') || str_starts_with($slug, '.loto-gen-')) {
        // Generator designs are machine-built; skipping the per-feature full
        // check cuts large bit holders from minutes to under a minute.
        $argv[] = '--validation';
        $argv[] = 'off';
    }
    $run = cad_proc($argv, $outDir, CAD_BUILD_TIMEOUT);
    if ($run['code'] !== 0 || !is_file($stl) || filesize($stl) <= 84) {
        if (!empty($run['timed_out'])) {
            $gen = str_starts_with($slug, '.loto-gen-') ? 'loto-placard' : (str_starts_with($slug, '.drill-gen-') ? 'drill-index' : (str_starts_with($slug, '.bit-gen-') ? 'bit-holder' : (str_starts_with($slug, '.bracket-gen-') ? 'brackets' : (str_starts_with($slug, '.bin-gen-') ? 'bin' : (str_starts_with($slug, '.outline-gen-') ? 'tool-outline' : 'project')))));
            return ['ok' => false, 'error' => cad_job_timeout_message($gen)];
        }
        $msg = trim($run['stderr'] !== '' ? $run['stderr'] : $run['stdout']);
        $fmt = function_exists('cad_format_cli_error') ? cad_format_cli_error($msg) : $msg;
        return ['ok' => false, 'error' => 'Could not build the STL for ' . $base . '.' . ($fmt !== '' ? ' ' . $fmt : '')];
    }
    return ['ok' => true, 'path' => $stl, 'built' => true];
}

/**
 * Stream an STL (binary or ASCII) and write a deduplicated 3MF object model file.
 * Vertices are moved so the XY bounding-box centre is at the origin and z_min is 0.
 * If flipZ, the mesh is rotated 180 degrees about X (rigid rotation, no mirroring)
 * so the design's top face (z = H) sits flat at z = 0 on the build plate.
 * If rotate, the mesh is turned 90 degrees about Z as well.
 *
 * @return array{vertices:int, triangles:int, stl_triangles:int, width:float, depth:float, height:float, rotated:bool, flipped_z:bool}
 */
function cad_stl_to_object_model(string $stl, string $outFile, int $meshId, bool $rotate, bool $flipZ = false): array {
    $fh = fopen($stl, 'rb');
    if ($fh === false) {
        throw new RuntimeException('Could not read ' . basename($stl));
    }
    $head = fread($fh, 84);
    if ($head === false || strlen($head) < 84) {
        fclose($fh);
        throw new RuntimeException(basename($stl) . ' is too small to be an STL.');
    }
    $n = unpack('V', substr($head, 80, 4))[1];
    $size = filesize($stl);
    $binary = ($size === 84 + 50 * $n) && $n > 0;
    $ascii = !$binary && stripos(ltrim($head), 'solid') === 0;

    // Pass 1: bounding box.
    $min = [INF, INF, INF];
    $max = [-INF, -INF, -INF];
    $count = 0;
    $visit = function (array $tri) use (&$min, &$max, &$count, $rotate, $flipZ): void {
        for ($k = 0; $k < 3; $k++) {
            $x = $tri[3 * $k];
            $y = $tri[3 * $k + 1];
            $z = $tri[3 * $k + 2];
            if ($flipZ) {
                $y = -$y;
                $z = -$z;
            }
            if ($rotate) {
                [$x, $y] = [-$y, $x];
            }
            $min[0] = min($min[0], $x); $max[0] = max($max[0], $x);
            $min[1] = min($min[1], $y); $max[1] = max($max[1], $y);
            $min[2] = min($min[2], $z); $max[2] = max($max[2], $z);
        }
        $count++;
    };
    $scan = function (callable $cb) use ($fh, $binary, $ascii, $n, $stl): void {
        if ($binary) {
            fseek($fh, 84);
            $left = $n;
            while ($left > 0) {
                $take = min($left, 2000);
                $chunk = fread($fh, 50 * $take);
                if ($chunk === false || strlen($chunk) < 50 * $take) {
                    throw new RuntimeException(basename($stl) . ' ended early.');
                }
                for ($i = 0; $i < $take; $i++) {
                    $u = unpack('f9', substr($chunk, $i * 50 + 12, 36));
                    $cb(array_values($u));
                }
                $left -= $take;
            }
        } elseif ($ascii) {
            fseek($fh, 0);
            $tri = [];
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if (stripos($line, 'vertex') !== 0) {
                    continue;
                }
                $p = preg_split('/\s+/', $line);
                if (count($p) < 4) {
                    continue;
                }
                array_push($tri, (float)$p[1], (float)$p[2], (float)$p[3]);
                if (count($tri) === 9) {
                    $cb($tri);
                    $tri = [];
                }
            }
        } else {
            throw new RuntimeException(basename($stl) . ' is not a binary or ASCII STL.');
        }
    };
    $scan($visit);
    if ($count === 0) {
        fclose($fh);
        throw new RuntimeException(basename($stl) . ' has no triangles.');
    }
    $cx = ($min[0] + $max[0]) / 2.0;
    $cy = ($min[1] + $max[1]) / 2.0;
    $z0 = $min[2];

    // Pass 2: deduplicate vertices and write the model XML.
    $out = fopen($outFile, 'wb');
    if ($out === false) {
        fclose($fh);
        throw new RuntimeException('Could not write temporary model file.');
    }
    fwrite($out, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>
"
        . "<model unit=\"millimeter\" xml:lang=\"en-US\" xmlns=\"http://schemas.microsoft.com/3dmanufacturing/core/2015/02\" xmlns:BambuStudio=\"http://schemas.bambulab.com/package/2021\" xmlns:p=\"http://schemas.microsoft.com/3dmanufacturing/production/2015/06\" requiredextensions=\"p\">
"
        . " <metadata name=\"BambuStudio:3mfVersion\">1</metadata>
"
        . " <resources>
"
        . "  <object id=\"" . $meshId . "\" p:UUID=\"" . cad_uuid() . "\" type=\"model\">
"
        . "   <mesh>
"
        . "    <vertices>
");
    $triFile = $outFile . '.tris';
    $tf = fopen($triFile, 'wb');
    $map = [];
    $verts = 0;
    $vbuf = '';
    $tbuf = '';
    $written = 0;
    $scan(function (array $tri) use (&$map, &$verts, &$vbuf, &$tbuf, &$written, $out, $tf, $rotate, $flipZ, $cx, $cy, $z0): void {
        $ids = [];
        for ($k = 0; $k < 3; $k++) {
            $x = $tri[3 * $k];
            $y = $tri[3 * $k + 1];
            $z = $tri[3 * $k + 2];
            if ($flipZ) {
                $y = -$y;
                $z = -$z;
            }
            if ($rotate) {
                [$x, $y] = [-$y, $x];
            }
            $x -= $cx;
            $y -= $cy;
            $z -= $z0;
            $key = pack('f3', $x, $y, $z);
            if (!isset($map[$key])) {
                $map[$key] = $verts++;
                $vbuf .= '     <vertex x="' . cad_fmt($x) . '" y="' . cad_fmt($y) . '" z="' . cad_fmt($z) . "\"/>
";
            }
            $ids[] = $map[$key];
        }
        if ($ids[0] === $ids[1] || $ids[1] === $ids[2] || $ids[0] === $ids[2]) {
            return; // degenerate after dedup
        }
        $tbuf .= '     <triangle v1="' . $ids[0] . '" v2="' . $ids[1] . '" v3="' . $ids[2] . "\"/>
";
        $written++;
        if (strlen($vbuf) > 1 << 20) {
            fwrite($out, $vbuf);
            $vbuf = '';
        }
        if (strlen($tbuf) > 1 << 20) {
            fwrite($tf, $tbuf);
            $tbuf = '';
        }
    });
    fclose($fh);
    fwrite($out, $vbuf);
    fwrite($tf, $tbuf);
    fclose($tf);
    unset($map, $vbuf, $tbuf);
    fwrite($out, "    </vertices>
    <triangles>
");
    $tf = fopen($triFile, 'rb');
    stream_copy_to_stream($tf, $out);
    fclose($tf);
    @unlink($triFile);
    fwrite($out, "    </triangles>
   </mesh>
  </object>
 </resources>
 <build/>
</model>
");
    fclose($out);
    return [
        'vertices' => $verts,
        'triangles' => $written,
        'stl_triangles' => $count,
        'width' => $max[0] - $min[0],
        'depth' => $max[1] - $min[1],
        'height' => $max[2] - $min[2],
        'rotated' => $rotate,
        'flipped_z' => $flipZ,
    ];
}

/** Bounding box size of an STL without writing anything (used to decide rotation). */
function cad_stl_bbox(string $stl): array {
    $fh = fopen($stl, 'rb');
    if ($fh === false) {
        throw new RuntimeException('Could not read ' . basename($stl));
    }
    $head = fread($fh, 84);
    $n = strlen((string)$head) >= 84 ? unpack('V', substr($head, 80, 4))[1] : 0;
    $size = filesize($stl);
    $min = [INF, INF, INF];
    $max = [-INF, -INF, -INF];
    $add = function (float $x, float $y, float $z) use (&$min, &$max): void {
        $min[0] = min($min[0], $x); $max[0] = max($max[0], $x);
        $min[1] = min($min[1], $y); $max[1] = max($max[1], $y);
        $min[2] = min($min[2], $z); $max[2] = max($max[2], $z);
    };
    if ($size === 84 + 50 * $n && $n > 0) {
        $left = $n;
        while ($left > 0) {
            $take = min($left, 2000);
            $chunk = fread($fh, 50 * $take);
            if ($chunk === false || strlen($chunk) < 50 * $take) {
                break;
            }
            for ($i = 0; $i < $take; $i++) {
                $u = array_values(unpack('f9', substr($chunk, $i * 50 + 12, 36)));
                for ($k = 0; $k < 3; $k++) {
                    $add($u[3 * $k], $u[3 * $k + 1], $u[3 * $k + 2]);
                }
            }
            $left -= $take;
        }
    } else {
        fseek($fh, 0);
        while (($line = fgets($fh)) !== false) {
            $line = trim($line);
            if (stripos($line, 'vertex') === 0) {
                $p = preg_split('/\s+/', $line);
                if (count($p) >= 4) {
                    $add((float)$p[1], (float)$p[2], (float)$p[3]);
                }
            }
        }
    }
    fclose($fh);
    if ($min[0] === INF) {
        throw new RuntimeException(basename($stl) . ' has no triangles.');
    }
    return ['width' => $max[0] - $min[0], 'depth' => $max[1] - $min[1], 'height' => $max[2] - $min[2]];
}

/** Human plate name from a design base name. */
function cad_plate_label(string $base, string $slug): string {
    $s = $base;
    if ($slug !== '' && str_starts_with($s, $slug . '-')) {
        $s = substr($s, strlen($slug) + 1);
    }
    $s = str_replace(['_', '-'], ' ', $s);
    $s = preg_replace('/\s+/', ' ', trim($s));
    $s = preg_replace_callback('/\b(bl|br|fl|fr)\b/i', fn($m) => [
        'bl' => 'Back-left', 'br' => 'Back-right', 'fl' => 'Front-left', 'fr' => 'Front-right',
    ][strtolower($m[1])], $s);
    $s = preg_replace('/^tile\s+/i', '', $s);
    return $s === '' ? $base : ucfirst($s);
}

/**
 * Build a multi-plate .3mf.
 *
 * @param list<array{rel:string, name?:string}> $designs design paths relative to designs/ (slug/file)
 * @param array|string|null $options Options array:
 *   - preset: built-in preset id (default x2d-08-asa-fast)
 *   - overrides: map of slicer overrides (see cad_3mf_setting_specs())
 *   - brim: true uses the preset's brim for every object; false or omitted disables the brim only for objects
 *     marked gridfinity_base (in the design entry or in project.json file_settings). Other objects keep the preset brim.
 *   - template: explicit template path (overrides the preset's template)
 *   - supports: true/false forces support generation on/off; omitted uses project.json "print_supports": true
 *   - generator: generator name for staged designs (e.g. bracket-generator); omitted reads project.json generator.name
 *   A template path string is also accepted for backwards compatibility.
 *   With no preset and no overrides, the default preset's settings are applied.
 * @return array{ok:bool, error?:string, parts?:list<array>, warnings?:list<string>, preset?:string, settings?:array<string,string>, template?:string}
 */

/**
 * Fuzzy skin (sides only) for Gridfinity generators.
 *
 * Bambu Studio 02.09 keys (PrintConfig.cpp):
 *   fuzzy_skin = external   UI label "Contour" (outer walls only, not holes)
 *   fuzzy_skin_mode = combined   UI label "Combined"
 *   fuzzy_skin_thickness = 0.3, fuzzy_skin_point_distance = 0.8 (Bambu defaults)
 *   fuzzy_skin_noise_type = classic (default)
 *
 * The object gets fuzzy skin. A height-range modifier in Metadata/layer_config_ranges.xml
 * covers Z = 0 up to the first layer boundary at or above 5 mm (feet are 4.75 mm) and sets
 * fuzzy_skin = none there, so the feet stay smooth. Layer ranges are applied after object
 * settings (region_config_from_model_volume), and fuzzy_skin is a region option that the
 * height range settings panel offers.
 */
function cad_fuzzy_skin_range_top(float $layerHeight, float $firstLayerHeight, float $minTop = 5.0): float {
    if ($layerHeight <= 0) {
        $layerHeight = 0.2;
    }
    if ($firstLayerHeight <= 0) {
        $firstLayerHeight = $layerHeight;
    }
    if ($firstLayerHeight >= $minTop - 1e-9) {
        return round($firstLayerHeight, 4);
    }
    $n = (int)ceil(($minTop - $firstLayerHeight) / $layerHeight - 1e-6);
    return round($firstLayerHeight + $n * $layerHeight, 4);
}

function cad_fuzzy_skin_project_enabled(string $slug): bool {
    if (!defined('CAD_DESIGNS') || !preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $slug)) {
        return false;
    }
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (!is_file($path)) {
        return false;
    }
    $doc = json_decode((string)file_get_contents($path), true);
    if (!is_array($doc) || !is_array($doc['generator'] ?? null)) {
        return false;
    }
    $name = (string)($doc['generator']['name'] ?? '');
    if (!in_array($name, ['gridfinity-bin', 'gridfinity-base', 'bit-holder', 'tool-holder', 'tool-outline', 'drill-index'], true)) {
        return false;
    }
    $params = $doc['generator']['parameters'] ?? null;
    return is_array($params) && function_exists('cad_fuzzy_skin_enabled') && cad_fuzzy_skin_enabled($params);
}

function cad_fuzzy_skin_ranges_xml(array $objectIndexes, float $top, float $layerHeight): string {
    if ($layerHeight <= 0) {
        $layerHeight = 0.2;
    }
    $lh = cad_fuzzy_skin_num($layerHeight);
    $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<objects>\n";
    foreach ($objectIndexes as $idx) {
        $xml .= ' <object id="' . (int)$idx . '">'
            . "\n  <range min_z=\"0\" max_z=\"" . cad_fuzzy_skin_num($top) . "\">\n"
            . '   <option opt_key="extruder">0</option>' . "\n"
            . '   <option opt_key="fuzzy_skin">none</option>' . "\n"
            . '   <option opt_key="layer_height">' . $lh . '</option>'
            . "\n  </range>\n </object>\n";
    }
    return $xml . "</objects>\n";
}

function cad_fuzzy_skin_num(float $v): string {
    $s = rtrim(rtrim(sprintf('%.4f', $v), '0'), '.');
    return $s === '' ? '0' : $s;
}

/**
 * Turn on sides-only fuzzy skin in a generated .3mf.
 * @return array{ok:bool, error?:string, top?:float}
 */
function cad_3mf_apply_fuzzy_skin(string $path): array {
    try {
        $z = cad_zip_read($path);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not read the .3mf: ' . $e->getMessage()];
    }
    if (!isset($z['Metadata/project_settings.config'], $z['Metadata/model_settings.config'])) {
        return ['ok' => false, 'error' => 'The .3mf is not a Bambu Studio project.'];
    }
    $cfg = json_decode($z['Metadata/project_settings.config'], true);
    if (!is_array($cfg)) {
        return ['ok' => false, 'error' => 'The .3mf print settings are not valid JSON.'];
    }
    $layer = (float)($cfg['layer_height'] ?? 0);
    $first = (float)($cfg['initial_layer_print_height'] ?? 0);
    $top = cad_fuzzy_skin_range_top($layer, $first);

    $ms = $z['Metadata/model_settings.config'];
    $indexes = [];
    $n = 0;
    $ms = preg_replace_callback('/<object id="(\d+)">(.*?)<\/object>/s', function ($m) use (&$n, &$indexes) {
        $n++;
        $body = $m[2];
        if (str_contains($body, 'key="fuzzy_skin"')) {
            $indexes[] = $n;
            return $m[0];
        }
        $add = '    <metadata key="fuzzy_skin" value="external"/>
'
            . '    <metadata key="fuzzy_skin_mode" value="combined"/>
'
            . '    <metadata key="fuzzy_skin_thickness" value="0.3"/>
'
            . '    <metadata key="fuzzy_skin_point_distance" value="0.8"/>
'
            . '    <metadata key="fuzzy_skin_noise_type" value="classic"/>
';
        $pos = strpos($body, '<part ');
        if ($pos === false) {
            $body .= $add;
        } else {
            $body = substr($body, 0, $pos) . ltrim($add) . '    ' . substr($body, $pos);
            // keep indentation tidy
            $body = preg_replace('/^    <metadata key="fuzzy_skin"/', '    <metadata key="fuzzy_skin"', $body);
        }
        $indexes[] = $n;
        return '<object id="' . $m[1] . '">' . $body . '</object>';
    }, $ms);
    if (!$indexes) {
        return ['ok' => false, 'error' => 'The .3mf has no objects.'];
    }
    $z['Metadata/model_settings.config'] = $ms;
    $z['Metadata/layer_config_ranges.xml'] = cad_fuzzy_skin_ranges_xml($indexes, $top, $layer);
    $tmp = $path . '.fuzzy.tmp';
    try {
        cad_zip_write($tmp, $z);
    } catch (Throwable $e) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not write the fuzzy skin settings: ' . $e->getMessage()];
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not save the fuzzy skin settings.'];
    }
    return ['ok' => true, 'top' => $top];
}


/**
 * After a nozzle conversion, recompute the feet height-range top for the converted layer height.
 * Only ranges that start at Z = 0 and set fuzzy_skin = none are updated.
 */
function cad_fuzzy_skin_refresh_ranges(string $path): array {
    try {
        $z = cad_zip_read($path);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not read the converted print file.'];
    }
    if (!isset($z['Metadata/layer_config_ranges.xml'], $z['Metadata/project_settings.config'])) {
        return ['ok' => true];
    }
    $xml = $z['Metadata/layer_config_ranges.xml'];
    if (!str_contains($xml, 'opt_key="fuzzy_skin">none<')) {
        return ['ok' => true];
    }
    $cfg = json_decode($z['Metadata/project_settings.config'], true);
    if (!is_array($cfg)) {
        return ['ok' => false, 'error' => 'The converted print settings are not valid JSON.'];
    }
    $layer = (float)($cfg['layer_height'] ?? 0);
    if ($layer <= 0) {
        $layer = 0.2;
    }
    $top = cad_fuzzy_skin_range_top($layer, (float)($cfg['initial_layer_print_height'] ?? 0));
    $lh = cad_fuzzy_skin_num($layer);
    $new = preg_replace_callback('/<range min_z="0" max_z="[^"]*">((?:(?!<\/range>).)*?<option opt_key="fuzzy_skin">none<\/option>(?:(?!<\/range>).)*?)<\/range>/s', function ($m) use ($top, $lh) {
        return '<range min_z="0" max_z="' . cad_fuzzy_skin_num($top) . '">' . "\n"
            . '   <option opt_key="extruder">0</option>' . "\n"
            . '   <option opt_key="fuzzy_skin">none</option>' . "\n"
            . '   <option opt_key="layer_height">' . $lh . '</option>' . "\n"
            . '  </range>';
    }, $xml);
    if (!is_string($new) || $new === $xml) {
        return ['ok' => true];
    }
    $z['Metadata/layer_config_ranges.xml'] = $new;
    $tmp = $path . '.fuzzy.tmp';
    try {
        cad_zip_write($tmp, $z);
    } catch (Throwable $e) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not update the fuzzy skin height range.'];
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Could not save the fuzzy skin height range.'];
    }
    return ['ok' => true];
}

function cad_build_multiplate_3mf(string $slug, array $designs, string $dest, array|string|null $options = []): array {
    if (is_string($options)) {
        $options = ['template' => $options];
    }
    $options = $options ?? [];
    $presetId = isset($options['preset']) && is_string($options['preset']) ? $options['preset'] : '';
    $overrides = isset($options['overrides']) && is_array($options['overrides']) ? $options['overrides'] : [];
    $forceBrim = ($options['brim'] ?? null) === true;
    $fileSettings = cad_3mf_project_file_settings($slug);
    $flipZ = isset($options['flip_z']) && is_bool($options['flip_z']) ? $options['flip_z'] : cad_3mf_project_flip_z($slug);
    $supports = isset($options['supports']) && is_bool($options['supports']) ? $options['supports'] : cad_3mf_project_supports($slug);
    $surfaces = cad_3mf_generator_surface_settings($slug, isset($options['generator']) && is_string($options['generator']) ? $options['generator'] : null);
    $resolved = cad_3mf_resolve_settings($presetId, $overrides);
    if (!$resolved['ok']) {
        return ['ok' => false, 'error' => $resolved['error']];
    }
    $template = isset($options['template']) && is_string($options['template']) && $options['template'] !== ''
        ? $options['template']
        : $resolved['template'];
    if (!is_file($template)) {
        return ['ok' => false, 'error' => 'The Bambu Studio template is missing.'];
    }
    if (!$designs) {
        return ['ok' => false, 'error' => 'Select at least one design.'];
    }
    if (count($designs) > 36) {
        return ['ok' => false, 'error' => 'Bambu Studio supports at most 36 plates.'];
    }
    try {
        $tpl = cad_zip_read($template);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not read the Bambu Studio template: ' . $e->getMessage()];
    }
    if (!isset($tpl['Metadata/project_settings.config'], $tpl['3D/3dmodel.model'])) {
        return ['ok' => false, 'error' => 'The Bambu Studio template is not a Bambu project.'];
    }
    $tmpDir = sys_get_temp_dir() . '/cad3mf-' . bin2hex(random_bytes(6));
    if (!mkdir($tmpDir, 0700, true)) {
        return ['ok' => false, 'error' => 'Could not create a temporary folder.'];
    }
    $parts = [];
    $warnings = [];
    try {
        $n = count($designs);
        foreach ($designs as $i => $d) {
            $stl = cad_ensure_stl($slug, $d['rel']);
            if (!$stl['ok']) {
                throw new RuntimeException($stl['error']);
            }
            $base = pathinfo($d['rel'], PATHINFO_FILENAME);
            $bb = cad_stl_bbox($stl['path']);
            $rotate = ($bb['width'] > CAD_3MF_BED && $bb['depth'] <= CAD_3MF_BED);
            $meshId = 2 * $i + 1;
            $objFile = $tmpDir . '/object_' . ($i + 1) . '.model';
            $info = cad_stl_to_object_model($stl['path'], $objFile, $meshId, $rotate, $flipZ);
            $w = $info['width'];
            $dp = $info['depth'];
            if ($w > CAD_3MF_BED + 0.001 || $dp > CAD_3MF_BED + 0.001) {
                $warnings[] = $base . ' is ' . cad_fmt($w) . ' x ' . cad_fmt($dp) . ' mm and does not fit a 256 x 256 mm plate.';
            } elseif ($w > CAD_3MF_DUAL_X + 0.001 && $dp > CAD_3MF_DUAL_X + 0.001) {
                $warnings[] = $base . ' is ' . cad_fmt($w) . ' x ' . cad_fmt($dp) . ' mm; it fits the 256 mm main-nozzle area but not the 235.5 mm dual-nozzle width in either orientation.';
            }
            $parts[] = [
                'base' => $base,
                'label' => ($d['name'] ?? '') !== '' ? $d['name'] : cad_plate_label($base, $slug),
                'file' => $objFile,
                'mesh_id' => $meshId,
                'object_id' => $meshId + 1,
                'plate' => $i + 1,
            ] + $info;
            if (!$forceBrim && cad_3mf_file_no_brim($slug, $d, $fileSettings)) {
                $parts[array_key_last($parts)]['no_brim'] = true;
            }
        }

        // Plate grid: matches Bambu Studio PartPlateList::compute_colum_count (ceil(sqrt(n))),
        // stride = bed * 1.2 (LOGICAL_PART_PLATE_GAP = 1/5), rows toward -Y.
        $cols = max(1, (int)ceil(sqrt($n)));
        $stride = CAD_3MF_BED * 1.2;

        $resources = '';
        $build = '';
        $rels = '';
        $msObjects = '';
        $plates = '';
        $assemble = '';
        foreach ($parts as $i => $p) {
            $row = intdiv($i, $cols);
            $col = $i % $cols;
            $tx = $col * $stride + CAD_3MF_BED / 2;
            $ty = -$row * $stride + CAD_3MF_BED / 2;
            $tr = '1 0 0 0 1 0 0 0 1 ' . cad_fmt($tx) . ' ' . cad_fmt($ty) . ' 0';
            $file = '/3D/Objects/object_' . ($i + 1) . '.model';
            $resources .= '  <object id="' . $p['object_id'] . '" p:UUID="' . cad_uuid() . '" type="model">
'
                . '   <components>
'
                . '    <component p:path="' . $file . '" objectid="' . $p['mesh_id'] . '" p:UUID="' . cad_uuid() . '" transform="1 0 0 0 1 0 0 0 1 0 0 0"/>
'
                . '   </components>
'
                . '  </object>
';
            $build .= '  <item objectid="' . $p['object_id'] . '" p:UUID="' . cad_uuid() . '" transform="' . $tr . '" printable="1"/>
';
            $rels .= ' <Relationship Target="' . $file . '" Id="rel-' . ($i + 1) . '" Type="http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel"/>
';
            $label = cad_xml_attr($p['label']);
            $srcName = cad_xml_attr($p['base'] . '.stl');
            $msObjects .= '  <object id="' . $p['object_id'] . '">
'
                . '    <metadata key="name" value="' . $label . '"/>
'
                . '    <metadata key="extruder" value="1"/>
'
                . (!empty($p['no_brim'])
                    ? '    <metadata key="brim_type" value="no_brim"/>
    <metadata key="brim_width" value="0"/>
'
                    : '')
                . '    <metadata face_count="' . $p['triangles'] . '"/>
'
                . '    <part id="' . $p['mesh_id'] . '" subtype="normal_part">
'
                . '      <metadata key="name" value="' . $label . '"/>
'
                . '      <metadata key="matrix" value="1 0 0 0 0 1 0 0 0 0 1 0 0 0 0 1"/>
'
                . '      <metadata key="source_file" value="' . $srcName . '"/>
'
                . '      <metadata key="source_object_id" value="0"/>
'
                . '      <metadata key="source_volume_id" value="0"/>
'
                . '      <mesh_stat face_count="' . $p['triangles'] . '" edges_fixed="0" degenerate_facets="0" facets_removed="0" facets_reversed="0" backwards_edges="0"/>
'
                . '    </part>
'
                . '  </object>
';
            $plates .= '  <plate>
'
                . '    <metadata key="plater_id" value="' . ($i + 1) . '"/>
'
                . '    <metadata key="plater_name" value="' . $label . '"/>
'
                . '    <metadata key="locked" value="false"/>
'
                . '    <metadata key="filament_map_mode" value="Auto For Flush"/>
'
                . '    <model_instance>
'
                . '      <metadata key="object_id" value="' . $p['object_id'] . '"/>
'
                . '      <metadata key="instance_id" value="0"/>
'
                . '      <metadata key="identify_id" value="' . (100 + $i) . '"/>
'
                . '    </model_instance>
'
                . '  </plate>
';
            $assemble .= '   <assemble_item object_id="' . $p['object_id'] . '" instance_id="0" transform="' . $tr . '" offset="0 0 0"/>
';
            $parts[$i]['tx'] = $tx;
            $parts[$i]['ty'] = $ty;
        }

        // Root model: keep the template header metadata (Application, version, dates).
        $root = $tpl['3D/3dmodel.model'];
        $headEnd = strpos($root, '<resources');
        if ($headEnd === false) {
            throw new RuntimeException('Template root model has no <resources>.');
        }
        $header = substr($root, 0, $headEnd);
        $today = date('Y-m-d');
        $header = preg_replace('/(<metadata name="ModificationDate">)[^<]*(<\/metadata>)/', '${1}' . $today . '${2}', $header);
        $model = $header . "<resources>
" . $resources . " </resources>
 <build p:UUID=\"2c7c17d8-22b5-4d84-8835-1976022ea369\">
" . $build . " </build>
</model>
";

        $modelSettings = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>
<config>
" . $msObjects . $plates . "  <assemble>
" . $assemble . "  </assemble>
</config>
";

        $entries = [];
        // Keep package glue and the project profile from the template, byte for byte.
        foreach (['[Content_Types].xml', 'Metadata/project_settings.config'] as $keep) {
            if (isset($tpl[$keep])) {
                $entries[$keep] = $tpl[$keep];
            }
        }
        $patched = cad_3mf_apply_settings($entries['Metadata/project_settings.config'], $resolved['settings']);
        if (!$patched['ok']) {
            throw new RuntimeException($patched['error']);
        }
        $entries['Metadata/project_settings.config'] = $patched['config'];
        $profile = cad_3mf_apply_process_profile($entries['Metadata/project_settings.config'], (string)$resolved['preset']);
        if (!$profile['ok']) {
            throw new RuntimeException($profile['error']);
        }
        $entries['Metadata/project_settings.config'] = $profile['config'];
        $filProf = cad_3mf_apply_filament_profile($entries['Metadata/project_settings.config'], (string)$resolved['preset']);
        if (!$filProf['ok']) {
            throw new RuntimeException($filProf['error']);
        }
        $entries['Metadata/project_settings.config'] = $filProf['config'];
        if ($supports) {
            $sup = cad_3mf_apply_supports($entries['Metadata/project_settings.config']);
            if (!$sup['ok']) {
                throw new RuntimeException($sup['error']);
            }
            $entries['Metadata/project_settings.config'] = $sup['config'];
        }
        $nozzles = cad_3mf_apply_nozzle_flow($entries['Metadata/project_settings.config']);
        if (!$nozzles['ok']) {
            throw new RuntimeException($nozzles['error']);
        }
        $entries['Metadata/project_settings.config'] = $nozzles['config'];
        if (cad_print_preset_nozzle((string)$resolved['preset']) === '0.6') {
            $native = cad_3mf_apply_native_06($entries['Metadata/project_settings.config']);
            if (!$native['ok']) {
                throw new RuntimeException($native['error']);
            }
            $entries['Metadata/project_settings.config'] = $native['config'];
        }
        if ($surfaces) {
            $surf = cad_3mf_apply_generator_surfaces($entries['Metadata/project_settings.config'], $surfaces);
            if (!$surf['ok']) {
                throw new RuntimeException($surf['error']);
            }
            $entries['Metadata/project_settings.config'] = $surf['config'];
        }
        // Root relationships: keep the model relationship, drop thumbnail links to removed plate PNGs.
        $rootRels = $tpl['_rels/.rels'] ?? "<?xml version=\"1.0\" encoding=\"UTF-8\"?>
<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">
 <Relationship Target=\"/3D/3dmodel.model\" Id=\"rel-1\" Type=\"http://schemas.microsoft.com/3dmanufacturing/2013/01/3dmodel\"/>
</Relationships>";
        $rootRels = preg_replace('/\s*<Relationship\b[^>]*Target="\/Metadata\/[^"]*\.png"[^>]*\/>/', '', $rootRels);
        $entries['_rels/.rels'] = $rootRels;
        $entries['3D/3dmodel.model'] = $model;
        $entries['3D/_rels/3dmodel.model.rels'] = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>
<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">
" . $rels . "</Relationships>
";
        foreach ($parts as $i => $p) {
            $entries['3D/Objects/object_' . ($i + 1) . '.model'] = ['file' => $p['file']];
        }
        $entries['Metadata/model_settings.config'] = $modelSettings;
        if (isset($tpl['Metadata/slice_info.config'])) {
            // Header only; drop any per-plate slice results from the template.
            $si = $tpl['Metadata/slice_info.config'];
            $si = preg_replace('/\s*<plate>.*?<\/plate>/s', '', $si);
            $entries['Metadata/slice_info.config'] = $si;
        }
        $seq = [];
        foreach ($parts as $i => $p) {
            $seq['plate_' . ($i + 1)] = ['nozzle_sequence' => [], 'optimal_assignment' => [], 'sequence' => []];
        }
        $entries['Metadata/filament_sequence.json'] = json_encode($seq, JSON_UNESCAPED_SLASHES);

        $tmpOut = $tmpDir . '/out.3mf';
        cad_zip_write($tmpOut, $entries);
        $destDir = dirname($dest);
        if (!is_dir($destDir) && !mkdir($destDir, 0775, true) && !is_dir($destDir)) {
            throw new RuntimeException('Could not create the print-files folder.');
        }
        if (!rename($tmpOut, $dest)) {
            if (!copy($tmpOut, $dest)) {
                throw new RuntimeException('Could not save the .3mf file.');
            }
        }
        @chmod($dest, 0664);
    } catch (Throwable $e) {
        cad_rmdir_tree($tmpDir);
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    cad_rmdir_tree($tmpDir);
    foreach ($parts as &$p) {
        unset($p['file']);
    }
    unset($p);
    $fuzzy = array_key_exists('fuzzy_skin', $options) ? $options['fuzzy_skin'] === true : cad_fuzzy_skin_project_enabled($slug);
    if ($fuzzy) {
        $fz = cad_3mf_apply_fuzzy_skin($dest);
        if (!$fz['ok']) {
            return ['ok' => false, 'error' => $fz['error'] ?? 'Could not apply fuzzy skin.'];
        }
    }
    return ['ok' => true, 'parts' => $parts, 'warnings' => $warnings, 'preset' => $resolved['preset'], 'settings' => $resolved['settings'], 'template' => basename($template), 'supports' => $supports];
}

function cad_rmdir_tree(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        $p = $dir . '/' . $f;
        is_dir($p) ? cad_rmdir_tree($p) : @unlink($p);
    }
    @rmdir($dir);
}
