<?php

declare(strict_types=1);

namespace ChargerEmulator\Controller;

use ChargerEmulator\Http\Request;
use ChargerEmulator\Http\Response;
use ChargerEmulator\Storage\ChargerRepository;
use PDOException;

/** Handles validation previews and atomic creation of CSV-provisioned chargers. */
final class BulkChargerImportController
{
    public function __construct(
        private readonly ChargerRepository $chargers,
        private readonly ChargerInput $chargerInput,
    ) {
    }

    public function preview(Request $request): Response
    {
        $import = $this->chargerInput->validatedChargerImport($request->body());

        return Response::json(200, [
            'valid' => $import['errors'] === [],
            'count' => count($import['rows']),
            'rows' => $import['rows'],
            'errors' => $import['errors'],
        ]);
    }

    public function import(Request $request): Response
    {
        $import = $this->chargerInput->validatedChargerImport($request->body());
        if ($import['errors'] !== []) {
            return Response::json(422, [
                'error' => $import['errors'][0],
                'errors' => $import['errors'],
            ]);
        }

        try {
            $ids = $this->chargers->createMany($import['chargers']);
        } catch (PDOException $exception) {
            return Response::json(409, ['error' => 'Charger identities changed while importing. Preview the CSV again and retry.']);
        }

        return Response::json(201, [
            'notice' => count($ids) . ' charger profiles imported. They are saved and ready to connect.',
            'count' => count($ids),
            'charger_ids' => $ids,
        ]);
    }
}
