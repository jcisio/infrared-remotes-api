"""Decode supported archive timings and build the match index keys."""

import hashlib

MIN_TIMINGS = 7
MAX_TIMINGS = 512
MAX_DURATION = 65535


def pronto_frames(value: str) -> list[list[int]]:
    words = value.split()
    if len(words) < 6 or any(len(word) != 4 for word in words):
        return []
    try:
        raw = bytes.fromhex("".join(words))
        if len(raw) != 2 * len(words):
            return []
        kind, carrier, intro, repeat, *ticks = [
            int.from_bytes(raw[index:index + 2], "big") for index in range(0, len(raw), 2)
        ]
    except ValueError:
        return []
    if kind != 0 or not carrier or len(ticks) != 2 * (intro + repeat):
        return []

    frames = []
    for frame in (ticks[:2 * intro], ticks[2 * intro:]):
        if not frame:
            continue
        timings = [int(tick * carrier * 0.241246 + 0.5) for tick in frame[:-1]]
        if any(not 0 < timing <= MAX_DURATION for timing in timings):
            return []
        frames.append(timings)
    return frames


def fingerprints(timings: list[int]) -> list[str]:
    """Use staggered buckets for four signal sections."""
    count = len(timings)
    if not MIN_TIMINGS <= count <= MAX_TIMINGS:
        return []
    keys = []
    for band in range(4):
        section = timings[count * band // 4:count * (band + 1) // 4]
        for offset in (0, 175):
            bins = ",".join(str((timing + offset) // 350) for timing in section)
            digest = hashlib.sha256(bins.encode("ascii")).hexdigest()[:16]
            keys.append(f"{count}:{band}:{offset}:{digest}")
    return keys
