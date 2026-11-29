<?php

use W4OS\Engine\Client\Bundled as Engine;
use W4OS\Grav\Bundled;
use W4OS\Helpers\Embedded;

/** What the engine of the grid's machine says of it for a site (GET /grids/{grid}/site-description), with this config. */
function bundled_description(array $config): array
{
    return ['grid' => ['nick' => 'demo', 'name' => 'Demo Grid', 'baseHostname' => 'grid.example.org', 'publicPort' => 8002, 'standalone' => false],
        'config' => $config, 'destinations' => null, 'checkedAt' => '2026-11-19T00:00:00Z'];
}

describe('bundled engine', function () {
    test('is there with the vendor folder', function () {
        expect(Bundled::available())->toBeTrue();
    });


    test('says a block whose database cannot be reached is unavailable, with why, never an empty or missing answer', function () {
        $root = sys_get_temp_dir().'/w4os-bundled-'.bin2hex(random_bytes(4));
        $bundled = new Engine(['grid' => 'demo', 'database' => ['host' => 'db.example.org', 'user' => 'site', 'password' => 'secret']], "$root/site", fn () => null, "$root/site/cache",
            describe: fn () => bundled_description(['Robust' => ['DatabaseService' => ['ConnectionString' => 'Data Source=;Database=demo_robust;']]]));
        W4OS\Engine\Data\Connections::using(static fn () => null);

        expect(fn () => Embedded::rendered($bundled->grid(), 'profile', ['name' => 'Ada.Love']))->toThrow(W4OS\Views\BlockUnavailable::class, 'cannot be reached');

        W4OS\Engine\Data\Connections::using(null);
        exec('rm -rf '.escapeshellarg($root));
    });

    test('never take a page of the admin: none of its routes is the prefix of the helpers nor under it, the page Helpers of the services among them', function () {
        $routes = W4OS\Grav\Site::adminRoutes(['admin' => W4OS\Grav\Site::ADMIN_ROUTE], []);
        $configured = ['https://example.org/helpers/query.php', 'https://example.org/helpers/currency.php'];
        $taken = array_filter($routes, fn (string $route) => $route === '/helpers' || str_starts_with($route, '/helpers/') || Embedded::answers($route, 'https://example.org/helpers', $configured));

        expect($taken)->toBe([])
            ->and(array_keys($routes))->toContain('settings_helpers', 'settings_connection', 'settings_grid')
            ->and($routes['settings_helpers'])->toBe('/w4os/helpers')
            // The helpers do answer what is theirs, beside it
            ->and(Embedded::answers('/helpers/query.php', 'https://example.org/helpers', $configured))->toBeTrue();
    });

});

describe('the cache of the site', function () {
    test('keeps a value for the grid the settings name: another login address, API, grid or engine is another key', function () {
        $settings = ['engine' => 'bundled', 'api_url' => '', 'grid' => '', 'bundled' => ['login' => 'http://grid.example.org:8002']];
        $id = W4OS\Grav\Site::cacheId('login uri', 'en', $settings);

        expect(W4OS\Grav\Site::cacheId('login uri', 'en', $settings))->toBe($id)
            ->and([
                W4OS\Grav\Site::cacheId('login uri', 'fr', $settings),
                W4OS\Grav\Site::cacheId('login uri', 'en', ['bundled' => ['login' => 'http://copy.example.org:3405']] + $settings),
                W4OS\Grav\Site::cacheId('login uri', 'en', ['api_url' => 'https://grid.example.org/api'] + $settings),
                W4OS\Grav\Site::cacheId('login uri', 'en', ['grid' => 'other'] + $settings),
                W4OS\Grav\Site::cacheId('login uri', 'en', ['engine' => 'remote'] + $settings),
            ])->not->toContain($id);
    });
});

describe('the helpers the site serves', function () {
    test('answer only the addresses they have a route for: the rest is the site\'s, with its own page for what is not found', function () {
        $bundled = (string) file_get_contents(dirname(__DIR__).'/classes/Bundled.php');
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');

        // The helpers say whether the address is theirs (their Embedded), and the site goes on when it is not
        expect($site)->toContain('\\W4OS\\Helpers\\Embedded::serves($grid, $path,', '&& \\W4OS\\Helpers\\Embedded::serve(fn (string $nick) => $grid);')
            // The plugin keeps the loader of its libraries alone: the engine it bundles and the helpers inside a site are the shared ones
            ->and($bundled)->not->toContain('function grid(', 'function route(', 'function block(', 'App::create(')
            ->and($site)->toContain('new \\W4OS\\Engine\\Client\\Bundled($settings, $root,')
            ->and(method_exists(Embedded::class, 'serve'))->toBeTrue();
    });
});

describe('the engine the site bundles, with no API of the grid to ask', function () {
    test('is told the address of the helpers when the site serves them: their base, which a grid described from its login address has not', function () {
        $config = ['grid' => 'demo', 'url' => ' https://example.org/helpers ', 'bundled' => ['login' => 'http://grid.example.org:8002']];

        expect(W4OS\Grav\Site::bundledSettings($config + ['serve_helpers' => true]))->toBe(['login' => 'http://grid.example.org:8002', 'grid' => 'demo', 'helpers' => 'https://example.org/helpers'])
            ->and(W4OS\Grav\Site::bundledSettings($config))->not->toHaveKey('helpers')
            ->and(W4OS\Grav\Site::bundledSettings($config + ['serve_helpers' => false]))->not->toHaveKey('helpers');
    });

    test('is made without asking the engine anything: the route of its pictures is read from the settings, never from the routes of the site, which ask the engine', function () {
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');
        preg_match('/public function engine\\(\\): Engine\\n    \\{(.*?)\\n    \\}\\n/s', $site, $engine);

        // Asking the routes there asked whether the registration is open, which asked the engine, which was being made: every page failed
        expect($engine[1] ?? '')->toContain("self::routeOf(\$this->config(), 'assets')")
            ->not->toContain("\$this->path(", "\$this->routes()", "\$this->url(")
            ->and(W4OS\Grav\Site::routeOf(['routes' => ['assets' => 'grid-assets/']], 'assets'))->toBe('/grid-assets')
            ->and(W4OS\Grav\Site::routeOf([], 'assets'))->toBe('/');
    });
});
