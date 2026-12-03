<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Model;

/**
 * Turns an email address and a shipping address into the hashes stored in mconnect_guest_coupon_usage.
 * Only hashes are stored and compared, never the plain values.
 */
class Identity
{
    private const GMAIL_DOMAINS = ['gmail.com', 'googlemail.com'];

    public function lowerEmail(?string $email): string
    {
        $email = strtolower(trim((string)$email));
        return strpos($email, '@') !== false ? $email : '';
    }

    /**
     * Lowercase, drop "+tag" from the local part, drop dots for Gmail and treat googlemail.com as gmail.com.
     */
    public function normalizeEmail(?string $email): string
    {
        $email = $this->lowerEmail($email);
        if ($email === '') {
            return '';
        }
        $at = strrpos($email, '@');
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $plus = strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = substr($local, 0, $plus);
        }
        if (in_array($domain, self::GMAIL_DOMAINS, true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }
        if ($local === '') {
            return '';
        }
        return $local . '@' . $domain;
    }

    public function emailHash(?string $email): string
    {
        $email = $this->lowerEmail($email);
        return $email !== '' ? hash('sha256', $email) : '';
    }

    public function normalizedEmailHash(?string $email): string
    {
        $email = $this->normalizeEmail($email);
        return $email !== '' ? hash('sha256', $email) : '';
    }

    /**
     * @param string|string[]|null $street
     */
    public function addressHash($street, ?string $postcode, ?string $countryId): ?string
    {
        if (is_array($street)) {
            $street = implode(' ', $street);
        }
        $street = $this->squash((string)$street);
        $postcode = $this->squash((string)$postcode);
        $countryId = $this->squash((string)$countryId);
        if ($street === '' || $postcode === '' || $countryId === '') {
            return null;
        }
        return hash('sha256', $street . '|' . $postcode . '|' . $countryId);
    }

    private function squash(string $value): string
    {
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        return (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
    }
}
