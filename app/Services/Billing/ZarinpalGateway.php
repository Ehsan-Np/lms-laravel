<?php

namespace App\Services\Billing;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ZarinpalGateway implements PaymentGateway
{
    public function create(Payment $payment, array $credentials, string $callbackUrl): array
    {
        $merchant = $credentials['merchant_id'] ?? config('services.zarinpal.merchant_id');
        if (! $merchant) {
            throw new RuntimeException('Zarinpal merchant id is not configured for this organization.');
        }
        $data = Http::acceptJson()->asJson()->timeout(15)->post(rtrim(config('services.zarinpal.base_url'), '/').'/payment/request.json', [
            'merchant_id' => $merchant, 'amount' => $payment->amount_rial, 'currency' => 'IRR', 'callback_url' => $callbackUrl,
            'description' => mb_substr('School invoice '.$payment->invoice_id, 0, 200), 'metadata' => ['order_id' => $payment->id],
        ])->throw()->json();
        $body = $data['data'] ?? [];
        if ((int) ($body['code'] ?? 0) !== 100 || empty($body['authority'])) {
            throw new RuntimeException('Zarinpal request failed: '.($body['message'] ?? 'unknown error'));
        }
        $authority = (string) $body['authority'];

        return ['track_id' => $authority, 'redirect_url' => 'https://www.zarinpal.com/pg/StartPay/'.$authority];
    }

    public function verify(Payment $payment, array $callback, array $credentials): array
    {
        $authority = (string) ($callback['Authority'] ?? $callback['authority'] ?? '');
        if ($authority === '' || ! hash_equals((string) $payment->gateway_track_id, $authority)) {
            throw new RuntimeException('Zarinpal authority mismatch.');
        }
        if (strtoupper((string) ($callback['Status'] ?? '')) !== 'OK') {
            throw new RuntimeException('Payment was cancelled or rejected by the customer.');
        }
        $merchant = $credentials['merchant_id'] ?? config('services.zarinpal.merchant_id');
        $data = Http::acceptJson()->asJson()->timeout(15)->post(rtrim(config('services.zarinpal.base_url'), '/').'/payment/verify.json', [
            'merchant_id' => $merchant, 'amount' => $payment->amount_rial, 'authority' => $authority,
        ])->throw()->json();
        $body = $data['data'] ?? [];
        $code = (int) ($body['code'] ?? 0);
        if (! in_array($code, [100, 101], true)) {
            throw new RuntimeException('Zarinpal verification failed: '.($body['message'] ?? 'unknown error'));
        }

        return ['reference' => (string) ($body['ref_id'] ?? ''), 'card_masked' => $body['card_pan'] ?? null, 'provider_code' => $code];
    }
}
