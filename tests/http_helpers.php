<?php
declare(strict_types=1);

function callApi(string $url, ?array $payload = null): array
{
    $data = file_get_contents($url, false, stream_context_create(['http' => [
        'method' => $payload === null ? 'GET' : 'POST',
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
        'header' => 'Content-Type: application/json',
        'ignore_errors' => true,
    ]]));
    $responseHeaders = function_exists('http_get_last_response_headers')
        ? http_get_last_response_headers() : $http_response_header;
    return [(int) explode(' ', $responseHeaders[0])[1], json_decode($data, true, flags: JSON_THROW_ON_ERROR)];
}

function check(bool $result, string $test): void
{
    if (!$result) {
        throw new RuntimeException("Failed fixture: $test");
    }
    echo "$test passed\n";
}
