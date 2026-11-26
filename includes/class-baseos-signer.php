<?php

class BaseOS_Signer
{
    public static function verify($payload, $secret, $id, $timestamp, $signature_header, $tolerance = 300)
    {
        if (abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }
        $expected = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$payload, $secret, true));
        foreach (preg_split('/\s+/', trim((string) $signature_header)) as $part) {
            if (strpos($part, 'v1,') !== 0) {
                continue;
            }
            $got = substr($part, 3);
            if (hash_equals($expected, $got)) {
                return true;
            }
        }

        return false;
    }

    public static function sign($payload, $secret, $id = null, $timestamp = null)
    {
        $id = $id ?: ('req_'.bin2hex(random_bytes(8)));
        $timestamp = $timestamp ?: time();
        $sig = base64_encode(hash_hmac('sha256', $id.'.'.$timestamp.'.'.$payload, $secret, true));

        return [
            'id' => $id,
            'timestamp' => $timestamp,
            'signature' => 'v1,'.$sig,
        ];
    }
}
