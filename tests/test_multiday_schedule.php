<?php

require_once __DIR__ . '/../includes/booking_schedule.php';
require_once __DIR__ . '/../includes/classes/AppointmentValidator.php';
require_once __DIR__ . '/../includes/classes/QuotationRequestService.php';
require_once __DIR__ . '/../includes/worker_calendar_events.php';

$statuses = ['pending', 'accepted', 'in_progress', 'completed', 'cancelled'];
$sessions = [];
foreach ($statuses as $index => $status) {
    $sessions[] = [
        'session_number' => $index + 1,
        'work_date' => date('Y-m-d', strtotime('2026-12-15 +' . $index . ' days')),
        'start_time' => '08:00:00',
        'end_time' => '09:00:00',
        'duration_minutes' => 60,
        'status' => $status,
    ];
}

$scheduleHtml = renderBookingMultiDaySchedule(
    ['id' => 42, 'status' => 'accepted'],
    ['total_days' => 5, 'total_minutes' => 300, 'sessions' => $sessions]
);

foreach ([
    'Multi-Day Project',
    '5-Day Project',
    '5.0 Total Hours',
    'Completed 1 of 5 Days',
    'Day 1',
    'Tue, Dec 15, 2026',
    '8:00 AM',
    '9:00 AM',
    '1.0 hrs',
    'Pending',
    'Accepted',
    'In Progress',
    'Completed',
    'Cancelled',
] as $expected) {
    if (strpos($scheduleHtml, $expected) === false) {
        fwrite(fopen('php://stderr', 'w'), "Missing multi-day schedule output: {$expected}\n");
        exit(1);
    }
}

$singleDayHtml = renderBookingMultiDaySchedule(
    ['id' => 43, 'total_days' => 1],
    ['total_days' => 1, 'total_minutes' => 60, 'sessions' => []]
);
if ($singleDayHtml !== '') {
    fwrite(fopen('php://stderr', 'w'), "Single-day bookings must not render a multi-day breakdown.\n");
    exit(1);
}

$normalizedSessions = AppointmentValidator::normalizeMultiDaySessions([
    ['work_date' => '2026-12-15', 'start_time' => '08:00', 'end_time' => '20:00'],
    ['work_date' => '2026-12-13', 'start_time' => '09:30', 'end_time' => '10:30'],
], strtotime('2026-12-01 08:00:00'));
if (count($normalizedSessions) !== 2
    || $normalizedSessions[0]['work_date'] !== '2026-12-13'
    || $normalizedSessions[0]['session_number'] !== 1
    || $normalizedSessions[1]['duration_minutes'] !== 720) {
    fwrite(STDERR, "Multi-day sessions must be sorted, numbered, and allow daily durations up to 12 hours.\n");
    exit(1);
}

$invalidSchedules = [
    [
        ['work_date' => '2026-12-13', 'start_time' => '08:00', 'end_time' => '09:00'],
        ['work_date' => '2026-12-13', 'start_time' => '10:00', 'end_time' => '11:00'],
    ],
    [
        ['work_date' => '2026-12-13', 'start_time' => '08:15', 'end_time' => '09:15'],
        ['work_date' => '2026-12-14', 'start_time' => '08:00', 'end_time' => '09:00'],
    ],
    [
        ['work_date' => '2026-12-13', 'start_time' => '08:00', 'end_time' => '08:30'],
        ['work_date' => '2026-12-14', 'start_time' => '08:00', 'end_time' => '09:00'],
    ],
    [
        ['work_date' => '2026-12-01', 'start_time' => '08:00', 'end_time' => '09:00'],
        ['work_date' => '2026-12-14', 'start_time' => '08:00', 'end_time' => '09:00'],
    ],
];
foreach ($invalidSchedules as $invalidSchedule) {
    try {
        AppointmentValidator::normalizeMultiDaySessions($invalidSchedule, strtotime('2026-12-01 08:00:00'));
        fwrite(STDERR, "Invalid multi-day schedule was accepted.\n");
        exit(1);
    } catch (InvalidArgumentException $exception) {
    }
}

$quotationHtml = '';
$quotationBooking = ['id' => 42, 'total_days' => 3, 'total_minutes' => 180];
$quotationSchedule = [
    'total_days' => 3,
    'total_minutes' => 180,
    'sessions' => array_slice($sessions, 0, 3),
];
$quotation = [
    'services' => [[
        'service_id' => 501,
        'service_name_snapshot' => 'Faucet repair',
        'quantity' => '1.000',
        'quantity_unit' => 'Job',
    ]],
    'items' => [
        ['service_id' => 501, 'item_type' => 'labor', 'pricing_method' => 'fixed', 'quantity' => '1.000', 'unit_amount' => '550.00', 'line_amount' => '550.00'],
        ['service_id' => 501, 'item_type' => 'material', 'description' => 'Replacement valve', 'quantity' => '1.000', 'unit_label' => 'pc', 'supplied_by' => 'worker'],
    ],
    'multi_day_material_staging' => 'phased',
    'multi_day_material_note' => 'Replacement parts arrive before their assigned work day.',
    'multi_day_milestones_json' => json_encode([
        '1' => 'Inspect the fixture and isolate water supply',
        '2' => 'Replace the valve and test the connection',
        '3' => 'Complete leak checks and customer walkthrough',
    ]),
    'multi_day_storage_note' => 'Tools leave the home after each visit; no items stay overnight.',
];
$quotationCatalogPrices = [501 => [
    'reference_price_lower' => '500.00',
    'reference_price_upper' => '700.00',
    'reference_price_unit' => 'Job',
]];
ob_start();
include __DIR__ . '/../includes/partials/multiday_quotation_context.php';
$quotationHtml = (string)ob_get_clean();
foreach ([
    '3-Day Project',
    'Tue, Dec 15, 2026',
    'Approved catalog range',
    '₱500.00–₱700.00 / Job',
    '₱550.00',
    'covers all 3 scheduled site visits',
    'Replacement valve',
    'Day-by-Day Work Milestones',
    'Day 3:',
    'Between-Day Tool and Material Storage',
    'no items stay overnight',
] as $expected) {
    if (strpos($quotationHtml, $expected) === false) {
        fwrite(STDERR, "Missing multi-day quotation output: {$expected}\n");
        exit(1);
    }
}

