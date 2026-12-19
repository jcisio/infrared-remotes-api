<?php
declare(strict_types=1);

const MAX_BUCKET = 256;
const MAX_CANDIDATES = 256;
const MAX_CAPTURES = 4;
const MAX_TIMINGS = 1024;
const MAX_BODY_BYTES = 32768;
const MAX_MATCH_DISTANCE = 0.16;

function readCaptures(): array
{
    $input = file_get_contents('php://input', length: MAX_BODY_BYTES + 1);
    if ($input === false || strlen($input) > MAX_BODY_BYTES) {
        respond(413, ['error' => 'capture_body_too_large']);
    }
    try {
        $body = json_decode($input, true, depth: 8, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        respond(400, ['error' => 'invalid_capture']);
    }
    $captures = is_array($body) ? ($body['captures'] ?? null) : null;
    if (!is_array($captures) || !array_is_list($captures)
        || !$captures || count($captures) > MAX_CAPTURES) {
        respond(400, ['error' => 'invalid_capture']);
    }

    $frames = [];
    foreach ($captures as $capture) {
        $timings = is_array($capture) ? ($capture['timings'] ?? null) : null;
        $command = is_array($capture) ? ($capture['command'] ?? null) : null;
        $decoded = is_array($capture) ? ($capture['decoded'] ?? null) : null;
        if ($decoded !== null && (!is_array($decoded)
            || !is_string($decoded['protocol'] ?? null)
            || !preg_match('/\A[a-z0-9_]{1,32}\z/', $decoded['protocol'])
            || !is_int($decoded['address'] ?? null) || $decoded['address'] < 0
            || !is_int($decoded['code'] ?? null) || $decoded['code'] < 0
            || ($decoded['protocol'] === 'samsung36'
                && ($decoded['address'] > 0xffff || $decoded['code'] > 0xfffff)))) {
            respond(400, ['error' => 'invalid_capture']);
        }
        $decoded = ($decoded['protocol'] ?? null) === 'samsung36'
            ? ['protocol' => $decoded['protocol'], 'address' => $decoded['address'], 'code' => $decoded['code']]
            : null;
        if (!is_array($timings) || !array_is_list($timings) || !$timings || count($timings) > MAX_TIMINGS
            || ($command !== null && (!is_string($command) || $command === '' || strlen($command) > 100))) {
            respond(400, ['error' => 'invalid_capture']);
        }
        foreach ($timings as $index => $timing) {
            if (!is_int($timing) || $timing < -65535 || $timing > 65535
                || ($index % 2 === 0 ? $timing <= 0 : $timing >= 0)) {
                respond(400, ['error' => 'invalid_capture']);
            }
        }
        if (count($timings) % 2 === 0) {
            array_pop($timings);
        }
        if (count($timings) >= 7) {
            $frames[] = [
                'timings' => array_map('abs', $timings),
                'command' => $command,
                'decoded' => $decoded,
            ];
        }
    }
    return $frames;
}

function timingKeys(array $timings): array
{
    $count = count($timings);
    $keys = [];
    for ($band = 0; $band < 4; $band++) {
        $start = intdiv($count * $band, 4);
        $section = array_slice($timings, $start, intdiv($count * ($band + 1), 4) - $start);
        foreach ([0, 175] as $offset) {
            $bins = array_map(static fn (int $timing): int => intdiv($timing + $offset, 350), $section);
            $digest = substr(hash('sha256', implode(',', $bins)), 0, 16);
            $keys[] = "$count:$band:$offset:$digest";
        }
    }
    return $keys;
}

function timingDistance(array $left, array $right): float
{
    $distance = 0.0;
    foreach ($left as $index => $timing) {
        $other = $right[$index];
        $distance += abs($timing - $other) / max($timing, $other);
    }
    return $distance / count($left);
}

function shortlist(SQLite3 $db, array $timings): array
{
    $votes = [];
    $limited = false;
    $read = $db->prepare(
        'SELECT signal_id FROM fingerprints WHERE fingerprint = :key LIMIT ' . MAX_BUCKET + 1
    );
    foreach (timingKeys($timings) as $key) {
        $read->bindValue(':key', $key, SQLITE3_TEXT);
        $result = $read->execute();
        $ids = [];
        while ($row = $result->fetchArray(SQLITE3_NUM)) {
            $ids[] = $row[0];
        }
        $result->finalize();
        if (count($ids) > MAX_BUCKET) {
            $limited = true;
            continue;
        }
        foreach ($ids as $id) {
            $votes[$id] = ($votes[$id] ?? 0) + 1;
        }
    }
    arsort($votes);
    return [array_slice(array_keys($votes), 0, MAX_CANDIDATES), $limited || count($votes) > MAX_CANDIDATES];
}

function findFrameMatches(SQLite3 $db, array $capture): array
{
    [$ids, $limited] = shortlist($db, $capture['timings']);
    $read = $db->prepare('SELECT source_path, command, timings FROM signals WHERE id = :id');
    $matches = [];
    foreach ($ids as $id) {
        $read->bindValue(':id', $id, SQLITE3_INTEGER);
        $result = $read->execute();
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        if ($capture['command'] !== null && $row['command'] !== $capture['command']) {
            continue;
        }
        $distance = timingDistance($capture['timings'], json_decode($row['timings'], true, flags: JSON_THROW_ON_ERROR));
        if ($distance <= MAX_MATCH_DISTANCE) {
            $source = $row['source_path'];
            $command = $row['command'];
            $matches[$source][$command] = min($distance, $matches[$source][$command] ?? 1);
        }
    }
    return [$matches, $limited];
}

function exactFrameMatches(SQLite3 $db, array $capture): array
{
    // An identical frame belongs to every one of its buckets. A small bucket
    // can find all exact matches even when the other buckets are too broad.
    $count = $db->prepare(
        'SELECT COUNT(*) FROM (SELECT 1 FROM fingerprints WHERE fingerprint = :key LIMIT '
        . (MAX_BUCKET + 1) . ')'
    );
    $key = null;
    $smallest = MAX_BUCKET + 1;
    foreach (timingKeys($capture['timings']) as $fingerprint) {
        $count->bindValue(':key', $fingerprint, SQLITE3_TEXT);
        $result = $count->execute();
        $size = $result->fetchArray(SQLITE3_NUM)[0];
        $result->finalize();
        if ($size === 0) {
            return [];
        }
        if ($size < $smallest) {
            $smallest = $size;
            $key = $fingerprint;
        }
    }
    if ($key === null) {
        return [];
    }

    $read = $db->prepare(
        'SELECT signals.source_path, signals.command
         FROM fingerprints JOIN signals ON signals.id = fingerprints.signal_id
         WHERE fingerprint = :key AND signals.timings = :timings
         AND (:command IS NULL OR signals.command = :command)'
    );
    $read->bindValue(':key', $key, SQLITE3_TEXT);
    $read->bindValue(':timings', json_encode($capture['timings'], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
    $read->bindValue(':command', $capture['command'], $capture['command'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
    $result = $read->execute();
    $matches = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $matches[$row['source_path']][] = $row['command'];
    }
    $result->finalize();
    return $matches;
}

function rankExactCaptures(SQLite3 $db, array $captures): ?array
{
    $ranked = null;
    $used = [];
    foreach ($captures as $capture) {
        $matches = exactFrameMatches($db, $capture);
        if ($ranked !== null) {
            $matches = array_intersect_key($matches, $ranked);
        }
        if (!$matches) {
            return null;
        }
        foreach ($matches as $commands) {
            $used = [...$used, ...$commands];
        }
        $ranked = array_fill_keys(array_keys($matches), 0.0);
    }
    return $ranked === null ? null : [$ranked, $used];
}

function suggestedCommand(SQLite3 $db, array $sources, array $used): ?string
{
    $count = count($sources);
    if ($count < 2) {
        return null;
    }
    $used = array_fill_keys($used, true);
    $read = $db->prepare('SELECT command, timings FROM signals WHERE source_path = :path AND frame = 0 LIMIT 129');
    $commands = [];
    foreach ($sources as $source) {
        $read->bindValue(':path', $source, SQLITE3_TEXT);
        $result = $read->execute();
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = $row['command'];
            if ($name !== '' && strlen($name) <= 100 && !isset($used[$name])) {
                $waveform = hash('sha256', $row['timings'], true);
                $commands[$name][$waveform][$source] = true;
            }
        }
        $result->finalize();
    }
    $best = null;
    $bestScore = [$count * $count, $count, 0];
    ksort($commands, SORT_STRING);
    foreach ($commands as $name => $groups) {
        $remaining = [];
        foreach ($groups as $group) {
            $size = count($group);
            foreach ($group as $source => $_) {
                $remaining[$source] = max($size, $remaining[$source] ?? 0);
            }
        }
        // A missing button gives no evidence. For an available button with
        // multiple archived waveforms, count its least informative outcome.
        $missing = $count - count($remaining);
        $score = [array_sum($remaining) + $missing * $count, max($remaining), $missing];
        if ($score[0] < $count * $count && $score < $bestScore) {
            $best = (string) $name;
            $bestScore = $score;
        }
    }
    return $best;
}

function indexedCaptures(SQLite3 $db, array $captures): array
{
    $read = null;
    $matches = [];
    $distinct = [];
    foreach ($captures as $index => $capture) {
        $key = $capture['decoded'];
        if ($key === null || count($capture['timings']) !== 77) {
            continue;
        }
        if ($read === null) {
            if (!$db->querySingle("SELECT 1 FROM sqlite_schema WHERE name = 'decoded_signals' AND type = 'table'")) {
                break;
            }
            $read = $db->prepare(
                'SELECT source_path, command FROM decoded_signals
                 WHERE protocol = :protocol AND address = :address AND code = :code
                 AND (:command IS NULL OR command = :command) LIMIT ' . (MAX_BUCKET + 1)
            );
        }
        $read->bindValue(':protocol', $key['protocol'], SQLITE3_TEXT);
        $read->bindValue(':address', $key['address'], SQLITE3_INTEGER);
        $read->bindValue(':code', $key['code'], SQLITE3_INTEGER);
        $read->bindValue(':command', $capture['command'], $capture['command'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $result = $read->execute();
        $rows = 0;
        $sources = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows++;
            $sources[$row['source_path']][$row['command']] = 0.0;
        }
        $result->finalize();
        if ($rows > 0 && $rows <= MAX_BUCKET) {
            $matches[$index] = $sources;
            $distinct["{$key['protocol']}:{$key['address']}:{$key['code']}"] = true;
        }
    }
    return [$matches, count($distinct)];
}

function rankApproximateCaptures(SQLite3 $db, array $captures, array $indexed = []): array
{
    $ranked = null;
    $limited = false;
    $used = [];
    $seen = [];
    foreach ($captures as $index => $capture) {
        foreach ($seen as $previous) {
            if ($previous['command'] === $capture['command']
                && (!$indexed || $previous['decoded'] === $capture['decoded'])
                && count($previous['timings']) === count($capture['timings'])
                && timingDistance($previous['timings'], $capture['timings']) < 0.10) {
                continue 2;
            }
        }
        $seen[] = $capture;
        $frameMatches = $indexed[$index] ?? [];
        if (!$frameMatches && $indexed) {
            foreach (exactFrameMatches($db, $capture) as $source => $commands) {
                $frameMatches[$source] = array_fill_keys($commands, 0.0);
            }
        }
        if (!$frameMatches) {
            [$frameMatches, $frameLimited] = findFrameMatches($db, $capture);
            $limited = $limited || $frameLimited;
        }
        $costs = [];
        foreach ($frameMatches as $source => $commands) {
            asort($commands);
            if (isset($indexed[$index])) {
                array_push($used, ...array_keys($commands));
            } else {
                $used[] = (string) array_key_first($commands);
            }
            if ($ranked === null || isset($ranked[$source])) {
                $costs[$source] = reset($commands) + ($ranked[$source] ?? 0);
            }
        }
        $ranked = $costs;
    }
    $ranked ??= [];
    return [$ranked, $used, count($seen), $limited];
}

function rankCaptures(SQLite3 $db, array $captures): array
{
    [$indexed, $distinct] = indexedCaptures($db, $captures);
    if ($indexed) {
        [$ranked, $used, $evidence, $limited] = rankApproximateCaptures($db, $captures, $indexed);
        if ($ranked) {
            if (count($ranked) !== 1 || $distinct >= 2) {
                return [$ranked, $used, $evidence, $limited];
            }
            // One decoded key can be a valid misdecode. Exact raw evidence
            // can still establish a match on its own.
            if (!($exact = rankExactCaptures($db, $captures))) {
                return [$ranked, $used, $evidence, true];
            }
            return [...$exact, count($captures), false];
        }
    }
    if ($exact = rankExactCaptures($db, $captures)) {
        return [...$exact, count($captures), false];
    }
    return rankApproximateCaptures($db, $captures);
}

function matchCaptures(SQLite3 $db): array
{
    $captures = readCaptures();
    if ($climate = matchClimateCaptures($db, $captures)) {
        return $climate;
    }
    [$ranked, $used, $evidence, $limited] = rankCaptures($db, $captures);
    asort($ranked);
    $status = match (true) {
        !$evidence || $limited => 'insufficient_evidence',
        !$ranked => 'no_match',
        count($ranked) === 1 => 'matched',
        default => 'ambiguous',
    };
    $candidates = [];
    $aliases = $db->prepare(
        'SELECT id, brand, model FROM devices WHERE source_path = :path
         UNION
         SELECT id, brand, model FROM devices JOIN catalog_aliases ON device_id = id WHERE fallback_path = :path
         ORDER BY id LIMIT 17'
    );
    $top = array_slice($ranked, 0, 8, true);
    foreach ($top as $source => $distance) {
        $aliases->bindValue(':path', $source, SQLITE3_TEXT);
        $result = $aliases->execute();
        $models = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $models[] = $row;
        }
        $result->finalize();
        $candidates[] = [
            'distance' => round($distance / $evidence, 4),
            'models' => array_slice($models, 0, 16),
            'more_models' => count($models) > 16,
        ];
    }
    return [
        'catalog' => readCatalog($db),
        'status' => $status,
        'candidates' => $candidates,
        'next_command' => count($captures) < MAX_CAPTURES
            ? suggestedCommand($db, array_keys($ranked), $used) : null,
    ];
}
