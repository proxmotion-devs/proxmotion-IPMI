# Hardware monitor (Redfish)

Read-only [Proxmotion](https://github.com/proxmotion-devs/proxmotion) panel extension (`hardware-monitor`, Extension API `1.0`, panel `>=1.1.0 <2.0.0`) that reads server management controllers (BMC) over HTTPS/Redfish using HTTP Basic authentication.

The extension sends only `GET` requests under `/redfish/v1` (at most 115 requests per reading, using `$expand` only when advertised by the Redfish service root). It never performs power actions, configuration changes or `POST` requests.

## What it reads

- **System and controller identity**: manufacturer, model, serial number, part number, hostname, power state, BIOS version (inline or from `Bios`), and management controller type, generation, model and firmware version.
- **Processors and memory**: CPU socket, manufacturer, model, architecture, core and thread counts, maximum clock speed and health; memory slot, capacity (GiB), type, operating speed, manufacturer, part number, serial number and health. Empty sockets and slots (`Status.State: Absent`) are omitted.
- **Temperatures and fans**: readings, health and hardware thresholds from `ThermalSubsystem` and `Sensors` on newer Redfish controllers, or from `Thermal` on older ones. Fan metrics use `rpm` or `percent` as reported by the controller.
- **Power supplies and redundancy**: PSU health, model, serial number, firmware, rated capacity, line input voltage, per-PSU input power (`watt`), per-PSU DC output power (`watt`, always labeled as DC output and never as input power), and PSU redundancy mode, minimum needed count and health.
- **Energy and input power**: chassis AC input power (`watt`, from `EnvironmentMetrics.PowerWatts` or `PowerControl.PowerConsumedWatts`) and cumulative energy (`kwh`, from `EnvironmentMetrics.EnergykWh` or documented vendor fields, emitted only when the controller reports one). With several chassis, the first one that reports power is the device's own and stays so between readings; the others get figures of their own.
- **Storage**: RAID and storage controllers, logical volumes (RAID level, capacity, health) and physical drives (protocol, media type, capacity, speed, failure prediction, health and predicted SSD media life left in `percent` when reported).

Data quality rules enforced during collection:

- Missing or unreported readings are left out, never reported as `0`.
- Absent parts (`Status.State: Absent`) are left out.
- Missing or unreported health is reported as `unknown`, never `ok`.
- Physical parts linked from both `Systems` and `Chassis` are deduplicated so they are never counted twice.
- Component identifiers and metric keys derive from stable Redfish identifiers and survive controller restarts.
- A failed sub-resource (`403`, `404`, `5xx`) does not discard the rest of the reading. When a part did not answer, or a limit was reached (115 requests, 140 seconds), the component *Reading* says that the reading is incomplete.
- English and Turkish (`lang/tr.json`) texts are included for every label and problem message the extension produces.

## Supported controllers

| Controller family | Status | Notes |
| --- | --- | --- |
| Dell iDRAC 8 and iDRAC 9 | Written from the public documentation, not tested on a real device | Standard Redfish plus `Oem.Dell` generation detection (`13G` vs `14G`–`16G`), virtual disk RAID fallback and `RemainingRatedWriteEndurance` |
| HPE iLO 4, iLO 5 and iLO 6 | Written from the public documentation, not tested on a real device | Standard Redfish plus `Oem.Hpe` / `Oem.Hp` generation detection, legacy fan units and `SmartStorage` fallback |
| Lenovo XClarity Controller (XCC / XCC2) | Written from the public documentation, not tested on a real device | Standard Redfish and `$expand` when advertised by the service root |
| Supermicro BMC (Redfish) | Written from the public documentation, not tested on a real device | Standard Redfish including `ThermalSubsystem`, `PowerSubsystem`, `EnvironmentMetrics` and `Sensors` |
| Generic DMTF Redfish (`1.0`+) | Written from the public documentation, not tested on a real device | Link discovery starting at `/redfish/v1` without hardcoded member names |

**Unsupported controllers**: Controllers without a Redfish service at `/redfish/v1` (such as IBM IMM2 or IPMI-only BMCs) are not supported yet and fail collection with a clear message telling the administrator that the controller does not expose Redfish.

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
# First build: create an Ed25519 signing key outside this repository and back it up
php artisan extensions:pack /path/to/ext-ipmi --key=/secure/path/proxmotion-devs.key --new-key --out=./dist

# Later builds: reuse the same signing key
php artisan extensions:pack /path/to/ext-ipmi --key=/secure/path/proxmotion-devs.key --out=./dist

# Verify the signed .proxext package
php artisan extensions:check ./dist/hardware-monitor-0.1.0.proxext
```

Keep the signing key secret and outside the repository: panels only accept updates signed with the same publisher key.

## Planning documents

- [Product and integration plan](PLAN.md)
- [Energy accounting](ENERGY.md)
- [Milestones and hardware validation](ROADMAP.md)

## License

`AGPL-3.0-only`.
