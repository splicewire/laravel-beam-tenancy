<?php

use Symfony\Component\Process\Process;

function readTopologyConfigInFreshProcess(array $environment): Process
{
    $root = dirname(__DIR__, 2);
    $code = 'require $argv[1]."/vendor/autoload.php"; new Illuminate\\Foundation\\Application($argv[1]); try { $config = require $argv[1]."/config/beam/tenancy.php"; echo json_encode($config["topology"]); } catch (Throwable $error) { fwrite(STDERR, $error->getMessage()); exit(23); }';
    $process = new Process([PHP_BINARY, '-r', $code, $root], $root, array_merge([
        'TOWER_TENANCY_TOPOLOGY' => false,
        'BEAM_TENANCY_TOPOLOGY' => false,
    ], $environment));
    $process->run();

    return $process;
}

it('refuses the retired topology env instead of silently choosing host', function (string $legacy) {
    $process = readTopologyConfigInFreshProcess(['TOWER_TENANCY_TOPOLOGY' => $legacy]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('TOWER_TENANCY_TOPOLOGY', 'BEAM_TENANCY_TOPOLOGY', 'rename');
})->with(['sole', 'path', 'host', '']);

it('refuses the retired env even when the new env is also set', function () {
    $process = readTopologyConfigInFreshProcess([
        'TOWER_TENANCY_TOPOLOGY' => 'sole',
        'BEAM_TENANCY_TOPOLOGY' => 'sole',
    ]);

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput())->toContain('TOWER_TENANCY_TOPOLOGY', 'BEAM_TENANCY_TOPOLOGY', 'rename');
});

it('reads only the new topology env and retains the explicit package default', function (?string $value, string $expected) {
    $process = readTopologyConfigInFreshProcess($value === null ? [] : ['BEAM_TENANCY_TOPOLOGY' => $value]);

    expect($process->isSuccessful())->toBeTrue()
        ->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
})->with([[null, 'host'], ['host', 'host'], ['path', 'path'], ['sole', 'sole']]);


it('refuses a stale config cache that has no topology at the new owner', function () {
    $previous = Illuminate\Container\Container::getInstance();
    try {
        $app = new Illuminate\Foundation\Application(dirname(__DIR__, 2));
        $app->instance('config', new Illuminate\Config\Repository(['beam' => ['tenancy' => []]]));

        expect(fn () => Splicewire\Beam\Tenancy\TenantTopology::configured())
            ->toThrow(InvalidArgumentException::class, 'config cache');
    } finally {
        Illuminate\Container\Container::setInstance($previous);
    }
});
