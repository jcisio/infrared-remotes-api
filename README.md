# Infrared remotes API

The infrared remotes API serves a read-only SQLite catalog built from the [Logitech Harmony IR archive](https://github.com/pickysysadmin/logitech-harmony-ir-archive). The live origin is `https://ir.jcisio.com`.

The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) captures timings and decodes supported signals. It uses the [Python client](https://github.com/jcisio/infrared-remotes-client) to call this API. Keep archive data, the live catalog, and credentials outside Git.

## Run the API

Serve `public/` with PHP and the SQLite3 extension. Place the existing schema v2 catalog at `infrared-remotes-private/catalog.sqlite3`, alongside a private `catalog.json` with a `token` of at least 32 characters. The private directory is next to the document root. On Apache, the supplied `.htaccess` routes API requests to PHP and forwards the Authorization header.

All endpoints require bearer authentication. Use `GET /v1/catalog` for the schema and revision, `GET /v1/devices?q=...` for model lookup, and `GET /v1/devices/{id}/profile` for a profile with archived Pronto commands and metadata.

## Match captured timings

`POST /v1/matches` accepts JSON with a `captures` array of one to four captures. Each capture has signed microsecond `timings` starting with a positive pulse and alternating with negative spaces. An optional `command` is the exact archive command name the user was prompted to press. The response includes the catalog revision, a status, ranked candidate command sets with model aliases, and a suggested next command when available. Repeat-only signals and work-limited searches return insufficient evidence.

When several command sets remain, `next_command` considers the full retained candidate pool, even when only eight candidates are returned. It favors unused buttons expected to leave the fewest candidates, grouping identical waveforms and counting a missing button as no reduction. If the suggested button is unavailable, submit a different button's timings without a command name.

For supported protocols, a capture can also include `decoded` with `protocol`, integer `address`, and integer `code`. Samsung36 is supported first. Its decoded keys are checked against the optional SQLite index and intersected across presses. A unique match based on decoded evidence needs two distinct keys unless exact raw timings already establish it. Without a usable decoded lookup, raw timing matching is available.

Raw timing matching uses bounded indexed retrieval and tolerates modest pulse variation. Additional protocol decoders and toggle-bit normalization are separate work.

## Run the HTTP tests

In a test checkout, copy the synthetic `tests/fixtures/matching.sqlite3` to `infrared-remotes-private/catalog.sqlite3`. Set up a local `infrared-remotes-private/catalog.json` as described above. Run both commands from the repository root, using a second shell for the test command.

```sh
php -S 127.0.0.1:8080 -t public public/index.php
```

```sh
php tests/http_matching.php infrared-remotes-private/catalog.json http://127.0.0.1:8080 --decoded
```
