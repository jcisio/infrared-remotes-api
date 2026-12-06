<?php
declare(strict_types=1);

$token = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)['token'];
$signals = json_decode(file_get_contents(__DIR__ . '/fixtures/matching.json'), true, flags: JSON_THROW_ON_ERROR);

function callApi(string $url, ?string $token = null, ?array $payload = null): array
{
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $data = file_get_contents($url, false, stream_context_create(['http' => [
        'method' => $payload === null ? 'GET' : 'POST',
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
        'header' => $headers,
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

$url = $argv[2] . '/v1/matches';
[$status] = callApi($url, payload: ['captures' => [$signals['initial']]]);
check($status === 401, 'requires authorization');
[$status] = callApi($url, $token);
check($status === 405, 'requires POST');
[$status, $data] = callApi($url, $token, ['captures' => [$signals['initial']]]);
check($status === 200 && $data['status'] === 'ambiguous'
    && $data['next_command'] === 'Mute' && count($data['candidates']) === 2, 'ambiguous noisy capture');
[$status, $ambiguousAgain] = callApi($url, $token, ['captures' => [$signals['initial'], $signals['initial']]]);
check($status === 200 && $ambiguousAgain === $data, 'duplicate evidence');
[$status, $data] = callApi($url, $token, ['captures' => [$signals['initial'], $signals['followup']]]);
check($status === 200 && $data['status'] === 'matched'
    && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'follow-up preserves aliases');
[$status, $data] = callApi($url, $token, ['captures' => [$signals['initial'], $signals['nearby']]]);
check($status === 200 && $data['status'] === 'matched'
    && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'similar waveform with a different label narrows the match');
[$status, $data] = callApi($url, $token, ['captures' => [$signals['crowded']]]);
check($status === 200 && $data['status'] === 'matched'
    && count($data['candidates']) === 1 && $data['candidates'][0]['distance'] === 0
    && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'exact capture in crowded buckets');
$captures = [$signals['adaptive_start']];
[$status, $data] = callApi($url, $token, ['captures' => $captures]);
check($status === 200 && $data['status'] === 'ambiguous'
    && count($data['candidates']) === 8 && $data['next_command'] === 'Tune', 'recommends across ten candidates');
$visibleIds = array_column(array_merge(...array_column($data['candidates'], 'models')), 'id');
check(!in_array(19, $visibleIds, true), 'target is outside the initial display');
$captures[] = $signals['adaptive_tune'];
[$status, $data] = callApi($url, $token, ['captures' => $captures]);
check($status === 200 && $data['status'] === 'ambiguous'
    && count($data['candidates']) === 2 && $data['next_command'] === 'ZDetail', 'updates recommendation');
$captures[] = $signals['adaptive_detail'];
[$status, $data] = callApi($url, $token, ['captures' => $captures]);
check($status === 200 && $data['status'] === 'matched' && $data['next_command'] === null
    && array_column($data['candidates'][0]['models'], 'id') === [19], 'finds profile outside initial display');
[$status, $data] = callApi($url, $token, ['captures' => [$signals['unknown']]]);
check($status === 200 && $data['status'] === 'no_match', 'unknown signal');
[$status, $data] = callApi($url, $token, ['captures' => [$signals['repeat_only']]]);
check($status === 200 && $data['status'] === 'insufficient_evidence', 'repeat-only frame');
[$status] = callApi($url, $token, ['captures' => [['timings' => [1, 2, 3]]]]);
check($status === 400, 'invalid pulse signs');
