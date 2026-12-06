# Infrared remotes API

The infrared remotes API serves a read-only SQLite catalog built from the [Logitech Harmony IR archive](https://github.com/pickysysadmin/logitech-harmony-ir-archive). The production site is `https://ir.jcisio.com`.

A small web UI at `/` sits alongside the API. It lets you search by brand, device type, and model and open the full device profile.

The [Home Assistant integration](https://github.com/jcisio/infrared-remotes-integration) captures timings and decodes supported signals. It uses the [Python client](https://github.com/jcisio/infrared-remotes-client) to call this API. Keep archive data, the live catalog, and credentials outside Git.

## Run the API

Serve `public/` with PHP and the SQLite3 extension. Place the existing schema v2 catalog at `infrared-remotes-private/catalog.sqlite3`, in a directory next to the document root. On Apache, the supplied `.htaccess` routes API requests to PHP.

Open `/` to search by brand, device type, and model. Search updates automatically and suggests matching brands and models. Choose a model suggestion or result to view its profile, metadata, and archived commands. All endpoints are public.

- `GET /v1/catalog` returns the schema version and archive revision stored in SQLite.
- `GET /v1/device-types` lists Logitech type codes and their display labels. Unmapped codes use labels such as `Type 49`.
- `GET /v1/brands?q=sung` suggests up to seven distinct brands containing the search text.
- `GET /v1/devices?brand=sung&model=H750&device_type=19` looks up devices. Supply any combination of the filters. Brand and model match text anywhere in the name, and device type matches the exact numeric code. Results include `device_type`, which is `null` for a device without a code. Pass the returned `next_offset` as `offset` to get the next page of up to 25 devices.
- `GET /v1/devices/{id}/profile` returns a profile with archived Pronto commands and metadata.

When the private catalog directory is writable, brand suggestions use a cache that is rebuilt from SQLite when the catalog file changes.

## Match captured timings

`POST /v1/matches` accepts JSON with a `captures` array of one to four captures. Each capture has signed microsecond `timings` starting with a positive pulse and alternating with negative spaces. An optional `command` is the exact archive command name the user was prompted to press. The response includes the catalog revision, a status, ranked candidate command sets with model aliases, and a suggested next command when available. Repeat-only signals and work-limited searches return insufficient evidence.

When several command sets remain, `next_command` considers the full retained candidate pool, even when only eight candidates are returned. It favors unused buttons expected to leave the fewest candidates, grouping identical waveforms and counting a missing button as no reduction. If the suggested button is unavailable, submit a different button's timings without a command name.

For supported protocols, a capture can also include `decoded` with `protocol`, integer `address`, and integer `code`. Samsung36 is supported first. Its decoded keys are checked against the optional SQLite index and intersected across presses. A unique match based on decoded evidence needs two distinct keys unless exact raw timings already establish it. Without a usable decoded lookup, raw timing matching is available.

Raw timing matching uses bounded indexed retrieval and tolerates modest pulse variation. Additional protocol decoders and toggle-bit normalization are separate work.

## Run the HTTP tests

In a test checkout, copy the synthetic `tests/fixtures/matching.sqlite3` to `infrared-remotes-private/catalog.sqlite3`. Run both commands from the repository root, using a second shell for the test command.

```sh
php -S 127.0.0.1:8080 -t public public/index.php
```

```sh
php tests/http_matching.php http://127.0.0.1:8080 --decoded
```

## Run the browser smoke test

From the repository root, with Node.js and Chrome installed, run the Playwright test against the site you want to check.

```sh
finder_test_dir=$(mktemp -d)
npm install --prefix "$finder_test_dir" --no-save --no-audit --no-fund playwright@1.61.1
FINDER_URL=https://ir.jcisio.com/ NODE_PATH="$finder_test_dir/node_modules" node --test .github/tests/live-finder.cjs
```

The test defaults to `https://ir-live.jcisio.com/` when `FINDER_URL` is unset. A local target needs a catalog containing Samsung HW-H7500 profile `265203`.

## Deployments

A push to `main` deploys the pushed tip to `https://ir-live.jcisio.com`. Pushing a tag deploys that tag's commit to `https://ir.jcisio.com`.

Configure these Actions secrets in the `live` and `production` GitHub environments, or at repository level if both sites use the same SSH account.

- `DEPLOY_SSH_HOST` and `DEPLOY_SSH_USER` identify the SSH server and account.
- `DEPLOY_SSH_KEY` contains a dedicated, passwordless deployment private key whose public key is authorized on that account.
- `DEPLOY_SSH_KNOWN_HOSTS` contains the verified server host key in OpenSSH `known_hosts` format.

The SSH account needs writable document roots at `~/ir-live.jcisio.com` and `~/ir.jcisio.com` for their respective environments, and a readable catalog at `~/infrared-remotes-private/catalog.sqlite3`. The workflow stages against a private catalog copy, deploys the files from `public/`, and restores the previous files if the deployment’s HTTPS checks fail.

After each successful deployment, the workflow runs the same Chrome smoke test against the deployed URL. It verifies brand autocomplete, partial brand and model searches, and profile loading on both sites.
