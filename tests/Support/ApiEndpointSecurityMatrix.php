<?php

namespace Tests\Support;

/**
 * Route inventory -> executable Feature-test suites. This is a traceability matrix,
 * not a substitute for per-parameter and all-role behavior assertions in those suites.
 */
final class ApiEndpointSecurityMatrix
{
    public const CONTROLLER_TESTS = [
        'AssignmentController' => ['AssignmentAttachmentAccessTest.php', 'CourseAssignmentTest.php'],
        'AttendanceController' => ['AttendanceApiTest.php'],
        'AttendanceStatusController' => ['AttendanceStatusDefinitionApiTest.php'],
        'AttendancePolicyController' => ['AttendanceRepeatedAbsencePolicyTest.php'],
        'AttendanceFollowupController' => ['AttendanceRepeatedAbsencePolicyTest.php'],
        'AuditEventController' => ['AuditEventTest.php', 'AuditChainTest.php'],
        'AuthController' => ['OtpLoginSafetyTest.php', 'OrganizationTenantIsolationTest.php'],
        'BotLinkController' => ['GuardianClaimSafetyTest.php', 'OtpLoginSafetyTest.php'],
        'BotWebhookController' => ['BotWebhookTenantIsolationTest.php'],
        'CalendarController' => ['CalendarTest.php'],
        'ClassroomController' => ['ClassroomConversationScopeTest.php', 'ClassroomRosterHistoryTest.php'],
        'CommunicationController' => ['ConversationMembershipTest.php', 'StudentMessagingPrivacyTest.php', 'NoteAuthorizationTest.php', 'ReminderPermissionAuthorizationTest.php', 'CommunicationTenantAudienceTest.php'],
        'CourseController' => ['CourseApiTest.php', 'TenantLearningEndpointIsolationTest.php'],
        'CustomizationController' => ['TenantCustomizationTest.php'],
        'DemoController' => ['DemoWorkspaceTest.php'],
        'DemoSettingsController' => ['DemoWorkspaceTest.php'],
        'ExamController' => ['ExamAttemptSafetyTest.php', 'ExamOwnershipAuthorizationTest.php', 'GuestExamAccessTest.php', 'ExamNavigationAndSpreadsheetImportTest.php'],
        'ExamQuestionAssetController' => ['ExamQuestionAssetAccessTest.php'],
        'DisciplineController' => ['DisciplineVisibilityApiTest.php'],
        'GradeReportPeriodController' => ['GradeReportPeriodApiTest.php'],
        'GradebookController' => ['GradebookApiTest.php'],
        'FamilyRegistrationController' => ['FamilyRegistrationSubmissionTest.php', 'FamilyRegistrationResubmissionTest.php'],
        'FamilyWorkflowController' => ['FamilyWorkflowTest.php'],
        'GuardianClaimController' => ['GuardianClaimSafetyTest.php'],
        'InvoiceController' => ['InvoiceDataPrivacyTest.php', 'InvoiceStudentOptionsTest.php'],
        'LibraryController' => ['LibraryApiTest.php'],
        'NotificationController' => ['NotificationRecipientScopeTest.php', 'NotificationDeliveryRecoveryTest.php'],
        'NotificationSettingsController' => ['NotificationSettingsAuthorizationTest.php'],
        'NutritionController' => ['NutritionOrderingTest.php', 'NutritionMigrationTest.php'],
        'OrganizationMembershipController' => ['PermissionCatalogTest.php', 'AdminEndpointRoleMatrixTest.php', 'MultiRolePermissionIsolationTest.php'],
        'OrganizationFeatureController' => ['FeatureModuleEnforcementTest.php'],
        'OtpController' => ['OtpLoginSafetyTest.php', 'PhoneChangeOtpTest.php', 'PasswordResetOtpTest.php'],
        'PasswordController' => ['AdministrativePasswordResetSecurityTest.php', 'PasswordChangeSessionSecurityTest.php'],
        'PaymentController' => ['PaymentWorkflowTest.php', 'OrganizationTenantIsolationTest.php'],
        'PlatformOrganizationController' => ['PlatformOrganizationManagementTest.php'],
        'PlatformFontController' => ['PlatformFontSettingsTest.php'],
        'PlatformUpdaterController' => ['PlatformUpdaterAuthorizationTest.php'],
        'RetentionPolicyController' => ['RetentionPolicyApiTest.php'],
        'SensitiveRetentionController' => ['RetentionPolicyApiTest.php', 'PrivacyRetentionCommandTest.php'],
        'RegistrationApprovalController' => ['RegistrationReviewWorkflowTest.php', 'AdminEndpointRoleMatrixTest.php'],
        'ReportController' => ['ReportAuthorizationTest.php'],
        'StudentController' => ['StudentAccessRevocationRaceTest.php', 'StudentSensitiveProfileAuthorizationTest.php'],
        'StudentDossierController' => ['StudentSensitiveProfileAuthorizationTest.php'],
        'TimetableController' => ['TimetableApiTest.php'],
        'TransportController' => ['TransportApiTest.php'],
    ];

    public static function exposure(string $uri): string
    {
        if (in_array($uri, ['api/public/font-theme', 'api/public/customization'], true)) {
            return 'public_readonly_catalog';
        }
        if ($uri === 'api/public/demo-accounts') {
            return 'public_demo_accounts_no_sensitive_data';
        }
        if (str_starts_with($uri, 'api/platform/')) {
            return 'platform_admin_only';
        }
        if (preg_match('#^api/bots/webhook/[^/]+/[^/]+$#', $uri)) {
            return 'provider_webhook_secret_and_tenant_binding';
        }
        if (preg_match('#^api/payments/[^/]+/[^/]+/callback$#', $uri)) {
            return 'provider_callback_signature_and_payment_binding';
        }
        if ($uri === 'api/exam-question-assets/{asset}') {
            return 'signed_exam_media_capability';
        }
        if (str_starts_with($uri, 'api/public/exams/') || str_starts_with($uri, 'api/public/exam-attempts/')) {
            return 'public_capability_token';
        }
        if (in_array($uri, ['api/auth/login', 'api/auth/otp/request', 'api/auth/otp/verify', 'api/auth/otp/select-account', 'api/auth/password/reset', 'api/registrations/family', 'api/auth/guardian/claim'], true)) {
            return 'public_auth_or_registration_challenge';
        }
        if (str_starts_with($uri, 'api/auth/phone/')) {
            return 'authenticated_account_scope_without_tenant';
        }

        return 'authenticated_active_tenant_and_controller_authorization';
    }

    public static function boundaryTest(string $exposure): string
    {
        return match ($exposure) {
            'provider_webhook_secret_and_tenant_binding' => 'BotWebhookTenantIsolationTest.php',
            'provider_callback_signature_and_payment_binding' => 'PaymentWorkflowTest.php',
            'public_capability_token' => 'GuestExamAccessTest.php',
            'signed_exam_media_capability' => 'ExamQuestionAssetAccessTest.php',
            'public_auth_or_registration_challenge' => 'OtpLoginSafetyTest.php',
            'public_readonly_catalog' => 'TenantCustomizationTest.php',
            'public_demo_accounts_no_sensitive_data' => 'DemoWorkspaceTest.php',
            'authenticated_account_scope_without_tenant' => 'PhoneChangeOtpTest.php',
            'platform_admin_only' => 'PlatformOrganizationManagementTest.php',
            default => 'TenantRouteMiddlewareTest.php',
        };
    }
}
