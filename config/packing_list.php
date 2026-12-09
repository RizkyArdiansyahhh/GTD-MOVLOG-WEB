<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Display Tolerance Percent
    |--------------------------------------------------------------------------
    | Percentage >= (100 - quantity_tolerance_percent) receives the
    | "Selesai (dalam toleransi)" display badge. Does not alter completion gates.
    */
    'quantity_tolerance_percent' => (float) env('QUANTITY_TOLERANCE_PERCENT', 0.5),

    /*
    |--------------------------------------------------------------------------
    | Quantity Source Field Mapping per Checkpoint Sequence
    |--------------------------------------------------------------------------
    | Defines the default action_key and quantity field_key per step (1-4).
    */
    'stage_quantity_fields' => [
        1 => [
            'action_key' => 'bongkar_mv',
            'field_key'  => 'jumlah_dipindah_sesi',
            'label'      => 'Dipindah ke Tongkang',
        ],
        2 => [
            'action_key' => 'discharge_port',
            'field_key'  => 'jumlah_didischarge_sesi',
            'label'      => 'Dibongkar di Pelabuhan',
        ],
        3 => [
            'action_key' => 'muat_barang',
            'field_key'  => 'quantity_moved',
            'label'      => 'Dimuat ke Truk',
        ],
        4 => [
            'action_key' => 'penerimaan_site',
            'field_key'  => 'jumlah_diterima',
            'label'      => 'Diterima di Site',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Units Classified as BULK (decimal weights/volumes)
    |--------------------------------------------------------------------------
    */
    'bulk_units' => ['TON', 'TONS', 'MT', 'METRIC TON', 'METRIC TONS', 'KG', 'KGS', 'M3', 'CBM', 'LITER', 'L'],

    /*
    |--------------------------------------------------------------------------
    | Canonical Unit Aliases (case-insensitive)
    |--------------------------------------------------------------------------
    | Used to match quantity_logs units against movement allocated_unit and
    | parent Tongkang allocated_unit (e.g. TON = MT = METRIC TON).
    */
    'unit_aliases' => [
        'TON'         => 'MT',
        'TONS'        => 'MT',
        'MT'          => 'MT',
        'METRIC TON'  => 'MT',
        'METRIC TONS' => 'MT',
        'UNIT'        => 'UNIT',
        'UNITS'       => 'UNIT',
        'PCS'         => 'PCS',
        'PC'          => 'PCS',
        'KG'          => 'KG',
        'KGS'         => 'KG',
        'M3'          => 'CBM',
        'CBM'         => 'CBM',
        'L'           => 'LITER',
        'LITER'       => 'LITER',
    ],
];
