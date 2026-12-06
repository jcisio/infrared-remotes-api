<?php
declare(strict_types=1);

$signals = json_decode(file_get_contents(__DIR__ . '/fixtures/matching.json'), true, flags: JSON_THROW_ON_ERROR);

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

$base = $argv[1];
[$status, $data] = callApi($base . '/v1/device-types');
$labels = array_column($data['device_types'], 'label', 'id');
check($status === 200 && $labels[19] === 'Amplifier' && $labels[49] === 'Type 49', 'lists device types');
[$status, $data] = callApi($base . '/v1/brands?q=IXTURE');
check($status === 200 && $data['brands'] === ['Fixture'], 'suggests distinct brands by substring');
[$status, $data] = callApi($base . '/v1/brands?q=Speaker');
check($status === 200 && $data['brands'] === [], 'does not suggest brands from model text');
[$status, $data] = callApi($base . '/v1/devices?brand=IXt&model=eak&device_type=19');
check($status === 200 && array_column($data['devices'], 'id') === [1, 2]
    && $data['devices'][0]['device_type'] === 19, 'combines brand and model substrings with device type');
[$status, $data] = callApi($base . '/v1/devices?device_type=5');
check($status === 200 && array_column($data['devices'], 'id') === [3], 'looks up devices by type alone');
[$status, $data] = callApi($base . '/v1/devices?brand=Fixture%20Speaker');
check($status === 200 && $data['devices'] === [], 'does not match model text as part of the brand');
[$status, $data] = callApi($base . '/v1/devices?model=missing');
check($status === 200 && $data['devices'][0]['id'] === 4 && $data['devices'][0]['device_type'] === null,
    'model lookup handles devices without a type');
[$status, $data] = callApi($base . '/v1/devices?brand=Fixture&offset=1');
check($status === 200 && count($data['devices']) === 13 && $data['next_offset'] === null,
    'brand search supports offsets');
[$status] = callApi($base . '/v1/devices?device_type=TV');
check($status === 400, 'rejects a nonnumeric device type');
[$status] = callApi($base . '/v1/devices');
check($status === 400, 'requires at least one device filter');

$url = $base . '/v1/matches';
[$status] = callApi($url);
check($status === 405, 'requires POST');
[$status, $data] = callApi($url, ['captures' => [$signals['initial']]]);
check($status === 200 && $data['status'] === 'ambiguous'
    && $data['next_command'] === 'Mute' && count($data['candidates']) === 2, 'anonymous noisy capture');
[$status, $ambiguousAgain] = callApi($url, ['captures' => [$signals['initial'], $signals['initial']]]);
check($status === 200 && $ambiguousAgain === $data, 'duplicate evidence');
[$status, $data] = callApi($url, ['captures' => [$signals['initial'], $signals['followup']]]);
check($status === 200 && $data['status'] === 'matched'
    && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'follow-up preserves aliases');
[$status, $data] = callApi($url, ['captures' => [$signals['initial'], $signals['nearby']]]);
check($status === 200 && $data['status'] === 'matched'
    && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'similar waveform with a different label narrows the match');
[$status, $data] = callApi($url, ['captures' => [$signals['crowded']]]);
check($status === 200 && $data['status'] === 'matched'
    && count($data['candidates']) === 1 && $data['candidates'][0]['distance'] === 0
    && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'exact capture in crowded buckets');
$captures = [$signals['adaptive_start']];
[$status, $data] = callApi($url, ['captures' => $captures]);
check($status === 200 && $data['status'] === 'ambiguous'
    && count($data['candidates']) === 8 && $data['next_command'] === 'Tune', 'recommends across ten candidates');
$visibleIds = array_column(array_merge(...array_column($data['candidates'], 'models')), 'id');
check(!in_array(19, $visibleIds, true), 'target is outside the initial display');
$captures[] = $signals['adaptive_tune'];
[$status, $data] = callApi($url, ['captures' => $captures]);
check($status === 200 && $data['status'] === 'ambiguous'
    && count($data['candidates']) === 2 && $data['next_command'] === 'ZDetail', 'updates recommendation');
$captures[] = $signals['adaptive_detail'];
[$status, $data] = callApi($url, ['captures' => $captures]);
check($status === 200 && $data['status'] === 'matched' && $data['next_command'] === null
    && array_column($data['candidates'][0]['models'], 'id') === [19], 'finds profile outside initial display');
[$status, $data] = callApi($url, ['captures' => [$signals['unknown']]]);
check($status === 200 && $data['status'] === 'no_match', 'unknown signal');
[$status, $data] = callApi($url, ['captures' => [$signals['repeat_only']]]);
check($status === 200 && $data['status'] === 'insufficient_evidence', 'repeat-only frame');
[$status] = callApi($url, ['captures' => [['timings' => [1, 2, 3]]]]);
check($status === 400, 'invalid pulse signs');
[$status, $data] = callApi($url, ['captures' => [$signals['initial']], 'padding' => str_repeat('x', 16384)]);
check($status === 413 && $data['error'] === 'capture_body_too_large', 'rejects oversized capture body');

$protocol = $signals['decoded_one'];
if (in_array('--decoded', $argv, true)) {
    [$status, $data] = callApi($url, ['captures' => [$protocol]]);
    check($status === 200 && $data['status'] === 'insufficient_evidence'
        && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'one decoded key needs corroboration');
    [$status, $data] = callApi($url, ['captures' => [$protocol, $protocol]]);
    check($status === 200 && $data['status'] === 'insufficient_evidence', 'duplicate decoded key is not corroboration');
    [$status, $data] = callApi($url, ['captures' => [$protocol, $signals['decoded_two']]]);
    check($status === 200 && $data['status'] === 'matched'
        && array_column($data['candidates'][0]['models'], 'id') === [1, 2], 'two decoded keys match a noisy profile');
}
$capture = $signals['followup'];
$capture['decoded'] = ['protocol' => 'unsupported', 'address' => 1, 'code' => 2];
[$status, $data] = callApi($url, ['captures' => [$signals['initial'], $capture]]);
check($status === 200 && $data['status'] === 'matched', 'unsupported protocol falls back to raw matching');
$raw = $protocol;
unset($raw['decoded']);
if (!in_array('--decoded', $argv, true)) {
    check(callApi($url, ['captures' => [$protocol]]) === callApi($url, ['captures' => [$raw]]),
        'catalog without protocol index uses raw matching');
}
$protocol['decoded']['code'] = 1 << 20;
[$status] = callApi($url, ['captures' => [$protocol]]);
check($status === 400, 'rejects out-of-range Samsung36 code');
