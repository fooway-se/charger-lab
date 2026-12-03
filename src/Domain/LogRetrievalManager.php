<?php

declare(strict_types=1);

namespace ChargerEmulator\Domain;

use ChargerEmulator\Storage\ExchangeRepository;
use ChargerEmulator\Protocol\OcppCallErrorException;

/** Owns active GetLog requests, retries, cancellation and LogStatusNotification payloads. */
final class LogRetrievalManager
{
    private array $jobs = [];

    private array $notifications = [];

    private array $diagnosticsSequences = [];

    public function __construct(
        private readonly ExchangeRepository $logs,
        private readonly LogUploader $uploader = new LogFileUploader(),
        private readonly GetLogRequestHandler $requestHandler = new GetLogRequestHandler(),
        private readonly LogUploadLocationResolver $uploadLocationResolver = new LogUploadLocationResolver(),
    ) {
    }

    public function request(int $chargerId, array $payload, ?string $csmsUrl = null): array
    {
        $response = $this->requestHandler->handle($payload);
        if (($response['status'] ?? null) !== 'Accepted') {
            return $response;
        }

        $requestId = (int) $payload['requestId'];
        $previousJob = $this->jobs[$chargerId] ?? null;
        if (is_array($previousJob)) {
            $this->notifications[$chargerId][] = $this->notificationForJob($previousJob, 'AcceptedCanceled');
            $response['status'] = 'AcceptedCanceled';
        }

        $log = $payload['log'];
        $entries = $this->logs->forLogUpload(
            $chargerId,
            $payload['logType'],
            $log['oldestTimestamp'] ?? null,
            $log['latestTimestamp'] ?? null,
        );
        $contents = implode("\n", array_map(
            static fn (array $entry): string => json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $entries,
        ));
        $this->jobs[$chargerId] = [
            'request_id' => $requestId,
            'status_notification_action' => 'LogStatusNotification',
            'remote_location' => $this->uploadLocationResolver->resolve($log['remoteLocation'], $csmsUrl),
            'filename' => $response['filename'],
            'contents' => $contents . ($contents === '' ? '' : "\n"),
            'retries' => $payload['retries'] ?? 0,
            'retry_interval' => $payload['retryInterval'] ?? 0,
            'attempts' => 0,
            'next_attempt_at' => null,
        ];

        return $response;
    }

    public function requestDiagnostics(int $chargerId, array $payload, ?string $csmsUrl = null): array
    {
        $allowedFields = ['location', 'retries', 'retryInterval', 'startTime', 'stopTime'];
        if (array_diff(array_keys($payload), $allowedFields) !== []
            || !$this->validDiagnosticsLocation($payload['location'] ?? null)
            || !$this->validDiagnosticsInteger($payload, 'retries')
            || !$this->validDiagnosticsInteger($payload, 'retryInterval')
            || !$this->validDiagnosticsTimestamp($payload, 'startTime')
            || !$this->validDiagnosticsTimestamp($payload, 'stopTime')) {
            throw new OcppCallErrorException('FormationViolation', 'GetDiagnostics requires a valid location, retry settings and timestamps.');
        }

        $sequence = ($this->diagnosticsSequences[$chargerId] ?? 0) + 1;
        $this->diagnosticsSequences[$chargerId] = $sequence;
        $filename = 'diagnostics-' . $sequence . '.log';
        $entries = $this->logs->forLogUpload(
            $chargerId,
            'DiagnosticsLog',
            $payload['startTime'] ?? null,
            $payload['stopTime'] ?? null,
        );
        $contents = implode("\n", array_map(
            static fn (array $entry): string => json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $entries,
        ));
        $this->jobs[$chargerId] = [
            'request_id' => $sequence,
            'status_notification_action' => 'DiagnosticsStatusNotification',
            'remote_location' => $this->uploadLocationResolver->resolve($payload['location'], $csmsUrl),
            'filename' => $filename,
            'contents' => $contents . ($contents === '' ? '' : "\n"),
            'retries' => $payload['retries'] ?? 0,
            'retry_interval' => $payload['retryInterval'] ?? 0,
            'attempts' => 0,
            'next_attempt_at' => null,
        ];

        return ['fileName' => $filename];
    }

    public function diagnosticsResponseSent(int $chargerId, string $filename): void
    {
        $job = $this->jobs[$chargerId] ?? null;
        if (!is_array($job) || $job['status_notification_action'] !== 'DiagnosticsStatusNotification' || $job['filename'] !== $filename) {
            return;
        }

        $this->notifications[$chargerId][] = $this->notificationForJob($job, 'Uploading');
        $this->jobs[$chargerId]['next_attempt_at'] = microtime(true);
    }

    public function acceptedResponse(int $chargerId, int $requestId): void
    {
        $job = $this->jobs[$chargerId] ?? null;
        if (!is_array($job) || $job['status_notification_action'] !== 'LogStatusNotification' || $job['request_id'] !== $requestId) {
            return;
        }

        $this->notifications[$chargerId][] = $this->notificationForJob($job, 'Uploading');
        $this->jobs[$chargerId]['next_attempt_at'] = microtime(true);
    }

    public function takeNextNotification(int $chargerId): ?array
    {
        if (($this->notifications[$chargerId] ?? []) === []) {
            return null;
        }

        return array_shift($this->notifications[$chargerId]);
    }

    public function uploadWhenDue(int $chargerId): bool
    {
        $job = $this->jobs[$chargerId] ?? null;
        if (!is_array($job) || !is_float($job['next_attempt_at']) || microtime(true) < $job['next_attempt_at']) {
            return false;
        }

        $this->jobs[$chargerId]['attempts']++;
        $uploaded = $this->uploader->upload($job['remote_location'], $job['filename'], $job['contents']);
        if ($uploaded) {
            $this->notifications[$chargerId][] = $this->notificationForJob($job, 'Uploaded');
            unset($this->jobs[$chargerId]);

            return true;
        }

        if ($this->jobs[$chargerId]['attempts'] <= $job['retries']) {
            $this->jobs[$chargerId]['next_attempt_at'] = microtime(true) + $job['retry_interval'];

            return true;
        }

        $this->notifications[$chargerId][] = $this->notificationForJob($job, 'UploadFailure');
        unset($this->jobs[$chargerId]);

        return true;
    }

    private function notificationForJob(array $job, string $status): array
    {
        if ($job['status_notification_action'] === 'DiagnosticsStatusNotification') {
            return ['status' => $status];
        }

        return ['requestId' => $job['request_id'], 'status' => $status];
    }

    private function validDiagnosticsLocation(mixed $location): bool
    {
        if (!is_string($location) || $location === '' || strlen($location) > 512 || preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
            return false;
        }

        try {
            $parts = parse_url($location);
        } catch (\ValueError) {
            return false;
        }

        return is_array($parts)
            && in_array($parts['scheme'] ?? null, ['ftp', 'ftps', 'http', 'https'], true)
            && isset($parts['host'])
            && !isset($parts['fragment']);
    }

    private function validDiagnosticsInteger(array $payload, string $field): bool
    {
        return !array_key_exists($field, $payload)
            || (is_int($payload[$field]) && $payload[$field] >= 0 && $payload[$field] <= 2_147_483_647);
    }

    private function validDiagnosticsTimestamp(array $payload, string $field): bool
    {
        return !array_key_exists($field, $payload)
            || (is_string($payload[$field])
                && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/', $payload[$field]) === 1
                && strtotime($payload[$field]) !== false);
    }
}
