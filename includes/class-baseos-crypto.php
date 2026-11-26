<?php

class BaseOS_Crypto
{
    public static function encrypt($plain)
    {
        $key = self::key();
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);

        return base64_encode($iv.$cipher);
    }

    public static function decrypt($blob)
    {
        $raw = base64_decode((string) $blob, true);
        if ($raw === false || strlen($raw) < 17) {
            return null;
        }
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', self::key(), OPENSSL_RAW_DATA, $iv);

        return $plain === false ? null : $plain;
    }

    private static function key()
    {
        $material = (defined('AUTH_KEY') ? AUTH_KEY : '').(defined('SECURE_AUTH_SALT') ? SECURE_AUTH_SALT : 'baseos');

        return hash('sha256', $material, true);
    }
}
