<?php

declare(strict_types=1);

namespace ChargerEmulator\Domain;

use ChargerEmulator\Protocol\TlsPolicy;

/** Uploads station log documents to the HTTP(S) location supplied by the CSMS. */
final class LogFileUploader implements LogUploader
{
    public function upload(string $remoteLocation, string $filename, string $contents): bool
    {
        try {
            $scheme = parse_url($remoteLocation, PHP_URL_SCHEME);
        } catch (\ValueError) {
            return false;
        }
        if (in_array($scheme, ['ftp', 'ftps'], true)) {
            return $this->uploadFtp($remoteLocation, $filename, $contents, $scheme === 'ftps');
        }

        $url = $remoteLocation;
        if (str_ends_with((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/')) {
            $url .= rawurlencode($filename);
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", [
                    'Content-Type: application/octet-stream',
                    'Content-Disposition: attachment; filename="' . addcslashes($filename, '"\\') . '"',
                    'Content-Length: ' . strlen($contents),
                    'Connection: close',
                ]),
                'content' => $contents,
                'timeout' => 3,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'crypto_method' => TlsPolicy::clientCryptoMethod(),
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        set_error_handler(static fn (): bool => true);
        try {
            $response = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }

        if (!is_string($response)) {
            return false;
        }

        $responseHeaders = $http_response_header ?? [];
        foreach ($responseHeaders as $header) {
            if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $header, $matches) === 1) {
                return (int) $matches[1] >= 200 && (int) $matches[1] < 300;
            }
        }

        return false;
    }

    private function uploadFtp(string $remoteLocation, string $filename, string $contents, bool $secure): bool
    {
        $parts = parse_url($remoteLocation);
        $connect = $secure ? 'ftp_ssl_connect' : 'ftp_connect';
        if (!is_array($parts) || !isset($parts['host']) || !function_exists($connect)) {
            return false;
        }

        $connection = @$connect($parts['host'], $parts['port'] ?? ($secure ? 990 : 21), 3);
        if ($connection === false) {
            return false;
        }

        try {
            $username = isset($parts['user']) ? rawurldecode($parts['user']) : 'anonymous';
            $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : 'anonymous@';
            if (!@ftp_login($connection, $username, $password) || !@ftp_pasv($connection, true)) {
                return false;
            }

            $remotePath = rawurldecode($parts['path'] ?? '/');
            if (str_ends_with($remotePath, '/')) {
                $remotePath .= rawurlencode($filename);
            }
            $stream = fopen('php://temp', 'r+b');
            if (!is_resource($stream)) {
                return false;
            }
            fwrite($stream, $contents);
            rewind($stream);
            try {
                return @ftp_fput($connection, $remotePath, $stream, FTP_BINARY);
            } finally {
                fclose($stream);
            }
        } finally {
            @ftp_close($connection);
        }
    }
}
