<?php
declare(strict_types=1);

require __DIR__ . '/matching.php';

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

function lookup(SQLite3 $db): array
{
    $query = $_GET['q'] ?? '';
    $offset = $_GET['offset'] ?? '0';
    if (!is_string($query) || strlen($query) > 160 || !preg_match('//u', $query)
        || !is_string($offset) || !preg_match('/\A[0-9]{1,4}\z/', $offset)) {
        respond(400, ['error' => 'invalid_search']);
    }
    $key = strtolower(trim(preg_replace('/\s+/u', ' ', $query)));
    if ($key === '') {
        respond(400, ['error' => 'invalid_search']);
    }

    $statement = $db->prepare(
        'SELECT id, brand, model, coverage FROM devices
         WHERE (brand_model_key >= :start AND brand_model_key < :end)
            OR (model_key >= :start AND model_key < :end)
         ORDER BY brand, model, id LIMIT 26 OFFSET :offset'
    );
    $statement->bindValue(':start', $key, SQLITE3_TEXT);
    $statement->bindValue(':end', $key . "\u{10FFFF}", SQLITE3_TEXT);
    $statement->bindValue(':offset', (int) $offset, SQLITE3_INTEGER);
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
$configDir = $documentRoot ? dirname($documentRoot) . '/infrared-remotes-private' : '';
$configPath = $configDir . '/catalog.json';
if (!$documentRoot || !is_readable($configPath)) {
    respond(503, ['error' => 'catalog_unavailable']);
}

try {
    $config = json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
    $token = $config['token'] ?? '';
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($token) || strlen($token) < 32 || !hash_equals('Bearer ' . $token, $authorization)) {
        respond(401, ['error' => 'unauthorized']);
    }
    $route = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $method = $route === '/v1/matches' ? 'POST' : 'GET';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        respond(405, ['error' => 'method_not_allowed']);
    }
    $path = realpath($configDir . '/catalog.sqlite3');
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
