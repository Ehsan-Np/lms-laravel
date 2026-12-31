<?php

namespace App\Services;

use App\Models\Family;
use App\Models\FamilyGuardian;
use App\Models\OrganizationMembership;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class StudentAccessScope
{
    public function forActiveRole(string $organizationId, User $user, ?OrganizationMembership $membership): Builder
    {
        $query = Student::query()->where('organization_id', $organizationId)->where('registration_status', 'active');

        return match ($membership?->role_key) {
            'student' => $query->where('user_id', $user->id),
            'guardian' => $query->whereIn('family_id', FamilyGuardian::query()
                ->select('family_id')
                ->where('user_id', $user->id)
                ->where('is_deceased', false)
                ->whereHas('family', fn ($family) => $family->where('organization_id', $organizationId)->where('registration_status', 'approved'))),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function lockForActiveRole(string $organizationId, User $user, ?OrganizationMembership $membership, string $studentId): ?Student
    {
        $role = $membership?->role_key;
        if (! in_array($role, ['student', 'guardian'], true)) {
            return null;
        }

        $activeMembership = OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->where('role_key', $role)
            ->activeAt()
            ->lockForUpdate()
            ->first();
        if (! $activeMembership) {
            return null;
        }

        if ($role === 'student') {
            return Student::query()->where('organization_id', $organizationId)->where('user_id', $user->id)
                ->where('registration_status', 'active')->whereKey($studentId)->lockForUpdate()->first();
        }

        $candidate = Student::query()->where('organization_id', $organizationId)->where('registration_status', 'active')->whereKey($studentId)->first();
        if (! $candidate?->family_id) {
            return null;
        }
        $family = Family::query()->where('organization_id', $organizationId)->whereKey($candidate->family_id)
            ->where('registration_status', 'approved')->lockForUpdate()->first();
        if (! $family) {
            return null;
        }
        $guardian = FamilyGuardian::query()->where('family_id', $family->id)->where('user_id', $user->id)
            ->where('is_deceased', false)->lockForUpdate()->first();
        if (! $guardian) {
            return null;
        }

        return Student::query()->where('organization_id', $organizationId)->where('family_id', $family->id)
            ->where('registration_status', 'active')->whereKey($studentId)->lockForUpdate()->first();
    }
}
