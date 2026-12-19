<?php
declare(strict_types=1);

require __DIR__ . '/../public/climate-matching.php';

function readCatalog(SQLite3 $db): array
{
    return ['schema_version' => 2, 'archive_revision' => 'fixture'];
}

$db = new SQLite3(':memory:');
$db->exec("CREATE TABLE devices (id INTEGER, brand TEXT, model TEXT);
    INSERT INTO devices VALUES
        (261443, 'Mitsubishi', 'MSZ-HJ35VA'), (334921, 'Mitsubishi', 'MSZ-HJ25VA');
    CREATE TABLE catalog_aliases (device_id INTEGER, capture_file TEXT);
    INSERT INTO catalog_aliases VALUES (261443, 'msz-hj35va.json'), (334921, 'msz-hj35va.json');");

$profile = json_decode(file_get_contents(__DIR__ . '/../public/captures/msz-hj35va.json'), true);
$words = array_map('hexdec', explode(' ', $profile['commands'][0]['pronto']));
$timings = array_map(static fn (int $word): int => (int) round($word * $words[1] * 0.241246),
    array_slice($words, 4, -1));
$damagedFirstCopy = $timings;
$damagedFirstCopy[3] = 2700;
$truncatedFirstCopy = array_slice($timings, 2);

foreach ([$timings, $damagedFirstCopy, $truncatedFirstCopy] as $signal) {
    $matched = matchClimateCaptures($db, [['timings' => $signal, 'command' => null]]);
    if (($matched['status'] ?? null) !== 'matched'
        || array_column($matched['candidates'][0]['models'], 'id') !== [261443, 334921]) {
        throw new RuntimeException('Expected both appliance choices from a valid HJ capture');
    }
}

$invalid = $timings;
foreach ([0, 292] as $offset) {
    $invalid[$offset + 3] = $invalid[$offset + 3] > 950 ? 420 : 1300;
}
if (matchClimateCaptures($db, [['timings' => $invalid, 'command' => null]]) !== null
    || matchClimateCaptures($db, [['timings' => $timings, 'command' => 'Mute']]) !== null) {
    throw new RuntimeException('Invalid captures must not identify an HJ climate profile');
}
echo "Mitsubishi HJ matching passed\n";
