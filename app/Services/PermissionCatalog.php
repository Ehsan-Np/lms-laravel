<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class PermissionCatalog
{
    public const KEYS = [
        'attendance.manage', 'attendance.view', 'attachments.manage', 'audit.view', 'comms.create', 'comms.manage', 'comms.moderate', 'comms.publish', 'courses.manage', 'discipline.manage', 'exams.manage', 'finance.manage', 'finance.view_all', 'grades.manage', 'integrations.manage', 'library.manage', 'memberships.manage', 'notes.manage', 'notifications.manage', 'nutrition.manage', 'registrations.approve', 'reminders.manage', 'student.sensitive.read', 'student.sensitive.review', 'students.password.reset', 'students.read', 'timetable.manage', 'transport.manage', 'transport.roster', 'users.password.reset',
    ];

    private const LABELS = [
        'attendance.manage' => 'مدیریت حضور و غیاب و اصلاح ثبت نهایی',
        'attendance.view' => 'مشاهدهٔ حضور و غیاب سازمان',
        'attachments.manage' => 'مدیریت پیوست‌های بدون مالک',
        'audit.view' => 'مشاهده‌ی گزارش ممیزی',
        'comms.create' => 'ساخت گفت‌وگو',
        'comms.manage' => 'مدیریت اعضا و تنظیمات گفت‌وگو',
        'comms.moderate' => 'ناظر پیام‌های گزارش‌شده (مشاهده‌ی محتوا فقط در صف رسیدگی)',
        'comms.publish' => 'انتشار اعلان‌ها',
        'courses.manage' => 'مدیریت دوره و تکلیف',
        'discipline.manage' => 'مدیریت پرونده‌های انضباطی و سیاست دیدپذیری',
        'exams.manage' => 'مدیریت آزمون‌ها',
        'finance.manage' => 'مدیریت مالی و صدور صورتحساب',
        'finance.view_all' => 'مشاهده‌ی همه‌ی امور مالی سازمان',
        'grades.manage' => 'مدیریت بازه‌های کارنامه و قواعد نمره‌دهی',
        'integrations.manage' => 'مدیریت اتصال‌ها و credentialها',
        'library.manage' => 'مدیریت فهرست کتاب و امانت‌ها',
        'memberships.manage' => 'مدیریت عضویت و کلاس‌ها',
        'notes.manage' => 'مدیریت یادداشت‌های مدرسه',
        'notifications.manage' => 'مدیریت سیاست اعلان',
        'nutrition.manage' => 'مدیریت منوی تغذیه و رزرو وعده‌ها',
        'registrations.approve' => 'مشاهده و بررسی ثبت‌نام',
        'reminders.manage' => 'مدیریت یادآوری‌ها',
        'student.sensitive.read' => 'مشاهده‌ی پرونده‌ی حساس',
        'student.sensitive.review' => 'بازبینی پرونده‌ی حساس',
        'students.password.reset' => 'بازنشانی رمز دانش‌آموز',
        'students.read' => 'مشاهده‌ی فهرست دانش‌آموزان',
        'timetable.manage' => 'مدیریت برنامه‌ریزی هفتگی',
        'transport.manage' => 'مدیریت مسیر، ایستگاه و تخصیص حمل‌ونقل',
        'transport.roster' => 'مشاهده و ثبت فهرست روزانهٔ مسیرهای حمل‌ونقل مدرسه',
        'users.password.reset' => 'بازنشانی رمز کاربران سازمان',
    ];

    public static function options(): array
    {
        $options = [];
        foreach (self::KEYS as $key) {
            $options[] = ['key' => $key, 'label' => self::LABELS[$key] ?? $key];
        }

        return $options;
    }

    public static function normalize(array $permissions): array
    {
        $unknown = array_values(array_diff(array_map('strval', array_keys($permissions)), self::KEYS));
        if ($unknown) {
            throw ValidationException::withMessages(['permissions' => 'کلید مجوز ناشناخته: '.implode(', ', array_slice($unknown, 0, 10))]);
        }
        foreach ($permissions as $key => $value) {
            if (! is_bool($value)) {
                throw ValidationException::withMessages(['permissions.'.$key => 'مقدار هر مجوز باید true یا false باشد.']);
            }
        }

        return $permissions;
    }
}
