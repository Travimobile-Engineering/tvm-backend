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

    'provisioning' => [
        'invitation_ttl' => 172800,
        'temporary_password_ttl' => 86400,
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
            'other' => 'Other',
        ],
        'escalation_actions' => [
            'vehicle_detained' => 'Vehicle detained at checkpoint',
            'subject_isolated' => 'Subject isolated for questioning',
            'vehicle_fled' => 'Vehicle fled / evaded stop',
        ],
    ],
];
