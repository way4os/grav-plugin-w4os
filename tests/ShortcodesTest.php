<?php

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use W4OS\Grav\Site;

describe('the page of the shortcodes', function () {
    test('is a page of the admin, as the page Shortcodes of w4os-wp', function () {
        expect(Site::adminRoutes(['admin' => '/w4os'], [])['shortcodes'])->toBe('/w4os/shortcodes')
            ->and(Site::ADMIN_PAGES['shortcodes']['label'])->toBe('w4os.admin_shortcodes_menu')
            ->and(Site::titleKey('shortcodes'))->toBe('w4os.shortcodes_title');
    });

    test('has the shortcodes the engine says: one by block, by the names of w4os-wp, and the other names they were written by', function () {
        $said = (new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->shortcodesOf();

        expect(Site::blockShortcodes($said))->toBe([
            'grid-info' => 'grid_info', 'gridinfo' => 'grid_info', 'grid-status' => 'grid_status', 'gridstatus' => 'grid_status',
            'avatar-profile' => 'profile', 'w4os_profile' => 'profile', 'gridprofile' => 'profile', 'popular-places' => 'popular_places',
            'web-search' => 'search', 'destination-guide' => 'destination_guide', 'new-avatars' => 'new_users', 'directory-info' => 'directory_info',
            'motd' => 'motd', 'grid-map' => 'map',
        ])
            // The engine's own when no contract is at hand
            ->and(Site::blockShortcodes())->toBe(Site::blockShortcodes($said))
            ->and(Site::blocksIn('[gridinfo] then [popular-places max=3 /] and [grid-info]'))->toBe(['grid_info', 'popular_places'])
            // What is written in one becomes the arguments of its block by the rule of the engine
            ->and(W4OS\Engine\Api\Shortcodes::argumentsOf(array_column($said, null, 'name')['popular-places'], ['max' => '5', 'include-hypergrid' => null, 'include-landsales' => '0', 'title' => 'Places', 'onclick' => 'x']))
            ->toBe(['title' => 'Places', 'count' => '5', 'include_hypergrid' => '1', 'include_landsales' => '0'])
            // The plugin lists none of them itself
            ->and((string) file_get_contents(dirname(__DIR__).'/classes/Site.php'))->not->toContain('BLOCK_SHORTCODES')->not->toContain("'[grid-info]'");
    });

    test('lists the ones of the engine first, in its order, each its code without a slash, then the shortcodes that are the plugin\'s own', function () {
        $list = Site::shortcodeList((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->shortcodesOf());
        $codes = array_column($list, 'code');
        $options = array_column($list, 'options', 'code');

        expect(array_slice($codes, 0, 5))->toBe(['[grid-info]', '[grid-status]', '[avatar-profile]', '[popular-places]', '[web-search]'])
            ->and($codes)->toContain('[new-avatars]', '[login-uri]', '[grid-name]', '[site-title]', '[site-slogan]', '[base_url]', '[w4os-home]…[/w4os-home]', '[w4os-guest]…[/w4os-guest]', '[w4os-register]…[/w4os-register]')
            ->and(implode(' ', $codes))->not->toContain('[w4os ', '[new-users]', ' /]', 'gridinfo')
            ->and(array_unique($codes))->toHaveCount(count($codes))
            ->and(array_column($options['[grid-info]'], 'option'))->toBe(['title', 'level=h3'])
            ->and(array_column($options['[avatar-profile]'], 'option'))->toContain('name')
            ->and(array_column($options['[popular-places]'], 'option'))->toBe(['title', 'level=h3', 'max=5', 'include-hypergrid', 'include-landsales'])
            ->and(array_column($options['[hypergrid-visit]'], 'option'))->toBe(['title', 'level=h2'])
            // A text of the catalog for each: what it shows, what each option is
            ->and(array_filter(array_column($list, 'help'), fn (string $key) => $key === ''))->toBe([])
            // A preview where the engine gives one: never a whole page (a search, a map, a profile, a guide) in a cell
            ->and(array_keys(array_column($list, 'preview', 'code')))->toBe(['[grid-info]', '[grid-status]', '[popular-places]', '[new-avatars]', '[directory-info]', '[motd]'])
            ->and(array_column($list, 'preview', 'code')['[popular-places]'])->toBe(['title' => '', 'level' => 'h3', 'count' => 3]);
    });

    test('shows each one with a short preview and the table of its options', function () {
        $asked = [];
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFunction(new TwigFunction('w4os_shortcodes', fn () => Site::shortcodeList((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->shortcodesOf())));
        $twig->addFunction(new TwigFunction('w4os_block', function (string $name, array $args = []) use (&$asked) {
            $asked[$name] = $args;

            return "<section class=\"block block-$name\">$name</section>";
        }, ['is_safe' => ['html']]));
        $twig->registerUndefinedFunctionCallback(fn (string $name) => new TwigFunction($name, fn () => ''));
        $twig->addFilter(new TwigFilter('t', fn ($key) => "[$key]"));
        $html = $twig->render('w4os/shortcodes.html.twig', []);

        expect($html)->toContain('[w4os.shortcodes_help]', '<code>[grid-info]</code>', '[w4os.block_grid_info_help]', '<section class="block block-grid-info">grid-info</section>')
            ->and($html)->toContain('[w4os.shortcode_options]', '<code>level=h3</code>', '[w4os.shortcode_option_level]')
            // The popular places a few; a search is a whole page, never drawn in a cell
            ->and($asked)->not->toHaveKey('search')
            ->and($asked['popular_places']['count'] ?? null)->toBe(3);
    });
});

describe('the shortcodes of a value of the grid', function () {
    test('are the ones the engine lists with a value, registered by its list: their names, their aliases, their options', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        $values = array_column(array_filter(W4OS\Engine\Api\Contract::document()['x-shortcodes'], fn (array $said) => isset($said['value'])), 'value', 'name');

        // Each value the engine names has where the site finds it; nothing registered by hand for them any more
        expect($values)->toBe(['login-uri' => 'loginUri', 'grid-name' => 'gridName', 'base_url' => 'siteUrl'])
            ->and($plugin)->toContain("foreach (isset(\$said['value'], \$values[\$said['value']]) ? [\$said['name'], ...(array) (\$said['aliases'] ?? [])] : [] as \$name)", "'loginUri' =>", "'gridName' =>", "'siteUrl' =>")
            ->and($plugin)->not->toContain("\$handlers->add('login-uri'", "\$handlers->add('base_url'", "\$handlers->add('grid-name'");
    });
});
