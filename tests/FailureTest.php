<?php

use W4OS\Engine\Client\EngineException;
use W4OS\Views\Failure;

describe('a failure', function () {
    test('of the engine: its status when it answered, the transport when it did not', function () {
        $unreachable = new EngineException(503, 'The engine API cannot be reached: Connection refused', previous: new RuntimeException('Failed to connect: Connection refused'));

        expect(Failure::of(new EngineException(500, 'Error 500')))->toBe('500 Internal Server Error')
            ->and(Failure::of($unreachable))->toBe('Connection refused')
            ->and(Failure::of(new W4OS\Grav\FormError('w4os.error_internal_error', previous: new EngineException(502, 'no JSON'))))->toBe('502 Bad Gateway');
    });

    test('is said one way on every page: the forms, the lists, the items, the settings, the tasks, the actions, the diagnostics, the blocks', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($plugin)->toContain(
            "if (\$engine instanceof EngineException && ! \$engine->answered()) {\n            \$line = Failure::line(Failure::of(\$engine), \$asked === '' ? 'engine' : \"engine: \$asked\");",
            "'error' => \$this->failureText(\$e, \"settings: \$group\")",
            "\$this->failureText(\$e, \"tasks: \$id\")",
            "'error' => \$this->failureText(\$e, \$type)",
            "fn (\\Throwable \$e) => \$this->failureText(\$e, 'health'));",
        )
            ->and(substr_count($plugin, '->getMessage(), \'error\')'))->toBe(0)
            ->and((string) file_get_contents((new ReflectionClass(W4OS\Views\Blocks::class))->getFileName()))->toContain("Failure::line((string) \$reason, 'helpers: '.implode(', ', \$names))");
        // No sentence of a failure left in the catalog: the status says it
        foreach (glob(dirname(__DIR__).'/i18n/*.yaml') as $file) {
            expect((string) file_get_contents($file))->not->toContain('admin_blocks_unavailable')->not->toContain('admin_blocks_http');
        }
    });

    test('is a problem of what was asked only when the engine answered it with its code: those keep their text', function () {
        expect((new EngineException(409, 'taken', problem(409, 'taken', 'name-taken')))->answered())->toBeTrue()
            ->and((new EngineException(401, 'refused', problem(401, 'refused', 'sign-in-refused')))->answered())->toBeTrue()
            ->and((new EngineException(401, 'Error 401'))->answered())->toBeFalse()
            ->and((new EngineException(401, 'key', problem(401, 'key', 'unauthorized')))->answered())->toBeFalse()
            ->and((new EngineException(500, 'boom', problem(500, 'boom', 'internal-error')))->answered())->toBeFalse();
    });
});
