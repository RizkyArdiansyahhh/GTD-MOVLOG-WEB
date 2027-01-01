<?php

return [
    'internal' => [
        'session_created'               => 'Sesi pengiriman baru :assignment_no telah dibuat.',
        'session_assigned'              => 'Anda ditugaskan sebagai PIC pada sesi :assignment_no.',
        'session_assigned_single_stage' => 'Anda ditugaskan pada Tahap :sequence (:stage_name) untuk sesi :assignment_no.',
        'session_assigned_multi_stage'  => 'Anda ditugaskan pada :count tahap (:stage_summary) untuk sesi :assignment_no.',
        'session_updated'               => 'Tahap :completed_stage selesai. Sesi :assignment_no berlanjut ke :next_stage.',
        'session_updated_pic'               => 'Tahap :next_stage pada sesi #:assignment_no siap Anda kerjakan.',
        'session_unassigned'                => 'Penugasan Anda pada sesi #:assignment_no telah dicabut.',
        'session_unassigned_single_stage'   => 'Penugasan Anda pada Tahap :sequence (:stage_name) sesi #:assignment_no telah dicabut.',
        'session_unassigned_multi_stage'    => 'Penugasan Anda pada :count tahap (:stage_summary) sesi #:assignment_no telah dicabut.',
        'session_unassigned_stage_fallback' => 'Penugasan Anda pada salah satu tahap sesi #:assignment_no telah dicabut.',
        'session_completed'                 => 'Sesi :assignment_no telah selesai dan diterima di :destination.',
    ],
    'push' => [
        'session_unassigned_title' => 'Penugasan Dicabut',
    ],
    'customer' => [
        'session_updated_with_next' => 'Kargo :assignment_no selesai di :checkpoint_name, kini di :next_checkpoint_name.',
        'session_updated_only'      => 'Kargo :assignment_no selesai di :checkpoint_name.',
        'session_completed'         => 'Pengiriman :assignment_no telah selesai dan diterima di :destination.',
    ],
    'fallback' => [
        'transit_checkpoint' => 'Pos Transit',
        'next_stage'         => 'Tahap Berikutnya',
        'destination'        => 'tujuan',
    ],
];
