<?php
declare(strict_types=1);

namespace App;

final class Crypto
{
    private const CIPHER = 'aes-256-cbc';

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $key = hash('sha256', Config::appKey(), true);
        if (function_exists('openssl_encrypt')) {
            $ivLen = openssl_cipher_iv_length(self::CIPHER);
            $iv = random_bytes($ivLen);
            $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);
            if ($cipher !== false) {
                return 'v1:' . base64_encode($iv . $cipher);
            }
        }
        return 'b64:' . base64_encode($plain);
    }

    public static function decrypt(string $encoded): string
    {
        if ($encoded === '') {
            return '';
        }
        if (str_starts_with($encoded, 'v1:')) {
            $raw = base64_decode(substr($encoded, 3), true);
            if ($raw === false || !function_exists('openssl_decrypt')) {
                return '';
            }
            $key = hash('sha256', Config::appKey(), true);
            $ivLen = openssl_cipher_iv_length(self::CIPHER);
            if (strlen($raw) <= $ivLen) {
                return '';
            }
            $iv = substr($raw, 0, $ivLen);
            $cipher = substr($raw, $ivLen);
            $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);
            return $plain === false ? '' : $plain;
        }
        if (str_starts_with($encoded, 'b64:')) {
            $plain = base64_decode(substr($encoded, 4), true);
            return $plain === false ? '' : $plain;
        }
        return $encoded;
    }
}
