<?php

// The client of the API is the one of the engine's package (W4OS\Engine\Client), tested there; here, what the site adds to it

describe('the address of a remote engine', function () {
    test('is its own setting, never the /api of the helpers', function () {
        expect(W4OS\Grav\Site::apiUrl(['url' => 'https://grid.example.org/helpers']))->toBe('')
            ->and(W4OS\Grav\Site::apiUrl(['url' => 'https://grid.example.org/helpers', 'api_url' => ' http://127.0.0.1:8780/api ']))->toBe('http://127.0.0.1:8780/api')
            ->and(W4OS\Grav\Site::apiUrl([]))->toBe('');
    });

    test('shows the pictures of the grid at the public address of its helpers, never at the API\'s', function () {
        expect(W4OS\Grav\Site::picturesUrl(['url' => 'https://grid.example.org/helpers/', 'api_url' => 'http://127.0.0.1:8780/api']))->toBe('https://grid.example.org/helpers/pictures')
            ->and(W4OS\Grav\Site::picturesUrl(['api_url' => 'https://grid.example.org/api']))->toBe('');
    });

    test('waits for the end of a change (an instance restarted), not for a read', function () {
        expect(W4OS\Grav\Site::timeout('GET'))->toBe(15)
            ->and(W4OS\Grav\Site::timeout('POST'))->toBeGreaterThanOrEqual(300)
            ->and(W4OS\Grav\Site::timeout('patch'))->toBe(W4OS\Grav\Site::timeout('POST'));
    });
});

describe('the contract of the engine', function () {
    test('is kept for the version of the engine: another version is another copy, an engine that says none keeps it for its time', function () {
        expect(W4OS\Grav\Site::contractKey(null))->toBe('openapi')
            ->and(W4OS\Grav\Site::contractKey('3.0.0~beta.15+53.g0f8693d'))->toBe('openapi 3.0.0~beta.15+53.g0f8693d')
            ->and(W4OS\Grav\Site::contractKey(''))->toBe('openapi');
    });
});

describe('the file of the plugin', function () {
    test('loads its libraries first, then only classes it has: the client of the engine and the lists are the shared ones', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        preg_match_all("#require_once __DIR__\\.'(/[^']+)'#", $plugin, $required);

        expect($required[1])->not->toBe([])
            ->and($required[1][0])->toBe('/vendor/autoload.php')
            ->and(array_values(array_filter($required[1], fn (string $file) => $file !== '/vendor/autoload.php' && ! is_file(dirname(__DIR__).$file))))->toBe([])
            ->and($required[1])->not->toContain('/classes/Engine.php', '/classes/EngineException.php', '/classes/Lists.php', '/classes/Blocks.php');
    });
});
