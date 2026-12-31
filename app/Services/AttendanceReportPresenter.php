<?php

namespace App\Services;

class AttendanceReportPresenter
{
    public function columns(): array
    {
        return [
            ['key' => 'student_name', 'label' => 'نام دانش‌آموز'], ['key' => 'student_number', 'label' => 'شماره دانش‌آموزی'],
            ['key' => 'classroom', 'label' => 'کلاس'], ['key' => 'recorded_sessions', 'label' => 'جلسه‌های ثبت‌شده'],
            ['key' => 'absent_count', 'label' => 'غیبت (جلسه)'], ['key' => 'absent_days', 'label' => 'روزهای غیبت'],
            ['key' => 'late_count', 'label' => 'تأخیر'], ['key' => 'excused_count', 'label' => 'موجه'],
            ['key' => 'present_count', 'label' => 'حاضر'], ['key' => 'neutral_count', 'label' => 'خنثی / سایر'],
            ['key' => 'custom_status_counts', 'label' => 'وضعیت‌های سفارشی'],
        ];
    }

    public function rows(iterable $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $custom = collect($row['custom_status_counts'] ?? [])->map(fn ($item) => ($item['label'] ?? $item['code'] ?? '').': '.(int) ($item['count'] ?? 0))->implode(' · ');
            $result[] = [
                'student_name' => trim(($row['first_name'] ?? '').' '.($row['last_name'] ?? '')),
                'student_number' => $row['student_number'] ?? '',
                'classroom' => trim(($row['grade'] ?? '').' '.($row['field_of_study'] ?? '').' '.($row['section_name'] ?? '')),
                'recorded_sessions' => (int) ($row['recorded_sessions'] ?? 0),
                'absent_count' => (int) ($row['absent_count'] ?? 0), 'absent_days' => (int) ($row['absent_days'] ?? 0),
                'late_count' => (int) ($row['late_count'] ?? 0), 'excused_count' => (int) ($row['excused_count'] ?? 0),
                'present_count' => (int) ($row['present_count'] ?? 0), 'neutral_count' => (int) ($row['neutral_count'] ?? 0),
                'custom_status_counts' => $custom ?: '—',
            ];
        }

        return $result;
    }
}
