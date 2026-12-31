<?php

return [
    'enabled' => filter_var(env('DEMO_MODE', false), FILTER_VALIDATE_BOOL),
    'reset_enabled' => filter_var(env('DEMO_RESET_ENABLED', false), FILTER_VALIDATE_BOOL),
    'organization_slug' => (string) env('DEMO_ORGANIZATION_SLUG', 'schoolyar-demo'),
    'domain' => env('DEMO_DOMAIN'),
    'password' => (string) env('DEMO_PASSWORD', 'Demo-Only-2026!'),
    'accounts' => [
        ['id' => '9999990001', 'role' => 'platform_admin', 'name' => 'مدیر سامانه (دمو)', 'password' => (string) env('DEMO_PASSWORD_PLATFORM_ADMIN', 'Demo-Platform-2026!')],
        ['id' => '9999990002', 'role' => 'organization_admin', 'name' => 'مدیر سازمان (دمو)', 'password' => (string) env('DEMO_PASSWORD_ORGANIZATION_ADMIN', 'Demo-OrgAdmin-2026!')],
        ['id' => '9999990003', 'role' => 'school_manager', 'name' => 'مدیر مدرسه (دمو)', 'password' => (string) env('DEMO_PASSWORD_SCHOOL_MANAGER', 'Demo-School-2026!')],
        ['id' => '9999990004', 'role' => 'teacher', 'name' => 'معلم (دمو)', 'password' => (string) env('DEMO_PASSWORD_TEACHER', 'Demo-Teacher-2026!')],
        ['id' => '9999990005', 'role' => 'staff', 'name' => 'کارمند (دمو)', 'password' => (string) env('DEMO_PASSWORD_STAFF', 'Demo-Staff-2026!')],
        ['id' => '9999990006', 'role' => 'finance', 'name' => 'مسئول مالی (دمو)', 'password' => (string) env('DEMO_PASSWORD_FINANCE', 'Demo-Finance-2026!')],
        ['id' => '9999990007', 'role' => 'guardian', 'name' => 'والد (دمو)', 'password' => (string) env('DEMO_PASSWORD_GUARDIAN', 'Demo-Parent-2026!')],
        ['id' => '9999990008', 'role' => 'student', 'name' => 'دانش‌آموز (دمو)', 'password' => (string) env('DEMO_PASSWORD_STUDENT', 'Demo-Student-2026!')],
    ],
];
