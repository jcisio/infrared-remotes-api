<?php
declare(strict_types=1);

require __DIR__ . '/matching.php';
require __DIR__ . '/catalog-aliases.php';
require __DIR__ . '/climate-matching.php';

// The combined search key ends with the model key, preceded by a space when nonempty.
const BRAND_KEY = "substr(brand_model_key, 1, length(brand_model_key) - length(model_key) - (model_key <> ''))";
// Ordering candidate IDs by search key lets SQLite scan the key index for substring matches.
const BRAND_CANDIDATES = 'id IN (
    SELECT id FROM devices WHERE instr(brand_model_key, :brand) > 0 ORDER BY brand_model_key
)';

$route = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (PHP_SAPI === 'cli-server' && in_array($route, ['/device-search.css', '/device-search.js'], true)) {
    return false;
}
if ($route === '/' && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    exit;
}

header('Content-Type: application/json');
header('Cache-Control: no-store');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function readCatalog(SQLite3 $db): array
{
    return $db->querySingle('SELECT schema_version, archive_revision FROM catalog', true);
}

function searchKey(string $field): string
{
    $value = $_GET[$field] ?? '';
    if (!is_string($value) || strlen($value) > 160 || !preg_match('//u', $value)) {
        respond(400, ['error' => 'invalid_search']);
    }
    return strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
}

function queryBrandDirectory(string $catalog, string $filter = ''): array
{
    $db = new SQLite3($catalog, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $select = 'SELECT brand, ' . BRAND_KEY . ' FROM devices';
    $order = ' GROUP BY brand COLLATE NOCASE ORDER BY brand COLLATE NOCASE';
    if ($filter === '') {
        $result = $db->query($select . $order);
    } else {
        $statement = $db->prepare($select . ' WHERE ' . BRAND_CANDIDATES
            . ' AND instr(' . BRAND_KEY . ', :brand) > 0' . $order . ' LIMIT 7');
        $statement->bindValue(':brand', $filter, SQLITE3_TEXT);
        $result = $statement->execute();
    }
    $brands = [];
    while ($row = $result->fetchArray(SQLITE3_NUM)) {
        $brands[] = $row;
    }
    return $brands;
}

function catalogIdentity(string $catalog): ?array
{
    clearstatcache(true, $catalog);
    $stat = @stat($catalog);
    return $stat === false ? null : array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
}

function cachedBrands(string $cache, array $identity): ?array
{
    $stored = json_decode(@file_get_contents($cache) ?: '', true);
    return ($stored['catalog'] ?? null) === $identity && is_array($stored['brands'] ?? null)
        ? $stored['brands'] : null;
}

function brandDirectory(string $catalog, string $query): array
{
    $cache = $catalog . '-brands-v1.json';
    $identity = catalogIdentity($catalog);
    if ($identity !== null && ($brands = cachedBrands($cache, $identity)) !== null) {
        return $brands;
    }

    $lock = is_writable(dirname($cache)) ? @fopen($cache . '.lock', 'c') : false;
    if ($lock === false) {
        return queryBrandDirectory($catalog, $query);
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            return queryBrandDirectory($catalog, $query);
        }
        // Another request may have populated the cache while we waited.
        $identity = catalogIdentity($catalog);
        if ($identity !== null && ($brands = cachedBrands($cache, $identity)) !== null) {
            return $brands;
        }

        $brands = queryBrandDirectory($catalog);
        if ($identity !== null && catalogIdentity($catalog) === $identity) {
            $payload = json_encode(['catalog' => $identity, 'brands' => $brands], JSON_UNESCAPED_UNICODE);
            if ($payload !== false && ($temporary = @tempnam(dirname($cache), '.catalog-brands-')) !== false) {
                if (dirname($temporary) !== dirname($cache)
                    || @file_put_contents($temporary, $payload) !== strlen($payload)
                    || !@rename($temporary, $cache)) {
                    @unlink($temporary);
                }
            }
        }
        return $brands;
    } finally {
        fclose($lock);
    }
}

function suggestBrands(string $catalog): array
{
    $query = searchKey('q');
    if ($query === '') {
        respond(400, ['error' => 'invalid_search']);
    }

    $brands = [];
    foreach (brandDirectory($catalog, $query) as [$brand, $key]) {
        if (str_contains($key, $query)) {
            $brands[] = $brand;
            if (count($brands) === 7) {
                break;
            }
        }
    }
    return ['brands' => $brands];
}

