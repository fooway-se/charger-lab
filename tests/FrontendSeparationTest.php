<?php

declare(strict_types=1);

it('serves a standalone frontend with strict JavaScript', function (): void {
    $htmlPath = __DIR__ . '/../public/index.html';

    expect(!is_file($htmlPath))->toBeFalse('The station GUI should be a standalone HTML file.');

    $html = file_get_contents($htmlPath);

    $scriptPath = __DIR__ . '/../public/app.js';

    expect(!is_string($html) || str_contains($html, '<?php') || !str_contains($html, '<script src="/app.js?v=15" defer></script>'))->toBeFalse('The GUI should be static HTML with a separate browser script.');

    foreach (['name="csms_password"', 'name="clear_csms_password"', 'name="outlet_count"', 'name="outlet_topology"', 'name="uses_default_csms"', 'name="outlet_number"', 'id="workspace-csms-form"', 'id="workspace-tls-form"', 'name="tls_server_name"', 'name="tls_ca_certificate"', 'id="network-test-form"', 'data-role="outlet-list"', 'id="charger-template"', 'id="add-charger"'] as $requiredElement) {
        expect(!str_contains($html, $requiredElement))->toBeFalse("The GUI should expose setup and charger controls: {$requiredElement}");
    }

    expect(!is_file($scriptPath))->toBeFalse('The static GUI should load its separate browser script.');

    $script = file_get_contents($scriptPath);

    expect(!is_string($script) || !str_starts_with($script, "'use strict';"))->toBeFalse('The browser script should enable strict mode.');

    expect(!str_contains($script, 'state.chargers') || !str_contains($script, 'charger.entries'))->toBeFalse('The browser should render multiple chargers with separate outlet and log state.');

    expect(!str_contains($script, 'connector_status')
        || !str_contains($script, '/api/outlet/plug-in')
        || !str_contains($script, '/api/outlet/unplug'))->toBeFalse('The outlet UI should display connector state and expose plug-in and unplug controls.');
    expect(!str_contains($script, 'remote_start_pending')
        || !str_contains($script, 'WAITING FOR VEHICLE')
        || !str_contains($script, 'Connect vehicle'))->toBeFalse('The outlet UI should distinguish an accepted remote start from a physically connected vehicle.');

});

it('separates network setup and connection testing from the OCPP test bench', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($html))->toBeFalse()
        ->and($html)->toContain('id="screen-navigation"')
        ->and($html)->toContain('id="setup-screen"')
        ->and($html)->toContain('id="testing-screen"')
        ->and($html)->toContain('id="network-test-form"')
        ->and($html)->toContain('name="network_test_charger_id"')
        ->and($html)->toContain('data-action="test-connection"')
        ->and($html)->toContain('id="setup-charger-list"')
        ->and($html)->toContain('id="test-bench-charger-list"')
        ->and($html)->toContain('data-screen-target="setup-screen"')
        ->and($html)->toContain('data-screen-target="testing-screen"')
        ->and(!is_string($script))->toBeFalse()
        ->and($script)->toContain('/api/connection/test')
        ->and($script)->toContain('/api/settings/tls')
        ->and($script)->toContain('data-screen-target');
});

it('splits Setup into workspace settings and individual charger views', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($html) || !is_string($script))->toBeFalse()
        ->and($html)->toContain('id="setup-navigation"')
        ->toContain('data-setup-view-target="setup-workspace-view"')
        ->toContain('data-setup-view-target="setup-chargers-view"')
        ->toContain('id="setup-workspace-view"')
        ->toContain('id="setup-chargers-view"')
        ->toContain('id="workspace-csms-form"')
        ->toContain('id="network-test-form"')
        ->toContain('id="charger-import-form"')
        ->toContain('id="setup-charger-list"')
        ->and($script)->toContain('function showSetupView(viewId)')
        ->toContain("showSetupView('setup-chargers-view')")
        ->toContain("setupNavigation.addEventListener('click'");
});

