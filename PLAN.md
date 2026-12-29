# Product and integration plan

## Operator workflow

1. Install the optional module once an integration contract is available. Select an existing Proxmotion node by its stable identifier.
2. Add its management controller (BMC), choose automatic discovery or a protocol, and test a read-only connection. Show the detected model, firmware and supported readings before saving.
3. Confirm the node association using the chassis serial or other stable identity. Pause collection if the controller identity changes. Keep history attached to the original hardware.
4. Set the location tariff, override it for a node if necessary, and choose alert recipients.
5. Review node health and daily costs. Drill into missing readings, hardware events and changes to the tariff.

## Module boundary

- Proxmotion owns node identity, locations, administrator identity, permissions, encrypted credentials, scheduled polling and measurement storage. Through the panel extension API (`1.0`, targeting panel `>=1.1.0 <2.0.0`), this repository ships as an installable panel extension package (`hardware-monitor`). Tariff history, cost reporting and alerting remain separate panel or follow-up scope.
- Integration uses the versioned panel extension contract (`collect(Device): Observation`) rather than direct dependencies on internal panel database tables, routes or UI code. The open choice between an external service and an installable panel package is resolved in favor of an installable panel extension package.
- Poll independently of page loads. The panel's scheduled collector runs the extension in an isolated, read-only PHP child process per reading and sends only the `GET /redfish/v1` requests declared in `extension.json`. A controller outage or failed reading leaves the last good observation in place and does not block panel operations or VM provisioning.
- Keep manifest compatibility (`>=1.1.0 <2.0.0`), translations (`lang/tr.json`), fixtures and release notes in this repository. Disabling the extension stops polling and preserves history; uninstalling removes the package and stored credentials while keeping paused devices and history until explicitly deleted.
- Access is governed by the panel's global extension permissions (`extensions.view` and `extensions.manage`) and node/location scoping. Credentials are encrypted by the panel and are never exposed to the extension process, browser responses, exports, logs or fixtures.
- First scope is read-only Redfish monitoring only. Power operations, firmware updates, fan control and remote consoles are outside scope.

## Proposed screens

| Screen | Contents |
| --- | --- |
| Node · Hardware | Controller health, serial, model, firmware, CPU, memory, RAID, disks, PSU redundancy and hardware events |
| Node · Sensors | Temperatures, fan RPM or percentage, units, device thresholds, last sample time and status |
| Node · Energy | Current, average and peak input watts, kWh, cost and measurement coverage |
| Reports · Energy | Node and location totals, date and billing period filters, daily comparisons and CSV export |
| Settings | Connections, capabilities, tariffs, polling, retention, channels and alert rules |

Display Turkish and English labels. Distinguish unsupported, stale, unavailable and zero readings. Show fan percentage as reported when RPM is unavailable. Use hardware thresholds where available. Avoid counting the same physical server twice after renames or cluster moves.

## Device discovery targets

| Family | Candidate interface | First questions to verify |
| --- | --- | --- |
| Dell iDRAC8, then newer generations | Redfish (`Oem.Dell` where needed) — written from public docs, untested on real hardware | Cumulative energy units, reset time, input watts, fans, PSU and event log |
| IBM IMM2 | Its web interface: health per group of parts and the disks (0.2.0), AC and DC power, temperatures, fans in RPM and power supplies (0.4.0). IPMI and SNMPv3 are out of reach of an HTTP-only extension | Event coverage, and other models and firmware |
| HPE iLO 4 and later | Redfish (`Oem.Hpe` / `Oem.Hp` where needed) — written from public docs, untested on real hardware | Generation-specific fields, power history and sensor availability |
| Lenovo XCC, Supermicro BMC, generic Redfish | Redfish capability discovery — written from public docs, untested on real hardware | Validate one model and firmware at a time before claiming support |
| Metered PDU, later | Supported outlet telemetry | Map every PSU feed and avoid double counting chassis totals |

Record controller generation, firmware, license, permissions, sensor source and unit per verified device. A value shown in a vendor web interface may be unavailable over its API.

## Alerts

Start with controller offline, high temperature, fan failure, PSU redundancy loss, memory events and degraded storage. Add sustained wattage limits and monthly budget alerts after validating energy accounting. Group repeated events, honor maintenance windows and send recovery notifications. Proposed channels are the panel, email and Telegram. Include node, component, value, threshold and timestamp.

## Reference material

- [Dell server power reporting](https://www.dell.com/en-us/infohub/articles/server-power-consumption-reporting-and-management)
- [HPE iLO generation differences](https://servermanagementportal.ext.hpe.com/docs/redfishservices/ilos/ilo5/ilo5_adaptation)
- [IBM / Lenovo IMM2 guide](https://pubs.lenovo.com/imm2/nn1jz_book.pdf)
