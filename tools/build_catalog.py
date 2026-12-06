"""Build the read-only SQLite catalog from an unpacked source archive."""

import argparse
from collections import Counter
import json
from pathlib import Path
import sqlite3
import tempfile

SCHEMA_VERSION = 1
NON_IR = frozenset({"ATI 21 Bit", "HID 16 Bit", "Sonos IP", "Roku IP"})
ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")


def search_key(value: str) -> str:
    """Match the normalization performed by the PHP search endpoint."""
    return " ".join(value.translate(ASCII_LOWER).split())


def read_json(path: Path):
    with path.open(encoding="utf-8") as file:
        return json.load(file)


def is_learned_pronto(value: str) -> bool:
    words = value.split()
    if len(words) < 6 or any(len(word) != 4 for word in words):
        return False

    try:
        raw = bytes.fromhex("".join(words))
        if len(raw) != 2 * len(words):
            return False
        kind, carrier, intro, repeat, *timings = [
            int.from_bytes(raw[index:index + 2]) for index in range(0, len(raw), 2)
        ]
    except ValueError:
        return False

    return kind == 0 and carrier > 0 and bool(timings) and len(timings) == 2 * (intro + repeat)


def command_set(connection, archive: Path, source_path: str) -> str:
    cached = connection.execute(
        "SELECT coverage FROM command_sets WHERE source_path = ?", (source_path,)
    ).fetchone()
    if cached:
        return cached[0]

    path = (archive / source_path).resolve()
    if not path.is_relative_to(archive / "codesets"):
        raise ValueError(f"Invalid command-set path: {source_path}")

    commands = read_json(path)["commands"]
    playable = [command for command in commands if is_learned_pronto(command.get("pronto", ""))]
    if not commands:
        coverage = "missing"
    elif len(playable) == len(commands):
        coverage = "playable"
    elif playable:
        coverage = "partial"
    elif all(command.get("protocol") in NON_IR for command in commands):
        coverage = "non_ir"
    else:
        coverage = "unsupported"

    connection.execute(
        "INSERT INTO command_sets VALUES (?, ?, ?)",
        (source_path, json.dumps(playable, ensure_ascii=False), coverage),
    )
    return coverage


def build(archive: Path, output: Path, revision: str) -> dict[str, int]:
    archive = archive.resolve()
    manifest = read_json(archive / "manifest.json")
    expected = manifest["counts"]["devices"]
    counts: Counter[str] = Counter()
    schema = Path(__file__).with_name("catalog.sql").read_text(encoding="utf-8")

    with tempfile.TemporaryDirectory(dir=output.parent) as temp:
        staging = Path(temp) / output.name
        connection = sqlite3.connect(staging)
        try:
            connection.executescript(schema)
            with connection:
                connection.execute("INSERT INTO catalog VALUES (?, ?)", (SCHEMA_VERSION, revision))
                for path in sorted(archive.glob("devices/*/*.json")):
                    if path.name == "index.json":
                        continue

                    info = read_json(path)
                    brand = info["manufacturer"]
                    model = info["model"]
                    source = info.get("codeset")
                    coverage = command_set(connection, archive, source) if source else "missing"
                    counts[coverage] += 1
                    metadata = {
                        key: info[key]
                        for key in ("deviceType", "timing", "power", "inputs", "channelTuning", "states")
                        if key in info
                    }
                    connection.execute(
                        "INSERT INTO devices VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                        (info["globalDeviceId"], brand, model, search_key(f"{brand} {model}"),
                         search_key(model), source, coverage, json.dumps(metadata, ensure_ascii=False)),
                    )

                if counts.total() != expected or not expected:
                    raise ValueError(f"Expected {expected} archive devices, imported {counts.total()}")
            if connection.execute("PRAGMA quick_check").fetchone() != ("ok",):
                raise ValueError("SQLite integrity check failed")
        finally:
            connection.close()
        staging.replace(output)

    return dict(counts)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--revision", required=True, help="Pinned source revision for the API")
    args = parser.parse_args()
    print(json.dumps(build(args.archive, args.output, args.revision), sort_keys=True))


if __name__ == "__main__":
    main()
