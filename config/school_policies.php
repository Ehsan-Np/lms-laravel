<?php

/*
 * Central default criteria for school-configurable policies.
 *
 * Every value here is a SAFE DEFAULT, not an approved school rule. Each policy
 * is `status => default_unapproved` until the school stores its own record
 * (or an operator explicitly approves the defaults). Schools override these by
 * saving their own policy records through the policy APIs; the defaults are
 * only used when no record exists for that organization.
 */
return [
    'attendance_repeated_absence' => [
        'status' => 'default_unapproved',
        'values' => [
            'enabled' => false,
            'lookback_days' => 30,
            'threshold' => 3,
            'threshold_mode' => 'count',
            'percentage_threshold' => null,
            'escalation_rules' => [],
            'measurement_unit' => 'days',
            'scope_mode' => 'classroom',
            'count_excused' => false,
            'count_late' => true,
            'late_weight' => '0.50',
            'follow_up_action' => 'report_only',
            'cooldown_days' => 7,
            'configured' => false,
        ],
    ],
    'discipline_visibility' => [
        'status' => 'default_unapproved',
        // Role-level visibility for discipline records: none | summary | full.
        'values' => [
            'teacher' => 'none',
            'staff' => 'none',
            'finance' => 'none',
            'guardian' => 'none',
            'student' => 'none',
        ],
    ],
    'retention' => [
        'status' => 'default_unapproved',
        // Null means "not configured": no automatic or approved permanent deletion.
        'values' => [
            'family_documents_days' => null,
            'deleted_messages_days' => null,
            'approved_for_permanent_deletion' => false,
            'approved_at' => null,
            'configured' => false,
        ],
    ],
];
