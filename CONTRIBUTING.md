# Contribute a remote

Find your device in the [catalog](https://ir.jcisio.com/) and open its profile. Copy the numeric device ID, brand and exact model. Check the handset label under the batteries. A service manual, parts listing or a public photo showing the model gives reviewers evidence to check.

## Remote, device and command set

A **remote** is the handheld controller. Its profile has a stable text `id`, such as `mitsubishi-ms16b`. The top-level `models` array lists verified labels on compatible handsets, such as `MS16B 5N`.

A **device** is an appliance receiving the infrared signal. Each entry in `devices` has a numeric `id`, a `brand` and a `model`. For example, [one Mitsubishi profile](catalog/m/mitsubishi/ms16b.json) controls two air conditioners, MSZ-HJ25VA (334921) and MSZ-HJ35VA (261443).

A **command set** contains the signals a remote sends. Different handsets can share those commands through `alias_of`. Only add a handset label if evidence ties it to the listed devices.

## Rate a remote–device association

Optionally add `confidence` to an individual entry in `devices` for a named remote. For example, a device tested with the labelled handset might look like this (metadata omitted).

```json
{"id": 261443, "brand": "Mitsubishi", "model": "MSZ-HJ35VA", "confidence": "high"}
```

- **high** — A physical test or manufacturer document confirms the exact pairing.
- **medium** — An archived manual, separate compatibility lists, or an owner report backed by a parts reference supports the exact pairing.
- **low** — A single third-party source supports the pairing, or the available evidence needs further review.

Count repeated listings from the same supplier once. Check that each source covers this exact device, including its suffix. A second review of the same source adds no independent evidence.

Omit the field for an unassessed pairing. Keep unsupported matches out of the catalog. Ratings apply only to this device and its enclosing profile. Shared commands through `alias_of` carry no rating. Reassess the rating when moving a device to another remote.

After rebuilding, run this query against the SQLite database to review low and medium ratings first.

```sql
SELECT a.confidence, a.id, a.brand, a.model, r.id AS remote_id, r.models, r.evidence
FROM appliances a JOIN remotes r ON r.id = a.remote_id
WHERE a.confidence IN ('low', 'medium')
ORDER BY a.confidence, a.brand, a.model, a.id;
```

## Find the profile

Search the [catalog](catalog) by exact device model, numeric ID or handset label. Locally, try `git grep -l '"id": 270273,' -- catalog/`. Browse `catalog/<initial>/<brand>/` using the lowercase first letter of the brand or `0-9` for brands starting with a digit. Follow `alias_of` to see shared commands.

Named profiles live directly under the brand. For an unidentified command set, use `unknown/<first hex digit>/unknown-<16 hex digits>.json` with an empty `models` array.

- [Sony RMT-AH101U](catalog/s/sony/rmt-ah101u.json) shows a documented handset with devices and commands.
- [An unidentified Mitsubishi profile](catalog/m/mitsubishi/unknown/0/unknown-01c8d15763045db3.json) groups devices by signal set. The physical handset is still unknown. Shared codes alone do not prove a handset identity.
- [Mitsubishi’s unassigned list](catalog/m/mitsubishi/unassigned.json) lists devices without codes. They remain searchable.

## Identify a handset

1. If your evidence covers every device in an unidentified profile, move the file to the brand folder and name it after the handset model and fill in `models` and `evidence`. Keep the stable `id` and any `codeset`. Update every `alias_of` link to the renamed file.
2. If only some devices are verified, move those complete device objects, including `metadata`, into the matching profile or a new file under `catalog/<initial>/<brand>/`. Each device ID must occur exactly once. Link the new profile to the command owner. If removing an empty owner, move its commands and original `codeset` to a remaining profile and update all links.
3. Include HTTPS evidence for the exact models and suffixes. Describe any buttons tested and the region or hardware revision in the pull request. Remove personal data from photos and logs.
4. Choose **Propose changes** on GitHub and open a pull request. CI rebuilds the database and exercises the HTTP API.

## Share commands across brands

Keep the command array in one file. Each compatible profile links to that file with `alias_of`, a case-sensitive path relative to [catalog/](catalog). The link shares commands only. Each profile keeps its own ID, devices, model labels and evidence. The builder rejects missing targets, chains, cycles and aliases containing their own commands or codeset.

For example, the [Samsung SIS-100 profile](catalog/s/samsung/unknown/0/unknown-0ea0d8e05e04e0fd.json) links to [the command owner](catalog/m/mitsubishi/unknown/0/unknown-0ea0d8e05e04e0fd.json). Here is the alias with device metadata omitted for brevity.

```json
{
  "id": "samsung-unknown-0ea0d8e05e04e0fd",
  "models": [],
  "devices": [{"id": 127629, "brand": "Samsung", "model": "SIS-100"}],
  "alias_of": "m/mitsubishi/unknown/0/unknown-0ea0d8e05e04e0fd.json"
}
```

[KM05B](catalog/m/mitsubishi/km05b.json) and [KM05A](catalog/m/mitsubishi/km05a.json) show the same pattern for two identified handsets. Use a unique lowercase ID for each profile. List verified handset labels in `models` with HTTPS links in `evidence`. If one handset uses different sets, give each profile a distinct ID suffix as in [Epson](catalog/e/epson).

For a device without codes, move it out of `unassigned.json` into a proven compatible profile, or supply `remote_model` and `commands` directly in a new file. Give each learned command a distinct `name` and Pronto hex in `pronto`. Include source and license for imported data. See the [Mitsubishi profile notes](catalog/m/mitsubishi/ms16b.md) for climate commands and source attribution. The optional `mitsubishi_hj` matcher applies only to that signal format.

## Rebuild locally

Allow about 3 GB per database copy in addition to the checkout. Use Python 3.11+ for the offline build and PHP 8.2+ with SQLite3 for HTTP checks. From the repository root run

```sh
python3 tools/build_catalog.py catalog infrared-remotes-private/catalog.sqlite3
php -S 127.0.0.1:8080 -t public public/index.php
```

Run `php tests/catalog.php http://127.0.0.1:8080` in another shell. Keep generated databases and research logs out of Git.

## Updating imported data

The JSON in `catalog/` is the source of truth. Make routine corrections directly in the profile. Source links and licenses document provenance.

For an upstream refresh, write a new one-time script outside the tracked tree for that specific revision. Compare its output with the current JSON and preserve local corrections, tested commands, device IDs and alias links. Commit the reviewed JSON and any required attribution. Keep the script and temporary files out of Git.

Before merging, audit changed handset and device pairings against evidence for the exact models and suffixes. Check that shared commands still apply to every linked device. Rebuild SQLite and test affected signal matches, including ambiguous results. Summarize the source revision, audit results and any unresolved cases in the pull request. Leave unsupported matches out of the update.

## Sources

The [catalog manifest](catalog/manifest.json) records the [Harmony archive revision](https://github.com/pickysysadmin/logitech-harmony-ir-archive/tree/f2d8adca0248aa5c3307d20f4b107d4ef2ee46e2). The archive maintainer applies [CC0](catalog/Harmony-LICENSE.txt) to their own work and makes no licensing claim for the underlying Logitech codes or protocol definitions. Profiles marked `"source": "harmony"` were imported once. Edit them directly in this repository.

Some handset labels and compatible devices come from [LIRC configuration headers](https://github.com/probonopd/lirc-remotes/tree/4faf526dbebbe84f160e540d60a720d8229077d9/remotes). Harmony supplies their commands.
