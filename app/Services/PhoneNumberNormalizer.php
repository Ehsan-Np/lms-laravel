<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class PhoneNumberNormalizer
{
    public function normalizeIranianMobile(string $phone): string
    {
        $digits = [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ];
        $phone = preg_replace('/[^0-9+]/', '', strtr($phone, $digits));
        if (str_starts_with($phone, '+98')) {
            $phone = '0'.substr($phone, 3);
        } elseif (str_starts_with($phone, '0098')) {
            $phone = '0'.substr($phone, 4);
        } elseif (str_starts_with($phone, '98') && strlen($phone) === 12) {
            $phone = '0'.substr($phone, 2);
        }

        if (! preg_match('/^09\d{9}$/', $phone)) {
            throw ValidationException::withMessages(['phone' => 'شماره موبایل ایران معتبر نیست.']);
        }

        return $phone;
    }
}
