# Agent guidance

- This repository owns the PHP/SQLite catalog API. The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) owns capture and decoding, and the [Python client](https://github.com/jcisio/infrared-remotes-client) owns HTTP transport. Check all three before changing the schema v2 JSON contract.
- Start with `public/index.php` for routes and catalog lookup, `public/matching.php` for matching and follow-up suggestions, and `public/index.html` and `public/device-search.js` for the device finder.
- Preserve raw timing matching for clients and catalogs without decoded keys. A unique decoded-only result needs two distinct keys. Score suggested buttons across the retained candidates, even when the response displays only eight.

## Verification

In a test checkout, copy `tests/fixtures/matching.sqlite3` to `infrared-remotes-private/catalog.sqlite3`. With PHP and the SQLite3 extension installed, start the server from the repository root.

```sh
php -S 127.0.0.1:8080 -t public public/index.php
```

In a second shell, run the HTTP fixture checks.

```sh
php tests/http_matching.php http://127.0.0.1:8080 --decoded
```

For matching changes, also run the checks against a temporary copy of the fixture without the `decoded_signals` table and omit `--decoded`. Use the Samsung HW-H7500 archived pair as a full-catalog regression.

For finder changes, run the Playwright test with Node.js and Chrome installed. Set `FINDER_URL` to a site serving a catalog that contains Samsung HW-H7500 profile `265203`.

```sh
finder_test_dir=$(mktemp -d)
npm install --prefix "$finder_test_dir" --no-save --no-audit --no-fund playwright@1.61.1
FINDER_URL=https://ir-live.jcisio.com/ NODE_PATH="$finder_test_dir/node_modules" node --test .github/tests/live-finder.cjs
```

## Deployments

- Pushes to `main` deploy to `ir-live.jcisio.com`. Push a version tag to release to `ir.jcisio.com`. The workflow runs the same Playwright smoke test after a successful deployment to either site.
- Stage deployments against a private copy of the full catalog. Check the target over HTTPS before publishing and verify the deployed endpoints afterward. Keep the prior files available for rollback and keep deployment credentials and generated databases outside Git. The JSON under `catalog/` is the canonical source.
