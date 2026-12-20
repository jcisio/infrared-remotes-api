<?php
declare(strict_types=1);

require __DIR__ . '/http_helpers.php';

$base = $argv[1];
function device(int $id): array
{
    global $base;
    [$status, $data] = callApi("$base/v1/devices/$id/profile");
    check($status === 200, "profile $id");
    return $data['device'];
}

function capture(array $command): array
{
    $words = array_map('hexdec', explode(' ', $command['pronto']));
    $timings = [];
    foreach (array_slice($words, 4, 2 * $words[2] - 1) as $index => $word) {
        $timings[] = ($index % 2 ? -1 : 1) * (int) round($word * $words[1] * 0.241246);
    }
    return ['timings' => $timings];
}

$salon = device(261443);
$bureau = device(334921);
check(count($salon['commands']) === 171 && $salon['commands'] === $bureau['commands']
    && $salon['captured_from_remote'] === 'MS16B 5N' && $salon['import_source']['license'] === 'MIT',
    'shared climate commands and provenance');
[$status, $results] = callApi("$base/v1/devices?model=MS16B%205N");
check($status === 200 && array_column($results['devices'], 'id') === [334921, 261443], 'handset search');
[$status, $match] = callApi("$base/v1/matches", ['captures' => [capture($salon['commands'][0])]]);
check($status === 200 && array_column($match['candidates'][0]['models'], 'id') === [261443, 334921],
    'climate capture resolves both indoor units');
$ga = device(73288);
check(count($ga['commands']) === 6 && $ga['commands'] === device(91437)['commands']
    && $ga['remote_models'] === ['KM05B'], 'shared archive commands');
$km05a = device(156771);
check($km05a['commands'] === $ga['commands'] && $km05a['remote_models'] === ['KM05A'],
    'command aliases keep independent handset labels');
$owner = device(163);
$alias = device(127629);
check($owner['brand'] === 'Mitsubishi' && $alias['brand'] === 'Samsung'
    && $owner['commands'] && $alias['commands'] === $owner['commands'], 'cross-brand command alias');
$samsung = device(265203);
$buttons = array_column($samsung['commands'], null, 'name');
[$status, $match] = callApi("$base/v1/matches", [
    'captures' => [capture($buttons['Anynet+']), capture($buttons['AudioSync'])],
]);
check($status === 200 && $match['status'] === 'matched'
    && array_column($match['candidates'][0]['models'], 'id') === [265203, 265252], 'Samsung archived pair');
