<?php

declare(strict_types=1);

it('names every scenario file on the scenarios page, and only those', function () {
    $root = dirname(__DIR__, 2);
    preg_match_all('#tests/Scenarios/\w+\.php#', file_get_contents($root.'/docs/usage/scenarios.md'), $m);
    $documented = array_values(array_unique($m[0]));
    sort($documented);

    $onDisk = array_map(fn ($f) => 'tests/Scenarios/'.basename($f), glob($root.'/tests/Scenarios/*Test.php'));
    sort($onDisk);

    expect($documented)->toBe($onDisk);
});