it('omits the USER ADDED label from charger section headings', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');

    expect(!is_string($html))->toBeFalse()
        ->and($html)->not->toContain('USER ADDED');
});

it('provides a CSV fleet import preview that never exposes imported passwords', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($html) || !is_string($script))->toBeFalse()
        ->and($html)->toContain('id="charger-import-form"')
        ->toContain('id="charger-import-csv"')
        ->toContain('id="charger-import-file"')
        ->toContain('id="charger-import-preview"')
        ->not->toContain('id="charger-import-csv" name="csv"')
        ->toContain('Optional column:')
        ->toContain('<code>rfid_token</code>')
        ->toContain('name="outlet_count"')
        ->toContain('name="outlet_topology"')
        ->and($script)->toContain('/api/charger/import/preview')
        ->toContain('/api/charger/import')
        ->toContain('station_identity')
        ->toContain('charger-import-preview');
});

it('provides a ramped RFID charging scenario with a live run summary', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($html) || !is_string($script))->toBeFalse()
        ->and($html)->toContain('id="load-test-form"')
        ->toContain('name="charger_count"')
        ->toContain('name="chargers_per_second"')
        ->toContain('name="charge_duration_seconds"')
        ->toContain('name="cycles_per_charger"')
        ->toContain('Cycles per charger')
        ->toContain('name="rfid_prefix"')
        ->toContain('Fallback RFID prefix')
        ->toContain('CSV RFID overrides this prefix')
        ->toContain('id="load-test-summary"')
        ->toContain('id="load-test-results"')
        ->and($script)->toContain('/api/boot')
        ->toContain('for (let cycle = 1; cycle <= run.cyclesPerCharger; cycle++)')
        ->toContain('run.completedCycles++')
        ->toContain('cycles complete')
        ->toContain('/api/outlet/plug-in')
        ->toContain('/api/authorize')
        ->toContain('/api/outlet/unplug')
        ->toContain('/api/command/status?command_id=')
        ->toContain('/api/command/cancel')
        ->toContain('beforeunload');
});

it('shows CSV-created chargers in a separate compact load-test view', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($html) || !is_string($script) || !is_string($styles))->toBeFalse()
        ->and($html)->toContain('data-screen-target="load-test-screen"')
        ->toContain('id="load-test-screen"')
        ->toContain('id="csv-charger-list"')
        ->toContain('id="charger-list"')
        ->toContain('id="csv-charger-template"')
        ->toContain('name="creation_source"')
        ->and($script)->toContain("charger.creation_source === 'csv'")
        ->toContain('function renderCsvCharger(')
        ->toContain('charger.rfid_token || `${run.rfidPrefix}')
        ->and($styles)->toContain('.csv-charger-row')
        ->toContain('.csv-charger-outlets');
});

it('refreshes CSMS initiated state without losing in-progress form input', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($script))->toBeFalse()
        ->and($script)->toContain('setInterval')
        ->and($script)->toContain('refreshState(true)')
        ->and($script)->toContain('captureFormState');
});

it('preserves active dropdown choices while polling', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $fetchPosition = is_string($script) ? strpos($script, "const state = await api('/api/state');") : false;
    $capturePosition = is_string($script) && is_int($fetchPosition)
        ? strpos($script, 'captureFormState()', $fetchPosition)
        : false;

    expect(!is_string($script))->toBeFalse()
        ->and(!is_int($fetchPosition) || !is_int($capturePosition) || $capturePosition < $fetchPosition)->toBeFalse()
        ->and($script)->toContain('if (document.activeElement === outletSelect) {')
        ->toContain('if (document.activeElement !== chargerSelect) {');
});

it('keeps charger connection status text on one line', function (): void {
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($styles))->toBeFalse()
        ->and(preg_match('/\.status-chip\s*\{[^}]*white-space:\s*nowrap/s', $styles))->toBe(1);
});

