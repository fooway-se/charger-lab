<?php

declare(strict_types=1);

$port = (int) (getenv('FTP_TEST_PORT') ?: 0);
$capturePath = getenv('FTP_CAPTURE_PATH') ?: '';
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errorNumber, $errorMessage);
if (!is_resource($server)) {
    fwrite(STDERR, $errorMessage . "\n");
    exit(1);
}

while (is_resource($client = @stream_socket_accept($server, 1))) {
    fwrite($client, "220 Local FTP test server ready\r\n");
    $passiveServer = null;
    while (is_resource($client) && ($line = fgets($client)) !== false) {
        [$command, $argument] = array_pad(explode(' ', trim($line), 2), 2, '');
        switch (strtoupper($command)) {
            case 'USER':
                fwrite($client, "331 Password required\r\n");
                break;
            case 'PASS':
                fwrite($client, "230 Logged in\r\n");
                break;
            case 'SYST':
                fwrite($client, "215 UNIX Type: L8\r\n");
                break;
            case 'FEAT':
                fwrite($client, "211-Features\r\n211 End\r\n");
                break;
            case 'PWD':
                fwrite($client, "257 \"/\" is the current directory\r\n");
                break;
            case 'TYPE':
                fwrite($client, "200 Type set\r\n");
                break;
            case 'PASV':
                $passiveServer = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
                $address = is_resource($passiveServer) ? stream_socket_get_name($passiveServer, false) : false;
                if (!is_string($address)) {
                    fwrite($client, "425 Cannot open passive connection\r\n");
                    break;
                }
                $dataPort = (int) substr($address, strrpos($address, ':') + 1);
                fwrite($client, '227 Entering Passive Mode (127,0,0,1,' . intdiv($dataPort, 256) . ',' . ($dataPort % 256) . ")\r\n");
                break;
            case 'STOR':
                fwrite($client, "150 Opening data connection\r\n");
                $dataClient = is_resource($passiveServer) ? @stream_socket_accept($passiveServer, 3) : false;
                $contents = is_resource($dataClient) ? stream_get_contents($dataClient) : false;
                if (is_resource($dataClient)) {
                    fclose($dataClient);
                }
                if (is_resource($passiveServer)) {
                    fclose($passiveServer);
                    $passiveServer = null;
                }
                $stored = is_string($contents) && $capturePath !== ''
                    && file_put_contents($capturePath, $contents, LOCK_EX) !== false;
                fwrite($client, $stored ? "226 Transfer complete\r\n" : "550 Transfer failed\r\n");
                break;
            case 'QUIT':
                fwrite($client, "221 Goodbye\r\n");
                break 2;
            default:
                fwrite($client, "200 Command ok\r\n");
                break;
        }
    }
    if (is_resource($passiveServer)) {
        fclose($passiveServer);
    }
    if (is_resource($client)) {
        fclose($client);
    }
}

fclose($server);
