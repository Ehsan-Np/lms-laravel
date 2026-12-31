<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FamilyGuardian;
use App\Models\Invoice;
use App\Models\OrganizationIntegration;
use App\Models\Payment;
use App\Services\AuditLogger;
use App\Services\Billing\PaymentGatewayFactory;
use App\Services\NotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PaymentController extends Controller
{
    public function checkout(Request $request, string $invoiceId, PaymentGatewayFactory $gateways, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $provider = $request->validate(['provider' => 'required|in:zibal,zarinpal'])['provider'];
        // The configuration check runs only after the payer's authorization for this invoice,
        // so an unrelated account cannot learn whether a school's gateway is enabled.
        $integration = OrganizationIntegration::where('organization_id', $org->id)->where('provider', 'payment_'.$provider)->where('enabled', true)->first();
        $idempotencyKey = trim((string) $request->header('Idempotency-Key'));
        abort_if(strlen($idempotencyKey) < 12 || strlen($idempotencyKey) > 128, 422, 'Idempotency-Key معتبر ارسال کنید.');

        $result = DB::transaction(function () use ($invoiceId, $org, $request, $idempotencyKey, $provider, $notifications, $integration) {
            $invoice = Invoice::where('organization_id', $org->id)->whereHas('student', fn ($q) => $q->where('organization_id', $org->id))->whereKey($invoiceId)->lockForUpdate()->firstOrFail();
            $student = $invoice->student()->where('organization_id', $org->id)->with('family.guardians')->firstOrFail();
            $payer = $request->user();
            $membership = $request->attributes->get('membership');
            $isOrgAdmin = $payer->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.manage') ?? false);
            $guardian = $student->family?->guardians()->where('user_id', $payer->id)->where('is_deceased', false)->where('can_pay', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->first();
            abort_unless($isOrgAdmin || $guardian, 403, 'برای این دانش‌آموز اجازه‌ی پرداخت ندارید.');
            abort_unless($integration, 422, 'درگاه انتخاب‌شده برای این مدرسه هنوز توسط مدیر پیکربندی نشده است.');

            if ($invoice->status === 'paid' || $invoice->paid_rial >= $invoice->amount_rial) {
                $paidByOther = $invoice->payments()->where('organization_id', $org->id)->where('status', 'paid')->where('payer_id', '!=', $payer->id)->latest('verified_at')->first();
                if ($paidByOther) {
                    $notifications->notify($payer, $org, 'invoice.already_paid_by_other_guardian', 'این صورتحساب قبلاً پرداخت شده است', 'این صورتحساب توسط سرپرست دیگر پرداخت شده؛ پرداخت دیگری انجام ندهید.', ['invoice_id' => $invoice->id, 'payer_id' => $paidByOther->payer_id], 'guardian');
                }

                return ['error' => 'already_paid', 'invoice' => $invoice, 'paid_by_other' => $paidByOther];
            }
            $reused = Payment::where('organization_id', $org->id)->where('idempotency_key', $idempotencyKey)->where('payer_id', $payer->id)->first();
            if ($reused) {
                abort_if($reused->invoice_id !== $invoice->id || $reused->provider !== $provider, 409, 'Idempotency-Key قبلاً برای صورتحساب یا درگاه دیگری استفاده شده است.');
                abort_if(in_array($reused->status, ['failed', 'verification_failed'], true), 409, 'این درخواست پرداخت ناموفق بوده؛ با یک Idempotency-Key جدید تلاش کنید.');

                return ['payment' => $reused, 'reused' => true];
            }
            // Never release an ambiguous gateway attempt just because it is old; it may have charged the payer.
            $openPayment = $invoice->payments()->where('organization_id', $org->id)->whereIn('status', ['initiated', 'pending', 'verification_failed'])->latest()->first();
            if ($openPayment) {
                if ($openPayment->payer_id !== $payer->id || $openPayment->provider !== $provider) {
                    $notifications->notify($payer, $org, 'invoice.payment_in_progress', 'پرداخت در حال انجام است', 'برای جلوگیری از پرداخت تکراری، ابتدا وضعیت پرداخت این صورتحساب را بررسی کنید.', ['invoice_id' => $invoice->id], 'guardian');

                    return ['error' => 'payment_in_progress', 'invoice' => $invoice];
                }

                return ['payment' => $openPayment, 'reused' => true];
            }
            $amount = max(0, (int) $invoice->amount_rial - (int) $invoice->paid_rial);
            abort_if($amount <= 0, 409, 'مبلغ قابل پرداخت وجود ندارد.');
            $payment = Payment::create([
                'id' => (string) Str::ulid(), 'organization_id' => $org->id, 'invoice_id' => $invoice->id, 'payer_id' => $payer->id,
                'provider' => $provider, 'amount_rial' => $amount, 'currency' => 'IRR', 'status' => 'initiated', 'idempotency_key' => $idempotencyKey,
            ]);
            $invoice->update(['status' => 'processing']);

            return ['payment' => $payment, 'reused' => false];
        }, 3);

        if (isset($result['error'])) {
            return response()->json(['message' => $result['error'] === 'already_paid' ? 'این صورتحساب قبلاً تسویه شده است.' : 'برای این صورتحساب یک پرداخت در حال انجام وجود دارد.', 'code' => $result['error'], 'invoice_id' => $result['invoice']->id ?? null], 409);
        }
        $payment = $result['payment'];
        if ($result['reused'] ?? false) {
            if ($payment->status === 'verification_failed') {
                return response()->json(['message' => 'وضعیت تلاش قبلی هنوز از درگاه قابل تأیید نیست؛ برای جلوگیری از برداشت تکراری، پرداخت جدید مسدود شده است.', 'code' => 'payment_reconciliation_required', 'payment_id' => $payment->id], 409);
            }
            if ($payment->gateway_track_id) {
                $redirect = $payment->provider === 'zibal' ? 'https://gateway.zibal.ir/start/'.$payment->gateway_track_id : 'https://www.zarinpal.com/pg/StartPay/'.$payment->gateway_track_id;

                return response()->json(['payment_id' => $payment->id, 'status' => $payment->status, 'redirect_url' => $redirect, 'reused' => true]);
            }

            return response()->json(['payment_id' => $payment->id, 'status' => $payment->status, 'message' => 'درخواست قبلی هنوز به درگاه ارسال/ثبت می‌شود؛ تلاش جدیدی ایجاد نشد.'], 202);
        }
        $callbackUrl = route('api.payments.callback', ['provider' => $provider, 'payment' => $payment->id]);
        try {
            $response = $gateways->make($provider)->create($payment, $integration->credentials ?? [], $callbackUrl);
            $payment = DB::transaction(function () use ($payment, $response) {
                $locked = Payment::where('organization_id', $payment->organization_id)->whereKey($payment->id)->whereHas('invoice', fn ($invoice) => $invoice->where('organization_id', $payment->organization_id)->whereHas('student', fn ($student) => $student->where('organization_id', $payment->organization_id)))->lockForUpdate()->firstOrFail();
                if ($locked->status === 'initiated') {
                    $locked->update(['gateway_track_id' => $response['track_id'], 'status' => 'pending']);
                }

                return $locked->fresh();
            }, 3);
            $audit->record('payment.checkout_started', $org->id, $payment, ['provider' => $provider, 'amount_rial' => $payment->amount_rial]);
            if ($payment->status === 'paid') {
                return response()->json(['payment_id' => $payment->id, 'status' => 'paid', 'message' => 'پرداخت پیش از بازگشت از درگاه تأیید شد.']);
            }
            if ($payment->gateway_track_id !== $response['track_id']) {
                return response()->json(['message' => 'وضعیت پرداخت تغییر کرده است؛ برای جلوگیری از پرداخت تکراری، وضعیت را بررسی کنید.', 'code' => 'payment_state_changed', 'payment_id' => $payment->id], 409);
            }

            return response()->json(['payment_id' => $payment->id, 'redirect_url' => $response['redirect_url'], 'status' => $payment->status]);
        } catch (Throwable $e) {
            DB::transaction(function () use ($payment) {
                $locked = Payment::where('organization_id', $payment->organization_id)->whereKey($payment->id)->whereHas('invoice', fn ($invoice) => $invoice->where('organization_id', $payment->organization_id)->whereHas('student', fn ($student) => $student->where('organization_id', $payment->organization_id)))->lockForUpdate()->first();
                if ($locked && $locked->status === 'initiated') {
                    $locked->update(['status' => 'verification_failed']);
                }
            }, 3);
            logger()->warning('Payment checkout outcome is ambiguous; invoice is locked for reconciliation', ['payment_id' => $payment->id, 'provider' => $provider, 'exception' => get_class($e)]);

            return response()->json(['message' => 'پاسخ قطعی از درگاه دریافت نشد. برای جلوگیری از برداشت تکراری، تلاش جدید مسدود شد؛ وضعیت را با پشتیبانی مدرسه پیگیری کنید.', 'code' => 'payment_reconciliation_required', 'payment_id' => $payment->id], 502);
        }
    }

    public function adminIndex(Request $request)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.view_all') ?? false), 403);
        $filters = $request->validate(['status' => 'sometimes|nullable|in:initiated,pending,paid,verification_failed,failed']);
        $query = Payment::where('organization_id', $org->id)->whereHas('invoice', fn ($invoice) => $invoice->where('organization_id', $org->id)->whereHas('student', fn ($student) => $student->where('organization_id', $org->id)))->with(['invoice' => fn ($invoice) => $invoice->where('organization_id', $org->id)->select(['id', 'organization_id', 'number', 'title']), 'payer:id,name'])->latest();
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->paginate(50);
        $page->getCollection()->transform(fn ($payment) => ['id' => $payment->id, 'invoice_id' => $payment->invoice_id, 'invoice_number' => $payment->invoice?->number, 'invoice_title' => $payment->invoice?->title, 'payer_name' => $payment->payer?->name, 'provider' => $payment->provider, 'amount_rial' => $payment->amount_rial, 'status' => $payment->status, 'created_at' => $payment->created_at, 'verified_at' => $payment->verified_at]);

        return $page;
    }

    public function status(Request $request, string $paymentId)
    {
        $org = $request->attributes->get('organization');
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $payment = Payment::where('organization_id', $org->id)->whereKey($paymentId)->whereHas('invoice', fn ($invoice) => $invoice->where('organization_id', $org->id)->whereHas('student', fn ($student) => $student->where('organization_id', $org->id)))->with(['invoice' => fn ($invoice) => $invoice->where('organization_id', $org->id)->select(['id', 'organization_id', 'student_id'])->with(['student' => fn ($student) => $student->where('organization_id', $org->id)->select(['id', 'organization_id', 'user_id', 'family_id'])])])->firstOrFail();
        $student = $payment->invoice?->student;
        abort_unless($student, 404);
        $finance = $user->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.view_all') ?? false);
        $guardian = FamilyGuardian::where('family_id', $student->family_id)->where('user_id', $user->id)->where('is_deceased', false)->where('can_view_financials', true)->whereHas('family', fn ($q) => $q->where('organization_id', $org->id)->where('registration_status', 'approved'))->exists();
        abort_unless($finance || $guardian || $payment->payer_id === $user->id, 403);

        return response()->json(['payment_id' => $payment->id, 'invoice_id' => $payment->invoice_id, 'status' => $payment->status, 'amount_rial' => $payment->amount_rial, 'provider' => $payment->provider, 'reference' => $payment->status === 'paid' ? $payment->gateway_reference : null, 'verified_at' => $payment->verified_at]);
    }

    public function reconcile(Request $request, string $paymentId, PaymentGatewayFactory $gateways, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        $org = $request->attributes->get('organization');
        $membership = $request->attributes->get('membership');
        abort_unless($request->user()->is_platform_admin || in_array($membership?->role_key, ['organization_admin', 'school_manager', 'finance'], true) || ($membership?->hasPermission('finance.manage') ?? false), 403);
        $payment = Payment::where('organization_id', $org->id)->whereKey($paymentId)->whereHas('invoice', fn ($invoice) => $invoice->where('organization_id', $org->id)->whereHas('student', fn ($student) => $student->where('organization_id', $org->id)))->firstOrFail();
        if ($payment->status === 'paid') {
            return response()->json(['status' => 'paid', 'payment_id' => $payment->id]);
        }
        abort_unless(in_array($payment->status, ['initiated', 'pending', 'verification_failed'], true), 409, 'این پرداخت در وضعیت قابل تطبیق نیست.');
        if (! $payment->gateway_track_id) {
            return response()->json(['status' => 'reconciliation_required', 'message' => 'شناسه‌ی درگاه در پاسخ اولیه دریافت نشده؛ پیگیری دستی از پنل ارائه‌دهنده لازم است.'], 409);
        }
        $integration = OrganizationIntegration::where('organization_id', $org->id)->where('provider', 'payment_'.$payment->provider)->where('enabled', true)->firstOrFail();
        $callback = $payment->provider === 'zibal' ? ['trackId' => $payment->gateway_track_id] : ['Authority' => $payment->gateway_track_id, 'Status' => 'OK'];
        try {
            $verified = $gateways->make($payment->provider)->verify($payment, $callback, $integration->credentials ?? []);
        } catch (Throwable $e) {
            logger()->warning('Payment reconciliation did not confirm settlement', ['payment_id' => $payment->id, 'provider' => $payment->provider, 'exception' => get_class($e)]);

            return response()->json(['status' => 'unconfirmed', 'message' => 'درگاه هنوز پرداخت را تأیید نکرده است؛ وضعیت مالی تغییر نکرد.'], 202);
        }
        try {
            $settled = $this->settleVerifiedPayment($payment, $verified);
        } catch (Throwable $e) {
            logger()->error('Reconciled payment ledger update failed', ['payment_id' => $payment->id, 'exception' => get_class($e)]);

            return response()->json(['status' => 'verified_pending_ledger', 'message' => 'درگاه پرداخت را تأیید کرده؛ ثبت مالی نیازمند بررسی فنی است.'], 202);
        }
        try {
            $audit->record('payment.reconciled', $org->id, $payment, ['provider' => $payment->provider, 'settled_now' => $settled]);
        } catch (Throwable $e) {
            logger()->error('Payment reconciliation audit failed', ['payment_id' => $payment->id]);
        }
        if ($settled) {
            $this->notifyOtherGuardians($payment, $notifications);
        }

        return response()->json(['status' => 'paid', 'payment_id' => $payment->id, 'settled_now' => $settled]);
    }

    public function callback(Request $request, string $provider, string $paymentId, PaymentGatewayFactory $gateways, AuditLogger $audit, NotificationDispatcher $notifications)
    {
        abort_unless(in_array($provider, ['zibal', 'zarinpal'], true), 404);
        $payment = Payment::where('provider', $provider)->whereKey($paymentId)
            ->whereHas('invoice', fn ($invoice) => $invoice->whereColumn('invoices.organization_id', 'payments.organization_id')->whereHas('student', fn ($student) => $student->whereColumn('students.organization_id', 'invoices.organization_id')))
            ->firstOrFail();
        if ($payment->status === 'paid') {
            return redirect('/?payment=success&payment_id='.$payment->id);
        }
        $integration = OrganizationIntegration::where('organization_id', $payment->organization_id)->where('provider', 'payment_'.$provider)->where('enabled', true)->first();
        abort_unless($integration, 503, 'درگاه پرداخت پیکربندی نشده است.');
        try {
            $callbackData = array_merge($request->query(), $request->input());
            $verified = $gateways->make($provider)->verify($payment, $callbackData, $integration->credentials ?? []);
        } catch (Throwable $e) {
            logger()->warning('Payment provider verification failed', ['payment_id' => $payment->id, 'provider' => $provider, 'exception' => get_class($e)]);

            // A callback can be forged or replayed; do not change the ledger unless provider verification succeeds.
            return redirect('/?payment=verification_failed&payment_id='.$payment->id);
        }

        try {
            $settled = $this->settleVerifiedPayment($payment, $verified);
        } catch (Throwable $e) {
            logger()->error('Verified payment could not be settled; it remains retryable', ['payment_id' => $payment->id, 'provider' => $provider, 'exception' => get_class($e)]);

            return redirect('/?payment=processing&payment_id='.$payment->id);
        }

        try {
            $audit->record('payment.verified', $payment->organization_id, $payment, ['provider' => $provider, 'reference' => $verified['reference'] ?: null, 'settled_now' => $settled]);
        } catch (Throwable $e) {
            logger()->error('Payment audit write failed', ['payment_id' => $payment->id, 'exception' => get_class($e)]);
        }
        if ($settled) {
            try {
                $this->notifyOtherGuardians($payment, $notifications);
            } catch (Throwable $e) {
                logger()->error('Post-payment notification dispatch failed', ['payment_id' => $payment->id, 'exception' => get_class($e)]);
            }
        }

        return redirect('/?payment=success&payment_id='.$payment->id);
    }

    private function settleVerifiedPayment(Payment $payment, array $verified): bool
    {
        return DB::transaction(function () use ($payment, $verified) {
            $locked = Payment::where('organization_id', $payment->organization_id)->whereKey($payment->id)->whereHas('invoice', fn ($invoice) => $invoice->where('organization_id', $payment->organization_id)->whereHas('student', fn ($student) => $student->where('organization_id', $payment->organization_id)))->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return false;
            }
            if (! in_array($locked->status, ['initiated', 'pending', 'verification_failed'], true)) {
                throw new RuntimeException('Payment status is not settleable.');
            }
            $invoice = Invoice::where('organization_id', $locked->organization_id)->whereHas('student', fn ($student) => $student->where('organization_id', $locked->organization_id))->whereKey($locked->invoice_id)->lockForUpdate()->firstOrFail();
            if ($invoice->organization_id !== $locked->organization_id || $locked->amount_rial <= 0) {
                throw new RuntimeException('Payment ledger invariant failed.');
            }
            $paid = (int) $invoice->paid_rial + (int) $locked->amount_rial;
            if ($paid > (int) $invoice->amount_rial) {
                throw new RuntimeException('Overpayment blocked.');
            }
            $locked->update(['status' => 'paid', 'gateway_reference' => $verified['reference'] ?: null, 'card_masked' => $verified['card_masked'] ?: null, 'verified_at' => now()]);
            $invoice->update(['paid_rial' => $paid, 'status' => $paid >= (int) $invoice->amount_rial ? 'paid' : 'partial']);

            return true;
        }, 3);
    }

    private function notifyOtherGuardians(Payment $payment, NotificationDispatcher $notifications): void
    {
        $invoice = $payment->invoice()->where('organization_id', $payment->organization_id)->whereHas('student', fn ($q) => $q->where('organization_id', $payment->organization_id))->with(['student' => fn ($student) => $student->where('organization_id', $payment->organization_id)->with(['organization', 'family' => fn ($family) => $family->where('organization_id', $payment->organization_id)->with('guardians.user')])])->first();
        foreach ($invoice?->student?->family?->guardians ?? [] as $guardian) {
            if ($guardian->user && ! $guardian->is_deceased && $guardian->user_id !== $payment->payer_id && $guardian->can_view_financials && $guardian->family?->organization_id === $payment->organization_id && $guardian->family?->registration_status === 'approved') {
                $notifications->notify($guardian->user, $invoice->student->organization, 'invoice.paid_by_other_guardian', 'پرداخت صورتحساب ثبت شد', 'یکی از سرپرستان این صورتحساب را پرداخت کرده است؛ جزئیات و رسید در پرونده‌ی مالی دانش‌آموز موجود است.', ['invoice_id' => $invoice->id, 'payment_id' => $payment->id], 'guardian');
            }
        }
    }
}
