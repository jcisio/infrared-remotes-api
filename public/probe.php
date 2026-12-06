<?php
declare(strict_types=1);

header('Content-Type: application/json');
header('Cache-Control: no-store');

function reply(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

$started = hrtime(true);
$documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
$configDir = $documentRoot ? dirname($documentRoot) . '/infrared-remotes-private' : '';
$configPath = $configDir . '/probe.json';
if (!$documentRoot || !is_readable($configPath)) {
    reply(404, ['ok' => false]);
}

try {
    $config = json_decode(file_get_contents($configPath), true, flags: JSON_THROW_ON_ERROR);
    $token = $config['token'] ?? '';
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!is_string($token) || strlen($token) < 32 || !hash_equals('Bearer ' . $token, $authorization)) {
        reply(401, ['ok' => false]);
    }

    if (!class_exists(SQLite3::class)) {
        reply(503, ['ok' => false, 'error' => 'sqlite3_unavailable', 'php' => PHP_VERSION]);
    }

    $path = realpath($configDir . '/probe.sqlite3');
    if (!$path || str_starts_with($path, $documentRoot . DIRECTORY_SEPARATOR)) {
        reply(503, ['ok' => false, 'error' => 'private_database_unavailable']);
    }

    $database = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $database->enableExceptions(true);
    $record = $database->querySingle('SELECT value FROM probe WHERE id = 1');
    $database->close();
    if ($record !== 'infrared-remotes-probe') {
        reply(503, ['ok' => false, 'error' => 'unexpected_fixture_value']);
    }

    reply(200, [
        'ok' => true,
        'php' => PHP_VERSION,
        'sqlite' => SQLite3::version()['versionString'],
        'elapsed_ms' => round((hrtime(true) - $started) / 1e6, 2),
    ]);
} catch (Throwable) {
    reply(503, ['ok' => false, 'error' => 'probe_failed']);
}
