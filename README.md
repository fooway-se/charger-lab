# Charger Lab

Charger Lab is a local OCPP Charging Station emulator for developing and testing Charging Station Management Systems (CSMSs). Each charger can use OCPP 2.0.1 or OCPP 1.6J. It includes a browser test bench and a mock CSMS for trying common flows. It is not a physical charger, production service, or OCA-certified implementation.

![Test bench with four chargers, showing the connected station expanded with its OCPP message log and the other stations collapsed](docs/images/charger-lab-test-bench.webp)

## Install and run

You need Docker Engine with Docker Compose v2 and a web browser.

1. Clone this repository and change into its directory.
2. Start the containers:

   ```sh
   docker compose up --build
   ```

3. Open [http://127.0.0.1:8080](http://127.0.0.1:8080).

The first run builds the PHP image and starts the web app, station worker, and mock CSMS. The default charger is set up to connect to the mock CSMS.

To stop the containers, press **Ctrl+C** or run `docker compose down` in another terminal. Charger settings, outlet state, and exchange logs live in the `charger-data` Docker volume and remain after stopping the containers. To remove that test data too, run `docker compose down --volumes`.

## First test

In **Setup**, edit a charger's station identity, CSMS endpoint, password, station details, and outlet layout. The endpoint is the OCPP-J URL without the station identity; Charger Lab appends each charger's percent-encoded identity when it connects. `ws://` and `wss://` endpoints using the `ocpp2.0.1` subprotocol are supported.

Use **Test CSMS connection** to check the WebSocket handshake, TLS, Basic Authentication, and the selected OCPP subprotocol. OCPP 2.0.1 and OCPP 1.6J are selected per charger. This check does not send `BootNotification`. Use **Connect & Boot** to start the OCPP session. In the test bench, simulate plugging in a vehicle, present an RFID token, suspend or resume charging, unplug, and inspect the message log. Add multiple charger cards to exercise more than one station.

The bundled mock CSMS negotiates either version for each WebSocket session, so OCPP 2.0.1 and OCPP 1.6J chargers can use the same test endpoint.

The outlet layout supports 1–16 outlets:

- **Independent EVSEs** assigns one EVSE ID to each outlet, with connector ID 1.
- **Shared EVSE** assigns all outlets to EVSE 1, with a distinct connector ID for each outlet.

![Charger setup view with four collapsed charger rows and their OCPP versions](docs/images/charger-lab-setup.png)

## Import a fleet and run a load test

In **Setup**, import a CSV to create many charger profiles at once. Each row needs a station identity and its matching CSMS password. You can include an optional `rfid_token` column for a charger-specific RFID:

```csv
station_identity,password,rfid_token
charger-001,allmeter-password-001,04A1B2C3D4
charger-002,allmeter-password-002
```

The RFID column may be left blank or omitted for a row. The scenario then generates a unique RFID using its fallback prefix. Tokens may contain up to 36 characters. The older two-column `station_identity,password` format is also accepted. CSV import supports up to 10,000 charger rows; vendor, model, and outlet layout are shared defaults for the import.

Preview the CSV before importing. The preview lists station identities but does not display passwords or RFID values. Passwords are saved with each charger profile in the local SQLite database. Imported profiles appear in the **Load test** view; manually added profiles remain in **Test bench**.

The built-in **RFID charging cycle** scenario runs on the selected number of CSV-created chargers, starting in import order. Set the connection ramp rate, charge duration, number of cycles per charger, and fallback RFID prefix. Each charger connects and boots once, then repeats plug-in, authorization, charging, and unplugging for the configured number of cycles. A supplied CSV RFID is reused for that charger's cycles; otherwise Charger Lab generates a unique token from the fallback prefix. The cycle count defaults to 1 and can be set from 1 to 1,000.

Keep the browser tab open while the scenario runs. The station worker owns the live CSMS sessions, and the browser sequences the scenario actions, shows progress, and can stop the run and unplug active vehicles. Chargers remain connected after their cycles finish.

## Connect to another CSMS

The app and station worker run in containers. If your CSMS runs in a separate Compose project, attach both Charger Lab containers to its Docker network with the optional overlay:

```sh
CSMS_DOCKER_NETWORK=your-csms-project_default \
  docker compose -f compose.yaml -f compose.external-csms.yaml up --build
```

Set the CSMS URL in **Setup** to its Docker service name and container port, for example `wss://ocpp-gateway:8080/ocpp`. The named network must already exist. Find available networks with `docker network ls`.

For a CSMS running on the host, use `host.docker.internal` and a port reachable from the station-worker container. The Compose file adds this hostname for the worker on Linux. Keep TLS verification enabled: the URL hostname must match the CSMS certificate, and its issuing CA must be trusted. Add a private CA certificate in the workspace TLS settings if needed.

![Workspace setup view for CSMS connection, certificate settings, connection testing, and charger import from CSV](docs/images/charger-lab-workspace-settings.png)

## Data and local access

The Compose setup publishes the browser app and mock CSMS on `127.0.0.1` only. The local browser API has no authentication, so keep it on the developer machine; do not expose it to a shared or public network. Use test credentials: CSMS passwords and workspace settings are persisted in the local SQLite data volume.

Local `.env` and `.env.*` files are excluded from the Docker build context so they are not copied into the image. `.env.example` is allowed for non-secret configuration examples.

## Implemented OCPP coverage

Select OCPP 2.0.1 or OCPP 1.6J on each charger. The current implementation covers these areas:

- For both versions: WebSocket boot, heartbeat, reconnect, TLS, and Basic Authentication.
- For OCPP 1.6J: local RFID authorization, `StartTransaction`/`StopTransaction`, remote start/stop, reset, availability and unlock requests, triggered, periodic and clock-aligned meter values, and all required Core `GetConfiguration`/`ChangeConfiguration` keys.
- For OCPP 2.0.1: local RFID authorization, remote start/stop, `TransactionEvent`, transaction status, and retry/offline delivery.
- For OCPP 2.0.1: selected Device Model reads/writes and reports, network profiles, availability, reset, and TriggerMessage behavior.
- For OCPP 2.0.1: simulated sampled and clock-aligned meter values.
- For OCPP 2.0.1: simulated firmware-update and certificate-management flows, plus diagnostic and security log uploads.

This is a **subset implementation**, not a claim that every mandatory or conditional behavior has been implemented or passed. Charger Lab simulates station behavior and meter readings; it does not control or measure real charging hardware. Some OCPP actions and configuration variables are unsupported. The conformance notes linked below cover OCPP 2.0.1 only.

## Conformance status

Repository unit and CSMS integration tests cover the behaviors described above. They do not replace OCA's Compliance Testing Tool (OCTT), and no OCTT result or OCA certification is claimed. The [Core conformance notes](docs/ocpp-2.0.1-core-compliance.md) list tracked areas and remaining PICS/OCTT verification gaps.

## Run the test suite

Install the development dependency and run both unit and integration tests:

```sh
composer install
composer test
```

The integration tests start local TCP services, so run them in an environment that permits localhost sockets.

## License

Charger Lab is licensed under the [Apache License 2.0](LICENSE).
