<?php

declare(strict_types=1);

namespace ChargerEmulator\Domain;

use ChargerEmulator\Protocol\OcppCallErrorException;
use ChargerEmulator\Storage\DeviceModelSettingsRepository;

/**
 * Serves the OCPP 1.6 configuration keys backed by the emulator's settings.
 */
final class Ocpp16ConfigurationRequestHandler
{
    private const CONFIGURATION_KEYS = [
        'HeartbeatInterval' => ['setting' => 'HeartbeatInterval', 'minimum' => 1],
        'ConnectionTimeOut' => ['setting' => 'EVConnectionTimeOut', 'minimum' => 1],
        'MeterValueSampleInterval' => ['setting' => 'TxUpdatedInterval', 'minimum' => 0],
        'MeterValuesSampledData' => ['setting' => 'TxUpdatedMeasurands', 'type' => 'measurands'],
    ];

    public function __construct(
        private readonly DeviceModelSettingsRepository $settings,
        private readonly int $chargerId,
        private readonly int $numberOfConnectors,
    ) {
    }

    public function getConfiguration(array $payload): array
    {
        if (array_key_exists('key', $payload)) {
            if (!is_array($payload['key']) || !array_is_list($payload['key'])) {
                throw new OcppCallErrorException('FormationViolation', 'GetConfiguration key must be an array of strings.');
            }
            $keys = $payload['key'];
        } else {
            $keys = [...array_keys(self::CONFIGURATION_KEYS), 'GetConfigurationMaxKeys', 'NumberOfConnectors', 'SupportedFeatureProfiles'];
        }

        $configurationKeys = [];
        $unknownKeys = [];
        foreach ($keys as $key) {
            if (!is_string($key) || $key === '') {
                throw new OcppCallErrorException('FormationViolation', 'GetConfiguration key must contain non-empty strings.');
            }

            $configurationKey = $this->configurationKey($key);
            if ($configurationKey === null) {
                $unknownKeys[] = $key;
            } else {
                $configurationKeys[] = $configurationKey;
            }
        }

        $response = ['configurationKey' => $configurationKeys];
        if ($unknownKeys !== []) {
            $response['unknownKey'] = $unknownKeys;
        }

        return $response;
    }

    public function changeConfiguration(array $payload): array
    {
        $key = $payload['key'] ?? null;
        $value = $payload['value'] ?? null;
        if (!is_string($key) || $key === '' || !is_string($value)) {
            throw new OcppCallErrorException('FormationViolation', 'ChangeConfiguration requires string key and value fields.');
        }

        $definition = self::CONFIGURATION_KEYS[$key] ?? null;
        if ($definition === null) {
            return ['status' => in_array($key, ['GetConfigurationMaxKeys', 'NumberOfConnectors', 'SupportedFeatureProfiles'], true) ? 'Rejected' : 'NotSupported'];
        }

        if (isset($definition['minimum'])) {
            $integer = filter_var($value, FILTER_VALIDATE_INT);
            if (!is_int($integer) || $integer < $definition['minimum']) {
                return ['status' => 'Rejected'];
            }
        } elseif (($definition['type'] ?? null) === 'measurands'
            && MeterMeasurands::parse($value) === null) {
            return ['status' => 'Rejected'];
        }

        $this->settings->set($this->chargerId, $definition['setting'], $value);

        return ['status' => 'Accepted'];
    }

    private function configurationKey(string $key): ?array
    {
        if ($key === 'GetConfigurationMaxKeys') {
            return ['key' => $key, 'value' => '50', 'readonly' => true];
        }
        if ($key === 'NumberOfConnectors') {
            return ['key' => $key, 'value' => (string) $this->numberOfConnectors, 'readonly' => true];
        }
        if ($key === 'SupportedFeatureProfiles') {
            return ['key' => $key, 'value' => 'Core', 'readonly' => true];
        }

        $definition = self::CONFIGURATION_KEYS[$key] ?? null;
        if ($definition === null) {
            return null;
        }

        return [
            'key' => $key,
            'value' => $this->settings->get($this->chargerId, $definition['setting']) ?? '',
            'readonly' => false,
        ];
    }
}
