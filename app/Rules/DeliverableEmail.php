<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;

/**
 * Validates that an email address is deliverable in non-testing environments
 * by rejecting reserved/dummy domains and verifying DNS MX/A records.
 */
class DeliverableEmail implements ValidationRule
{
    /**
     * Reserved or common dummy domains that cannot receive real mail (RFC 2606 / RFC 7505).
     *
     * @var array<int, string>
     */
    private const BLOCKED_DOMAINS = [
        'example.com',
        'example.org',
        'example.net',
        'test.com',
        'invalid',
        'localhost',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || trim($value) === '') {
            return;
        }

        // Skip external DNS and dummy-domain restrictions during automated tests
        // because test suites rely on @example.com fixtures.
        if (app()->environment('testing')) {
            return;
        }

        $email = strtolower(trim($value));
        $atPos = strrpos($email, '@');
        $domain = $atPos !== false ? substr($email, $atPos + 1) : '';

        if ($domain === '' || self::isBlockedDomain($domain)) {
            $fail('Domain email contoh/fiktif tidak diperbolehkan. Gunakan alamat email aktif yang dapat menerima pesan.');
            return;
        }

        $dnsValidator = Validator::make(
            ['email' => $email],
            ['email' => ['email:rfc,filter,dns']]
        );

        if ($dnsValidator->fails()) {
            $fail('Domain alamat email tersebut tidak ditemukan atau tidak dapat menerima email. Periksa kembali penulisan email Anda.');
        }
    }

    public static function isBlockedDomain(string $domain): bool
    {
        $domain = strtolower(trim($domain));

        foreach (self::BLOCKED_DOMAINS as $blocked) {
            if ($domain === $blocked || str_ends_with($domain, '.' . $blocked)) {
                return true;
            }
        }

        return false;
    }
}
