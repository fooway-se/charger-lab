<?php

declare(strict_types=1);

namespace ChargerEmulator\Protocol;

/** TLS versions allowed by the station emulator for secure transport. */
final class TlsPolicy
{
    public static function clientCryptoMethod(): int
    {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= constant('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT');
        }

        return $method;
    }

    public static function isVersionNegotiationFailure(string $message): bool
    {
        return preg_match('/(?:unsupported protocol|protocol version|no protocols available)/i', $message) === 1;
    }

    public static function isCertificateVerificationFailure(string $message): bool
    {
        return preg_match(
            '/(?:certificate verify failed|self-signed certificate|unable to (?:get|verify) .*certificate|certificate has expired|certificate is not yet valid|peer certificate.*(?:did not match|does not match)|hostname mismatch|no subject alternative name matching)/i',
            $message,
        ) === 1;
    }
}
