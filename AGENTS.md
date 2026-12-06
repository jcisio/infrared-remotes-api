# Agent guidance

- This repository owns the PHP/SQLite catalog API. The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) owns capture and decoding, and the [Python client](https://github.com/jcisio/infrared-remotes-client) owns HTTP transport. Check all three before changing the schema v2 JSON contract.
- Start with `public/index.php` for routes and authentication, `public/matching.php` for matching and follow-up suggestions, and `tools/build_catalog.py` and `tools/index_protocols.py` for offline preprocessing.
- Preserve raw timing matching for clients and catalogs without decoded keys. A unique decoded-only result needs two distinct keys. Score suggested buttons across the retained candidates, even when the response displays only eight.
- Run `python3 -m unittest discover -s tests` for the importer and the PHP HTTP fixture checks documented in the README. For matching changes, run the fixture checks with and without the decoded index. Use the Samsung HW-H7500 archived pair as a full-catalog regression.
- Stage deployments against a private copy of the full catalog. Validate the candidate database and HTTPS endpoints before switching live files. Keep the prior files available for rollback and keep production credentials and catalog data outside Git.
