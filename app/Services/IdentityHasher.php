<?php

namespace App\Services;

class IdentityHasher
{
    public function normalize(string $value): string
    {
        $digits = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

        return preg_replace('/\s+/u', '', strtr(trim($value), $digits));
    }

    public function hash(string $value): string
    {
        return hash_hmac('sha256', $this->normalize($value), (string) config('app.key'));
    }
}
