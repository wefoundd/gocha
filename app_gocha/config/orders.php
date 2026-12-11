<?php

/*
 * Orders and reservations (3-10). Design: docs/design/orders.md.
 */
return [
    // An unpaid order (draft or awaiting payment) holds its stock or slot this
    // long, then `gocha:orders-expire` closes it and gives them back.
    'payment_window_minutes' => (int) env('GOCHA_ORDER_PAYMENT_WINDOW_MINUTES', 15),

    // The one payments switch. 3-11: the Pay button on order and reservation
    // cards (off: "Payments are coming soon"). 3-14: the Stripe endpoints,
    // the fee and the charges_enabled gate (config/payments.php).
    // Published in /api/meta as `payments.enabled`. Nothing on the client can
    // mark an order paid either way.
    'payments_enabled' => (bool) env('GOCHA_PAYMENTS_ENABLED', false),

    // Creating orders and reservations, per customer per minute.
    'create_per_minute' => (int) env('GOCHA_ORDER_CREATE_PER_MINUTE', 10),

    // Unpaid orders one customer may hold at once (each holds stock), and
    // reservation requests still waiting for the business.
    'max_open_unpaid_per_customer' => 5,
    'max_pending_reservations_per_customer' => 5,

    'limits' => [
        'max_lines' => 50,
        'max_quantity' => 99,
        'address_max' => 300,
        'note_max' => 500,
        'reason_max' => 300,
    ],

    'reservations' => [
        // Bookings of one service that may overlap in time. No per-business
        // setting exists yet; CommerceService::slotCapacity is the one place to add it.
        'capacity_per_service' => (int) env('GOCHA_RESERVATION_CAPACITY', 1),
        // PLAN Q12, not answered yet. `none`: reservations are free requests.
        // `full`: a priced service is paid in full when it is requested, through
        // a linked order. A service priced 0 is always `none`.
        'payment' => env('GOCHA_RESERVATION_PAYMENT', 'none'),
        'max_party_size' => 50,
        'max_advance_days' => 365,
    ],
];
