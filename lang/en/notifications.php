<?php

return [
    'internal' => [
        'session_created' => 'New shipping session #:assignment_no has been created.',
        'session_assigned' => 'You have been assigned as PIC on session #:assignment_no.',
        'session_updated' => 'Session #:assignment_no moved to stage :next_stage.',
        'session_completed' => 'Session #:assignment_no has been completed and received at :destination.',
    ],
    'customer' => [
        'session_updated_with_next' => 'Cargo #:assignment_no has completed processing at :checkpoint_name and is now at :next_checkpoint_name.',
        'session_updated_only' => 'Cargo #:assignment_no has completed processing at :checkpoint_name.',
        'session_completed' => 'Shipment #:assignment_no has been completed and received at :destination.',
    ],
    'fallback' => [
        'transit_checkpoint' => 'Transit Checkpoint',
        'next_stage' => 'Next Stage',
        'destination' => 'destination',
    ],
];
