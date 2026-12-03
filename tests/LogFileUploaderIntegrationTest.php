<?php

declare(strict_types=1);

use ChargerEmulator\Domain\LogFileUploader;

it('uploads an OCPP 1.6 diagnostics file to an FTP server', function (): void {
    $directory = sys_get_temp_dir() . '/charger-ftp-upload-' . bin2hex(random_bytes(6));
    mkdir($directory, 0775, true);
    $port = findOpenPort();
    $capturePath = $directory . '/uploaded.log';
    $server = null;

    try {
        $server = startProcess([PHP_BINARY, __DIR__ . '/fixtures/ftp-upload-server.php'], [
            'PATH' => (string) getenv('PATH'),
            'FTP_TEST_PORT' => (string) $port,
            'FTP_CAPTURE_PATH' => $capturePath,
        ]);
        waitUntilAvailable($port);

        $uploaded = (new LogFileUploader())->upload(
            "ftp://anonymous:anonymous%40@127.0.0.1:{$port}/logs/",
            'diagnostics-1.log',
            "OCPP diagnostics payload\n",
        );

        expect($uploaded)->toBeTrue()
            ->and(file_get_contents($capturePath))->toBe("OCPP diagnostics payload\n");
    } finally {
        if (is_resource($server)) {
            stopProcess($server);
        }
        if (is_file($capturePath)) {
            unlink($capturePath);
        }
        rmdir($directory);
    }
})->group('integration');
