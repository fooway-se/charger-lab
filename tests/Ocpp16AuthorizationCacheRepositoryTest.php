<?php

declare(strict_types=1);

use ChargerEmulator\Storage\ChargerRepository;
use ChargerEmulator\Storage\Database;
use ChargerEmulator\Storage\Ocpp16AuthorizationCacheRepository;

it('persists authorization results for offline OCPP 1.6 use and ignores expired entries', function (): void {
    $database = Database::connect(':memory:');
    $chargerId = (new ChargerRepository($database))->createDefault();
    $cache = new Ocpp16AuthorizationCacheRepository($database);
    $validInfo = [
        'status' => 'Accepted',
        'parentIdTag' => 'PARENT',
        'expiryDate' => gmdate(DATE_ATOM, time() + 60),
    ];

    $cache->remember($chargerId, 'TAG-CACHED', $validInfo);
    $cache->remember($chargerId, 'TAG-EXPIRED', [
        'status' => 'Accepted',
        'expiryDate' => gmdate(DATE_ATOM, time() - 60),
    ]);

    expect($cache->find($chargerId, 'TAG-CACHED'))->toBe($validInfo)
        ->and($cache->find($chargerId, 'TAG-EXPIRED'))->toBeNull()
        ->and($cache->find($chargerId, 'TAG-MISSING'))->toBeNull();
});
