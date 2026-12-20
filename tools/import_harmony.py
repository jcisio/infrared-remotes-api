"""One-time conversion of the pinned upstream tarball into repository JSON."""

import argparse
from collections import defaultdict
import json
from pathlib import Path
import re
import tarfile
import tempfile

REVISION = "f2d8adca0248aa5c3307d20f4b107d4ef2ee46e2"


def write_group(path, items):
    path.parent.mkdir(parents=True, exist_ok=True)
    records = [json.dumps(item, ensure_ascii=False, separators=(",", ":")) for item in items]
    path.write_text("[\n" + ",\n".join(records) + "\n]\n", encoding="utf-8")


def import_archive(archive: Path, output: Path):
    with tempfile.TemporaryDirectory(dir=output.parent) as temp:
        staging = Path(temp)
        devices = defaultdict(list)
        codesets = []
        prefix = None
        count = 0
        manifest = None
        with tarfile.open(archive, "r|gz") as tar:
            for member in tar:
                if not member.isfile():
                    continue
                root, _, path = member.name.partition("/")
                if root != f"logitech-harmony-ir-archive-{REVISION}":
                    raise ValueError("Unexpected Harmony archive revision")
                if path == "LICENSE":
                    (staging / "LICENSE").write_bytes(tar.extractfile(member).read())
                elif path == "manifest.json":
                    manifest = json.load(tar.extractfile(member))
                elif re.fullmatch(r"codesets/[0-9a-f]{2}/[0-9a-f]{16}\.json", path):
                    group = Path(path).stem[:3]
                    if prefix != group and codesets:
                        write_group(staging / "codesets" / f"{prefix}.json", codesets)
                        codesets = []
                    prefix = group
                    data = json.load(tar.extractfile(member))
                    codesets.append({"id": path, "commands": data["commands"]})
                    count += 1
                elif path.startswith("devices/") and path.endswith(".json") and not path.endswith("/index.json"):
                    data = json.load(tar.extractfile(member))
                    key = data.pop("globalDeviceId")
                    devices[key // 1000].append({
                        "id": key, "brand": data.pop("manufacturer"), "model": data.pop("model"),
                        "codeset": data.pop("codeset"), "metadata": data,
                    })
        counts = {"devices": sum(map(len, devices.values())), "codesets": count}
        if not manifest or any(manifest["counts"][key] != n or not n for key, n in counts.items()):
            raise ValueError(f"Incomplete archive: {counts}")
        write_group(staging / "codesets" / f"{prefix}.json", codesets)
        for group, items in devices.items():
            write_group(staging / "devices" / f"{group:03}.json", sorted(items, key=lambda x: x["id"]))
        source = {"revision": REVISION, **counts}
        (staging / "manifest.json").write_text(json.dumps(source, indent=2) + "\n")
        staging.rename(output)
        print(counts)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("archive", type=Path)
    parser.add_argument("output", type=Path)
    args = parser.parse_args()
    import_archive(args.archive, args.output)
