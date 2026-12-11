<?php

function bookingLifecycleFingerprint(array $state): string {
    static $fields = [
        'status',
        'travel_auth_status',
        'travel_started_at',
        'started_at',
        'completed_at',
        'customer_arrival_confirmed_at',
        'worker_arrival_confirmed_at',
        'worker_arrival_method',
        'arrival_method',
        'arrived_at',
        'mutual_arrival_verified_at',
        'customer_safety_acknowledged_at',
        'worker_safety_acknowledged_at',
        'safety_verified_at',
        'work_started_at',
        'completion_status',
        'worker_completion_submitted_at',
        'customer_completion_confirmed_at',
        'customer_completion_disputed_at',
        'completion_verified_at',
        'settlement_status',
        'settlement_id',
        'payment_ack_status',
        'payment_ack_version',
        'cancellation_hold',
        'review_count',
        'updated_at',
    ];
    $snapshot = [];
    foreach ($fields as $field) {
        $snapshot[$field] = $state[$field] ?? null;
    }

    return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