it('keeps workspace notices on one line without applying icon sizing to the message', function (): void {
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($styles))->toBeFalse()
        ->and(preg_match('/\.notice\s*>\s*span:first-child\s*\{/', $styles))->toBe(1)
        ->and(preg_match('/\.notice\s*>\s*span:last-child\s*\{[^}]*white-space:\s*nowrap/s', $styles))->toBe(1);
});

it('groups each charger and communication log in one aligned panel with a single log scroll area', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');
    $workspaceStyles = is_string($styles) && preg_match('/^\.charger-workspace\s*\{[^}]*\}/ms', $styles, $matches) === 1
        ? $matches[0]
        : '';
    $logCardPosition = is_string($html) ? strpos($html, '<div class="log-card">') : false;
    $logToolbarPosition = is_string($html) && is_int($logCardPosition)
        ? strpos($html, 'class="log-toolbar"', $logCardPosition)
        : false;

    expect(!is_string($html) || !str_contains($html, 'class="charger-workspace is-collapsed"'))->toBeFalse()
        ->and(!str_contains($html, 'class="charger-card"') || !str_contains($html, 'class="log-card"'))->toBeFalse()
        ->and(!is_int($logCardPosition) || !is_int($logToolbarPosition) || $logToolbarPosition < $logCardPosition)->toBeFalse('The log toolbar should sit inside the same panel as its messages.')
        ->and(!is_string($styles))->toBeFalse()
        ->and($workspaceStyles)->toContain('border: 1px solid')
        ->toContain('background: #fff')
        ->toContain('overflow: hidden')
        ->toContain('gap: 0')
        ->toContain('align-items: stretch')
        ->and(preg_match('/\.log-card\s*\{[^}]*height:\s*min\([^}]*display:\s*flex[^}]*flex-direction:\s*column/s', $styles))->toBe(1)
        ->and(preg_match('/\.log-content\s*\{[^}]*min-height:\s*0[^}]*overflow-y:\s*auto/s', $styles))->toBe(1)
        ->and(preg_match('/\.log-entry\s+pre\s*\{[^}]*overflow:\s*auto/s', $styles))->toBe(0);
});

it('shows the newest exchange first and preserves the log position during polling', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect($script)->toContain('[...entries].reverse()')
        ->and(!is_string($script) || !str_contains($script, 'captureLogScrollPositions'))->toBeFalse()
        ->and(!is_string($script) || !str_contains($script, 'restoreLogScrollPositions'))->toBeFalse();
});

it('shows an animated charging indicator only for outlets that are actively charging', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($script))->toBeFalse()
        ->and($script)->toContain('outlet.is_charging === true')
        ->toContain("chargingIndicator.className = 'charging-indicator'")
        ->toContain("tile.querySelector('.charging-indicator').hidden = !isCharging")
        ->toContain("chargingMeter.className = 'charging-meter'")
        ->and(!is_string($styles))->toBeFalse()
        ->and($styles)->toContain('.charging-indicator')
        ->toContain('.charging-meter-fill')
        ->toContain('@keyframes charging-meter-flow');
});

it('loads versioned frontend assets and gives active charging a visible badge', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');
    $chargingIndicatorStyles = is_string($styles)
        && preg_match('/\.charging-indicator\s*\{([^}]*)\}/', $styles, $matches) === 1
        ? $matches[1]
        : '';

    expect(!is_string($html))->toBeFalse()
        ->and($html)->toContain('<script src="/app.js?v=15" defer></script>')
        ->toContain('<link rel="stylesheet" href="/style.css?v=15">')
        ->and($chargingIndicatorStyles)->toContain('min-height: 18px')
        ->toContain('padding: 3px 7px')
        ->toContain('background: #e5f5eb')
        ->toContain('border-radius: 0');
});

