<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Storage\OcppCommandRepository;

/** Exposes queued command status without returning the queued OCPP payload. */
final class OcppCommandStatusController
{
    public function __construct(private readonly OcppCommandRepository $commands)
    {
    }

    public function get(Request $request): Response
    {
        $id = $this->commandId($request->query['command_id'] ?? null);
        if ($id === null) {
            return Response::json(422, ['error' => 'Select a valid command.']);
        }
        $command = $this->commands->get($id);
        if ($command === null) {
            return Response::json(404, ['error' => 'The requested command does not exist.']);
        }

        return Response::json(200, [
            'command_id' => $id,
            'status' => $command['status'],
            'result' => $command['result'],
            'error' => $command['error'],
        ]);
    }

    public function cancel(Request $request): Response
    {
        $id = $this->commandId($request->body()['command_id'] ?? null);
        if ($id === null) {
            return Response::json(422, ['error' => 'Select a valid command.']);
        }
        if ($this->commands->cancelPending($id)) {
            return Response::json(200, ['command_id' => $id, 'status' => 'failed', 'error' => 'Command cancelled by user.']);
        }
        if ($this->commands->get($id) === null) {
            return Response::json(404, ['error' => 'The requested command does not exist.']);
        }

        return Response::json(409, ['error' => 'The command is already being processed or has completed.']);
    }

    private function commandId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }
}
