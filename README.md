# Infrared remotes API

[Open the device finder](https://ir.jcisio.com/) to search by brand, device type, or model and view device profiles and archived infrared commands. The API reads a SQLite catalog built from the [Logitech Harmony IR archive](https://github.com/pickysysadmin/logitech-harmony-ir-archive).

The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) uses the [Python client](https://github.com/jcisio/infrared-remotes-client) to call the API.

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

The [shared profile](public/captures/msz-hj35va.json) keeps the three MS16B 5N handset captures tested on an MSZ-HJ35VA and adds presets derived from [SmartIR profile 1128](https://github.com/smartHomeHub/SmartIR/blob/3dca407e3c475b57c02c08b97ae521a4ef0bbf43/codes/climate/1128.json), distributed under its [MIT license](public/captures/SmartIR-LICENSE.txt).

It provides 171 distinct commands. Cool and Heat cover 16–31°C at five fan settings each. Dry and Fan only provide one command per fan setting. The importer validates the captured payload checksums, reconstructs the truncated Cool 30°C medium-fan setting from adjacent captures, and uses the fan flag and vane setting observed on the MS16B 5N.

Run `python3 tools/import-msz-hj35va.py 1128.json public/captures/msz-hj35va.json` with that pinned source file to regenerate the profile on stdout.
