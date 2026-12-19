<?php
declare(strict_types=1);

function loadCatalogAliases(SQLite3 $db): void
{
    $db->exec('CREATE TEMP TABLE catalog_aliases (
        device_id INTEGER PRIMARY KEY, remote_models TEXT NOT NULL, fallback_path TEXT, fallback_coverage TEXT,
        capture_file TEXT
    )');
    $insert = $db->prepare(
        "INSERT INTO catalog_aliases
         SELECT device.id, :remote_models, donor.source_path,
                CASE WHEN device.coverage = 'missing' AND :capture_file IS NOT NULL THEN 'partial' ELSE donor.coverage END,
                CASE WHEN device.coverage = 'missing' THEN :capture_file END
         FROM devices AS device
         LEFT JOIN devices AS donor ON donor.id = :donor_id
           AND device.coverage = 'missing' AND donor.coverage IN ('playable', 'partial')
           AND donor.source_path IS NOT NULL
         WHERE device.id = :device_id"
    );

    // Mitsubishi lists E22915426 (KM05B) for the GA22/25/35VA and GB35/50VA.
    // https://www.mitsubishi-electric.co.nz/shop/i/E22915426/air-conditioning-heat-pumps/remote-control-for-msz-gb50va-a1-high-wall
    // The FA35VA has KM05A. HJ25/35VA use MP13A (E1/ER1) or MS16B (E2/ER2).
    // https://library.mitsubishielectric.co.uk/pdf/download_full/1602#page=35
    // https://library.mitsubishielectric.co.uk/pdf/download_full/2461#page=3
    // https://doc.mitsubishielectric.es/Manuales/Tecnico/OBH647E.pdf#page=5
    $aliases = [
        95164 => [['KM05B'], null],         // MSZ-GA22VA
        111596 => [['KM05B'], null],        // MSZ-GA25VA
        73288 => [['KM05B'], 111596],       // MSZ-GA35VA
        138579 => [['KM05B'], null],        // MSZ-GB35VA
        91437 => [['KM05B'], 111596],       // MSZ-GB50VA
        156771 => [['KM05A'], null],        // MSZ-FA35
        334921 => [['MP13A', 'MS16B'], null], // MSZ-HJ25VA
        261443 => [['MP13A', 'MS16B', 'MS16B 5N'], null], // MSZ-HJ35VA
    ];
    foreach ($aliases as $id => [$remoteModels, $donorId]) {
        $insert->bindValue(':device_id', $id, SQLITE3_INTEGER);
        $insert->bindValue(':remote_models', json_encode($remoteModels, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $insert->bindValue(':donor_id', $donorId, $donorId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $insert->bindValue(':capture_file', $id === 261443 ? 'msz-hj35va.json' : null);
        $insert->execute()->finalize();
    }
}
