<?php
declare(strict_types=1);

function isMitsubishiHjFrame(array $timings, int $start, int $end): bool
{
    if ($end - $start !== 291 || $timings[$start] < 2800 || $timings[$start] > 4200
        || $timings[$start + 1] < 1300 || $timings[$start + 1] > 2300
        || $timings[$end - 1] < 170 || $timings[$end - 1] > 750) {
        return false;
    }

    $state = array_fill(0, 18, 0);
    for ($bit = 0; $bit < 144; $bit++) {
        $mark = $timings[$start + 2 + 2 * $bit];
        $space = $timings[$start + 3 + 2 * $bit];
        if ($mark < 170 || $mark > 750 || $space < 250 || $space > 1750
            || ($space > 750 && $space < 950)) {
            return false;
        }
        if ($space >= 950) {
            $state[intdiv($bit, 8)] |= 1 << ($bit % 8);
        }
    }

    // Both HJ presets and handset captures use these mode bytes and companion flags.
    // Other handsets may share the same state format, so setup still needs a test send.
    $modeFlags = [0x08 => 0x30, 0x10 => 0x32, 0x18 => 0x36, 0x38 => 0x30];
    return array_slice($state, 0, 5) === [0x23, 0xcb, 0x26, 0x01, 0x00]
        && (array_sum(array_slice($state, 0, 17)) & 0xff) === $state[17]
        && in_array($state[5], [0, 0x20], true) && $state[7] <= 15
        && ($modeFlags[$state[6]] ?? null) === $state[8] && ($state[9] & 7) <= 4;
}

function matchesMitsubishiHj(array $timings): bool
{
    // A long inter-frame space separates the two copies. Some receivers
    // distort one of them, so try decoding each copy independently.
    $start = 0;
    for ($i = 1, $length = count($timings); $i < $length; $i += 2) {
        if ($timings[$i] >= 8000) {
            if (isMitsubishiHjFrame($timings, $start, $i)) {
                return true;
            }
            $start = $i + 1;
        }
    }
    return isMitsubishiHjFrame($timings, $start, count($timings));
}

function matchClimateCaptures(SQLite3 $db, array $captures): ?array
{
    if (!$captures) {
        return null;
    }
    foreach ($captures as $capture) {
        if ($capture['command'] !== null || !matchesMitsubishiHj($capture['timings'])) {
            return null;
        }
    }
    $result = $db->query(
        "SELECT id, brand, model FROM devices JOIN catalog_aliases ON device_id = id
         WHERE capture_file = 'msz-hj35va.json' ORDER BY id"
    );
    $models = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $models[] = $row;
    }
    return $models ? [
        'catalog' => readCatalog($db),
        'status' => 'matched',
        'candidates' => [['distance' => 0.0, 'models' => $models, 'more_models' => false]],
        'next_command' => null,
    ] : null;
}
