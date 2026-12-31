<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FamilyGuardian;
use App\Models\Invoice;
use App\Models\Student;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InvoiceController extends Controller
{
    public function studentOptions(Request $request)
    {
        $membership = $request->attributes->get('membership');
        $canManage = $request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.manage') ?? false);
        abort_unless($canManage, 403);
        $filters = $request->validate(['q' => 'sometimes|nullable|string|max:120', 'page' => 'sometimes|integer|min:1']);
        $term = trim($filters['q'] ?? '');
        $organization = $request->attributes->get('organization');
        $page = Student::where('organization_id', $organization->id)->where('registration_status', 'active')->when($term !== '', fn ($query) => $query->where(fn ($search) => $search->where('first_name', 'like', '%'.$term.'%')->orWhere('last_name', 'like', '%'.$term.'%')->orWhere('student_number', 'like', '%'.$term.'%')))->orderBy('last_name')->orderBy('first_name')->paginate(50, ['id', 'first_name', 'last_name', 'student_number', 'grade']);
        $page->getCollection()->transform(fn ($student) => ['id' => $student->id, 'first_name' => $student->first_name, 'last_name' => $student->last_name, 'student_number' => $student->student_number, 'grade' => $student->grade]);

        return response()->json($page)->header('Cache-Control', 'no-store, private');
    }

    public function index(Request $request)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $query = Invoice::where('organization_id', $org->id)->whereHas('student', fn ($q) => $q->where('organization_id', $org->id))->with(['student' => fn ($q) => $q->where('organization_id', $org->id)->select(['id', 'organization_id', 'first_name', 'last_name', 'student_number', 'family_id'])]);
        $canManage = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.view_all') ?? false);
        if (! $canManage) {
            $studentIds = Student::where('organization_id', $org->id)->where('user_id', $user->id)->pluck('id');
            $guardianFamilyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->where('can_view_financials', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id');
            $familyStudentIds = Student::where('organization_id', $org->id)->whereIn('family_id', $guardianFamilyIds)->pluck('id');
            $query->whereIn('student_id', $studentIds->merge($familyStudentIds)->unique());
        }
        $page = $query->latest()->paginate(30);
        $staffCanPay = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.manage') ?? false);
        $payableFamilyIds = [];
        if (! $staffCanPay) {
            $payableFamilyIds = FamilyGuardian::where('user_id', $user->id)->where('is_deceased', false)->where('can_pay', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->pluck('family_id')->all();
        }$page->getCollection()->transform(function ($invoice) use ($staffCanPay, $payableFamilyIds, $canManage) {
            if (! $canManage) {
                $invoice->makeHidden('metadata');
            }$invoice->setAttribute('can_pay', $staffCanPay || in_array($invoice->student?->family_id, $payableFamilyIds, true));

            return $invoice;
        });

        return $page;
    }

    public function create(Request $request, AuditLogger $audit)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.manage') ?? false), 403);
        $data = $request->validate(['student_id' => 'required|ulid', 'title' => 'required|string|max:200', 'amount_rial' => 'required|integer|min:1|max:100000000000', 'due_date' => 'nullable|date|after_or_equal:today', 'metadata' => 'sometimes|array']);
        $invoice = DB::transaction(function () use ($org, $data, $audit) {
            $student = Student::where('organization_id', $org->id)->where('registration_status', 'active')->whereKey($data['student_id'])->lockForUpdate()->firstOrFail();
            $invoice = Invoice::create(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'student_id' => $student->id, 'number' => 'INV-'.$org->id.'-'.strtoupper(Str::random(8)), 'title' => $data['title'], 'amount_rial' => $data['amount_rial'], 'paid_rial' => 0, 'due_date' => $data['due_date'] ?? null, 'status' => 'unpaid', 'metadata' => $data['metadata'] ?? []]);
            $audit->record('invoice.created', $org->id, $invoice, ['amount_rial' => $invoice->amount_rial, 'student_id' => $student->id]);

            return $invoice;
        }, 3);

        return response()->json(['invoice' => $invoice], 201);
    }

    public function show(Request $request, string $invoiceId)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $invoice = Invoice::where('organization_id', $org->id)->whereHas('student', fn ($q) => $q->where('organization_id', $org->id))->whereKey($invoiceId)->with(['student' => fn ($q) => $q->where('organization_id', $org->id)->select(['id', 'organization_id', 'first_name', 'last_name', 'student_number', 'user_id', 'family_id']), 'payments' => fn ($q) => $q->where('organization_id', $org->id)->where('status', 'paid')->select(['id', 'organization_id', 'invoice_id', 'provider', 'amount_rial', 'gateway_reference', 'verified_at'])])->firstOrFail();
        $isFinance = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.view_all') ?? false);
        if (! $isFinance) {
            $guardian = FamilyGuardian::where('family_id', $invoice->student->family_id)->where('user_id', $user->id)->where('is_deceased', false)->where('can_view_financials', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->exists();
            $isStudent = $invoice->student->user_id === $user->id;
            abort_unless($guardian || $isStudent, 403);
            $invoice->makeHidden('metadata');
        }

        return response()->json(['invoice' => $invoice]);
    }
}
