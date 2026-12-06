# Infrared remotes API

Bearer-authenticated PHP API backed by read-only SQLite on DreamHost Shared Hosting. The live origin is `https://ir.jcisio.com`. PHP serves requests directly. Archive import and protocol indexing run offline as build steps.

The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) captures timings and decodes supported signals. It uses the [Python client](https://github.com/jcisio/infrared-remotes-client) to call this API. Keep archive data, catalog databases, and credentials outside Git.

## Build and deploy the catalog

Build a catalog with Python 3.11+ from an unpacked, pinned archive.

```sh
python3 tools/build_catalog.py /path/to/unpacked-archive archive.sqlite3 --revision FULL_ARCHIVE_REVISION
python3 -m unittest discover -s tests
```

Replace `/path/to/unpacked-archive` with the unpacked archive root containing `manifest.json`, `devices/`, and `codesets/`. The builder prints coverage counts and only replaces its output path after validation. Build to a separate file before deploying a catalog update.

Deploy the built file as `infrared-remotes-private/catalog.sqlite3`, alongside a private `catalog.json` with a `token` of at least 32 characters. The private directory is adjacent to the web site's document root. Upload `public/index.php`, `public/matching.php`, and `public/.htaccess` to that document root. All endpoints require bearer authentication. Use `GET /v1/catalog` for the schema and revision, `GET /v1/devices?q=...` for model lookup, and `GET /v1/devices/{id}/profile` for a profile with archived Pronto commands and metadata.

## Match captured timings

Version 2 of the catalog schema adds a timing index. Rebuild any version 1 database from the pinned archive before using this version.

`POST /v1/matches` accepts JSON with a `captures` array of one to four captures. Each capture has signed microsecond `timings` starting with a positive pulse and alternating with negative spaces. An optional `command` is the exact archive command name the user was prompted to press. The response includes the catalog revision, a status, ranked candidate command sets with model aliases, and a suggested next command when available. Repeat-only signals and work-limited searches return insufficient evidence.

When several command sets remain, `next_command` considers the full retained candidate pool, even when only eight candidates are returned. It favors unused buttons expected to leave the fewest candidates, grouping identical waveforms and counting a missing button as no reduction. If the suggested button is unavailable, submit a different button's timings without a command name.

For supported protocols, a capture can also include `decoded` with `protocol`, integer `address`, and integer `code`. Samsung36 is supported first. Its decoded keys are checked against the optional SQLite index and intersected across presses. A unique match based on decoded evidence needs two distinct keys unless exact raw timings already establish it. Without a usable decoded lookup, raw timing matching is available.

Build the decoded index after importing the archive. Run this on a **private copy** of the catalog before deploying the database:

```sh
python3.14 -m pip install -r tools/protocol-requirements.txt
python3.14 tools/index_protocols.py /private/path/catalog.sqlite3
```

The preprocessor decodes stored frames with the same library used by Home Assistant. The clustered primary key in the `WITHOUT ROWID` table covers the lookup and returns command sets without reading the raw timing table. The builder gathers index statistics with `ANALYZE`. The catalog version and raw schema are compatible with existing clients and catalogs. For indexed fixture checks, build the index on the fixture database and pass `--decoded` to the HTTP test script.

Raw timing matching uses bounded indexed retrieval and tolerates modest pulse variation. Additional protocol decoders and toggle-bit normalization are separate work.

On Apache shared hosting, the supplied `.htaccess` forwards the Authorization header to PHP. To run the fixture checks with a local PHP server, generate a database using `python3 -m tests.make_matching_fixture /private/db/path/catalog.sqlite3`, use the private configuration described above, and then run `php tests/http_matching.php /private/config/catalog.json http://127.0.0.1:8080`.


## Verification baseline

The deployed catalog built from archive revision `f2d8adca0248aa5c3307d20f4b107d4ef2ee46e2` had 278,220 models and 11,719 indexed Samsung36 signal records. Archived Anynet+ and Audio Sync resolved to the Samsung HW-H7500 (profile `265203`) and its catalog alias in DreamHost tests, including synthetic timing jitter up to ±200 µs. Volume Down, Mute, and Power Toggle are shared across multiple profiles.

## Shared-host runtime probe

Use this disposable probe when qualifying a new host.

1. Create a fresh fixture with `sqlite3 probe.sqlite3 < tools/probe-fixture.sql`.
2. Make an `infrared-remotes-private` directory next to the site's document root. Upload the fixture there with a `probe.json` containing a randomly generated `token` of at least 32 characters. Keep both files private to the site user.
3. Upload `public/probe.php` under a temporary unguessable name in the document root. Request it over HTTPS with and without the `Authorization: Bearer …` header. Expect HTTP 200 with PHP and SQLite versions for the authorized request and HTTP 401 for the other. Verify that the SQLite file has no public URL.
4. Remove the deployed probe, token, and fixture after recording the results.
