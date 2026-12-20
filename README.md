# Infrared remotes API

[Open the device finder](https://ir.jcisio.com/) to search by brand, device type, or model and view device profiles and archived infrared commands. The API reads a SQLite catalog built from the [JSON profiles in this repository](catalog).

The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) uses the [Python client](https://github.com/jcisio/infrared-remotes-client) to call the API.

## Contribute a remote

[Add a handset or compatible device on GitHub](CONTRIBUTING.md). Browse [catalog](catalog) by initial and brand. A remote is the handset that sends commands. Each device is an appliance it controls. For example, the [MS16B profile](catalog/m/mitsubishi/ms16b.json) lists two Mitsubishi air conditioners. Different remotes can share commands using `alias_of`.

In each brand folder, named profiles sit beside `unassigned.json` for devices without codes and `unknown/` for command sets awaiting a handset identification.

The [catalog JSON](catalog) is the source of truth. Edit profiles directly. See [updating imported data](CONTRIBUTING.md#updating-imported-data) for the review process when an upstream source changes.

## Build offline

From a clean checkout, run this command with Python 3.11+ and its standard library.

```sh
python3 tools/build_catalog.py catalog infrared-remotes-private/catalog.sqlite3
```

The builder creates the output directory, resolves device assignments and indexes raw signals and Samsung36 keys. It checks SQLite integrity before replacing the output. Allow about 3 GB for each database copy in addition to the checkout. Pull requests and deployments use the same build. Each site receives its own database outside the web root.

## Public API

All endpoints are available at `https://ir.jcisio.com`.

- `GET /v1/catalog` returns the catalog schema version and Harmony archive revision.
- `GET /v1/device-types` lists device type codes and labels.
- `GET /v1/brands?q=sung` suggests up to seven brands containing the search text.
- `GET /v1/devices?brand=sung&model=H750&device_type=19` searches by any combination of these filters. Brand and model match substrings. The model filter also matches verified handheld remote model aliases. Pass `next_offset` as `offset` to fetch the next page.
- `GET /v1/devices/{id}/profile` returns device metadata and archived Pronto commands, including `remote_models` where known. A device with missing coverage can reuse commands from a verified shared remote.

## Match captured timings

`POST /v1/matches` accepts a JSON `captures` array with one to four captures. Each capture has `timings` in microseconds, alternating positive pulses and negative spaces. Optional fields include the exact archive `command` name and a `decoded` object with `protocol: "samsung36"`, integer `address`, and integer `code`.

The response includes the match status, ranked candidates, and a suggested next command when available.

The matcher accepts signed two-frame Mitsubishi HJ captures and returns the shared HJ25VA and HJ35VA profile as a candidate. Its commands carry an `hvac` object with the mode and any applicable temperature and fan setting.

## Mitsubishi MSZ-HJ25VA and MSZ-HJ35VA profile

The [shared profile](catalog/m/mitsubishi/ms16b.json) keeps the three MS16B 5N handset captures tested on an MSZ-HJ35VA and adds presets derived from [SmartIR profile 1128](https://github.com/smartHomeHub/SmartIR/blob/3dca407e3c475b57c02c08b97ae521a4ef0bbf43/codes/climate/1128.json), distributed under its [MIT license](catalog/m/mitsubishi/SmartIR-LICENSE.txt).

It provides 171 distinct commands. Cool and Heat cover 16–31°C at five fan settings each. Dry and Fan only provide one command per fan setting. The Cool 30°C medium-fan preset was reconstructed from adjacent captures because the original was truncated. The profile uses the fan flag and vane setting observed on the MS16B 5N.
