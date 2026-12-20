# Contribute a remote

Find your device in the [catalog](https://ir.jcisio.com/) and open its profile. Copy the numeric device ID, brand and exact model. Check the handset label under the batteries. A service manual, parts listing or a public photo showing the model gives reviewers evidence to check.

## Add a model to an existing remote

1. Search [catalog](catalog) for the handset number. Each brand folder contains one file per remote profile.
2. On GitHub, edit the matching JSON file. Add an object like `{"id": 73288, "brand": "Mitsubishi", "model": "MSZ-GA35VA"}` to that profile's `devices` array. Use each device ID once.
3. Add an HTTPS evidence link to `evidence`. Include the region or hardware revision and any buttons you tried in the pull request. Remove personal data from photos and logs.
4. Choose **Propose changes** and open a pull request. The catalog check rebuilds the database and exercises the HTTP API. A maintainer reviews the evidence and command compatibility.

## Add a handset

Create one file at `catalog/<brand>/<remote>.json`. Use a unique lowercase ID and list the labels printed on compatible handsets in `models`. Here is a shortened [Sony example](catalog/sony/rmt-ah101u.json).

```json
{
  "id": "sony-rmt-ah101u",
  "models": ["RMT-AH101U"],
  "devices": [{"id": 270273, "brand": "Sony", "model": "HT-CT380"}],
  "codeset": "codesets/b0/b02419067a61e636.json",
  "evidence": ["https://www.sony.com/electronics/support/sound-bars-home-theater-systems-sound-bars-surround-speakers/ht-ct380/specifications"]
}
```

Choose one source of commands.

- **Existing commands** — Find the device in [the baseline](catalog/_harmony/devices). Divide its ID by 1,000, round down and pad to three digits. Device 270273 is in [270.json](catalog/_harmony/devices/270.json). Copy its exact `codeset` identifier. The first three hex digits of the filename locate the command array in [b02.json](catalog/_harmony/codesets/b02.json). Several remotes may use one set. If one handset has different archived sets, give each profile a distinct ID suffix as in [Epson](catalog/epson).
- **Learned commands** — For a device with no archived commands, put `remote_model` and `commands` directly in the remote file. Give each command a distinct `name` and learned Pronto hex in `pronto`. Include source and license for imported data. The [Mitsubishi profile](catalog/mitsubishi/ms16b.json) also carries climate state and import metadata. The optional `mitsubishi_hj` matcher applies only to that signal format.

A device without commands can also join a proven compatible profile. The builder checks device identity, rejects conflicting assignments and preserves existing codes. If only the handset is known, open an issue with the device ID, model, remote number and evidence. Shared IR codes alone cannot establish a handset identity.

## Rebuild locally

Use Python 3.11+ for the offline build and PHP 8.2+ with SQLite3 for HTTP checks. From the repository root run

```sh
python3 tools/build_catalog.py catalog infrared-remotes-private/catalog.sqlite3
php -S 127.0.0.1:8080 -t public public/index.php
```

Run `php tests/catalog.php http://127.0.0.1:8080` in another shell. Keep generated databases and research logs out of Git.

## Sources

The [baseline manifest](catalog/_harmony/manifest.json) records the [Harmony archive revision](https://github.com/pickysysadmin/logitech-harmony-ir-archive/tree/f2d8adca0248aa5c3307d20f4b107d4ef2ee46e2). The archive maintainer applies [CC0](catalog/_harmony/LICENSE) to their own work and makes no licensing claim for the underlying Logitech codes or protocol definitions. The one-time conversion tool is `tools/import_harmony.py`. Normal builds read the checked-in JSON directly.

Some handset labels and compatible devices come from [LIRC configuration headers](https://github.com/probonopd/lirc-remotes/tree/4faf526dbebbe84f160e540d60a720d8229077d9/remotes). Harmony supplies their commands.