it('reserves rounded corners for buttons', function (): void {
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($styles))->toBeFalse();

    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $styles, $rules, PREG_SET_ORDER);
    $nonButtonRadii = [];

    foreach ($rules as $rule) {
        if (preg_match_all('/border-radius:\s*([^;]+);/', $rule[2], $radii) === 0) {
            continue;
        }

        foreach ($radii[1] as $radius) {
            if (trim($radius) === '0') {
                continue;
            }

            foreach (explode(',', trim($rule[1])) as $selector) {
                if (!str_contains($selector, 'button') && !str_contains($selector, '.button')) {
                    $nonButtonRadii[] = trim($selector) . ' { border-radius: ' . trim($radius) . ' }';
                }
            }
        }
    }

    expect($nonButtonRadii)->toBe([]);
});

it('requires an outlet choice before linking an RFID token to a transaction', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($html))->toBeFalse()
        ->and($html)->toContain('<select name="outlet_number" aria-label="Outlet" required>')
        ->toContain('<option value="">Choose an outlet</option>')
        ->toContain('<option value="authorization-only">Authorization only</option>')
        ->and(!is_string($script))->toBeFalse()
        ->and($script)->toContain('const selectedOutlet = form.elements.namedItem(\'outlet_number\').value;')
        ->toContain("outlet_number: selectedOutlet === 'authorization-only' ? undefined : selectedOutlet");
});

it('keeps the log count and clear control together in one responsive toolbar', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($html))->toBeFalse()
        ->and($html)->not->toContain('Communication log')
        ->not->toContain('LIVE INSPECTION')
        ->toContain('class="log-toolbar-info"')
        ->toContain('class="log-toolbar-actions"')
        ->toContain('data-role="log-count"')
        ->toContain('data-action="clear-log"')
        ->and(!is_string($styles))->toBeFalse()
        ->and(preg_match('/\.log-toolbar\s*\{[^}]*min-height:[^}]*flex-wrap:\s*wrap/s', $styles))->toBe(1);
});

it('updates charger panels in place during polling instead of rebuilding their contents', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($script))->toBeFalse()
        ->and($script)->not->toContain('chargerList.replaceChildren(...state.chargers.map(renderCharger))')
        ->not->toContain('list.replaceChildren()')
        ->not->toContain('content.replaceChildren()')
        ->toContain('function reconcileChildren(')
        ->toContain('function updateOutletTile(')
        ->toContain('function updateLogEntry(');
});

it('starts charger cards collapsed with a details toggle in both screens', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($html) || !is_string($script) || !is_string($styles))->toBeFalse()
        ->and($html)->toContain('class="charger-workspace is-collapsed"')
        ->toContain('data-action="toggle-details"')
        ->toContain('aria-expanded="false"')
        ->and($script)->toContain('function setChargerDetailsExpanded(workspace, expanded)')
        ->toContain("button.dataset.action === 'toggle-details'")
        ->toContain('setChargerDetailsExpanded(workspace, true)')
        ->and($styles)->toContain('.charger-workspace.is-collapsed .outlet-map')
        ->toContain('.charger-workspace.is-collapsed .config-form')
        ->toContain('.charger-workspace.is-collapsed .log-column');
});

it('places the expanded Test bench details toggle before Clear in the log toolbar', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');
    $toolbarPosition = is_string($html) ? strpos($html, 'class="log-toolbar-actions"') : false;
    $hideDetailsPosition = is_string($html) && is_int($toolbarPosition)
        ? strpos($html, 'data-action="toggle-details"', $toolbarPosition)
        : false;
    $clearPosition = is_string($html) && is_int($toolbarPosition)
        ? strpos($html, 'data-action="clear-log"', $toolbarPosition)
        : false;

    expect(!is_string($html) || !is_string($script) || !is_string($styles))->toBeFalse()
        ->and(!is_int($hideDetailsPosition) || !is_int($clearPosition) || $hideDetailsPosition >= $clearPosition)->toBeFalse()
        ->and($script)->toContain("workspace.querySelectorAll('[data-action=\"toggle-details\"]')")
        ->and($styles)->toContain('body[data-active-screen="testing-screen"] .charger-workspace:not(.is-collapsed) .log-details-toggle')
        ->toContain('body[data-active-screen="testing-screen"] .charger-workspace:not(.is-collapsed) .header-details-toggle');
});

