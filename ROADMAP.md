# Proposed milestones

No implementation or release dates are approved. Each milestone ends with a review of evidence and remaining limitations.

## M0 · Decide how modules connect

- [x] Choose a standalone service or panel package and document the minimum supported panel version. *(Installable panel extension package `hardware-monitor` on Extension API `1.0`, panel `>=1.1.0 <2.0.0`.)*
- [x] Agree on node identity, access roles, credential ownership, collector placement and removal policy. *(Owned by the panel extension runtime: node/location binding, `extensions.view`/`extensions.manage`, panel-encrypted credentials, isolated scheduled collector process, and history-preserving disable/uninstall.)*
- [ ] Confirm the first two lab machines and availability of a reference power meter.

## M1 · Validate device capabilities

- [ ] Start with Dell R630 / iDRAC8 and IBM x3650 M4 / IMM2. Add an HPE iLO pilot when available.
  The answers of an x3650 M4 were compared in its web interface (2026-12-29) and are the fixture `imm2-x3650m4`; both servers still have to be read by the extension.
- [ ] Compare API readings with the controller display. Record firmware, license, units and unavailable fields.
- [ ] Prepare anonymized fixtures for routine automated checks. Keep live hardware checks opt-in and limited to authorized lab controllers. *(Synthetic fixtures written from public Redfish schemas are in `fixtures/`; anonymized captures from real controllers remain pending.)*

## M2 · Hardware dashboard

- [ ] Display temperatures, fans, power supplies, inventory and events where supported.
- [ ] Verify missing sensors, controller outages, stale data, hardware replacement and recovery.
- [ ] Confirm that monitoring failures leave the core panel usable.

## M3 · Metering and tariffs

- [ ] Reproduce the worked example and verify variable loads, missing samples, resets and price changes.
- [ ] Compare 24 hours of measured consumption against a metered outlet with all PSU feeds included. Record deviations and agree on an acceptable tolerance before claiming accuracy.
- [ ] Verify daily totals, month boundaries, timezone changes and location overrides.

## M4 · Alerts and reports

- [ ] Verify duplicate suppression, maintenance windows and recovery using recorded events.
- [ ] Check permissions, Turkish and English screens, CSV totals and email or Telegram delivery to test recipients.

## M5 · Release readiness

- [ ] Document verified models, known gaps, installation, upgrades, rollback, export and uninstall.
- [ ] Measure collector overhead and storage growth during a multi-node pilot.
- [ ] Confirm the module can be disabled independently and review results before proposing an RC.
