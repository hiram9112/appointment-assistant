<?php

namespace App\Application\Customer;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final class NormalizeCustomerPhone
{
    /** Return the canonical contact number, or null if absent, invalid or ambiguous. */
    public function handle(?string $phone, ?string $countryCode): ?string
    {
        if ($phone === null || ! preg_match('/\A\p{Zs}*\+?(?=[0-9(])(?:[0-9\p{Zs}.-]|\([0-9]+\))+(?<=[0-9)])\p{Zs}*\z/u', $phone)) {
            return null;
        }

        $compact = preg_replace('/[\p{Zs}.()-]/u', '', $phone);
        if (str_starts_with($compact, '00')) {
            $compact = '+'.substr($compact, 2);
        }

        if (str_starts_with($compact, '+')) {
            return $this->canonical($compact, null) === $compact ? $compact : null;
        }

        $region = strtoupper(trim($countryCode ?? ''));
        $callingCode = PhoneNumberUtil::getInstance()->getCountryCodeForRegion($region);
        if ($callingCode === 0) {
            return null;
        }

        $national = $this->canonical($compact, $region);
        if (! str_starts_with($compact, (string) $callingCode)) {
            return $national;
        }

        // A bare country calling code is usable only if it cannot address a different valid number.
        $withCallingCode = '+'.$compact;
        if ($this->canonical($withCallingCode, $region) !== $withCallingCode) {
            return $national;
        }

        return $national === null || $national === $withCallingCode ? $withCallingCode : null;
    }

    private function canonical(string $phone, ?string $region): ?string
    {
        $numbers = PhoneNumberUtil::getInstance();
        try {
            $number = $numbers->parse($phone, $region);
        } catch (NumberParseException) {
            return null;
        }

        $valid = $region === null
            ? $numbers->isValidNumber($number)
            : $numbers->isValidNumberForRegion($number, $region);
        if (! $valid) {
            return null;
        }

        $formatted = $numbers->format($number, PhoneNumberFormat::E164);

        return strlen($formatted) <= 16 ? $formatted : null;
    }
}
