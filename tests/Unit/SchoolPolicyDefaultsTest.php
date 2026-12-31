<?php

namespace Tests\Unit;

use App\Services\SchoolPolicyDefaults;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolPolicyDefaultsTest extends TestCase
{
    #[Test]
    public function every_school_policy_default_is_marked_unapproved_and_inactive(): void
    {
        foreach (['attendance_repeated_absence', 'discipline_visibility', 'retention'] as $policy) {
            $this->assertSame('default_unapproved', SchoolPolicyDefaults::status($policy), $policy);
        }

        $attendance = SchoolPolicyDefaults::for('attendance_repeated_absence');
        $this->assertFalse($attendance['enabled'], 'Repeated-absence alerts must stay off until a school enables them.');
        $this->assertFalse($attendance['configured']);

        $retention = SchoolPolicyDefaults::for('retention');
        $this->assertNull($retention['family_documents_days']);
        $this->assertNull($retention['deleted_messages_days']);
        $this->assertFalse($retention['approved_for_permanent_deletion'], 'No permanent deletion without an approved school policy.');
    }

    #[Test]
    public function discipline_visibility_defaults_hide_records_from_every_role(): void
    {
        $this->assertSame(
            ['teacher' => 'none', 'staff' => 'none', 'finance' => 'none', 'guardian' => 'none', 'student' => 'none'],
            SchoolPolicyDefaults::for('discipline_visibility'),
        );
    }

    #[Test]
    public function unknown_policy_names_fail_loudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SchoolPolicyDefaults::for('does_not_exist');
    }
}
