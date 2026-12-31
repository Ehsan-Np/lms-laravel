<?php

namespace App\Services;

final class OrganizationRoleCatalog
{
    public const KEYS = ['organization_admin', 'school_manager', 'teacher', 'staff', 'finance', 'guardian', 'student'];

    public const PRIVILEGED_ROLES = ['organization_admin', 'school_manager', 'finance'];

    public const ADMIN_ONLY_PERMISSIONS = ['attendance.manage', 'discipline.manage', 'library.manage', 'memberships.manage', 'finance.manage', 'finance.view_all', 'integrations.manage', 'registrations.approve', 'student.sensitive.read', 'student.sensitive.review', 'students.password.reset', 'transport.manage', 'nutrition.manage', 'users.password.reset'];
}
