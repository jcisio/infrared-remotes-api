# Infrared remotes API

PHP and read-only SQLite on DreamHost Shared Hosting. The first milestone checks the site's web PHP runtime with a disposable fixture.

1. Create a fresh fixture with `sqlite3 probe.sqlite3 < tools/probe-fixture.sql`.
2. Make an `infrared-remotes-private` directory next to the site's document root. Upload the fixture there with a `probe.json` containing a randomly generated `token` of at least 32 characters. Keep both files private to the site user.
3. Upload `public/probe.php` under a temporary unguessable name in the document root. Request it over HTTPS with and without the `Authorization: Bearer …` header. Expect HTTP 200 with PHP and SQLite versions for the authorized request and HTTP 401 for the other. Verify that the SQLite file has no public URL.
4. Remove the deployed probe, token, and fixture after recording the results.

No archive data or credentials belong in this repository.

## Local catalog slice

Build a catalog with Python 3.11+ from an unpacked, pinned archive.

```sh
python3 tools/build_catalog.py /path/to/unpacked-archive archive.sqlite3 --revision FULL_ARCHIVE_REVISION
python3 -m unittest discover -s tests
```

Replace `/path/to/unpacked-archive` with the unpacked archive root containing `manifest.json`, `devices/`, and `codesets/`. The builder prints coverage counts and only replaces its output path after validation. Build to a separate file before deploying a catalog update.

Deploy the built file as `infrared-remotes-private/catalog.sqlite3`, alongside a private `catalog.json` with a `token` of at least 32 characters. The private directory is adjacent to the web site's document root. Upload `public/index.php` and `public/.htaccess` to that document root. The read-only endpoints are `GET /v1/catalog`, `GET /v1/devices?q=...`, and `GET /v1/devices/{id}/profile`. All require bearer authentication. This slice exposes archived Pronto commands and metadata. Live signal matching and Home Assistant setup are subsequent milestones.