it('shows the configured OCPP version in the charger summary', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($html) || !is_string($script) || !is_string($styles))->toBeFalse()
        ->and($html)->toContain('data-role="protocol-version"')
        ->and($script)->toContain("charger.protocol_version === 'ocpp1.6'")
        ->toContain('OCPP 1.6J')
        ->toContain('OCPP 2.0.1')
        ->and($styles)->toContain('.charger-summary-meta');
});

it('scrolls a newly added charger into view and focuses its setup field', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($script))->toBeFalse()
        ->and($script)->toContain('function revealNewCharger(')
        ->toContain("workspace.scrollIntoView({ behavior: 'smooth', block: 'start' })")
        ->toContain("workspace.querySelector('[data-action=\"save\"] [name=\"station_identity\"]')")
        ->toContain('revealNewCharger(result.charger_id)');
});

it('fetches fresh state after waiting for an in-flight polling refresh', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');

    expect(!is_string($script))->toBeFalse()
        ->and($script)->toContain('const refreshTask = (async () => {')
        ->toContain('await stateRefreshPromise.catch(() => {});')
        ->toContain('if (preserveFormInput) {')
        ->toContain('const state = await api(\'/api/state\');')
        ->toContain('stateRefreshPromise = refreshTask;');
});

it('provides a clear confirmed delete action in charger setup', function (): void {
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $configFormPosition = is_string($html) ? strpos($html, 'data-action="save" class="config-form"') : false;
    $deleteButtonPosition = is_string($html) ? strpos($html, 'data-action="delete"') : false;

    expect(!is_string($html) || !is_string($script))->toBeFalse()
        ->and(!is_int($configFormPosition) || !is_int($deleteButtonPosition) || $deleteButtonPosition < $configFormPosition)->toBeFalse()
        ->and($html)->toContain('Delete charger')
        ->not->toContain('>Remove</button>')
        ->and($script)->toContain('window.confirm(')
        ->toContain("/api/charger/delete");
});

it('styles OCPP message payloads like a dark terminal', function (): void {
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($styles))->toBeFalse()
        ->and(preg_match('/\.log-entry\s+pre\s*\{[^}]*background:\s*#192722[^}]*color:\s*#e7f0e9/s', $styles))->toBe(1);
});

it('makes message direction labels easy to distinguish at a glance', function (): void {
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($styles))->toBeFalse()
        ->and(preg_match('/\.tag-out\s*\{[^}]*color:\s*#fff[^}]*background:\s*#266b9e/s', $styles))->toBe(1)
        ->and(preg_match('/\.tag-in\s*\{[^}]*color:\s*#fff[^}]*background:\s*#167250/s', $styles))->toBe(1);
});

it('disables vehicle plug-in actions for inoperative outlets', function (): void {
    $script = file_get_contents(__DIR__ . '/../public/app.js');
    $styles = file_get_contents(__DIR__ . '/../public/style.css');

    expect(!is_string($script) || !is_string($styles))->toBeFalse()
        ->and($script)->toContain("connectorStatus === 'Unavailable'")
        ->toContain("outlet.can_start_transaction === false")
        ->toContain("availabilityScheduled\n            ? 'CHANGE SCHEDULED'")
        ->toContain('SUSPENDED BY ${outlet.suspended_by}')
        ->toContain("button.dataset.action === 'cold-boot'")
        ->and(preg_match('/\.outlet-status-unavailable\s*\{[^}]*background:\s*#fde8e8[^}]*color:\s*#832d2d/s', $styles))->toBe(1);
});
