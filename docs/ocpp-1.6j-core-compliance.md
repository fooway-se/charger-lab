# OCPP 1.6J Core compliance notes

Charger Lab emulates the **Charging Station** side of OCPP 1.6J for developers testing CSMS implementations. This document tracks the repository's implementation and local test evidence. It is not an OCA conformance result or certification claim.

## Reference scope

These OCA references were checked on 2026-12-03:

- [OCPP 1.6 Certification Procedure, Appendix A](https://openchargealliance.org/wp-content/uploads/2026/03/01.-Certification-Procedure-v361_final.pdf#page=29).
- [OCPP 1.6 OCTT Test Case Document, 2026-02](https://openchargealliance.org/wp-content/uploads/2026/03/CompliancyTestTool-TestCaseDocument.pdf).
- [OCPP 1.6 Security Whitepaper, 4th edition](https://openchargealliance.org/ocpp-info-whitepapers/ocpp-1-6-security-whitepaper-4th-edition/).

The current OCA Core scope includes basic boot, authorization, configuration, transactions, remote control, diagnostics, Security General, secure firmware updates, certificate management, and Security Profile 2. Reservation, Local Authorization List Management, and Remote Trigger are optional features within Core; Smart Charging and Advanced Security are optional profiles. See OCA's [updated program overview](https://openchargealliance.org/new-certification-program-ocpp-1-6/).

## Repository coverage map

| Area | Local implementation and test evidence | OCA test cases tracked |
| --- | --- | --- |
| OCPP-J connection and Security Profile 2 | `WebSocketConnectionProtocolIntegrationTest.php` covers the `ocpp1.6` subprotocol, trusted TLS, and Basic Auth. `StationOcpp16SecurityProfileIntegrationTest.php` covers a Profile 1 to 2 upgrade followed by Hard Reset and WSS reconnect. | `TC_083` profile upgrade; `TC_084` downgrade rejected. OCTT not run. |
| Boot, authorization, transactions, status, and meter values | `StationOcpp16IntegrationTest.php` covers boot, RFID authorization, local/remote transaction flows, status, meter values, reset, availability, connector unlock, and selected TriggerMessage requests. `StationOcpp16OfflineIntegrationTest.php` covers cached authorization and offline transaction-message retry. | Basic Core behavior is mapped by local tests, but individual OCTT case applicability has not been reconciled against the current PICS. |
| Configuration | `Ocpp16ConfigurationRequestHandlerTest.php` and `StationOcpp16ConfigurationIntegrationTest.php` cover GetConfiguration, ChangeConfiguration, supported Core keys, and SecurityProfile upgrade/downgrade behavior. | `TC_083` and `TC_084` are tracked above. Other configuration OCTT cases need a PICS-based mapping. |
| Diagnostics | `StationOcpp16DiagnosticsIntegrationTest.php` and `LogFileUploaderIntegrationTest.php` cover GetDiagnostics and upload reporting. | Core diagnostic log download is in scope. OCTT not run. |
| Security events and log | `StationOcpp16InvalidServerCertificateIntegrationTest.php` covers rejecting an untrusted CSMS TLS certificate, reconnecting after the CSMS restores its trusted certificate, and sending `InvalidCentralSystemCertificate`. `StationOcpp16SecurityLogIntegrationTest.php` covers GetLog for a security log and upload status. | `TC_078` invalid Central System certificate event; `TC_079` Get Security Log. The local `TC_078` test covers an untrusted certificate; OCTT's other certificate variants and retry timing remain unverified. |
| Secure firmware updates | `StationOcpp16FirmwareIntegrationTest.php` covers signed firmware download, signature validation, status notifications, and invalid signatures. Firmware contents are verified and stored by the emulator, not executed. | `TC_080` secure firmware update; `TC_081` invalid signature. OCTT not run. |
| Certificate management | `StationOcpp16CertificateManagementIntegrationTest.php` covers installing, listing, and deleting Manufacturer and Central System root certificates, plus reporting an invalid installed Central System root certificate. | `TC_075_1`, `TC_075_2`, and `TC_076`. OCTT not run. |
| Basic Auth password update | `StationOcpp16AuthorizationKeyIntegrationTest.php` covers AuthorizationKey update, reconnect with the new password, and log redaction. | `TC_073` update Charge Point password. OCTT not run. |

This is a repository test map, not a complete OCTT case inventory. Passing local tests does not establish conformance; the current PICS and OCTT still determine applicable cases and expected behavior.

## Optional feature scope

- **Remote Trigger:** The emulator supports a tested subset for Heartbeat, StatusNotification, and MeterValues. OCA classifies this as optional.
- **Reservations and Local Authorization List Management:** These are optional and are not claimed as part of this Core coverage map. Offline authorization-cache behavior is tested separately.
- **Smart Charging and Advanced Security / Security Profile 3:** Not included in the mandatory Charging Station Core target.

## Verification status

- `composer test` passed on 2026-12-03: 271 unit tests and 100 integration tests, 2,495 assertions.
- Security Profile 1 to 2 reconnect and invalid-server-certificate event tests use local mock CSMS processes. Earlier Allmeter exchange logs covered normal OCPP 1.6J boot and transaction operation; they do not replace OCTT security conformance testing.
- No OCTT run or laboratory certification has been performed for this emulator.