$expiry = QuotationRequestService::calculateOfferExpiry(
    '2026-12-14 09:00:00',
    '2026-12-20 08:00:00',
    '2026-12-15 08:00:00'
);
if ($expiry !== '2026-12-15 07:59:59') {
    fwrite(STDERR, "Multi-day offer expiration must end before the Day 1 start.\n");
    exit(1);
}
try {
    QuotationRequestService::calculateOfferExpiry(
        '2026-12-15 08:00:00',
        '2026-12-20 08:00:00',
        '2026-12-15 08:00:00'
    );
    fwrite(STDERR, "A quotation at or after Day 1 was not rejected.\n");
    exit(1);
} catch (DomainException $exception) {
}

$pricingService = new QuotationRequestService(new PDO('sqlite::memory:'));
$laborMethod = new ReflectionMethod(QuotationRequestService::class, 'laborLine');
$laborMethod->setAccessible(true);
$pricingServiceRow = [
    'service_id' => 501,
    'service_name_snapshot' => 'Faucet repair',
    'quantity_unit' => 'Job',
    'quantity' => '1.000',
    'reference_price_lower' => '500.00',
    'reference_price_upper' => '700.00',
];
try {
    $laborMethod->invoke($pricingService, $pricingServiceRow, '1.000', '1.000', [
        'method' => 'fixed',
        'amount' => '701.00',
        'scope_note' => 'Replace faucet and verify water flow',
    ]);
    fwrite(STDERR, "An out-of-range per-service labor amount was accepted.\n");
    exit(1);
} catch (ReflectionException $exception) {
    throw $exception;
} catch (DomainException $exception) {
}

$calendarEvents = projectWorkerCalendarEvents(
    [
        ['id' => 42, 'booking_model' => 'specific_quote', 'total_days' => 3, 'scheduled_at' => '2026-12-15 08:00:00', 'status' => 'in_progress', 'cat_name' => 'Repair', 'customer_name' => 'Customer A', 'service_barangay' => 'Taculing'],
        ['id' => 43, 'booking_model' => 'legacy_hourly', 'total_days' => 1, 'scheduled_at' => '2026-12-16 09:00:00', 'duration_minutes' => 60, 'status' => 'accepted', 'cat_name' => 'Cleaning', 'customer_name' => 'Customer B'],
        ['id' => 44, 'booking_model' => 'specific_quote', 'total_days' => 2, 'scheduled_at' => '2026-12-17 08:00:00', 'status' => 'accepted', 'cat_name' => 'Painting', 'customer_name' => 'Customer C'],
    ],
    [
        42 => ['total_days' => 3, 'sessions' => [
            ['session_number' => 1, 'work_date' => '2026-12-15', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'status' => 'completed'],
            ['session_number' => 2, 'work_date' => '2026-12-18', 'start_time' => '09:30:00', 'end_time' => '12:00:00', 'status' => 'in_progress'],
            ['session_number' => 3, 'work_date' => '2026-12-22', 'start_time' => '08:30:00', 'end_time' => '10:00:00', 'status' => 'accepted'],
        ]],
        44 => ['total_days' => 2, 'sessions' => [
            ['session_number' => 1, 'work_date' => '2026-12-17', 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'cancelled'],
            ['session_number' => 2, 'work_date' => '2026-12-19', 'start_time' => '08:00:00', 'end_time' => '09:00:00', 'status' => 'accepted'],
        ]],
    ],
    [42 => ['Faucet repair', 'Valve replacement']],
    'https://fixitpro.test'
);
$multiDayEvents = array_values(array_filter($calendarEvents, static fn(array $event): bool => (int)$event['bookingId'] === 42));
if (count($multiDayEvents) !== 3
    || array_column($multiDayEvents, 'start') !== [
        '2026-12-15T08:00:00',
        '2026-12-18T09:30:00',
        '2026-12-22T08:30:00',
    ]
    || count($calendarEvents) !== 5
    || ($multiDayEvents[0]['dayLabel'] ?? '') !== 'Day 1 of 3'
    || ($multiDayEvents[1]['status'] ?? '') !== 'in_progress'
    || count(array_filter($calendarEvents, static fn(array $event): bool => (int)$event['bookingId'] === 44)) !== 1
    || ($calendarEvents[3]['status'] ?? '') !== 'accepted') {
    fwrite(STDERR, "Worker calendar projection must create one event per non-cancelled session and retain single-day events.\n");
    exit(1);
}

echo "PASS: multi-day schedules render required details and statuses; single-day output is unchanged.\n";
echo "PASS: multi-day session normalization and validation constraints.\n";
echo "PASS: multi-day quotations embed schedule, per-service price limits, logistics, and Day 1 expiry.\n";
echo "PASS: worker calendar projects every multi-day session without duplicating Day 1.\n";
