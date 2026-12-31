<?php

namespace App\Services\Billing;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ZibalGateway implements PaymentGateway
{
    public function create(Payment $payment, array $credentials, string $callbackUrl): array
    {
        $merchant = $credentials['merchant'] ?? config('services.zibal.merchant');
        if (! $merchant) {
            throw new RuntimeException('Zibal merchant is not configured for this organization.');
        }
        $response = Http::acceptJson()->asJson()->timeout(15)->post(rtrim(config('services.zibal.base_url'), '/').'/request', [
            'merchant' => $merchant, 'amount' => $payment->amount_rial, 'callbackUrl' => $callbackUrl,
            'description' => mb_substr('School invoice '.$payment->invoice_id, 0, 200), 'orderId' => $payment->id,
        ])->throw()->json();
        if ((int) ($response['result'] ?? 0) !== 100 || empty($response['trackId'])) {
            throw new RuntimeException('Zibal request failed: '.($response['message'] ?? 'unknown error'));
        }
        $track = (string) $response['trackId'];

        return ['track_id' => $track, 'redirect_url' => 'https://gateway.zibal.ir/start/'.$track];
    }

    public function verify(Payment $payment, array $callback, array $credentials): array
    {
        $track = (string) ($callback['trackId'] ?? $callback['track_id'] ?? '');
        if ($track === '' || ! hash_equals((string) $payment->gateway_track_id, $track)) {
            throw new RuntimeException('Zibal callback track id mismatch.');
        }
        $merchant = $credentials['merchant'] ?? config('services.zibal.merchant');
        $data = Http::acceptJson()->asJson()->timeout(15)->post(rtrim(config('services.zibal.base_url'), '/').'/verify', ['merchant' => $merchant, 'trackId' => $track])->throw()->json();
        $result = (int) ($data['result'] ?? 0);
        if (! in_array($result, [100, 201], true)) {
            throw new RuntimeException('Zibal verification failed: '.($data['message'] ?? 'unknown error'));
        }
        if (! isset($data['amount']) || (int) $data['amount'] !== (int) $payment->amount_rial) {
            throw new RuntimeException('Zibal amount missing or mismatched.');
        }

        return ['reference' => (string) ($data['refNumber'] ?? $data['ref_number'] ?? ''), 'card_masked' => $data['cardNumber'] ?? null, 'provider_code' => $result];
    }
}