function lookup(SQLite3 $db): array
{
    $brand = searchKey('brand');
    $model = searchKey('model');
    $type = $_GET['device_type'] ?? '';
    $offset = $_GET['offset'] ?? '0';
    if (!is_string($offset) || !preg_match('/\A[0-9]{1,4}\z/', $offset)
        || !is_string($type) || ($type !== '' && !preg_match('/\A[0-9]{1,4}\z/', $type))
        || ($brand === '' && $model === '' && $type === '')) {
        respond(400, ['error' => 'invalid_search']);
    }

    $filters = [];
    $values = [':offset' => (int) $offset];
    $typeExpression = "CASE WHEN json_type(metadata, '$.deviceType') = 'integer'
                       THEN json_extract(metadata, '$.deviceType') END";
    if ($brand !== '') {
        if ($model === '') {
            $filters[] = BRAND_CANDIDATES;
        }
        $filters[] = 'instr(' . BRAND_KEY . ', :brand) > 0';
        $values[':brand'] = $brand;
    }
    if ($model !== '') {
        $filters[] = 'id IN (
            SELECT id FROM (
                SELECT id FROM devices WHERE instr(model_key, :model) > 0 ORDER BY model_key
            )
            UNION ALL
            SELECT device_id FROM catalog_aliases, json_each(remote_models) WHERE instr(lower(value), :model) > 0
        )';
        $values[':model'] = $model;
    }
    if ($type !== '') {
        $filters[] = "($typeExpression) = :device_type";
        $values[':device_type'] = (int) $type;
    }

    // Type-only browsing can stop at the page boundary in row ID order.
    $order = $brand === '' && $model === '' ? 'id' : 'brand, model, id';
    $where = implode(' AND ', $filters);
    // Find the page before resolving coverage through the catalog view.
    $statement = $db->prepare(
        "SELECT id, brand, model, coverage, $typeExpression AS device_type
         FROM (
             SELECT id FROM devices WHERE $where ORDER BY $order LIMIT 26 OFFSET :offset
         ) AS page CROSS JOIN devices USING (id)
         ORDER BY $order"
    );
    foreach ($values as $parameter => $value) {
        $statement->bindValue($parameter, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
    }
    $result = $statement->execute();
    $devices = [];
    while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
        $devices[] = $row;
    }

    return [
        'devices' => array_slice($devices, 0, 25),
        'next_offset' => count($devices) === 26 && (int) $offset + 25 <= 9999 ? (int) $offset + 25 : null,
    ];
}

function profile(SQLite3 $db, int $id): array
{
    $statement = $db->prepare(
        'SELECT devices.id, brand, model, devices.coverage,
                metadata, commands, remote_models, captured_from_remote, import_source
         FROM devices LEFT JOIN catalog_aliases ON device_id = devices.id
         LEFT JOIN command_sets ON command_sets.source_path = devices.source_path
         WHERE devices.id = :id'
    );
    $statement->bindValue(':id', $id, SQLITE3_INTEGER);
    $row = $statement->execute()->fetchArray(SQLITE3_ASSOC);
    if ($row === false) {
        respond(404, ['error' => 'unknown_device']);
    }
    $row['metadata'] = json_decode($row['metadata'], flags: JSON_THROW_ON_ERROR);
    $row['commands'] = json_decode($row['commands'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    if ($row['captured_from_remote'] === null) {
        unset($row['captured_from_remote']);
    }
    if ($row['import_source'] === null) {
        unset($row['import_source']);
    } elseif (is_string($row['import_source'])) {
        $row['import_source'] = json_decode($row['import_source'], true, flags: JSON_THROW_ON_ERROR);
    }
    if ($row['remote_models'] === null) {
        unset($row['remote_models']);
    } else {
        $row['remote_models'] = json_decode($row['remote_models'], true, flags: JSON_THROW_ON_ERROR);
    }
    return ['catalog' => readCatalog($db), 'device' => $row];
}

$documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
if (!$documentRoot) {
    respond(503, ['error' => 'catalog_unavailable']);
}

try {
    $method = $route === '/v1/matches' ? 'POST' : 'GET';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        respond(405, ['error' => 'method_not_allowed']);
    }
    if ($route === '/v1/device-types') {
        $types = require __DIR__ . '/device-types.php';
        asort($types, SORT_NATURAL | SORT_FLAG_CASE);
        $deviceTypes = [];
        foreach ($types as $id => $label) {
            $deviceTypes[] = ['id' => $id, 'label' => $label];
        }
        respond(200, ['device_types' => $deviceTypes]);
    }
    $site = basename($documentRoot);
    $filename = in_array($site, ['ir-live.jcisio.com', 'ir.jcisio.com'], true)
        ? "$site.sqlite3" : 'catalog.sqlite3';
    $path = realpath(dirname($documentRoot) . '/infrared-remotes-private/' . $filename);
    if (!$path || str_starts_with($path, $documentRoot . DIRECTORY_SEPARATOR)) {
        respond(503, ['error' => 'catalog_unavailable']);
    }
    if ($route === '/v1/brands') {
        respond(200, suggestBrands($path));
    }

    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $isProfile = is_string($route) && preg_match('~\A/v1/devices/([1-9][0-9]{0,9})/profile\z~', $route, $parts);
    if ($route === '/v1/matches' || $route === '/v1/devices' || $isProfile) {
        loadCatalogAliases($db);
    }
    if ($route === '/v1/matches') {
        respond(200, matchCaptures($db));
    }
    if ($route === '/v1/catalog') {
        respond(200, readCatalog($db));
    }
    if ($route === '/v1/devices') {
        respond(200, lookup($db));
    }
    if ($isProfile) {
        respond(200, profile($db, (int) $parts[1]));
    }
    respond(404, ['error' => 'unknown_endpoint']);
} catch (Throwable) {
    respond(503, ['error' => 'catalog_unavailable']);
}
