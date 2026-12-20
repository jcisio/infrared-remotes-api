# Infrared remotes API

[Open the device finder](https://ir.jcisio.com/) to search by brand, device type, or model and view device profiles and archived infrared commands. The SQLite catalog, built from the [JSON profiles in this repository](catalog), covers about **76,000 remotes** and **278,000 appliances**.

The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) uses the [Python client](https://github.com/jcisio/infrared-remotes-client) to call the API.

[Contribute a remote or build the catalog offline](CONTRIBUTING.md).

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
