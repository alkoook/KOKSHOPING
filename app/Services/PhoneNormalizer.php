<?php

namespace App\Services;

use Illuminate\Support\Str;

class PhoneNormalizer
{
    public function normalize(string $phone): string
    {
        $latinDigits = strtr(Str::squish($phone), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $digits = preg_replace('/\D+/', '', $latinDigits) ?? '';

        if (str_starts_with($digits, '00963')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '963'.substr($digits, 1);
        } elseif (preg_match('/^9[0-9]{8}$/', $digits) === 1) {
            $digits = '963'.$digits;
        }

        return $digits === '' ? '' : '+'.$digits;
    }

    public function isValid(string $phone): bool
    {
        $digits = ltrim($this->normalize($phone), '+');

        return strlen($digits) >= 8 && strlen($digits) <= 15;
    }
}
