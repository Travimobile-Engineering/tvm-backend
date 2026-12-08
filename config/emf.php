<?php

return [
    'session_ttl' => 28800, // eight hours

    'rate_limit' => [
        'per_minute' => (int) env('EMF_RATE_LIMIT_PER_MINUTE', 600),
    ],

    'roles' => [
        'national_overseer' => [
            'label' => 'National / HQ Overseer',
            'category' => 'Oversight',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'manifests:read', 'watchlist:read',
                'incidents:read', 'cases:read', 'officers:read', 'analytics:read',
                'audit:read', 'exports:create',
            ],
        ],
        'state_commander' => [
            'label' => 'State Commander',
            'category' => 'Command',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'alerts:respond', 'manifests:read', 'manifests:check',
                'watchlist:read', 'watchlist:manage', 'incidents:read', 'incidents:manage',
                'cases:read', 'cases:manage', 'officers:read', 'officers:manage', 'grants:manage',
                'duty:read', 'duty:manage', 'analytics:read', 'audit:read', 'settings:manage',
                'exports:create',
            ],
        ],
        'area_commander' => [
            'label' => 'Area / Divisional Commander',
            'category' => 'Command',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'alerts:respond', 'manifests:read', 'manifests:check',
                'watchlist:read', 'incidents:read', 'incidents:manage', 'cases:read', 'cases:manage',
                'officers:read', 'officers:manage', 'duty:read', 'duty:manage', 'analytics:read',
                'audit:read', 'exports:create',
            ],
        ],
        'ops_officer' => [
            'label' => 'Operations Room Analyst',
            'category' => 'Operations',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'alerts:respond', 'manifests:read', 'manifests:check',
                'watchlist:read', 'incidents:read', 'incidents:manage', 'cases:read', 'cases:manage',
                'officers:read', 'duty:read', 'analytics:read', 'exports:create',
            ],
        ],
        'duty_point_supervisor' => [
            'label' => 'Duty Point Supervisor',
            'category' => 'Operations',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'alerts:respond', 'manifests:read', 'manifests:check',
                'watchlist:read', 'incidents:read', 'incidents:manage', 'cases:read', 'officers:read',
                'duty:read',
            ],
        ],
        'duty_officer' => [
            'label' => 'Field Officer',
            'category' => 'Operations',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'alerts:respond', 'manifests:read', 'manifests:check',
                'watchlist:read', 'incidents:read', 'incidents:manage', 'cases:read', 'duty:read',
            ],
        ],
        'analyst' => [
            'label' => 'Intelligence Analyst',
            'category' => 'Oversight',
            'permissions' => [
                'dashboard:read', 'manifests:read', 'watchlist:read', 'incidents:read',
                'cases:read', 'analytics:read', 'audit:read', 'exports:create',
            ],
        ],
        'interagency_liaison' => [
            'label' => 'Inter-agency Liaison',
            'category' => 'Oversight',
            'permissions' => [
                'dashboard:read', 'manifests:read', 'watchlist:read', 'incidents:read',
                'cases:read', 'analytics:read',
            ],
        ],
        'auditor' => [
            'label' => 'Auditor / Inspector General',
            'category' => 'Oversight',
            'permissions' => [
                'dashboard:read', 'manifests:read', 'watchlist:read', 'incidents:read',
                'cases:read', 'officers:read', 'analytics:read', 'audit:read', 'exports:create',
            ],
        ],
        'admin' => [
            'label' => 'System Administrator',
            'category' => 'System',
            'permissions' => [
                'dashboard:read', 'alerts:read', 'alerts:respond', 'manifests:read', 'manifests:check',
                'watchlist:read', 'watchlist:manage', 'incidents:read', 'incidents:manage',
                'cases:read', 'cases:manage', 'officers:read', 'officers:manage', 'grants:manage',
                'duty:read', 'duty:manage', 'analytics:read', 'audit:read', 'settings:manage',
                'exports:create',
            ],
        ],
    ],

    'modes' => [
        'road' => 'Road',
        'sea' => 'Sea',
        'air' => 'Air',
        'rail' => 'Rail',
        'hospitality' => 'Hospitality',
    ],

    'verdicts' => ['clear', 'flagged', 'mismatch', 'unverified'],
    'alert_types' => ['critical', 'flagged', 'mismatch', 'unverified'],
    'risk_levels' => ['critical', 'high', 'medium', 'low'],
    'severities' => ['critical', 'high', 'medium', 'low'],
    'case_statuses' => ['open', 'in_review', 'awaiting_approval', 'closed'],
    'duty_point_types' => ['motor_park', 'jetty', 'airport', 'rail', 'hotel', 'other'],

    'console' => [
        'max_features_per_layer' => (int) env('EMF_CONSOLE_MAX_FEATURES', 2000),
        'map_default_zoom' => 12,
        'stream_seconds' => (int) env('EMF_CONSOLE_STREAM_SECONDS', 25),
        'stream_poll_seconds' => (int) env('EMF_CONSOLE_STREAM_POLL_SECONDS', 3),
        'stream_reconnect_seconds' => 5,
        'alert_active_statuses' => ['open', 'acknowledged', 'assigned', 'escalated'],
        'map_styles' => [
            ['key' => 'light', 'label' => 'Light'],
            ['key' => 'dark', 'label' => 'Dark'],
            ['key' => 'satellite', 'label' => 'Satellite'],
        ],
        'base_layers' => [
            ['key' => 'roads', 'label' => 'Roads', 'defaultEnabled' => true],
            ['key' => 'waterways', 'label' => 'Waterways', 'defaultEnabled' => true],
            ['key' => 'state_boundaries', 'label' => 'State boundaries', 'defaultEnabled' => true],
            ['key' => 'place_labels', 'label' => 'Place labels', 'defaultEnabled' => true],
        ],
    ],

    'alert_severities' => [
        'critical' => 'Critical',
        'high' => 'High',
        'normal' => 'Normal',
        'low' => 'Low',
    ],

    'alert_severity_by_type' => [
        'critical' => 'critical',
        'flagged' => 'high',
        'mismatch' => 'high',
        'unverified' => 'normal',
    ],

    'duty_point_modes' => [
        'motor_park' => 'road',
        'jetty' => 'sea',
        'airport' => 'air',
        'rail' => 'rail',
        'hotel' => 'hospitality',
        'other' => 'road',
    ],

    'poi_layers' => [
        'hotels' => 'hotel',
        'airports' => 'airport',
        'seaports' => 'seaport',
        'transport_companies' => 'transport_company',
    ],

    'poi_category_modes' => [
        'hotel' => 'hospitality',
        'airport' => 'air',
        'seaport' => 'sea',
        'transport_company' => 'road',
    ],

    'map_layers' => [
        'duty_points' => ['label' => 'Duty points', 'mode' => null],
        'hotels' => ['label' => 'Hotels', 'mode' => 'hospitality'],
        'airports' => ['label' => 'Airports', 'mode' => 'air'],
        'seaports' => ['label' => 'Seaports', 'mode' => 'sea'],
        'transport_companies' => ['label' => 'Transport companies', 'mode' => 'road'],
        'alerts' => ['label' => 'Active alerts', 'mode' => null],
    ],

    'provisioning' => [
        'invitation_ttl' => 172800,
        'temporary_password_ttl' => 86400,
        // Field-app screen that consumes the activation token and lets the
        // officer set a password. The token and service number are appended.
        'activation_url' => env('EMF_ACTIVATION_URL', 'https://command.ntem.ng/activate'),
    ],

    'two_factor' => [
        'challenge_ttl' => (int) env('EMF_TWO_FACTOR_CHALLENGE_TTL', 300),
        'issuer' => env('EMF_TWO_FACTOR_ISSUER', 'Nigeria Police Force'),
    ],

    'biometric' => [
        'device_ttl' => (int) env('EMF_BIOMETRIC_DEVICE_TTL', 2592000),
    ],

    'webauthn' => [
        'rp_id' => env('EMF_WEBAUTHN_RP_ID'),
        'rp_name' => env('EMF_WEBAUTHN_RP_NAME', 'NTEM Field'),
        'allowed_origins' => array_values(array_filter(array_map(
            static fn (string $origin): string => trim($origin),
            explode(',', (string) env('EMF_WEBAUTHN_ORIGINS', '')),
        ))),
        'challenge_ttl' => (int) env('EMF_WEBAUTHN_CHALLENGE_TTL', 300),
    ],

    'field' => [
        'ops_room_phone' => env('EMF_OPS_ROOM_PHONE', '+234 803 000 0000'),
        'flag_reasons' => [
            'photo_mismatch' => 'Photo mismatch',
            'name_mismatch' => 'Name differs from NIN record',
            'watchlist_hit' => 'Watchlist match',
            'unverified_id' => 'Unverified ID',
            'suspected_impersonation' => 'Suspected impersonation',
            'other' => 'Other',
        ],
        'escalation_categories' => [
            'watchlist_hit' => 'Watchlist / wanted hit',
            'suspected_impersonation' => 'Suspected impersonation / fake ID',
            'trafficking' => 'Trafficking / minor without guardian',
            'refusal' => 'Refusal to cooperate / hostile',
            'kidnapping' => 'Suspected kidnapping / duress',
            'contraband' => 'Contraband / security threat',
            'overloading_unmanifested' => 'Overloading / unmanifested',
            'vehicle_evaded_stop' => 'Vehicle evaded stop',
            'security_threat_distress' => 'Security threat / distress',
            'guest_missing' => 'Guest missing / not found in room',
            'front_desk_dispute' => 'Front desk dispute / refusal',
            'other' => 'Other',
        ],
        'escalation_actions' => [
            'vehicle_detained' => 'Vehicle detained at checkpoint',
            'subject_isolated' => 'Subject isolated for questioning',
            'vehicle_fled' => 'Vehicle fled / evaded stop',
            'held_at_front_desk' => 'Held at front desk',
            'guest_isolated' => 'Guest isolated',
            'guest_left_hotel' => 'Guest left the hotel',
        ],
    ],
];
