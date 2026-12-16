# Product and integration plan

## Operator workflow

1. Install the optional module once an integration contract is available. Select an existing Proxmotion node by its stable identifier.
2. Add its management controller (BMC), choose automatic discovery or a protocol, and test a read-only connection. Show the detected model, firmware and supported readings before saving.
3. Confirm the node association using the chassis serial or other stable identity. Pause collection if the controller identity changes. Keep history attached to the original hardware.
4. Set the location tariff, override it for a node if necessary, and choose alert recipients.
5. Review node health and daily costs. Drill into missing readings, hardware events and changes to the tariff.

## Module boundary

- Proxmotion owns node identity, locations, administrator identity and permissions. The module owns device bindings, measurements, tariff history, alerts and reporting.
- Prefer a documented, versioned integration interface for node lookup and permission checks. Avoid direct dependencies on internal panel database tables. The final choice between an external service and an installable panel package is open.
- Poll independently of page loads. A proposed collector on the management network sends normalized observations to the module. A controller outage must not block panel operations or VM provisioning.
- Keep installation, upgrades, migrations, release notes and compatibility requirements in this repository. Define disable, export and uninstall behavior before implementing storage. Disabling collection should preserve history.
- Separate permissions for viewing health, viewing costs, managing connections and editing tariffs. Keep credentials encrypted and out of browser responses, exports, logs and fixtures. Record configuration changes in an audit trail.
- First scope is monitoring only. Power operations, firmware updates, fan control and remote consoles are outside this proposal.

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
| Dell iDRAC8, then newer generations | Redfish or vendor metrics | Cumulative energy units, reset time, input watts, fans, PSU and event log |
| IBM IMM2 | IPMI, SNMPv3 or vendor metrics | Whether available power is AC input or DC output, fan units and event coverage |
| HPE iLO 4 and later | Redfish or HPE REST | Generation-specific fields, power history and sensor availability |
| Lenovo XCC, Supermicro BMC, Huawei iBMC | Capability discovery | Validate one model and firmware at a time before claiming support |
| Metered PDU, later | Supported outlet telemetry | Map every PSU feed and avoid double counting chassis totals |

Record controller generation, firmware, license, permissions, sensor source and unit per verified device. A value shown in a vendor web interface may be unavailable over its API.

## Alerts

Start with controller offline, high temperature, fan failure, PSU redundancy loss, memory events and degraded storage. Add sustained wattage limits and monthly budget alerts after validating energy accounting. Group repeated events, honor maintenance windows and send recovery notifications. Proposed channels are the panel, email and Telegram. Include node, component, value, threshold and timestamp.

## Reference material

- [Dell server power reporting](https://www.dell.com/en-us/infohub/articles/server-power-consumption-reporting-and-management)
- [HPE iLO generation differences](https://servermanagementportal.ext.hpe.com/docs/redfishservices/ilos/ilo5/ilo5_adaptation)
- [IBM / Lenovo IMM2 guide](https://pubs.lenovo.com/imm2/nn1jz_book.pdf)
