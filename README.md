# Hardware monitor

Read-only [Proxmotion](https://github.com/proxmotion-devs/proxmotion) panel extension (`hardware-monitor`, Extension API `1.0`, panel `>=1.1.0 <2.0.0`) that reads server management controllers (BMC): over HTTPS/Redfish using HTTP Basic authentication, or through the web interface of an IBM/Lenovo IMM2, which has no Redfish.

On a Redfish controller the extension sends only `GET` requests under `/redfish/v1` (at most 115 requests per reading, using `$expand` only when advertised by the Redfish service root). On an IMM2 it signs in (`POST /data/login`, the only `POST` it may send), reads six pages and signs out again. It never performs power actions or configuration changes.

## What it reads

- **System and controller identity**: manufacturer, model, serial number, part number, hostname, power state, BIOS version (inline or from `Bios`), and management controller type, generation, model and firmware version.
- **Processors and memory**: CPU socket, manufacturer, model, architecture, core and thread counts, maximum clock speed and health; memory slot, capacity (GiB), type, operating speed, manufacturer, part number, serial number and health. Empty sockets and slots (`Status.State: Absent`) are omitted.
- **Temperatures and fans**: readings, health and hardware thresholds from `ThermalSubsystem` and `Sensors` on newer Redfish controllers, or from `Thermal` on older ones. Fan metrics use `rpm` or `percent` as reported by the controller.
- **Power supplies and redundancy**: PSU health, model, serial number, firmware, rated capacity, line input voltage, per-PSU input power (`watt`), per-PSU DC output power (`watt`, always labeled as DC output and never as input power), and PSU redundancy mode, minimum needed count and health. Fan redundancy is read the same way.
- **Energy and input power**: chassis AC input power (`watt`, from `EnvironmentMetrics.PowerWatts` or `PowerControl.PowerConsumedWatts`) and cumulative energy (`kwh`, from `EnvironmentMetrics.EnergykWh` or documented vendor fields, emitted only when the controller reports one). With several chassis, the first one that reports power is the device's own and stays so between readings; the others get figures of their own.
- **Storage**: RAID and storage controllers, logical volumes (RAID level, capacity, health) and physical drives (protocol, media type, capacity, speed, failure prediction, health and predicted SSD media life left in `percent` when reported).
- **Hardware log**: the newest 30 entries (10 from a controller that lists only links) of the first of these logs it has: SEL, IML, PlatformLog, ActiveLog, EventLog, Log1. Logs of sign-ins and of every small change, such as Dell's Lifecycle log, are not read. The log is asked for at most every 15 minutes, never decides the health of the device, and needs panel 1.1.0-beta.22 or newer. IMM2 gives no log.

Data quality rules enforced during collection:

- Missing or unreported readings are left out, never reported as `0`.
- Absent parts (`Status.State: Absent`) are left out.
- Missing or unreported health is reported as `unknown`, never `ok`.
- Physical parts linked from both `Systems` and `Chassis` are deduplicated so they are never counted twice.
- Component identifiers and metric keys derive from stable Redfish identifiers and survive controller restarts.
- A failed sub-resource (`403`, `404`, `5xx`) does not discard the rest of the reading. A page may take 45 seconds. When a part did not answer in time, or a limit was reached (115 requests, 250 seconds), the component *Reading* says that the reading is incomplete.
- English and Turkish (`lang/tr.json`) texts are included for every label and problem message the extension produces.

## Supported controllers

**Only iDRAC 8 was read on real devices so far.** *Documentation* means that the reader follows what the vendor or the DMTF publishes and was run against synthetic answers in `fixtures/`; *published clients* means that the vendor documents nothing and the reader follows what open-source clients of real devices expect. Please open an issue with the model, the firmware version and what was missing or wrong, never with a serial number, address or password.

| Controller | Typical servers | Firmware | How it is read | Based on | Recorded answers |
| --- | --- | --- | --- | --- | --- |
| HPE iLO 4 | ProLiant Gen8, Gen9 | 2.30 or newer ([Redfish 1.0 since 2.30](https://hewlettpackard.github.io/ilo-rest-api-docs/ilo4)) | Redfish, `Oem.Hp`, SmartStorage | Documentation | `ilo4` |
| HPE iLO 5 | ProLiant Gen10 | Any | Redfish, `Oem.Hpe`, SmartStorage where `Storage` is missing | Documentation | `ilo5` |
| HPE iLO 6 | ProLiant Gen11 | Any | Redfish, as iLO 5 | Documentation | None of its own |
| Dell iDRAC 7 and 8 | PowerEdge 12th and 13th generation; read on a real R630 and R730 | [2.30.30.30](https://www.dell.com/support/manuals/en-us/idrac7-8-lifecycle-controller-v2.30.30.30/redfish_v2.30.30.30/overview) or newer; early ones report less | Redfish | Read on 2026-12-30: iDRAC 8 with 2.60.60.60 and 2.85.85.85 | `idrac8` |
| Dell iDRAC 9 | PowerEdge 14th to 16th generation | Any | Redfish, `Oem.Dell` | Documentation | `idrac9` |
| Lenovo XCC and XCC2 | ThinkSystem | [Any documented one](https://pubs.lenovo.com/xcc-restapi/) | Redfish | Documentation | `xcc` |
| Supermicro | [X10 and H11 or newer](https://www.supermicro.com/en/solutions/management-software/redfish) | Depends on the board; Redfish may need the licence `SFT-OOB-LIC` or `SFT-DCMS-SINGLE` | Redfish | Documentation | `modern-subsystems` (not specific to it) |
| Other DMTF Redfish | | 1.0 or newer | Redfish, links followed from `/redfish/v1` | Documentation | `modern-subsystems` |
| IBM/Lenovo IMM2 | System x M4 and M5 | Unknown; needs the web interface | Web interface, see below | Answers of an x3650 M4, seen in its web interface; the extension itself has not signed in to one yet | `imm2-x3650m4`, `imm2` |

### IBM/Lenovo IMM2

[The interfaces documented for IMM2](https://lenovopress.lenovo.com/tips0849) are IPMI, SNMP and CIM, not Redfish, and an extension can speak only HTTP(S). Its web interface has no documented API. From it the extension reads:

- the health of each group of parts: cooling, power modules, disks, processors, memory, system and adapters;
- the **power** drawn from the mains (AC), which *Energy* counts, and the DC power behind the power supplies;
- the **temperatures** with their limits, converted from Fahrenheit;
- each **fan** with its speed, and each **power supply** with its part and serial number and capacity;
- the disks behind a RAID controller: slot, model and firmware. Their health is known only for all of them together.

An IMM2 keeps no energy meter that is read here, so consumption is estimated from the power of each reading. Voltages and the event log are not read. The serial number of the server is not read either, so the panel cannot tell when the server behind the address was replaced.

An IMM2 can be slow: an x3650 M4 took a minute for its temperatures and up to three seconds for every other page. The temperatures are therefore read last and get 90 seconds. That needs panel 1.1.0; an older one waits 20 seconds for a page, so the temperatures are usually missing there and *Reading* says so. A page that does not answer in time is left out in the same way; only the sign-in and the health of the groups must answer. A firmware that answers in another form is reported as such instead of being guessed at. It needs panel 1.1.0-beta.21 or newer.

### Not supported

Controllers with neither Redfish nor an IMM2 web interface: IPMI-only BMCs, IBM IMM (the first one), Dell iDRAC 6 and older, HPE iLO 3 and older. The reading fails with a message saying so, and the password is not sent to any sign-in page.

## Creating a read-only BMC account

Always use a dedicated read-only account for monitoring.

### Dell iDRAC 8 / iDRAC 9

1. Sign in to the iDRAC web interface as an administrator.
2. Open **iDRAC Settings → Users → Local Users** (on iDRAC 8: **iDRAC Settings → User Authentication**).
3. Select an empty user slot or click **Add**, enter a user name and password, and enable the account.
4. Set privileges to **Read Only** (keep **Login to iDRAC** enabled only; leave all configuration, server control, virtual console and virtual media permissions unchecked) and save.
5. Verify that **Redfish** is enabled under **iDRAC Settings → Services → Redfish**.

### HPE iLO 4 / iLO 5 / iLO 6

1. Sign in to the iLO web interface as an administrator.
2. Open **Administration → User Administration** and click **New** under Local Accounts.
3. Enter a login name, user name and password.
4. Uncheck every modification and control privilege (**Administer User Accounts**, **Remote Console Access**, **Virtual Power and Reset**, **Virtual Media**, **Configure iLO Settings**, **Host BIOS**, **Host NIC**, **Host Storage**) so only login/read access remains, then save.

### Lenovo XClarity Controller (XCC / XCC2)

1. Sign in to the XCC web interface as an administrator.
2. Open **BMC Configuration → User/LDAP** and click **Create User** under Local Users.
3. Enter a user name and password, select the **Read Only** role (no power, remote console or configuration permissions) and save.
4. Verify that the Redfish service is enabled under **BMC Configuration → Network → Service Enablement**.

### IBM/Lenovo IMM2

1. Sign in to the IMM2 web interface as an administrator.
2. Open **IMM Management → Users** and create a user with the authority level **Read-Only**.
3. Each reading opens a session and closes it again. When the IMM2 has no free session, the device says so.

## Running the tests

Run the standalone fixture suite against the panel's `runtime.php`:

```bash
php tests/run.php /path/to/panel/resources/extensions/runtime.php
```

The runner executes each synthetic fixture in `fixtures/*.json` inside a restricted PHP child process using the same stdin/stdout JSON-line protocol and function allow-list as the panel, refuses requests not declared in `extension.json`, checks all panel observation limits, compares the result with `fixtures/*.expected.json`, and verifies that every produced English label and problem message has a Turkish translation in `lang/tr.json`.

From a Proxmotion panel directory, you can also check the manifest and run a single recorded fixture:

```bash
php artisan extensions:check /path/to/ext-ipmi
php artisan extensions:check /path/to/ext-ipmi --recorded=/path/to/ext-ipmi/fixtures/idrac9.json
```

## Packing the extension

From a Proxmotion panel directory (`>=1.1.0`):

```bash
php artisan extensions:pack /path/to/ext-ipmi --out=./dist
php artisan extensions:check ./dist/hardware-monitor-0.4.2.proxext
```

The package has no signature of its own. Panels accept it only while the signed extension catalog of Proxmotion lists its digest, so install it from *Extensions → Catalog* (panel 1.1.0-beta.20 or newer).

## Planning documents

- [Product and integration plan](PLAN.md)
- [Energy accounting](ENERGY.md)
- [Milestones and hardware validation](ROADMAP.md)

## License

`AGPL-3.0-only`.
