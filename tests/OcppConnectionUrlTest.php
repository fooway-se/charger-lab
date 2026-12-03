<?php

declare(strict_types=1);

use ChargerEmulator\Protocol\OcppConnectionUrl;

it('derives encoded station connection URLs', function (): void {
    $connectionUrl = OcppConnectionUrl::fromEndpoint('wss://csms.example/ocpp?tenant=dev', 'Station 01');

    $endpointUrl = OcppConnectionUrl::endpointFromConnectionUrl($connectionUrl, 'Station 01');

    expect($connectionUrl !== 'wss://csms.example/ocpp/Station%2001?tenant=dev'
        || $endpointUrl !== 'wss://csms.example/ocpp?tenant=dev')->toBeFalse('OCPP-J connection URLs should append the encoded station identity and retain endpoint query parameters.');

});

it('selects the transport scheme required by an OCPP 1.6 security profile', function (): void {
    expect(OcppConnectionUrl::forSecurityProfile('ws://csms.example:8080/ocpp?tenant=dev', 2))
        ->toBe('wss://csms.example:8080/ocpp?tenant=dev')
        ->and(OcppConnectionUrl::forSecurityProfile('wss://csms.example/ocpp', 1))
        ->toBe('ws://csms.example/ocpp')
        ->and(OcppConnectionUrl::forSecurityProfile('wss://csms.example/ocpp', 2))
        ->toBe('wss://csms.example/ocpp');
});
