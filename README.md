# Infrared remotes API

PHP and read-only SQLite on DreamHost Shared Hosting. The first milestone checks the site's web PHP runtime with a disposable fixture.

1. Create a fresh fixture with `sqlite3 probe.sqlite3 < tools/probe-fixture.sql`.
2. Make an `infrared-remotes-private` directory next to the site's document root. Upload the fixture there with a `probe.json` containing a randomly generated `token` of at least 32 characters. Keep both files private to the site user.
3. Upload `public/probe.php` under a temporary unguessable name in the document root. Request it over HTTPS with and without the `Authorization: Bearer …` header. Expect HTTP 200 with PHP and SQLite versions for the authorized request and HTTP 401 for the other. Verify that the SQLite file has no public URL.
4. Remove the deployed probe, token, and fixture after recording the results.

No archive data or credentials belong in this repository.
