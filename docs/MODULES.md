# Feature modules

The module registry has two levels of control:

1. **System-wide default:** `LMS_MODULE_<KEY>=true|false` in the deployment environment. Every module defaults to `true` when omitted. Set environment values before building Laravel's configuration cache; refresh that cache whenever the deployment environment changes.
2. **Organization override:** organization administrators (`organization_admin` / `school_manager`) can switch a globally-enabled module off or back on from **Settings → Organization modules**. Only explicit opt-outs are persisted in `organizations.settings.features`. A tenant cannot enable a module that is globally disabled.

Turning a module off blocks its mapped API controller actions with a non-cacheable `404` response. It does **not** delete data, cancel payments, revoke user accounts, or run retention cleanup. Re-enabling a module restores access to its existing data. Payment provider callback actions are intentionally exempt from the billing switch so delayed provider callbacks can still be reconciled; core authentication, password recovery, platform organization management, module-management endpoints, and the permission-checked settings catalog are also not feature-gated, so authorized administrators can inspect configuration and re-enable a module.

The action-to-module mapping lives in `config/features.php`. A feature test audits every API controller route: each action must be assigned to a module or explicitly classified as core/bypassed. When adding a route, update this mapping and add enforcement coverage for any public route where tenant context must be inferred from a slug, token, or record identifier.

Available system-wide flags (all default to enabled):

`LMS_MODULE_FAMILIES`, `LMS_MODULE_STUDENTS`, `LMS_MODULE_CLASSROOMS`, `LMS_MODULE_BILLING`, `LMS_MODULE_CALENDAR`, `LMS_MODULE_NOTIFICATIONS`, `LMS_MODULE_INTEGRATIONS`, `LMS_MODULE_BOTS`, `LMS_MODULE_REPORTS`, `LMS_MODULE_AUDIT`, `LMS_MODULE_ANNOUNCEMENTS`, `LMS_MODULE_MESSAGING`, `LMS_MODULE_NOTES`, `LMS_MODULE_REMINDERS`, `LMS_MODULE_COURSES`, `LMS_MODULE_ASSIGNMENTS`, `LMS_MODULE_EXAMS`, and `LMS_MODULE_ACCESS`.

System-wide values are deployment configuration rather than tenant-editable database state. A production environment should keep its environment/configuration cache and rollback procedure under release management. Feature switches are not substitutes for permission checks: a module being enabled never grants a user access to its records or operations.
