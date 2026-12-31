<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Services\AuditLogger;
use App\Services\PersianSpreadsheetExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AuditEventController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeAuditView($request);
        $filters = $this->validatedFilters($request);
        $rows = $this->query($request, $filters)->with('actor:id,name')->paginate($filters['per_page'] ?? 50);
        $rows->getCollection()->transform(fn (AuditEvent $event) => $this->present($event));

        return response()->json($rows);
    }

    public function exportXlsx(Request $request, PersianSpreadsheetExportService $xlsx, AuditLogger $audit)
    {
        $this->authorizeAuditView($request);
        $filters = $this->validatedFilters($request);
        $events = $this->query($request, $filters)->with('actor:id,name')->orderByDesc('occurred_at')->limit(5001)->get();
        abort_if($events->count() > 5000, 422, 'خروجی بیش از ۵۰۰۰ ردیف است؛ بازهٔ زمانی یا فیلترها را محدود کنید.');
        $audit->record('audit.exported_xlsx', $request->attributes->get('organization')->id, null, ['row_count' => $events->count(), 'filters' => $this->safeFilters($filters)]);
        $columns = [
            ['key' => 'id', 'label' => 'شناسه رویداد'], ['key' => 'occurred_at', 'label' => 'زمان رخداد'],
            ['key' => 'actor', 'label' => 'کاربر'], ['key' => 'event_key', 'label' => 'کلید رویداد'],
            ['key' => 'subject_type', 'label' => 'نوع موضوع'], ['key' => 'subject_id', 'label' => 'شناسه موضوع'],
            ['key' => 'metadata', 'label' => 'فراداده پالایش‌شده'], ['key' => 'chain_key', 'label' => 'کلید زنجیره'],
            ['key' => 'previous_hash', 'label' => 'هش پیشین'], ['key' => 'record_hash', 'label' => 'هش رکورد'],
        ];
        $rows = $events->map(function (AuditEvent $event): array {
            $row = $this->present($event);

            return ['id' => $row['id'], 'occurred_at' => $row['occurred_at'], 'actor' => $row['actor']['name'] ?? 'کاربر حذف‌شده / سیستمی',
                'event_key' => $row['event_key'], 'subject_type' => $row['subject_type'], 'subject_id' => $row['subject_id'],
                'metadata' => $row['metadata'], 'chain_key' => $row['chain_key'], 'previous_hash' => $row['previous_hash'], 'record_hash' => $row['record_hash']];
        })->all();

        return $xlsx->download('گزارش-ممیزی.xlsx', 'گزارش ممیزی سازمان', $columns, $rows);
    }

    public function printData(Request $request)
    {
        $this->authorizeAuditView($request);
        $filters = $this->validatedFilters($request);
        $events = $this->query($request, $filters)->with('actor:id,name')->orderByDesc('occurred_at')->limit(5001)->get();
        abort_if($events->count() > 5000, 422, 'گزارش چاپی بیش از ۵۰۰۰ ردیف است؛ بازهٔ زمانی یا فیلترها را محدود کنید.');
        $columns = [
            ['key' => 'id', 'label' => 'شناسه رویداد'], ['key' => 'occurred_at', 'label' => 'زمان رخداد'], ['key' => 'actor', 'label' => 'کاربر'],
            ['key' => 'event_key', 'label' => 'کلید رویداد'], ['key' => 'subject_type', 'label' => 'نوع موضوع'], ['key' => 'subject_id', 'label' => 'شناسه موضوع'],
            ['key' => 'metadata', 'label' => 'فراداده پالایش‌شده'], ['key' => 'chain_key', 'label' => 'کلید زنجیره'],
            ['key' => 'previous_hash', 'label' => 'هش پیشین'], ['key' => 'record_hash', 'label' => 'هش رکورد'],
        ];
        $rows = $events->map(function (AuditEvent $event): array {
            $row = $this->present($event);

            return ['id' => $row['id'], 'occurred_at' => $row['occurred_at'], 'actor' => $row['actor']['name'] ?? 'کاربر حذف‌شده / سیستمی',
                'event_key' => $row['event_key'], 'subject_type' => $row['subject_type'], 'subject_id' => $row['subject_id'],
                'metadata' => $row['metadata'], 'chain_key' => $row['chain_key'], 'previous_hash' => $row['previous_hash'], 'record_hash' => $row['record_hash']];
        })->values();

        return response()->json(['title' => 'گزارش ممیزی سازمان', 'columns' => $columns, 'rows' => $rows])->header('Cache-Control', 'no-store, private');
    }

    public function export(Request $request, AuditLogger $audit)
    {
        $this->authorizeAuditView($request);
        $filters = $this->validatedFilters($request);
        $events = $this->query($request, $filters)->with('actor:id,name')->orderByDesc('occurred_at')->limit(5001)->get();
        abort_if($events->count() > 5000, 422, 'خروجی بیش از ۵۰۰۰ ردیف است؛ بازه‌ی زمانی یا فیلترها را محدود کنید.');
        $audit->record('audit.exported', $request->attributes->get('organization')->id, null, ['row_count' => $events->count(), 'filters' => $this->safeFilters($filters)]);

        return response()->streamDownload(function () use ($events) {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['id', 'occurred_at', 'actor', 'event_key', 'subject_type', 'subject_id', 'metadata', 'chain_key', 'previous_hash', 'record_hash']);
            foreach ($events as $event) {
                $row = $this->present($event);
                fputcsv($output, array_map(fn ($cell) => $this->csvCell((string) $cell), [$row['id'], $row['occurred_at'], $row['actor']['name'] ?? '', $row['event_key'], $row['subject_type'] ?? '', $row['subject_id'] ?? '', json_encode($row['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $row['chain_key'], $row['previous_hash'] ?? '', $row['record_hash'] ?? '']));
            }
            fclose($output);
        }, 'audit-events.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function authorizeAuditView(Request $request): void
    {
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager'], true) || ($membership?->hasPermission('audit.view') ?? false), 403, 'دسترسی مشاهده‌ی گزارش ممیزی لازم است.');
    }

    private function validatedFilters(Request $request): array
    {
        return Validator::make($request->query(), [
            'event_key' => 'sometimes|nullable|string|max:120|regex:/^[A-Za-z0-9._-]+$/', 'actor_id' => 'sometimes|nullable|ulid', 'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from', 'per_page' => 'sometimes|integer|min:1|max:100',
        ])->validate();
    }

    private function query(Request $request, array $filters)
    {
        $query = AuditEvent::where('organization_id', $request->attributes->get('organization')->id);
        if (! empty($filters['event_key'])) {
            $query->where('event_key', 'like', $filters['event_key'].'%');
        }
        if (! empty($filters['actor_id'])) {
            $query->where('actor_id', $filters['actor_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('occurred_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('occurred_at', '<=', $filters['to']);
        }

        return $query->orderByDesc('occurred_at')->orderByDesc('id');
    }

    private function present(AuditEvent $event): array
    {
        return ['id' => $event->id, 'occurred_at' => $event->occurred_at?->toIso8601String(), 'actor' => $event->actor?->only(['id', 'name']), 'event_key' => $event->event_key, 'subject_type' => $event->subject_type, 'subject_id' => $event->subject_id, 'metadata' => $this->sanitize($event->metadata ?? []), 'chain_key' => $event->chain_key, 'previous_hash' => $event->previous_hash, 'record_hash' => $event->record_hash];
    }

    private function sanitize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $safe = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $key));
                $blocked = in_array($normalized, ['ip', 'iphash', 'address', 'postalcode', 'zipcode'], true) || preg_match('/(password|secret|token|credential|authorization|otp|phone|email|nationalid|healthprofile|insuranceprofile|supportprofile|payload|body|ipaddress|iphash|firstname|lastname|fullname|birth|dob|studentid|guardianid|familyid|medical|diagnos|disability)/', $normalized);
                if ($blocked) {
                    continue;
                }
            }$safe[$key] = $this->sanitize($item);
        }

        return $safe;
    }

    private function csvCell(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        $first = ord($value[0]);
        $startsWithFormula = str_contains('=+-@', $value[0]) || $first < 0x20;
        $formulaAfterWhitespace = preg_match('/^[\\p{Z}\\s]*[=+\\-@]/u', $value) === 1;

        return $startsWithFormula || $formulaAfterWhitespace ? "'".$value : $value;
    }

    private function safeFilters(array $filters): array
    {
        return array_intersect_key($filters, array_flip(['event_key', 'actor_id', 'from', 'to']));
    }
}
