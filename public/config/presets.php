<?php
/**
 * Built-in Bambu Studio .3mf presets and slicer override validation.
 *
 * Each preset picks a Bambu Studio project template from public/config/templates/
 * and a full set of slicer settings that the multi-plate generator writes into
 * Metadata/project_settings.config (and marks in different_settings_to_system).
 *
 * Setting keys used here are the UI/API names. "chamber_temperature" maps to the
 * Bambu filament key "chamber_temperatures" (a JSON array of strings).
 */

const CAD_3MF_TEMPLATE_DIR = __DIR__ . '/templates';
const CAD_3MF_DEFAULT_PRESET = 'x2d-08-asa-fast';

/** Preset definitions, in display order. */
function cad_3mf_presets(): array {
    $common = [
        'wall_generator' => 'arachne',
        'brim_type' => 'outer_only',
        'brim_object_gap' => '0.1',
        'chamber_temperature' => '65',
        'filament_shrink' => '99.5%',
    ];
    return [
        'x2d-08-asa-fast' => [
            'label' => 'X2D 0.8mm ASA — Fast Tool Bin',
            // Bambu system process this preset is based on (resources/profiles/BBL/process).
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo ASA fast',
            'summary' => '0.8 mm nozzle, 0.32 mm layers, 2 walls, 3 top / 3 bottom, 8% gyroid, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '2', 'top_shell_layers' => '3', 'bottom_shell_layers' => '3', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + $common,
        ],
        'x2d-08-asa-heavy' => [
            'label' => 'X2D 0.8mm ASA — Heavy Duty / Structural',
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo ASA heavy',
            'summary' => '0.8 mm nozzle, 0.32 mm layers, 3 walls, 4 top / 4 bottom, 15% gyroid, 3 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '3', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '3'] + $common,
        ],
        'x2d-08-asa-draft' => [
            'label' => 'X2D 0.8mm ASA — Ultra-Fast Draft',
            'process_inherits' => '0.40mm Standard @BBL X2D 0.8 nozzle',
            'process_name' => '0.40mm Standard @BBL X2D 0.8 nozzle - CAD Repo ASA draft',
            'summary' => '0.8 mm nozzle, 0.40 mm layers, 2 walls, 3 top / 3 bottom, 5% gyroid, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.40', 'wall_loops' => '2', 'top_shell_layers' => '3', 'bottom_shell_layers' => '3', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '5%', 'brim_width' => '2'] + $common,
        ],
        'x2d-08-petg-airtight' => [
            'label' => 'X2D 0.8mm PETG — Airtight Box',
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo PETG airtight',
            'summary' => '0.8 mm nozzle, 0.32 mm layers, PETG HF, 5 walls, 6 top / 6 bottom, 15% gyroid, outer wall 120 mm/s, chamber off, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '5', 'top_shell_layers' => '6', 'bottom_shell_layers' => '6', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D 0.8 nozzle" (filament_id GFG02).
            // Values below are that profile's resolved system values; chamber heating stays off (0).
            'filament_profile' => 'Bambu PETG HF @BBL X2D 0.8 nozzle',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D 0.8 nozzle'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['245'],
                'nozzle_temperature_initial_layer' => ['230'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '35', '35', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            // Slightly slower outer walls for better layer bonding on the sealing faces.
            'print_arrays' => [
                'outer_wall_speed' => ['120', '120', '120', '50', '50', '50'],
            ],
        ],
        'x2d-08-petg-fast' => [
            'label' => 'X2D 0.8mm PETG — Fast Tool Bin',
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo PETG fast',
            'summary' => '0.8 mm nozzle, 0.32 mm layers, PETG HF, 2 walls, 3 top / 3 bottom, 8% gyroid, chamber off, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '2', 'top_shell_layers' => '3', 'bottom_shell_layers' => '3', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D 0.8 nozzle" (filament_id GFG02).
            // Values below are that profile's resolved system values, except tool-bin temperatures and chamber (off).
            'filament_profile' => 'Bambu PETG HF @BBL X2D 0.8 nozzle',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D 0.8 nozzle'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['240'],
                'nozzle_temperature_initial_layer' => ['245'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '35', '35', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            // Print speeds stay the same as the matching ASA preset.
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-08-petg-heavy' => [
            'label' => 'X2D 0.8mm PETG — Heavy Duty / Structural',
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo PETG heavy',
            'summary' => '0.8 mm nozzle, 0.32 mm layers, PETG HF, 3 walls, 4 top / 4 bottom, 15% gyroid, chamber off, 3 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '3', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '3'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D 0.8 nozzle" (filament_id GFG02).
            // Values below are that profile's resolved system values, except tool-bin temperatures and chamber (off).
            'filament_profile' => 'Bambu PETG HF @BBL X2D 0.8 nozzle',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D 0.8 nozzle'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['240'],
                'nozzle_temperature_initial_layer' => ['245'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '35', '35', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            // Print speeds stay the same as the matching ASA preset.
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-08-petg-light' => [
            'label' => 'X2D 0.8mm PETG — Light',
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo PETG light',
            'summary' => '0.8 mm nozzle, 0.32 mm layers, PETG HF, 4 walls, 5 top / 5 bottom, 15% gyroid, outer wall 120 mm/s, chamber off, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '4', 'top_shell_layers' => '5', 'bottom_shell_layers' => '5', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D 0.8 nozzle" (filament_id GFG02).
            // Values below are that profile's resolved system values; chamber heating stays off (0).
            'filament_profile' => 'Bambu PETG HF @BBL X2D 0.8 nozzle',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D 0.8 nozzle'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['245'],
                'nozzle_temperature_initial_layer' => ['230'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '35', '35', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            // Slightly slower outer walls for better layer bonding on the sealing faces.
            'print_arrays' => [
                'outer_wall_speed' => ['120', '120', '120', '50', '50', '50'],
            ],
        ],

        'x2d-06-asa-fast' => [
            'label' => 'X2D 0.6mm ASA — Fast Tool Bin (Default)',
            'process_inherits' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle',
            'process_name' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle - CAD Repo ASA fast',
            'summary' => '0.6 mm nozzle, 0.24 mm layers, 2 walls, 4 top / 4 bottom, 8% gyroid, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.6',
            'settings' => ['layer_height' => '0.24', 'wall_loops' => '2', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + $common,
        ],
        'x2d-06-asa-heavy' => [
            'label' => 'X2D 0.6mm ASA — Heavy Duty / Structural',
            'process_inherits' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle',
            'process_name' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle - CAD Repo ASA heavy',
            'summary' => '0.6 mm nozzle, 0.24 mm layers, 4 walls, 5 top / 5 bottom, 15% gyroid, 3 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.6',
            'settings' => ['layer_height' => '0.24', 'wall_loops' => '4', 'top_shell_layers' => '5', 'bottom_shell_layers' => '5', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '3'] + $common,
        ],
        'x2d-06-petg-fast' => [
            'label' => 'X2D 0.6mm PETG — Fast Tool Bin',
            'process_inherits' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle',
            'process_name' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle - CAD Repo PETG fast',
            'summary' => '0.6 mm nozzle, 0.24 mm layers, PETG HF, 2 walls, 4 top / 4 bottom, 8% gyroid, chamber off, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.6',
            'settings' => ['layer_height' => '0.24', 'wall_loops' => '2', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D" (filament_id GFG02).
            // Values below are that profile's resolved system values; chamber heating stays off (0).
            'filament_profile' => 'Bambu PETG HF @BBL X2D',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['240'],
                'nozzle_temperature_initial_layer' => ['245'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '35', '35', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            // Print speeds stay the Bambu 0.6 mm profile speeds.
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-06-petg-heavy' => [
            'label' => 'X2D 0.6mm PETG — Heavy Duty / Structural',
            'process_inherits' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle',
            'process_name' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle - CAD Repo PETG heavy',
            'summary' => '0.6 mm nozzle, 0.24 mm layers, PETG HF, 4 walls, 5 top / 5 bottom, 15% gyroid, chamber off, 3 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.6',
            'settings' => ['layer_height' => '0.24', 'wall_loops' => '4', 'top_shell_layers' => '5', 'bottom_shell_layers' => '5', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '3'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D" (filament_id GFG02).
            // Values below are that profile's resolved system values; chamber heating stays off (0).
            'filament_profile' => 'Bambu PETG HF @BBL X2D',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['240'],
                'nozzle_temperature_initial_layer' => ['245'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '35', '35', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            // Print speeds stay the Bambu 0.6 mm profile speeds.
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-04-asa-detail' => [
            'label' => 'X2D 0.4mm ASA — Fine Detail',
            'process_inherits' => '0.20mm Standard @BBL X2D',
            'process_name' => '0.20mm Standard @BBL X2D - CAD Repo ASA detail',
            'summary' => '0.4 mm nozzle, 0.20 mm layers, 3 walls, 4 top / 4 bottom, 15% gyroid, 3 mm outer brim.',
            'template' => 'bambu-x2d-asa-0.4.3mf',
            'nozzle_diameter' => '0.4',
            'settings' => ['layer_height' => '0.20', 'wall_loops' => '3', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '3'] + $common,
        ],
        'x2d-04-petg-detail' => [
            'label' => 'X2D 0.4mm PETG — Fine Detail',
            'process_inherits' => '0.20mm Standard @BBL X2D',
            'process_name' => '0.20mm Standard @BBL X2D - CAD Repo PETG detail',
            'summary' => '0.4 mm nozzle, 0.20 mm layers, PETG HF, 3 walls, 4 top / 4 bottom, 15% gyroid, chamber off, 3 mm outer brim.',
            'template' => 'bambu-x2d-asa-0.4.3mf',
            'nozzle_diameter' => '0.4',
            'settings' => ['layer_height' => '0.20', 'wall_loops' => '3', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '15%', 'brim_width' => '3'] + ['chamber_temperature' => '0'] + $common,
            // Filament: Bambu system profile "Bambu PETG HF @BBL X2D 0.4 nozzle" (filament_id GFG02).
            // Values below are that profile's resolved system values, except tool-bin temperatures and chamber (off).
            'filament_profile' => 'Bambu PETG HF @BBL X2D 0.4 nozzle',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PETG HF @BBL X2D 0.4 nozzle'],
                'filament_ids' => ['GFG02'],
                'filament_type' => ['PETG'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['240'],
                'nozzle_temperature_initial_layer' => ['245'],
                'nozzle_temperature_range_low' => ['230'],
                'nozzle_temperature_range_high' => ['270'],
                'textured_plate_temp' => ['70'],
                'textured_plate_temp_initial_layer' => ['70'],
                'hot_plate_temp' => ['70'],
                'hot_plate_temp_initial_layer' => ['70'],
                'eng_plate_temp' => ['70'],
                'eng_plate_temp_initial_layer' => ['70'],
                'cool_plate_temp' => ['0'],
                'cool_plate_temp_initial_layer' => ['0'],
                'supertack_plate_temp' => ['60'],
                'supertack_plate_temp_initial_layer' => ['60'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['55'],
                'filament_flow_ratio' => ['0.95'],
                'filament_density' => ['1.28'],
                'filament_max_volumetric_speed' => ['21', '30', '30', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['30'],
                'fan_max_speed' => ['60'],
                'fan_cooling_layer_time' => ['20'],
                'overhang_fan_speed' => ['50'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['40'],
                'close_fan_the_first_x_layers' => ['3'],
                'filament_tower_interface_print_temp' => ['245'],
            ],
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-06-pla-fast' => [
            'label' => 'X2D 0.6mm PLA — Standard',
            'process_inherits' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle',
            'process_name' => '0.24mm Balanced Quality @BBL X2D 0.6 nozzle - CAD Repo PLA',
            'summary' => '0.6 mm nozzle, 0.24 mm layers, PLA, 2 walls, 4 top / 4 bottom, 8% gyroid, chamber off, 2 mm outer brim.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.6',
            'settings' => ['layer_height' => '0.24', 'wall_loops' => '2', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            'filament_profile' => 'Bambu PLA Basic @BBL X2D',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PLA Basic @BBL X2D'],
                'filament_ids' => ['GFA00'],
                'filament_type' => ['PLA'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['220'],
                'nozzle_temperature_initial_layer' => ['220'],
                'nozzle_temperature_range_low' => ['190'],
                'nozzle_temperature_range_high' => ['240'],
                'textured_plate_temp' => ['55'],
                'textured_plate_temp_initial_layer' => ['55'],
                'hot_plate_temp' => ['55'],
                'hot_plate_temp_initial_layer' => ['55'],
                'eng_plate_temp' => ['55'],
                'eng_plate_temp_initial_layer' => ['55'],
                'cool_plate_temp' => ['35'],
                'cool_plate_temp_initial_layer' => ['35'],
                'supertack_plate_temp' => ['45'],
                'supertack_plate_temp_initial_layer' => ['45'],
                'chamber_temperatures' => ['0'],
                'temperature_vitrification' => ['45'],
                'filament_flow_ratio' => ['0.98'],
                'filament_density' => ['1.24'],
                'filament_max_volumetric_speed' => ['21', '25', '25', '21', '21', '21'],
                'filament_shrink' => ['100%'],
                'fan_min_speed' => ['100'],
                'fan_max_speed' => ['100'],
                'fan_cooling_layer_time' => ['60'],
                'overhang_fan_speed' => ['100'],
                'overhang_fan_threshold' => ['10%'],
                'first_x_layer_fan_speed' => ['0'],
                'close_fan_the_first_x_layers' => ['1'],
                'filament_tower_interface_print_temp' => ['220'],
            ],
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-08-pla-fast' => [
            'label' => 'X2D 0.8mm PLA — Standard',
            'process_inherits' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle',
            'process_name' => '0.32mm Balanced Quality @BBL X2D 0.8 nozzle - CAD Repo PLA',
            'summary' => '0.8 mm nozzle, PLA, chamber off.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.8',
            'settings' => ['layer_height' => '0.32', 'wall_loops' => '2', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            'filament_profile' => 'Bambu PLA Basic @BBL X2D',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PLA Basic @BBL X2D'],
                'filament_ids' => ['GFA00'],
                'filament_type' => ['PLA'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['220'],
                'nozzle_temperature_initial_layer' => ['220'],
                'textured_plate_temp' => ['55'],
                'textured_plate_temp_initial_layer' => ['55'],
                'hot_plate_temp' => ['55'],
                'hot_plate_temp_initial_layer' => ['55'],
                'chamber_temperatures' => ['0'],
                'filament_density' => ['1.24'],
                'fan_min_speed' => ['100'],
                'fan_max_speed' => ['100'],
            ],
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
        'x2d-04-pla-detail' => [
            'label' => 'X2D 0.4mm PLA — Fine Detail',
            'process_inherits' => '0.16mm Balanced Quality @BBL X2D 0.4 nozzle',
            'process_name' => '0.16mm Balanced Quality @BBL X2D 0.4 nozzle - CAD Repo PLA',
            'summary' => '0.4 mm nozzle, PLA, chamber off.',
            'template' => 'bambu-x2d-asa.3mf',
            'nozzle_diameter' => '0.4',
            'settings' => ['layer_height' => '0.16', 'wall_loops' => '2', 'top_shell_layers' => '4', 'bottom_shell_layers' => '4', 'sparse_infill_pattern' => 'gyroid', 'sparse_infill_density' => '8%', 'brim_width' => '2'] + ['chamber_temperature' => '0'] + $common,
            'filament_profile' => 'Bambu PLA Basic @BBL X2D',
            'filament_settings' => [
                'filament_settings_id' => ['Bambu PLA Basic @BBL X2D'],
                'filament_ids' => ['GFA00'],
                'filament_type' => ['PLA'],
                'filament_vendor' => ['Bambu Lab'],
                'nozzle_temperature' => ['220'],
                'nozzle_temperature_initial_layer' => ['220'],
                'textured_plate_temp' => ['55'],
                'textured_plate_temp_initial_layer' => ['55'],
                'hot_plate_temp' => ['55'],
                'hot_plate_temp_initial_layer' => ['55'],
                'chamber_temperatures' => ['0'],
                'filament_density' => ['1.24'],
                'fan_min_speed' => ['100'],
                'fan_max_speed' => ['100'],
            ],
            'filament_overrides' => ['nozzle_temperature', 'nozzle_temperature_initial_layer'],
        ],
    ];
}

/**
 * Overridable settings.
 * kind: float | int | percent | enum
 * scope: print | filament (which different_settings_to_system slot the Bambu key goes in)
 * bambu: key written in project_settings.config
 */
function cad_3mf_setting_specs(): array {
    return [
        'layer_height' => ['label' => 'Layer Height', 'kind' => 'float', 'min' => 0.04, 'max' => 0.8, 'scope' => 'print', 'bambu' => 'layer_height'],
        'wall_loops' => ['label' => 'Wall Loops', 'kind' => 'int', 'min' => 1, 'max' => 20, 'scope' => 'print', 'bambu' => 'wall_loops'],
        'top_shell_layers' => ['label' => 'Top Shell Layers', 'kind' => 'int', 'min' => 0, 'max' => 30, 'scope' => 'print', 'bambu' => 'top_shell_layers'],
        'bottom_shell_layers' => ['label' => 'Bottom Shell Layers', 'kind' => 'int', 'min' => 0, 'max' => 30, 'scope' => 'print', 'bambu' => 'bottom_shell_layers'],
        'sparse_infill_pattern' => ['label' => 'Infill Pattern', 'kind' => 'enum', 'values' => ['gyroid', 'grid', 'cubic', 'adaptive_cubic', 'rectilinear', 'lightning'], 'scope' => 'print', 'bambu' => 'sparse_infill_pattern'],
        'sparse_infill_density' => ['label' => 'Infill Density', 'kind' => 'percent', 'min' => 0, 'max' => 100, 'scope' => 'print', 'bambu' => 'sparse_infill_density'],
        'wall_generator' => ['label' => 'Wall Generator', 'kind' => 'enum', 'values' => ['arachne', 'classic'], 'scope' => 'print', 'bambu' => 'wall_generator'],
        'brim_type' => ['label' => 'Brim Type', 'kind' => 'enum', 'values' => ['outer_only', 'no_brim', 'auto_brim', 'outer_and_inner'], 'scope' => 'print', 'bambu' => 'brim_type'],
        'brim_width' => ['label' => 'Brim Width', 'kind' => 'float', 'min' => 0, 'max' => 30, 'scope' => 'print', 'bambu' => 'brim_width'],
        'brim_object_gap' => ['label' => 'Brim Gap', 'kind' => 'float', 'min' => 0, 'max' => 2, 'scope' => 'print', 'bambu' => 'brim_object_gap'],
        'chamber_temperature' => ['label' => 'Chamber Temp', 'kind' => 'int', 'min' => 0, 'max' => 65, 'scope' => 'filament', 'bambu' => 'chamber_temperatures'],
        'filament_shrink' => ['label' => 'Filament Shrinkage', 'kind' => 'percent', 'min' => 90, 'max' => 110, 'scope' => 'filament', 'bambu' => 'filament_shrink'],
    ];
}

/** Format a float the way Bambu Studio writes it: at least one decimal, no trailing zeros beyond that. */
function cad_3mf_fmt_float(float $v, int $decimals = 2): string {
    $s = number_format($v, $decimals, '.', '');
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return $s === '-0.0' ? '0.0' : $s;
}

/** Format a percentage number without a trailing .0 (8 -> '8', 99.5 -> '99.5'). */
function cad_3mf_fmt_percent(float $v): string {
    $s = number_format($v, 2, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/**
 * Validate and normalise one override value.
 * @return array{ok:bool, value?:string, error?:string}
 */
function cad_3mf_normalize_setting(string $key, mixed $raw): array {
    $specs = cad_3mf_setting_specs();
    if (!isset($specs[$key])) {
        return ['ok' => false, 'error' => 'Unknown slicer setting: ' . $key . '.'];
    }
    $spec = $specs[$key];
    if (is_bool($raw) || is_array($raw) || is_object($raw) || $raw === null) {
        return ['ok' => false, 'error' => $spec['label'] . ' has an invalid value.'];
    }
    $v = trim((string)$raw);
    if ($v === '') {
        return ['ok' => false, 'error' => $spec['label'] . ' is empty.'];
    }
    if (strlen($v) > 32) {
        return ['ok' => false, 'error' => $spec['label'] . ' is too long.'];
    }
    switch ($spec['kind']) {
        case 'enum':
            $e = strtolower($v);
            if (!in_array($e, $spec['values'], true)) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be one of: ' . implode(', ', $spec['values']) . '.'];
            }
            return ['ok' => true, 'value' => $e];
        case 'int':
            if (!preg_match('/^[+-]?\d+$/', $v)) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be a whole number.'];
            }
            $n = (int)$v;
            if ($n < $spec['min'] || $n > $spec['max']) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be between ' . $spec['min'] . ' and ' . $spec['max'] . '.'];
            }
            return ['ok' => true, 'value' => (string)$n];
        case 'float':
            $v = str_replace(',', '.', $v);
            if (!preg_match('/^\d*\.?\d+$/', $v)) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be a number.'];
            }
            $f = (float)$v;
            if ($f < $spec['min'] || $f > $spec['max']) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be between ' . cad_3mf_fmt_float((float)$spec['min']) . ' and ' . cad_3mf_fmt_float((float)$spec['max']) . '.'];
            }
            return ['ok' => true, 'value' => cad_3mf_fmt_float($f)];
        case 'percent':
            $p = rtrim($v, '% ');
            $p = str_replace(',', '.', $p);
            if (!preg_match('/^\d*\.?\d+$/', $p)) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be a percentage.'];
            }
            $f = (float)$p;
            if ($f < $spec['min'] || $f > $spec['max']) {
                return ['ok' => false, 'error' => $spec['label'] . ' must be between ' . $spec['min'] . '% and ' . $spec['max'] . '%.'];
            }
            return ['ok' => true, 'value' => cad_3mf_fmt_percent($f) . '%'];
    }
    return ['ok' => false, 'error' => 'Unsupported setting type.'];
}

/**
 * Resolve a preset plus overrides into the template path and final settings.
 *
 * @param string $presetId preset id, or '' for the default preset
 * @param array<string,mixed> $overrides user overrides (empty strings are ignored)
 * @return array{ok:bool, error?:string, preset?:string, label?:string, template?:string, settings?:array<string,string>, overridden?:list<string>}
 */
function cad_3mf_resolve_settings(string $presetId, array $overrides = []): array {
    $presets = cad_3mf_presets();
    $presetId = trim($presetId);
    if ($presetId === '') {
        $presetId = CAD_3MF_DEFAULT_PRESET;
    }
    if (!isset($presets[$presetId])) {
        return ['ok' => false, 'error' => 'Unknown .3mf preset: ' . $presetId . '.'];
    }
    $preset = $presets[$presetId];
    $template = CAD_3MF_TEMPLATE_DIR . '/' . $preset['template'];
    if (!is_file($template)) {
        return ['ok' => false, 'error' => 'The Bambu Studio template for ' . $preset['label'] . ' is missing (' . $preset['template'] . ').'];
    }
    $settings = [];
    foreach ($preset['settings'] as $k => $v) {
        $n = cad_3mf_normalize_setting($k, $v);
        if (!$n['ok']) {
            return ['ok' => false, 'error' => 'Preset ' . $presetId . ' is invalid: ' . $n['error']];
        }
        $settings[$k] = $n['value'];
    }
    $specs = cad_3mf_setting_specs();
    $changed = [];
    foreach ($overrides as $k => $raw) {
        $k = (string)$k;
        if (!isset($specs[$k])) {
            return ['ok' => false, 'error' => 'Unknown slicer setting: ' . $k . '.'];
        }
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            continue;
        }
        $n = cad_3mf_normalize_setting($k, $raw);
        if (!$n['ok']) {
            return ['ok' => false, 'error' => $n['error']];
        }
        if ($n['value'] !== $settings[$k]) {
            $changed[] = $k;
        }
        $settings[$k] = $n['value'];
    }
    return [
        'ok' => true,
        'preset' => $presetId,
        'label' => $preset['label'],
        'template' => $template,
        'settings' => $settings,
        'overridden' => $changed,
    ];
}

/** Presets shaped for the browser dialog (id, label, summary, template, settings). */
function cad_3mf_presets_for_ui(): array {
    $out = [];
    foreach (cad_3mf_presets() as $id => $p) {
        $r = cad_3mf_resolve_settings($id);
        $out[] = [
            'id' => $id,
            'label' => $p['label'],
            'summary' => $p['summary'],
            'template' => $p['template'],
            'settings' => $r['ok'] ? $r['settings'] : $p['settings'],
        ];
    }
    return $out;
}

/**
 * Per-file print settings from project.json.
 *
 * "file_settings": {
 *   "part.json": {"gridfinity_base": true},
 *   "part.sc":   {"gridfinity_base": true, "brim": true}
 * }
 *
 * Only files explicitly marked gridfinity_base print without a brim.
 * Per-file "brim": true records the user's choice to keep the preset brim.
 * Files that are not listed use the preset brim.
 */
function cad_3mf_project_file_settings(string $slug): array {
    if (!defined('CAD_DESIGNS') || !preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $slug)) {
        return [];
    }
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (!is_file($path)) {
        return [];
    }
    $doc = json_decode((string)file_get_contents($path), true);
    if (!is_array($doc) || !is_array($doc['file_settings'] ?? null)) {
        return [];
    }
    return $doc['file_settings'];
}

/** Whether one design ($rel is relative to designs/, e.g. slug/part.json) prints without a brim. */
function cad_3mf_file_no_brim(string $slug, array $design, array $fileSettings): bool {
    $rel = (string)($design['rel'] ?? '');
    if (array_key_exists('gridfinity_base', $design)) {
        return $design['gridfinity_base'] === true;
    }
    if (!str_starts_with($rel, $slug . '/')) {
        return false;
    }
    $file = substr($rel, strlen($slug) + 1);
    $cfg = $fileSettings[$file] ?? null;
    return is_array($cfg) && ($cfg['gridfinity_base'] ?? null) === true && ($cfg['brim'] ?? null) !== true;
}

/** Saved files of a project that print without a brim by default. */
function cad_3mf_no_brim_files(string $slug): array {
    $settings = cad_3mf_project_file_settings($slug);
    $out = [];
    foreach (array_keys($settings) as $file) {
        $file = (string)$file;
        if (cad_3mf_file_no_brim($slug, ['rel' => $slug . '/' . $file], $settings)) {
            $out[] = $file;
        }
    }
    return $out;
}

/** Metadata for a newly generated Gridfinity part and its matching .sc copy. */
function cad_3mf_gridfinity_file_settings(string $dir, string $base, bool $brim): array {
    $cfg = ['gridfinity_base' => true];
    if ($brim) {
        $cfg['brim'] = true;
    }
    $out = [];
    foreach (['json', 'sc'] as $ext) {
        $file = $base . '.' . $ext;
        if ($ext === 'json' || is_file($dir . '/' . $file)) {
            $out[$file] = $cfg;
        }
    }
    return $out;
}

/**
 * Read the .3MF dialog's request-level brim override.
 * The current dialog always sends a marker and a separate checkbox, because its
 * slicer fields show the preset brim used by the non-Gridfinity parts.
 * Scripted callers can still enable the brim with explicit brim slicer settings.
 */
function cad_3mf_dialog_brim_override(array $post): ?bool {
    if (($post['brim_mode'] ?? null) === 'per-object') {
        return ($post['print_brim'] ?? null) === '1' ? true : null;
    }
    if (($post['print_brim'] ?? null) === '1') {
        return true;
    }
    $ov = isset($post['overrides']) && is_array($post['overrides']) ? $post['overrides'] : [];
    foreach (['brim_type', 'brim_width'] as $k) {
        if (!array_key_exists($k, $ov) && isset($post[$k]) && is_string($post[$k])) {
            $ov[$k] = $post[$k];
        }
    }
    $type = is_string($ov['brim_type'] ?? null) ? strtolower(trim($ov['brim_type'])) : '';
    $width = $ov['brim_width'] ?? null;
    if (is_string($width)) {
        $width = str_replace(',', '.', trim($width));
    }
    if ($type !== '') {
        return in_array($type, ['outer_only', 'auto_brim', 'outer_and_inner'], true) ? true : null;
    }
    if (is_numeric($width) && (float)$width > 0) {
        return true;
    }
    return null;
}

/** Gridfinity generator form: brim is off unless the user ticks the checkbox. */
function cad_3mf_gridfinity_brim_enabled(array $in): bool {
    return ($in['print_brim'] ?? null) === '1';
}


/**
 * "Fuzzy skin (sides only)" generator option, off by default.
 * Stored as print_fuzzy_skin in the saved generator parameters so a restored form keeps it.
 */
function cad_fuzzy_skin_enabled(array $in): bool {
    $v = $in['print_fuzzy_skin'] ?? null;
    if (is_array($v)) {
        $v = end($v);
    }
    if (is_bool($v)) {
        return $v;
    }
    return is_string($v) && $v === '1' || is_int($v) && $v === 1;
}

function cad_fuzzy_skin_field(array $in): string {
    return '<label class="check"><input type="hidden" name="print_fuzzy_skin" value="0"><input type="checkbox" name="print_fuzzy_skin" value="1"'
        . (cad_fuzzy_skin_enabled($in) ? ' checked' : '')
        . '> Fuzzy skin (sides only)</label><span class="small muted">Fuzzy texture on outside walls; Gridfinity feet stay smooth so they still fit.</span>';
}

/** Add the saved fuzzy-skin choice to generator parameters. */
function cad_fuzzy_skin_params(array $params, array $post): array {
    $params['print_fuzzy_skin'] = cad_fuzzy_skin_enabled($post);
    return $params;
}

function cad_3mf_gridfinity_brim_field(array $in): string {
    return '<label class="check"><input type="hidden" name="print_brim" value="0"><input type="checkbox" name="print_brim" value="1"'
        . (cad_3mf_gridfinity_brim_enabled($in) ? ' checked' : '')
        . '> Add the print preset\'s brim to Gridfinity parts in the .3MF (off by default)</label>';
}

/**
 * Support generation for a saved project.
 * project.json "print_supports": true turns support generation on in every .3mf
 * the project builds, so regenerating the print file keeps supports enabled.
 * Used for parts with flat ceilings above the bed, such as the Packout baseplate
 * tiles whose 19 mm underside rail channels are roofed at the 6.25 mm riser top.
 *
 * The values are written as modified process settings (listed in
 * different_settings_to_system) on top of the chosen preset, so the Bambu process
 * name and inherits_group stay the same.
 */
function cad_3mf_support_settings(): array {
    return [
        'enable_support' => '1',
        // tree(auto) in the Tree Hybrid style: normal grid support under the flat channel roofs, branches elsewhere.
        // (The "default" style resolves to Tree Organic for same-filament supports, which spaces contacts out.)
        'support_type' => 'tree(auto)',
        'support_style' => 'tree_hybrid',
        // Slope angle from horizontal; the channel roofs are flat (0 deg), the socket chamfers are 45 deg and stay unsupported.
        'support_threshold_angle' => '30',
        // Every overhang sits above open space down to the bed.
        'support_on_build_plate_only' => '1',
        // Same-filament ASA supports: 0.2 mm top gap releases cleanly.
        'support_top_z_distance' => '0.2',
        'support_interface_top_layers' => '2',
    ];
}

function cad_3mf_project_supports(string $slug): bool {
    if (!defined('CAD_DESIGNS') || !preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $slug)) {
        return false;
    }
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (!is_file($path)) {
        return false;
    }
    $doc = json_decode((string)file_get_contents($path), true);
    return is_array($doc) && ($doc['print_supports'] ?? null) === true;
}

/**
 * Generator-specific process overrides, applied on top of whichever preset is chosen.
 * Shipping brackets print with the lettering face down: the exposed top surface is
 * concentric, while the bottom (lettering) face keeps the monotonic pattern for adhesion.
 * These are written as modified process settings without changing the base presets.
 */
function cad_3mf_generator_surface_settings(string $slug, ?string $generator = null): array {
    if ($generator === null) {
        $generator = '';
        if (defined('CAD_DESIGNS') && preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $slug)) {
            $path = CAD_DESIGNS . '/' . $slug . '/project.json';
            if (is_file($path)) {
                $doc = json_decode((string)file_get_contents($path), true);
                if (is_array($doc) && is_array($doc['generator'] ?? null)) {
                    $generator = (string)($doc['generator']['name'] ?? '');
                }
            }
        }
    }
    if ($generator === 'bracket-generator') {
        return [
            'top_surface_pattern' => 'concentric',
            'bottom_surface_pattern' => 'monotonic',
        ];
    }
    return [];
}

/**
 * Print orientation default for a saved project.
 * project.json "print_flip_z": true rotates the 3MF mesh 180 deg around X so
 * the design's top face (z = H) sits flat on the build plate (z = 0).
 * Shipping brackets default to true so their debossed label face prints down
 * against the build plate; STL and source designs stay in design orientation.
 */
function cad_3mf_project_flip_z(string $slug): bool {
    if (!defined('CAD_DESIGNS') || !preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/', $slug)) {
        return false;
    }
    $path = CAD_DESIGNS . '/' . $slug . '/project.json';
    if (!is_file($path)) {
        return false;
    }
    $doc = json_decode((string)file_get_contents($path), true);
    if (!is_array($doc)) {
        return false;
    }
    if (isset($doc['print_flip_z']) && is_bool($doc['print_flip_z'])) {
        return $doc['print_flip_z'];
    }
    $generator = is_array($doc['generator'] ?? null) ? (string)($doc['generator']['name'] ?? '') : '';
    return $generator === 'bracket-generator';
}

/**
 * Generator material choice. ASA (the default) leaves the chosen preset as it is;
 * PETG maps the fast and heavy ASA presets to their PETG counterparts.
 */
function cad_print_petg_map(): array {
    return [
        'x2d-08-asa-fast' => 'x2d-08-petg-fast',
        'x2d-08-asa-heavy' => 'x2d-08-petg-heavy',
        // No separate PETG draft preset: use the nearest strength.
        'x2d-08-asa-draft' => 'x2d-08-petg-fast',
        'x2d-04-asa-detail' => 'x2d-04-petg-detail',
        'x2d-06-asa-fast' => 'x2d-06-petg-fast',
        'x2d-06-asa-heavy' => 'x2d-06-petg-heavy',
    ];
}

function cad_print_preset_is_petg(string $presetId): bool {
    $p = cad_3mf_presets()[$presetId] ?? [];
    return ($p['filament_settings']['filament_type'][0] ?? '') === 'PETG';
}

/** Apply the generator's material choice to an already validated preset id. */
function cad_print_material_preset(array $in, string $presetId): string {
    if (($in['print_material'] ?? null) === 'petg') {
        return cad_print_petg_map()[$presetId] ?? $presetId;
    }
    return $presetId;
}

function cad_print_material_field(array $in, string $printId): string {
    $petg = ($in['print_material'] ?? null) === 'petg' || cad_print_preset_is_petg($printId);
    $petgs = [];
    foreach (cad_3mf_presets() as $id => $p) {
        if (cad_print_preset_is_petg($id)) {
            $petgs[] = $id;
        }
    }
    $flags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;
    $map = json_encode(cad_print_petg_map(), $flags);
    $list = json_encode($petgs, $flags);
    $h = '<label>Material<select name="print_material" id="gen-print-material">'
        . '<option value="asa"' . ($petg ? '' : ' selected') . '>ASA (default)</option>'
        . '<option value="petg"' . ($petg ? ' selected' : '') . '>PETG (Bambu PETG HF)</option>'
        . '</select></label>';
    $h .= '<script>(function(){
  function init(){
    var m=document.getElementById("gen-print-material");
    if(!m)return;
    var f=m.closest("form");
    var p=f?f.elements.namedItem("print_preset"):null;
    if(!p)return;
    var map=' . $map . ', petg=' . $list . ';
    var toAsa={"x2d-08-petg-fast":"x2d-08-asa-fast","x2d-08-petg-heavy":"x2d-08-asa-heavy","x2d-08-petg-light":"x2d-08-asa-heavy","x2d-08-petg-airtight":"x2d-08-asa-heavy","x2d-06-petg-fast":"x2d-06-asa-fast","x2d-06-petg-heavy":"x2d-06-asa-heavy","x2d-04-petg-detail":"x2d-04-asa-detail"};
    m.addEventListener("change",function(){
      if(m.value==="petg"&&Object.prototype.hasOwnProperty.call(map,p.value))p.value=map[p.value];
      else if(m.value==="asa"&&Object.prototype.hasOwnProperty.call(toAsa,p.value))p.value=toAsa[p.value];
    });
    p.addEventListener("change",function(){
      m.value=petg.indexOf(p.value)>=0?"petg":"asa";
    });
  }
  if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init);else init();
})();</script>';
    return $h;
}

/** Whether this generator result should be recorded and named as PETG. */
function cad_print_material_new_petg(string $presetId): bool {
    if (!cad_print_preset_is_petg($presetId)) {
        return false;
    }
    return in_array($presetId, ['x2d-08-petg-fast', 'x2d-08-petg-heavy', 'x2d-06-petg-fast', 'x2d-06-petg-heavy', 'x2d-04-petg-detail'], true)
        || ($_POST['print_material'] ?? null) === 'petg';
}

/** PETG print filename. ASA keeps the existing filename exactly. */
function cad_print_material_filename(string $base, string $presetId): string {
    if (cad_print_material_new_petg($presetId)) {
        if (preg_match('/-asa$/i', $base)) {
            return (string)preg_replace('/-asa$/i', '-petg', $base) . '.3mf';
        }
        return $base . '-petg.3mf';
    }
    return $base . '.3mf';
}

/** Record the actual print material on a newly saved generator project. */
function cad_print_material_save(string $slug, string $dir, string $base, string $presetId): void {
    cad_print_material_save_name($slug, $dir, $base, $presetId);
    if (!function_exists('cad_nozzle_setups')) {
        return;
    }
    $name = cad_print_material_filename($base, $presetId);
    $src = $dir . '/print-files/' . $name;
    if (!is_file($src)) {
        return;
    }
    $g = cad_project_meta($slug)['generator'] ?? [];
    $saved = is_array($g) ? cad_nozzle_valid($g['nozzle'] ?? null) : '';
    $setup = $saved !== '' ? $saved : cad_nozzle_generator_request($_POST['nozzle'] ?? null);

    // Apply the selected nozzle to this newly saved file, as a direct generator download does.
    if (!cad_nozzle_is_default($setup)) {
        $info = cad_print_info_format(cad_print_info_extract($src));
        if ($info['setup'] !== $setup) {
            $tmp = $src . '.nozzle.tmp';
            $res = cad_nozzle_rewrite_zip($src, $tmp, $setup);
            if (!$res['ok']) {
                @unlink($tmp);
                throw new RuntimeException('Could not apply the selected nozzle to the saved print file: ' . ($res['error'] ?? 'unknown error'));
            }
            $mode = fileperms($src);
            if ($mode !== false) @chmod($tmp, $mode & 0777);
            if (!rename($tmp, $src)) {
                @unlink($tmp);
                throw new RuntimeException('Could not write the saved print file.');
            }
        }
    }
    $newName = cad_nozzle_download_name($name, $setup);
    if ($newName !== $name) {
        if (!cad_3mf_name_ok($newName)) {
            $suffix = cad_nozzle_setups()[$setup]['suffix'];
            $stem = (string)preg_replace('/\.3mf$/i', '', $name);
            $newName = substr($stem, 0, 121 - strlen($suffix)) . $suffix . '.3mf';
        }
        if (!rename($src, $dir . '/print-files/' . $newName)) {
            throw new RuntimeException('Could not rename the saved print file for its nozzle.');
        }
    }
}

function cad_print_material_save_name(string $slug, string $dir, string $base, string $presetId): void {
    if (!cad_print_material_new_petg($presetId)) {
        return;
    }
    $meta = cad_project_meta($slug);
    $meta['material'] = 'PETG';
    $tags = is_array($meta['tags'] ?? null) ? $meta['tags'] : [];
    $tags = in_array('asa', $tags, true)
        ? array_map(static fn($t) => $t === 'asa' ? 'petg' : $t, $tags)
        : array_merge($tags, ['petg']);
    $meta['tags'] = array_values(array_unique($tags));
    if (isset($meta['generator']) && is_array($meta['generator'])) {
        $meta['generator']['print_material'] = 'petg';
    }
    $name = cad_print_material_filename($base, $presetId);
    if ($name !== $base . '.3mf' && is_file($dir . '/print-files/' . $base . '.3mf')) {
        if (!rename($dir . '/print-files/' . $base . '.3mf', $dir . '/print-files/' . $name)) {
            throw new RuntimeException('Could not rename the saved PETG print file.');
        }
    }
    cad_project_meta_write($slug, $meta);
}

function cad_print_generator_routes(): array {
    return [
        'gridfinity-bin' => '/bin',
        'gridfinity-base' => '/gridfinity-base',
        'bit-holder' => '/bit-holder',
        'tool-holder' => '/tool-holder',
        'drill-index' => '/drill-index',
        'loto-placard' => '/loto-placard',
        'gridfinity-plate' => '/gridfinity-plate',
        'tool-outline' => '/tool-outline',
        'bracket-generator' => '/brackets',
    ];
}

/** URL to reopen a saved generator project in its generator, or null if not recoverable. */
function cad_print_generator_url(string $slug, ?array $meta = null): ?string {
    $meta = $meta ?? cad_project_meta($slug);
    $g = $meta['generator'] ?? null;
    if (!is_array($g)) {
        return null;
    }
    $routes = cad_print_generator_routes();
    $name = (string)($g['name'] ?? '');
    if (!isset($routes[$name])) {
        return null;
    }
    $params = $g['parameters'] ?? null;
    if (!is_array($params) || !$params) {
        return null;
    }
    return cad_url($routes[$name] . '?from_project=' . rawurlencode($slug));
}

/** Load a saved generator project's parameters for /generator?from_project=slug. */
function cad_print_restore_project(string $path, array $user): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !isset($_GET['from_project'])) {
        return;
    }
    $slug = $_GET['from_project'];
    if (is_string($slug) && function_exists('cad_gensave_remember_source')) {
        cad_gensave_remember_source($slug);
    }
    if (!is_string($slug) || !cad_can_view_project($slug, $user)) {
        cad_access_not_found();
    }
    $meta = cad_project_meta($slug);
    $g = $meta['generator'] ?? null;
    $routes = cad_print_generator_routes();
    if (!is_array($g) || ($routes[(string)($g['name'] ?? '')] ?? null) !== $path
        || !is_array($g['parameters'] ?? null) || !$g['parameters']) {
        cad_access_not_found();
    }
    $in = $g['parameters'];
    if (($g['name'] ?? '') === 'bracket-generator' && isset($g['preset'])) {
        $in['preset'] = $g['preset'];
    }
    foreach ($in as $k => $v) {
        if (is_bool($v)) {
            $in[$k] = $v ? '1' : '0';
        }
    }
    $fallback = $path === '/brackets' ? 'x2d-08-asa-heavy' : CAD_3MF_DEFAULT_PRESET;
    $preset = is_string($g['print_preset'] ?? null) ? $g['print_preset'] : $fallback;
    $in['print_preset'] = $preset;
    $in['print_material'] = (($g['print_material'] ?? '') === 'petg' || cad_print_preset_is_petg($preset)) ? 'petg' : 'asa';
    $nozzle = is_string($g['nozzle'] ?? null) ? $g['nozzle'] : (is_string($in['nozzle'] ?? null) ? $in['nozzle'] : '');
    if ($nozzle === '') {
        // Older projects without a saved nozzle used the previous generator default.
        $nozzle = cad_print_preset_nozzle($preset) === '0.6' ? '06hf' : '08hf';
    }
    $in['nozzle'] = $nozzle;
    foreach (cad_3mf_project_file_settings($slug) as $cfg) {
        if (is_array($cfg) && ($cfg['brim'] ?? false) === true) {
            $in['print_brim'] = '1';
        }
    }
    $_GET = $in;
}

/**
 * Native 0.6 mm nozzle presets. A generator can ask for a 0.6 mm nozzle setup;
 * the matching native preset is then built instead of scaling a 0.8 mm file.
 */
function cad_print_06_map(): array {
    return [
        'x2d-08-asa-fast' => 'x2d-06-asa-fast',
        'x2d-08-asa-heavy' => 'x2d-06-asa-heavy',
        'x2d-08-petg-fast' => 'x2d-06-petg-fast',
        'x2d-08-petg-heavy' => 'x2d-06-petg-heavy',
        'x2d-06-asa-fast' => 'x2d-06-asa-fast',
        'x2d-06-asa-heavy' => 'x2d-06-asa-heavy',
        'x2d-06-petg-fast' => 'x2d-06-petg-fast',
        'x2d-06-petg-heavy' => 'x2d-06-petg-heavy',
        'x2d-08-pla-fast' => 'x2d-06-pla-fast',
        'x2d-06-pla-fast' => 'x2d-06-pla-fast',
    ];
}

function cad_print_preset_nozzle(string $presetId): string {
    $p = cad_3mf_presets()[$presetId] ?? [];
    return (string)($p['nozzle_diameter'] ?? '0.8');
}

/** Map a preset to its native 0.6 mm counterpart when the chosen nozzle setup is 0.6 mm. */
function cad_print_nozzle_preset(array $in, string $presetId): string {
    $setup = function_exists('cad_nozzle_request') ? cad_nozzle_request($in['nozzle'] ?? null) : '08hf';
    $dia = function_exists('cad_nozzle_setups') ? (string)(cad_nozzle_setups()[$setup]['diameter'] ?? '0.8') : '0.8';
    if ($dia !== '0.6') {
        return $presetId;
    }
    return cad_print_06_map()[$presetId] ?? $presetId;
}

/** Default preset for a generator, following the selected nozzle. */
function cad_print_generator_default_preset(array $in, bool $heavy = false): string {
    $setup = function_exists('cad_nozzle_generator_request')
        ? cad_nozzle_generator_request($in['nozzle'] ?? null) : '06hf';
    $dia = function_exists('cad_nozzle_setups')
        ? (string)(cad_nozzle_setups()[$setup]['diameter'] ?? '0.8') : '0.6';
    return 'x2d-' . ($dia === '0.6' ? '06' : '08') . '-asa-' . ($heavy ? 'heavy' : 'fast');
}

/** Generator preset after the material choice and the nozzle choice. */
function cad_print_generator_preset(array $in, string $presetId): string {
    $in['nozzle'] = function_exists('cad_nozzle_generator_request')
        ? cad_nozzle_generator_request($in['nozzle'] ?? null) : '06hf';
    return cad_print_nozzle_preset($in, cad_print_material_preset($in, $presetId));
}

/**
 * Project dialog: when a 0.6 mm nozzle setup is chosen and the selected preset has a
 * native 0.6 mm counterpart, switch to it. Overrides that still equal the originally
 * selected preset are dropped so the native preset's own values apply; overrides the
 * user actually changed are kept.
 * @return array{0:string,1:array<string,mixed>}
 */
function cad_print_nozzle_dialog(array $in, string $presetId, array $overrides): array {
    $base = trim($presetId) === '' ? CAD_3MF_DEFAULT_PRESET : trim($presetId);
    $mapped = cad_print_nozzle_preset($in, $base);
    if ($mapped === $base) {
        return [$presetId, $overrides];
    }
    $src = cad_3mf_resolve_settings($base);
    if ($src['ok']) {
        foreach ($overrides as $k => $v) {
            if (!is_scalar($v) || !isset($src['settings'][$k])) {
                continue;
            }
            $n = cad_3mf_normalize_setting((string)$k, $v);
            if ($n['ok'] && (string)$n['value'] === (string)$src['settings'][$k]) {
                unset($overrides[$k]);
            }
        }
    }
    return [$mapped, $overrides];
}

