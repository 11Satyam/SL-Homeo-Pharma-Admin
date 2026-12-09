<?php

/*
| Field staff mobile app policy. Everything the business may want to tune
| without a code change lives here; defaults are the conservative choice.
*/
return [

    // Roles allowed to sign in to the field app.
    'roles' => ['staff'],

    // Business day boundaries ("today" on the dashboard, attendance date).
    'timezone' => env('FIELDAPP_TIMEZONE', env('APP_TIMEZONE', 'UTC')),

    // Bearer token lifetime; /auth/refresh rotates a still-valid token.
    'token_ttl_minutes' => (int) env('FIELDAPP_TOKEN_TTL_MINUTES', 60 * 24 * 7),

    'attendance' => [
        // off: ignore geofence | flag: record inside/outside | enforce: reject outside.
        'geofence_mode' => env('FIELDAPP_GEOFENCE_MODE', 'flag'),
        // Reject fixes coarser than this (metres) when enforcing; null = accept any.
        'max_accuracy_m' => env('FIELDAPP_MAX_ACCURACY_M') !== null ? (int) env('FIELDAPP_MAX_ACCURACY_M') : null,
        // When true, orders and collections require an open check-in today.
        'require_check_in' => (bool) env('FIELDAPP_REQUIRE_CHECK_IN', false),
        // Show a place name instead of raw coordinates (OpenStreetMap reverse geocoding, free, no key).
        'geocode' => (bool) env('FIELDAPP_GEOCODE', true),
        'geocode_url' => env('FIELDAPP_GEOCODE_URL', 'https://nominatim.openstreetmap.org/reverse'),
    ],

    'collections' => [
        // Methods that must carry a bank/UPI/cheque reference.
        'reference_required' => ['upi', 'bank_transfer', 'cheque'],
        // How far back a client-reported collection time may be.
        'max_backdate_days' => 7,
    ],

    'orders' => [
        // Highest discount % staff may give on a cart/order line. Default 100 = no business limit (only 0–100 is
        // checked); set FIELDAPP_MAX_DISCOUNT_PERCENT to cap it, 0 = discounts not allowed.
        'max_discount_percent' => (float) env('FIELDAPP_MAX_DISCOUNT_PERCENT', 100),
    ],

    'visits' => [
        // true: a doctor visit is refused without a GPS fix (location permission denied or no fix) — the app must ask
        // the user to turn location on. false: the visit is saved without coordinates and flagged "No GPS" in the Admin Panel.
        'require_location' => (bool) env('FIELDAPP_VISIT_REQUIRE_LOCATION', true),
        // Refuse fixes coarser than this many metres; null = accept any accuracy (it is still stored and shown).
        'max_accuracy_m' => env('FIELDAPP_VISIT_MAX_ACCURACY_M') !== null ? (int) env('FIELDAPP_VISIT_MAX_ACCURACY_M') : null,
        // Whether a photo must be attached to every visit.
        'photo_required' => (bool) env('FIELDAPP_VISIT_PHOTO_REQUIRED', false),
        'photo_disk' => 'local',
        'photo_max_kb' => 5120,
        // A second visit to the same doctor by the same person within this many minutes is treated as a double submit (409).
        'duplicate_window_minutes' => (int) env('FIELDAPP_VISIT_DUPLICATE_MINUTES', 10),
        // How far back a device-reported visit time may be (visits saved offline and sent later).
        'max_backdate_hours' => 48,
        'purposes' => ['Product detailing', 'Sample delivery', 'Order follow-up', 'Payment follow-up', 'Relationship visit', 'Other'],
    ],

    'expenses' => [
        // Categories are managed by the admin under Staff Expenses (expense_categories table). This caps every claim.
        'max_amount' => 100000,
        'max_age_days' => 30,
        // Amounts at or below this are auto-approved; null = every expense needs review.
        'auto_approve_upto' => env('FIELDAPP_EXPENSE_AUTO_APPROVE_UPTO') ?: null,
        'receipt_disk' => 'local',
        'receipt_max_kb' => 5120,
    ],
];
