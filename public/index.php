<?php
declare(strict_types=1);

require __DIR__ . '/matching.php';

// The combined search key ends with the model key, preceded by a space when nonempty.
const BRAND_KEY = "substr(brand_model_key, 1, length(brand_model_key) - length(model_key) - (model_key <> ''))";
// Screen candidate IDs using a covering index before reading device rows.
const BRAND_CANDIDATES = 'id IN (SELECT id FROM devices WHERE instr(brand_model_key, :brand) > 0)';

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

function suggestBrands(SQLite3 $db): array
{
    $query = searchKey('q');
    if ($query === '') {
        respond(400, ['error' => 'invalid_search']);
    }

    $statement = $db->prepare(
        'SELECT brand FROM devices WHERE ' . BRAND_CANDIDATES . ' AND instr(' . BRAND_KEY . ', :brand) > 0
         GROUP BY brand COLLATE NOCASE ORDER BY brand COLLATE NOCASE LIMIT 7'
    );
    $statement->bindValue(':brand', $query, SQLITE3_TEXT);
    $result = $statement->execute();
    $brands = [];
    while ($row = $result->fetchArray(SQLITE3_NUM)) {
        $brands[] = $row[0];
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
        $filters[] = 'id IN (SELECT id FROM devices WHERE instr(model_key, :model) > 0)';
        $values[':model'] = $model;
    }
    if ($type !== '') {
        $filters[] = "($typeExpression) = :device_type";
        $values[':device_type'] = (int) $type;
    }

    // Type-only browsing can stop at the page boundary in row ID order.
    $order = $brand === '' && $model === '' ? 'id' : 'brand, model, id';
    $where = implode(' AND ', $filters);
    $statement = $db->prepare(
        "SELECT id, brand, model, coverage, $typeExpression AS device_type FROM devices
         WHERE $where ORDER BY $order LIMIT 26 OFFSET :offset"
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
        'SELECT devices.id, brand, model, devices.coverage, metadata, commands
         FROM devices LEFT JOIN command_sets USING (source_path) WHERE devices.id = :id'
    );
    $statement->bindValue(':id', $id, SQLITE3_INTEGER);
    $row = $statement->execute()->fetchArray(SQLITE3_ASSOC);
    if ($row === false) {
        respond(404, ['error' => 'unknown_device']);
    }
    $row['metadata'] = json_decode($row['metadata'], flags: JSON_THROW_ON_ERROR);
    $row['commands'] = json_decode($row['commands'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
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
    $path = realpath(dirname($documentRoot) . '/infrared-remotes-private/catalog.sqlite3');
    if (!$path || str_starts_with($path, $documentRoot . DIRECTORY_SEPARATOR)) {
        respond(503, ['error' => 'catalog_unavailable']);
    }

    $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    if ($route === '/v1/matches') {
        respond(200, matchCaptures($db));
    }
    if ($route === '/v1/catalog') {
        respond(200, readCatalog($db));
    }
    if ($route === '/v1/brands') {
        respond(200, suggestBrands($db));
    }
    if ($route === '/v1/devices') {
        respond(200, lookup($db));
    }
    if (is_string($route) && preg_match('~\A/v1/devices/([1-9][0-9]{0,9})/profile\z~', $route, $parts)) {
        respond(200, profile($db, (int) $parts[1]));
    }
    respond(404, ['error' => 'unknown_endpoint']);
} catch (Throwable) {
    respond(503, ['error' => 'catalog_unavailable']);
}
