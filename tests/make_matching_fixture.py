"""Generate a small catalog and configuration for fixture-only HTTP tests."""

import json
from pathlib import Path
import sys
import tempfile

from tools.build_catalog import build

COMMON = "0000 006D 0005 0000 00A0 0050 0014 0028 0014 0014 0014 0028 0014 0100"
MUTE = "0000 006D 0005 0000 00A0 0050 0014 0014 0014 0014 0014 0014 0014 0100"
OTHER_MUTE = "0000 006D 0005 0000 00A0 0050 0014 0070 0014 0070 0014 0070 0014 0100"
CROWDED = "0000 006D 0006 0000 00A0 0050 0014 0028 0014 0014 0014 0028 0014 0014 0014 0100"


def make_database(output: Path) -> None:
    with tempfile.TemporaryDirectory() as temp_dir:
        archive = Path(temp_dir)
        models = archive / "devices/Fixture"
        models.mkdir(parents=True)
        codes = archive / "codesets/ff"
        codes.mkdir(parents=True)
        (archive / "manifest.json").write_text(json.dumps({"counts": {"devices": 4}}))
        for filename, mute in (("primary", MUTE), ("other", OTHER_MUTE)):
            commands = [
                {"name": "VolumeDown", "pronto": COMMON},
                {"name": "Mute", "pronto": mute},
            ]
            if filename == "primary":
                commands.append({"name": "PowerToggle", "pronto": CROWDED})
            else:
                # The different leading pulse leaves six shared fingerprint buckets.
                similar = CROWDED.replace("00A0", "00C0", 1)
                commands.extend(
                    {"name": f"Other{index}", "pronto": similar}
                    for index in range(257)
                )
            (codes / f"{filename}.json").write_text(json.dumps({"commands": commands}))
        for index, (model, source) in enumerate((
            ("Speaker", "primary"), ("Speaker alias", "primary"),
            ("Receiver", "other"), ("Missing", None),
        ), start=1):
            (models / f"{index}.json").write_text(json.dumps({
                "manufacturer": "Fixture", "model": model, "globalDeviceId": index,
                "codeset": f"codesets/ff/{source}.json" if source else None,
            }))
        build(archive, output, "fixture-revision")


if __name__ == "__main__":
    make_database(Path(sys.argv[1]))
