<?php

use W4OS\Views\BlockUnavailable;
use W4OS\Views\KeptBlocks;

/**
 * Kept blocks on a fake cache and a fake clock: the blocks asked are logged by call (one call, all the blocks it asks).
 *
 * @return array{0: KeptBlocks, 1: ArrayObject, 2: ArrayObject, 3: ArrayObject} the blocks, the cache, the calls, the clock (`t`)
 */
function kept_blocks(int $fresh = 60, bool $closesFirst = true, array $failing = [], array $locked = []): array
{
    $cache = new ArrayObject();
    $calls = new ArrayObject();
    $clock = new ArrayObject(['t' => 1000]);
    $blocks = new KeptBlocks(
        read: fn (string $key) => $cache[$key] ?? null,
        write: function (string $key, array $copy, int $lifetime) use ($cache) {
            $cache[$key] = $copy + ['lifetime' => $lifetime];
        },
        fetch: function (array $asked) use ($calls, $clock, $failing) {
            $calls[] = array_values($asked);

            return array_map(fn (string $what) => in_array($what, $failing, true)
                ? new BlockUnavailable("Idle timeout reached for \"https://grid.example.org/helpers/blocks/$what\".", 'Timeout')
                : ['html' => "<p>$what at {$clock['t']}</p>", 'notices' => []], $asked);
        },
        fresh: $fresh,
        closesFirst: $closesFirst,
        lock: fn (string $key) => in_array($key, $locked, true) ? null : fn () => null,
        now: fn () => $clock['t'],
    );

    return [$blocks, $cache, $calls, $clock];
}

describe('the page sent before the end of the request', function () {
    test('as Grav closes the connection before onShutdown: FastCGI, else Apache by the length of the page, uncompressed', function () {
        $closed = fn (array $server) => W4OS\Grav\Site::closedFirst(...($server + ['close' => true, 'fastcgi' => false, 'apache' => false, 'zlib' => false, 'gzip' => false, 'webserverGzip' => false]));

        expect($closed(['fastcgi' => true]))->toBeTrue()
            // Apache with mod_php: the length of the page and Connection: close, mod_deflate off for it
            ->and($closed(['apache' => true]))->toBeTrue()
            // PHP's built-in server: no length, the client waits for the end
            ->and($closed([]))->toBeFalse()
            // Compressed by PHP, by Grav or by the web server: the length would not be the one sent
            ->and($closed(['apache' => true, 'zlib' => true]))->toBeFalse()
            ->and($closed(['apache' => true, 'gzip' => true]))->toBeFalse()
            ->and($closed(['apache' => true, 'webserverGzip' => true]))->toBeFalse()
            // Grav's closing of the connection off
            ->and($closed(['fastcgi' => true, 'close' => false]))->toBeFalse();
    });
});
