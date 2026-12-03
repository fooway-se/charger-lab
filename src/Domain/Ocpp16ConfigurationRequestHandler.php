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
        'AuthorizeRemoteTxRequests' => ['setting' => 'AuthorizeRemoteTxRequests', 'type' => 'boolean'],
        'ClockAlignedDataInterval' => ['setting' => 'Interval', 'minimum' => 0],
        'ConnectionTimeOut' => ['setting' => 'EVConnectionTimeOut', 'minimum' => 1],
        'ConnectorPhaseRotation' => ['setting' => 'ConnectorPhaseRotation', 'type' => 'phaseRotation'],
        'HeartbeatInterval' => ['setting' => 'HeartbeatInterval', 'minimum' => 1],
        'LocalAuthorizeOffline' => ['setting' => 'LocalAuthorizeOffline', 'type' => 'boolean'],
        'LocalPreAuthorize' => ['setting' => 'LocalPreAuthorize', 'type' => 'boolean'],
        'MeterValuesAlignedData' => ['setting' => 'Measurands', 'type' => 'measurands'],
        'MeterValuesSampledData' => ['setting' => 'TxUpdatedMeasurands', 'type' => 'measurands'],
        'MeterValueSampleInterval' => ['setting' => 'TxUpdatedInterval', 'minimum' => 0],
        'ResetRetries' => ['setting' => 'ResetRetries', 'minimum' => 0],
        'SecurityProfile' => ['setting' => 'SecurityProfile', 'minimum' => 1, 'maximum' => 2],
        'StopTransactionOnEVSideDisconnect' => ['setting' => 'StopTxOnEVSideDisconnect', 'type' => 'boolean'],
        'StopTransactionOnInvalidId' => ['setting' => 'StopTxOnInvalidId', 'type' => 'boolean'],
        'StopTxnAlignedData' => ['setting' => 'AlignedTxEndedMeasurands', 'type' => 'measurands'],
        'StopTxnSampledData' => ['setting' => 'TxEndedMeasurands', 'type' => 'measurands'],
        'TransactionMessageAttempts' => ['setting' => 'Ocpp16TransactionMessageAttempts', 'minimum' => 1],
        'TransactionMessageRetryInterval' => ['setting' => 'Ocpp16TransactionMessageRetryInterval', 'minimum' => 0],
        'UnlockConnectorOnEVSideDisconnect' => ['setting' => 'UnlockConnectorOnEVSideDisconnect', 'type' => 'boolean'],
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

        if ($key === 'AuthorizationKey') {
            return preg_match('/\A(?:[a-fA-F0-9]{2}){16,20}\z/', $value) === 1
                ? ['status' => 'Accepted']
                : ['status' => 'Rejected'];
        }

        $definition = self::CONFIGURATION_KEYS[$key] ?? null;
        if ($definition === null) {
            return ['status' => in_array($key, ['GetConfigurationMaxKeys', 'NumberOfConnectors', 'SupportedFeatureProfiles'], true) ? 'Rejected' : 'NotSupported'];
        }

        if (isset($definition['minimum'])) {
            $integer = preg_match('/^(0|[1-9][0-9]*)$/', $value) === 1
                ? filter_var($value, FILTER_VALIDATE_INT)
                : false;
            if (!is_int($integer) || $integer < $definition['minimum']
                || isset($definition['maximum']) && $integer > $definition['maximum']) {
                return ['status' => 'Rejected'];
            }
            if ($key === 'SecurityProfile'
                && $integer < $this->settings->getInteger($this->chargerId, 'SecurityProfile', 1, 1)) {
                return ['status' => 'Rejected'];
            }
        } elseif (!$this->isValidValue($definition['type'] ?? '', $value)) {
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

    private function isValidValue(string $type, string $value): bool
    {
        return match ($type) {
            'boolean' => in_array($value, ['true', 'false'], true),
            'measurands' => MeterMeasurands::parse($value) !== null,
            'phaseRotation' => $this->isValidPhaseRotation($value),
            default => false,
        };
    }

    private function isValidPhaseRotation(string $value): bool
    {
        if ($value === 'NotApplicable') {
            return true;
        }

        $rotations = ['NotApplicable', 'Unknown', 'RST', 'RTS', 'SRT', 'STR', 'TRS', 'TSR'];
        $seenConnectors = [];
        foreach (explode(',', $value) as $entry) {
            if (preg_match('/^(0|[1-9][0-9]*)\.([A-Za-z]+)$/', $entry, $matches) !== 1
                || !in_array($matches[2], $rotations, true)
                || in_array($matches[1], $seenConnectors, true)) {
                return false;
            }
            $seenConnectors[] = $matches[1];
        }

        return $seenConnectors !== [];
    }
}
