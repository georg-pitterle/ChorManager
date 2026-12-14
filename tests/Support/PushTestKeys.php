<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Echte Geräteschlüssel für Push-Tests: ein Punkt auf P-256, wie ihn ein
 * Browser liefert. 65 beliebige Bytes reichen nicht - sie liegen fast nie auf
 * der Kurve, und daran scheitert die Verschlüsselung.
 */
final class PushTestKeys
{
    public static function devicePublicKey(): string
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new \RuntimeException('P-256-Schlüssel ließ sich nicht erzeugen.');
        }
        $details = openssl_pkey_get_details($key);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        return self::base64Url("\x04" . $x . $y);
    }

    /** 65 Byte im richtigen Format, aber kein Punkt auf der Kurve. */
    public static function offCurvePublicKey(): string
    {
        return self::base64Url("\x04" . str_repeat("\x11", 64));
    }

    public static function authToken(): string
    {
        return self::base64Url(random_bytes(16));
    }

    public static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
