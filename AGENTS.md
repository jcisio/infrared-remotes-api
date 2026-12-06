# Agent guidance

- This repository owns the PHP/SQLite catalog API. The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) owns capture and decoding, and the [Python client](https://github.com/jcisio/infrared-remotes-client) owns HTTP transport. Check all three before changing the schema v2 JSON contract.
- Start with `public/index.php` for routes and catalog lookup, `public/matching.php` for matching and follow-up suggestions, and `public/index.html` and `public/device-search.js` for the device finder.
- Preserve raw timing matching for clients and catalogs without decoded keys. A unique decoded-only result needs two distinct keys. Score suggested buttons across the retained candidates, even when the response displays only eight.
- Run the PHP HTTP fixture checks documented in the README. For matching changes, also run the checks against a temporary copy of the fixture without the `decoded_signals` table and omit `--decoded`. Use the Samsung HW-H7500 archived pair as a full-catalog regression.
- Run `.github/tests/live-finder.cjs` for finder changes. Set `FINDER_URL` to the target site as shown in the README. The deployment workflow runs this test after a successful deployment from `main` to `ir-live.jcisio.com` or from a tag to `ir.jcisio.com`.
- Stage deployments against a private copy of the full catalog. Check the target over HTTPS before publishing and verify the deployed endpoints afterward. Keep the prior files available for rollback and keep deployment credentials and catalog data outside Git.
