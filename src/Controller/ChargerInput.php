<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Domain\OutletMap;
use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\WorkspaceSettingsRepository;
use InvalidArgumentException;

/**
 * Parses and validates charger request fields before the controller persists them.
 */
final class ChargerInput
{
    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly WorkspaceSettingsRepository $settings,
    ) {
    }

    public function validatedCharger(int $id, array $input): array
    {
        $current = $this->chargers->get($id);
        if ($current === null) {
            throw new InvalidArgumentException('The requested charger does not exist.');
        }

        $charger = [
            'station_identity' => $this->stringValue($input, 'station_identity', $current['station_identity']),
            'csms_url' => $this->stringValue($input, 'csms_url', $current['csms_url']),
            'csms_password' => $this->passwordValue($input, $current['csms_password']),
            'vendor_name' => $this->stringValue($input, 'vendor_name', $current['vendor_name']),
            'model' => $this->stringValue($input, 'model', $current['model']),
            'serial_number' => $this->stringValue($input, 'serial_number', $current['serial_number']),
            'outlet_count' => $this->integerValue($input, 'outlet_count', (int) $current['outlet_count']),
            'outlet_topology' => $this->stringValue($input, 'outlet_topology', $current['outlet_topology']),
            'protocol_version' => $this->stringValue($input, 'protocol_version', $current['protocol_version']),
            'creation_source' => $this->stringValue($input, 'creation_source', $current['creation_source']),
            'rfid_token' => $this->stringValue($input, 'rfid_token', $current['rfid_token']),
            'uses_default_csms' => $this->booleanValue($input, 'uses_default_csms', (bool) $current['uses_default_csms']),
        ];

        if (!in_array($charger['creation_source'], ['manual', 'csv'], true)) {
            throw new InvalidArgumentException('Choose a valid charger view.');
        }
        if (!in_array($charger['protocol_version'], ['ocpp2.0.1', 'ocpp1.6'], true)) {
            throw new InvalidArgumentException('Choose OCPP 2.0.1 or OCPP 1.6J.');
        }
        if (strlen($charger['rfid_token']) > 36) {
            throw new InvalidArgumentException('RFID token must be 36 characters or fewer.');
        }

        $charger['csms_url'] = $charger['uses_default_csms']
            ? $this->settings->getCsmsUrl()
            : $this->stringValue($input, 'csms_url', $current['csms_url']);

        if ($charger['station_identity'] === '' || $charger['vendor_name'] === '' || $charger['model'] === '') {
            throw new InvalidArgumentException('Station identity, vendor, and model are required.');
        }

        if ($this->chargers->identityInUse($charger['station_identity'], $id)) {
            throw new InvalidArgumentException('Each charger needs a unique station identity.');
        }

        $this->validateCsmsUrl($charger['csms_url']);
        if (str_starts_with($charger['csms_url'], 'wss://')
            && $charger['csms_password'] !== ''
            && strlen($charger['csms_password']) < 16) {
            throw new InvalidArgumentException('Security Profile 2 CSMS passwords must be at least 16 characters.');
        }

        new OutletMap($charger['outlet_count'], $charger['outlet_topology']);

        return $charger;
    }

    public function chargerId(array $input): int
    {
        $id = $this->integerValue($input, 'charger_id', 0);
        if ($id < 1 || $this->chargers->get($id) === null) {
            throw new InvalidArgumentException('Select a valid charger.');
        }

        return $id;
    }

    private function stringValue(array $input, string $key, string $fallback): string
    {
        if (!array_key_exists($key, $input)) {
            return $fallback;
        }

        if (!is_string($input[$key])) {
            throw new InvalidArgumentException("{$key} must be a string.");
        }

        return trim($input[$key]);
    }

    public function integerValue(array $input, string $key, int $fallback): int
    {
        if (!array_key_exists($key, $input)) {
            return $fallback;
        }

        $value = $input[$key];
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new InvalidArgumentException("{$key} must be a whole number.");
    }

    public function requiredString(array $input, string $key): string
    {
        if (!isset($input[$key]) || !is_string($input[$key])) {
            throw new InvalidArgumentException("{$key} must be a string.");
        }

        return trim($input[$key]);
    }

    /**
     * Validates a CSV fleet import and returns persistable rows plus a safe preview.
     * Passwords are kept only in the persistable rows and never included in preview data or errors.
     */
    public function validatedChargerImport(array $input): array
    {
        $errors = [];
        $csv = $input['csv'] ?? null;
        if (!is_string($csv) || trim($csv) === '') {
            return ['chargers' => [], 'rows' => [], 'errors' => ['Paste a CSV with station_identity and password columns.']];
        }
        if (strlen($csv) > 5_000_000) {
            return ['chargers' => [], 'rows' => [], 'errors' => ['CSV must be 5 MB or smaller.']];
        }

        $defaults = [];
        foreach (['vendor_name', 'model', 'outlet_topology'] as $key) {
            try {
                $defaults[$key] = $this->requiredString($input, $key);
            } catch (InvalidArgumentException $exception) {
                $errors[] = ucfirst(str_replace('_', ' ', $key)) . ' is required.';
            }
        }
        try {
            $defaults['outlet_count'] = $this->integerValue($input, 'outlet_count', 0);
        } catch (InvalidArgumentException $exception) {
            $errors[] = 'Outlet count must be a whole number.';
        }

        if (($defaults['vendor_name'] ?? '') === '' || ($defaults['model'] ?? '') === '') {
            $errors[] = 'Vendor and model are required.';
        }
        $csmsUrl = $this->settings->getCsmsUrl();
        try {
            $this->validateCsmsUrl($csmsUrl);
        } catch (InvalidArgumentException $exception) {
            $errors[] = 'Set a valid workspace CSMS WebSocket URL before importing chargers.';
        }
        try {
            new OutletMap($defaults['outlet_count'] ?? 0, $defaults['outlet_topology'] ?? '');
        } catch (InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            return ['chargers' => [], 'rows' => [], 'errors' => ['Unable to read the CSV data.']];
        }
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream, separator: ',', enclosure: '"', escape: '');
        if (!is_array($header)) {
            fclose($stream);

            return ['chargers' => [], 'rows' => [], 'errors' => ['CSV must start with station_identity,password.']];
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
        $header = array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $header);
        $allowedHeaders = [
            ['station_identity', 'password'],
            ['station_identity', 'csms_password'],
            ['station_identity', 'password', 'rfid_token'],
            ['station_identity', 'csms_password', 'rfid_token'],
        ];
        if (!in_array($header, $allowedHeaders, true)) {
            fclose($stream);

            return ['chargers' => [], 'rows' => [], 'errors' => ['CSV columns must be station_identity,password and optional rfid_token.']];
        }

        $chargers = [];
        $previewRows = [];
        $identities = [];
        $line = 1;
        while (($cells = fgetcsv($stream, separator: ',', enclosure: '"', escape: '')) !== false) {
            $line++;
            if ($cells === [null] || (count($cells) === 1 && trim((string) $cells[0]) === '')) {
                continue;
            }
            $missingOptionalRfid = in_array('rfid_token', $header, true)
                && count($cells) === count($header) - 1;
            if (count($cells) !== count($header) && !$missingOptionalRfid) {
                $errors[] = "Row {$line}: expected " . count($header) . ' CSV columns, with the optional RFID value allowed to be blank or omitted.';
                continue;
            }

            $identity = trim((string) ($cells[0] ?? ''));
            $password = (string) ($cells[1] ?? '');
            $rfidToken = trim((string) ($cells[2] ?? ''));
            if ($identity === '' || $password === '') {
                $errors[] = "Row {$line}: station identity and password are required.";
                continue;
            }
            if (strlen($password) > 1024) {
                $errors[] = "Row {$line}: CSMS password must be 1024 bytes or fewer.";
                continue;
            }
            if (strlen($rfidToken) > 36) {
                $errors[] = "Row {$line}: RFID token must be 36 characters or fewer.";
                continue;
            }

            $previewRows[] = ['row' => $line, 'station_identity' => $identity];
            $rowHasError = false;
            if (isset($identities[$identity])) {
                $errors[] = "Row {$line}: station identity is duplicated in this CSV.";
                $rowHasError = true;
            } elseif ($this->chargers->identityInUse($identity, 0)) {
                $errors[] = "Row {$line}: station identity is already configured.";
                $rowHasError = true;
            }
            $identities[$identity] = true;

            if (str_starts_with($csmsUrl, 'wss://') && strlen($password) < 16) {
                $errors[] = "Row {$line}: Security Profile 2 CSMS passwords must be at least 16 characters.";
                $rowHasError = true;
            }
            if ($rowHasError || $errors !== []) {
                continue;
            }

            $chargers[] = [
                'station_identity' => $identity,
                'csms_url' => $csmsUrl,
                'csms_password' => $password,
                'vendor_name' => $defaults['vendor_name'],
                'model' => $defaults['model'],
                'serial_number' => '',
                'outlet_count' => $defaults['outlet_count'],
                'outlet_topology' => $defaults['outlet_topology'],
                'creation_source' => 'csv',
                'rfid_token' => $rfidToken,
                'uses_default_csms' => true,
            ];
            if (count($previewRows) > 10000) {
                $errors[] = 'A single import can contain at most 10,000 chargers.';
                break;
            }
        }
        fclose($stream);

        if ($previewRows === []) {
            $errors[] = 'CSV must contain at least one charger row.';
        }
        if ($errors !== []) {
            $chargers = [];
        }

        return ['chargers' => $chargers, 'rows' => $previewRows, 'errors' => $errors];
    }

    public function validateCsmsUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['ws', 'wss'], true) || !isset($parts['host'])) {
            throw new InvalidArgumentException('Enter a CSMS WebSocket URL starting with ws:// or wss://.');
        }
    }

    public function validateTlsServerName(string $serverName): void
    {
        if ($serverName === '') {
            return;
        }

        if (strlen($serverName) > 253
            || (filter_var($serverName, FILTER_VALIDATE_IP) === false
                && preg_match('/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$/D', $serverName) !== 1)) {
            throw new InvalidArgumentException('TLS server name must be a hostname or IP address.');
        }
    }

    public function booleanValue(array $input, string $key, bool $fallback): bool
    {
        if (!array_key_exists($key, $input)) {
            return $fallback;
        }

        if (is_bool($input[$key])) {
            return $input[$key];
        }
        if (is_string($input[$key]) && in_array(strtolower($input[$key]), ['1', 'true', 'on'], true)) {
            return true;
        }
        if (is_string($input[$key]) && in_array(strtolower($input[$key]), ['0', 'false', 'off'], true)) {
            return false;
        }

        throw new InvalidArgumentException("{$key} must be a boolean value.");
    }

    private function passwordValue(array $input, string $currentPassword): string
    {
        if ($this->booleanValue($input, 'clear_csms_password', false)) {
            return '';
        }

        $password = $input['csms_password'] ?? '';
        if (!is_string($password)) {
            throw new InvalidArgumentException('csms_password must be a string.');
        }

        if ($password === '') {
            return $currentPassword;
        }
        if (strlen($password) > 1024) {
            throw new InvalidArgumentException('CSMS password must be 1024 bytes or fewer.');
        }

        return $password;
    }
}
