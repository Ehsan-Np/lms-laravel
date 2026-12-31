# Permission-to-test coverage map

**Current interpretation (18 December 2026):** the map below records targeted tests for 22 grantable keys in `app/Services/PermissionCatalog.php`; it is not a percentage of implemented permissions, routes, or security coverage. The latest full PHP suite is 342 tests / 5,829 assertions; Playwright is 9/9; typecheck/build passed. The 22 permission keys remain a targeted map, not exhaustive proof. Manager-only sensitive deletion endpoints are tested separately in `SensitiveManualDeletionTest`; see `docs/QA_HANDOFF.md` for current validation evidence and environment limits.

Scope: grantable keys in `app/Services/PermissionCatalog.php`. This is a map of targeted Feature tests, not proof of every route × role × tenant combination. The contract test `PermissionCatalogTest::test_every_assignable_permission_has_a_controller_enforcement_reference_and_a_label` additionally rejects catalog/controller drift.

| Permission key | Targeted runtime coverage |
|---|---|
| `attachments.manage` | `ConversationAttachmentLifecycleTest::test_uploader_can_queue_private_unattached_file_for_deletion_but_cannot_delete_sent_attachment` — delegated download of unattached file works; the same permission does not bypass private conversation membership. |
| `audit.view` | `AuditEventTest::test_audit_view_permission_grants_scoped_read_but_not_unrelated_management` — denied without grant, tenant audit readable with grant, membership administration still denied. |
| `comms.create` | `ConversationMembershipTest::test_conversation_owner_can_add_and_remove_members_but_cannot_remove_the_owner`; classroom conversation scope tests. |
| `comms.manage` | `ConversationMembershipTest::test_comms_manage_allows_an_existing_member_to_manage_only_that_conversation` — member with permission can add a participant; ordinary member cannot. |
| `comms.moderate` | `ConversationMembershipTest::test_conversation_owner_can_add_and_remove_members_but_cannot_remove_the_owner` — moderation queue and review are denied to an ordinary staff account and allowed to the moderator. |
| `comms.publish` | `AnnouncementManagementTest::test_author_can_schedule_and_edit_before_publication_then_only_target_audience_is_notified` — staff without permission is denied; authorized publisher can schedule and publish. |
| `courses.manage` | `CourseApiTest::test_courses_manage_can_manage_another_owners_course_without_teacher_role` — denied before grant, allowed after grant. |
| `exams.manage` | `ExamOwnershipAuthorizationTest::test_exams_manage_grants_staff_access_to_another_owners_exam_only_when_assigned` — exam details/publish denied before grant and allowed after grant. |
| `finance.manage` | `FinancePermissionAuthorizationTest::test_finance_manage_can_create_invoices_but_does_not_grant_finance_read_all` — invoice creation requires manage; read-all alone does not permit creation; manage alone does not expose all invoices. |
| `finance.view_all` | `ReportAuthorizationTest::test_students_read_and_finance_view_all_permissions_expand_only_their_own_report_scope` — finance report allowed with grant, roster scope remains independent. |
| `integrations.manage` | `NotificationSettingsAuthorizationTest::test_permissions_receive_only_the_configuration_they_can_manage_and_never_credentials` — integration config operations work without exposing credentials or granting unrelated rule management. |
| `memberships.manage` | `PermissionCatalogTest::test_delegated_membership_manager_cannot_grant_privileged_roles_or_permissions` — permitted ordinary membership management is separated from privileged grants. |
| `notes.manage` | `NoteAuthorizationTest::test_notes_manage_grants_access_to_shared_staff_notes_but_not_without_permission` — shared notes are hidden/deletion denied before grant and available after grant. |
| `notifications.manage` | `NotificationSettingsAuthorizationTest::test_permissions_receive_only_the_configuration_they_can_manage_and_never_credentials` — notification rules and integrations remain separately scoped. |
| `registrations.approve` | `RegistrationReviewWorkflowTest::test_registrations_approve_permission_grants_review_and_approval_not_other_admin_access` — review/approval works with the grant; unrelated membership administration remains denied. |
| `reminders.manage` | `ReminderPermissionAuthorizationTest::test_reminders_manage_grants_cross_author_list_and_cancellation_only` — cross-author listing and cancellation require the grant. |
| `student.sensitive.read` | `StudentSensitiveProfileAuthorizationTest::test_teacher_requires_explicit_sensitive_profile_permissions` — explicit read grant enables reading but not review/write. |
| `student.sensitive.review` | `StudentSensitiveProfileAuthorizationTest::test_teacher_requires_explicit_sensitive_profile_permissions` — review grant enables the review action and metadata remains server-authored. |
| `students.password.reset` | `AdministrativePasswordResetSecurityTest::test_password_reset_permissions_are_separate_and_revoke_target_sessions` — separate from user reset; successful reset revokes existing student sessions. |
| `students.read` | `ReportAuthorizationTest::test_students_read_and_finance_view_all_permissions_expand_only_their_own_report_scope` — roster report is granted independently of finance access. |
| `timetable.manage` | `TimetableApiTest::test_manager_can_save_generate_edit_publish_and_view_a_versioned_timetable` — delegated staff can manage and view schedules; `TimetableApiTest::test_staff_without_timetable_permission_cannot_manage_or_view_schedule` verifies denial without the grant. |
| `users.password.reset` | `AdministrativePasswordResetSecurityTest::test_password_reset_permissions_are_separate_and_revoke_target_sessions` — separate from student reset; successful reset revokes existing user sessions. |

## Manual deletion of sensitive data (not a grantable permission key)

- `DELETE /api/admin/students/{student}/sensitive-profile`, `DELETE /api/admin/discipline/records/{recordId}/sensitive-data`, and `DELETE /api/admin/attendance/repeated-absence-followups/{followupId}/sensitive-data` are restricted server-side to tenant school/organization managers or platform admins, require reason plus `confirmation=DELETE`, and emit audit events.
- `SensitiveManualDeletionTest` covers role denial, cross-tenant 404/non-mutation, profile-only clearing, legal-hold denial, and cascading removal of linked appeal/action history. This is targeted SQLite coverage, not MariaDB/concurrency or legal-policy approval.

## Remaining limitations

- These are carefully selected endpoint/use-case tests, not exhaustive verb, role, tenant, context-switch, and concurrency combinations for every key.
- The permission contract test detects missing references and undeclared consumed keys; it does not prove the correctness of each authorization branch by itself.
- Tests execute on the repository's configured SQLite test environment. MariaDB, Redis, provider sandboxes, browser E2E, and production deployment behavior remain outside this validation.
