<?php

return [
    'internal' => [
        'session_created' => 'Sesi pengiriman baru #:assignment_no telah dibuat.',
        'session_assigned' => 'Anda ditugaskan sebagai PIC pada sesi #:assignment_no.',
        'session_updated' => 'Sesi #:assignment_no berlanjut ke tahap :next_stage.',
        'session_completed' => 'Sesi #:assignment_no telah selesai dan diterima di :destination.',
    ],
    'customer' => [
        'session_updated_with_next' => 'Kargo #:assignment_no selesai di :checkpoint_name, kini di :next_checkpoint_name.',
        'session_updated_only' => 'Kargo #:assignment_no selesai di :checkpoint_name.',
        'session_completed' => 'Pengiriman #:assignment_no telah selesai dan diterima di :destination.',
    ],
    'fallback' => [
        'transit_checkpoint' => 'Pos Transit',
        'next_stage' => 'Tahap Berikutnya',
        'destination' => 'tujuan',
    ],
];
