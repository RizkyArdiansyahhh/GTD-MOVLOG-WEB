<?php

return [
    'internal' => [
        'session_created' => 'New shipping session #:assignment_no has been created.',
        'session_assigned' => 'You have been assigned as PIC on session #:assignment_no.',
        'session_updated'     => 'Session #:assignment_no moved to stage :next_stage.',
        'session_updated_pic'               => 'Stage :next_stage on session #:assignment_no is ready for you to work on.',
        'session_unassigned'                => 'Your assignment on session #:assignment_no has been revoked.',
        'session_unassigned_single_stage'   => 'Your assignment on Stage :sequence (:stage_name) of session #:assignment_no has been revoked.',
        'session_unassigned_multi_stage'    => 'Your assignment on :count stages (:stage_summary) of session #:assignment_no has been revoked.',
        'session_unassigned_stage_fallback' => 'Your assignment on a stage of session #:assignment_no has been revoked.',
        'session_completed'                 => 'Session #:assignment_no has been completed and received at :destination.',
    ],
    'push' => [
        'session_unassigned_title' => 'Assignment Revoked',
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
