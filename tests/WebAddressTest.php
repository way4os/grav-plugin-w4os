<?php

use W4OS\Engine\Api\Contract as EngineContract;
use W4OS\Grav\Items;
use W4OS\Grav\Site;
use W4OS\Views\Contract;
use W4OS\Views\FormView;

/** The field of a page of the grid for people on the grid info, for a value the engine gives. */
function webAddressField(array $value, array $pages = []): array
{
    $form = (new Contract(EngineContract::document()))->settingsOf('gridinfo');
    // The texts of the catalog, in English
    $translate = fn (string $key) => W4OS\Engine\I18n\Catalog::MESSAGES[substr($key, 5)] ?? $key;
    $fields = Items::fields(FormView::of($form, ['webProfileUrl' => $value], null, true, 250), shown: true, translate: $translate, pages: $pages);

    return $fields['webProfileUrl'];
}

describe('the address of a page of the grid for people', function () {
    $pages = ['https://example.org' => 'Home (/)', 'https://example.org/people' => 'People (/people)'];
    $value = ['way' => 'helpers', 'url' => 'https://example.org/helpers/profile', 'path' => 'profile', 'base' => 'https://example.org/helpers/'];

    test('is drawn in its three ways: the choice of one, the pages of the site, the path under the helpers, a custom URL', function () use ($pages, $value) {
        $field = webAddressField($value, $pages);
        $parts = $field['fields'];

        expect($field)->toMatchArray(['type' => 'fieldset', 'label' => 'w4os.setting_profile_page', 'classes' => 'w4os-web-address'])
            // The input of each way in the order the engine offers the ways: the helpers first
            ->and(array_keys($parts))->toBe(['webProfileUrl.way', 'webProfileUrl.path', 'webProfileUrl.page', 'webProfileUrl.url'])
            ->and($parts['webProfileUrl.way'])->toMatchArray(['type' => 'radio', 'options' => ['helpers' => 'w4os.web_address_helpers', 'page' => 'w4os.web_address_page', 'url' => 'w4os.web_address_url']])
            // Each way its input, shown when its way is chosen
            // The pages chosen by typing, each with its address; the path alone, its whole address under the field, never the base before it
            ->and($parts['webProfileUrl.page'])->toMatchArray(['type' => 'select', 'options' => ['' => 'None'] + $pages, 'outerclasses' => 'w4os-way w4os-way-page', 'datasets' => ['w4os-searchable' => '1']])
            ->and($parts['webProfileUrl.path'])->toMatchArray(['type' => 'w4os_path', 'base' => '', 'placeholder' => 'profile', 'outerclasses' => 'w4os-way w4os-way-helpers',
                'datasets' => ['w4os-default' => 'profile', 'w4os-base' => 'https://example.org/helpers/']])
            ->and((string) file_get_contents(dirname(__DIR__).'/js/web-address.js'))->toContain('select[data-w4os-searchable]', "searchField: ['text', 'value']", 'w4os-final-url', 'path.dataset.w4osBase')
            ->and($parts['webProfileUrl.url'])->toMatchArray(['type' => 'url', 'outerclasses' => 'w4os-way w4os-way-url'])
            // Its help names the tag an address may have; the whole address it gives under it
            ->and($field['description'])->toContain('[AGENT_NAME]')
            ->and($field['w4os_final'])->toBe('https://example.org/helpers/profile');
    });

    test('has the page the grid has chosen among the pages of the site, one that is none of them kept as it is', function () use ($pages) {
        $base = ['path' => 'profile', 'base' => 'https://example.org/helpers/'];
        $known = webAddressField(['way' => 'page', 'url' => 'https://example.org/people'] + $base, $pages)['fields']['webProfileUrl.page'];
        $other = webAddressField(['way' => 'page', 'url' => 'https://example.org/avatars'] + $base, $pages)['fields']['webProfileUrl.page'];
        $helpers = webAddressField(['way' => 'helpers', 'url' => 'https://example.org/helpers/profile'] + $base, $pages)['fields']['webProfileUrl.page'];

        expect($known['default'])->toBe('https://example.org/people')
            ->and($other['options'])->toBe(['' => 'None'] + $pages + ['https://example.org/avatars' => 'https://example.org/avatars'])
            ->and($other['default'])->toBe('https://example.org/avatars')
            // Another way: no page chosen
            ->and($helpers)->not->toHaveKey('default');
    });

    test('has no way through the helpers for a grid without helpers', function () use ($pages) {
        $field = webAddressField(['way' => '', 'url' => '', 'path' => 'profile', 'base' => ''], $pages);

        expect(array_keys($field['fields']))->toBe(['webProfileUrl.way', 'webProfileUrl.page', 'webProfileUrl.url'])
            ->and(array_keys($field['fields']['webProfileUrl.way']['options']))->toBe(['page', 'url']);
    });

    test('shows the input of the way chosen only, without a script', function () {
        $css = (string) file_get_contents(dirname(__DIR__).'/css/admin.css');

        expect($css)->toContain('.form-field.row.w4os-way { display: none; }');
        foreach (['page', 'helpers', 'url'] as $way) {
            expect($css)->toContain('.w4os-web-address:has(input[value="'.$way.'"]:checked) .w4os-fieldset-parts > .form-field.row.w4os-way-'.$way);
        }
    });

    test('is chosen among the pages of the site: each its address at the base of the site, its title and its route', function () {
        $page = fn (string $route, string $title) => new class($route, $title) {
            public function __construct(private string $route, private string $title) {}

            public function route(): string
            {
                return $this->route;
            }

            public function title(): string
            {
                return $this->title;
            }
        };

        expect(Site::pageChoices([$page('/people', 'People'), $page('/', 'Home'), $page('/blog/first', 'First post')], 'https://example.org/'))
            ->toBe(['https://example.org' => 'Home (/)', 'https://example.org/blog/first' => 'First post (/blog/first)', 'https://example.org/people' => 'People (/people)'])
            // The pages the plugin serves for the grid are pages of the site too; a page of the site at the same address has its own title
            ->and(Site::pageChoices([$page('/', 'Home'), $page('/search', 'Find a place')], 'https://example.org', ['/profile' => 'Avatar profile', '/search' => 'Web Search']))
            ->toBe(['https://example.org' => 'Home (/)', 'https://example.org/profile' => 'Avatar profile (/profile)', 'https://example.org/search' => 'Find a place (/search)']);
    });
});

describe('the grid info', function () {
    test('leads from an address to the other settings of its service, from one it only shows to the page where it is chosen', function () {
        $contract = new Contract(EngineContract::document());
        $adminPages = $contract->adminOf()['pages'];
        $placed = fn (array $place) => Site::settingPage($adminPages, $place);
        $fields = Items::fields(FormView::of($contract->settingsOf('gridinfo'), [], null, true, 250), shown: true, placed: $placed);
        $field = (string) file_get_contents(dirname(__DIR__).'/templates/forms/layouts/field/w4os-admin-field.html.twig');
        $fieldset = (string) file_get_contents(dirname(__DIR__).'/templates/forms/fields/fieldset/w4os-admin-fieldset.html.twig');

        expect(array_slice(array_keys(array_diff_key($fields, ['id' => 1])), 0, 4))->toBe(['loginUri', 'gridName', 'gridNick', 'welcomeMessage'])
            ->and($fields['welcomePage']['w4os_link'])->toBe(['url' => 'settings_splash', 'text' => 'w4os.settings_splash'])
            ->and($fields['registerPage']['w4os_link'])->toBe(['url' => 'settings_avatars', 'text' => 'w4os.settings_avatars'])
            ->and($fields['webSearchUrl']['w4os_link'])->toBe(['url' => 'settings_search', 'text' => 'w4os.settings_search'])
            ->and($fields['helpPage'])->not->toHaveKey('w4os_link')
            // Shown here, chosen on the page of its service: its link, no other text
            ->and($fields['economyUrl'])->toMatchArray(['type' => 'display', 'w4os_link' => ['url' => 'settings_economy', 'text' => 'w4os.settings_economy']])
            ->and($fields['economyUrl'])->not->toHaveKey('description')
            ->and($fields['destinationGuide']['w4os_link'])->toBe(['url' => 'settings_guide', 'text' => 'w4os.settings_guide'])
            // Under the label, in a field and in a fieldset
            ->and($field)->toContain('field.w4os_link.url', 'field.w4os_link.text|t')
            ->and($fieldset)->toContain('field.w4os_link.url', 'field.w4os_final');
    });
});

describe('the whole address of a web address', function () {
    test('not set, is none whatever way is pre-selected: the script keeps the one the page was given until a change', function () {
        $form = (new Contract(EngineContract::document()))->settingsOf('gridinfo');
        $fields = Items::fields(FormView::of($form, ['webProfileUrl' => ['way' => '', 'url' => '', 'path' => 'profile', 'base' => 'https://example.org/helpers/']], null, true, 250), shown: true);

        expect($fields['webProfileUrl']['w4os_final'])->toBe('')
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/forms/fields/fieldset/w4os-admin-fieldset.html.twig'))->toContain('w4os-final-url" data-w4os-given')
            ->and((string) file_get_contents(dirname(__DIR__).'/js/web-address.js'))->toContain('shown.dataset.w4osGiven === undefined && update();');
    });
});

describe('the chooser of a page', function () {
    test('being typed in, shows the text typed alone: the page chosen hidden while its list is open (Tom Select\'s own state)', function () {
        expect((string) file_get_contents(dirname(__DIR__).'/css/admin.css'))->toContain('.w4os-admin .ts-wrapper.single.dropdown-active .ts-control .item { display: none; }');
    });
});

describe('the splash page of the grid', function () {
    test('has its page of settings under the services of the admin, as the engine places it, with the address of the page as the grid info has it and the blocks of the helpers', function () {
        $routes = Site::adminRoutes(['admin' => '/w4os'], []);
        $form = (new Contract(EngineContract::document()))->settingsOf('splash');
        $view = FormView::of($form, ['welcomePage' => ['way' => 'helpers', 'url' => 'https://example.org/helpers/splash', 'path' => 'splash', 'base' => 'https://example.org/helpers/'],
            'splashBlocks' => ['logo', 'motd']], null, true, 250);
        $fields = Items::fields($view, shown: true);
        $page = Symfony\Component\Yaml\Yaml::parse(explode('---', (string) file_get_contents(dirname(__DIR__).'/pages/settings_splash.md'))[1]);

        expect($routes['settings_splash'])->toBe('/w4os/splash')
            ->and(Site::ADMIN_PLACES['services/splash'])->toBe('settings_splash')
            ->and(admin_titles()['settings_splash'])->toBe(['title' => 'w4os.settings_splash', 'pretitle' => 'w4os.group_services'])
            ->and(Site::ADMIN_OPERATIONS['settings_splash'])->toBe(['get', '/grids/{grid}/settings/splash'])
            ->and($page)->toMatchArray(['template' => 'w4os-admin', 'w4os' => 'settings_splash'])
            ->and($page['form']['name'])->toBe('w4os-service')
            // Its address its value alone, chosen on the grid info: said in a sentence, the page of the grid linked in it
            ->and($fields['welcomePage'])->toMatchArray(['type' => 'display', 'label' => 'w4os.setting_welcome', 'content' => '<a href="https://example.org/helpers/splash">https://example.org/helpers/splash</a>'])
            ->and(Items::fields($view, shown: true, placed: fn (array $place) => Site::settingPage((new Contract(EngineContract::document()))->adminOf()['pages'], $place))['welcomePage']['description'])
            ->toBe('w4os.value_set_on')
            // The blocks with the page of the helpers alone
            ->and(Items::conditions($view)['splashBlocks'] ?? null)->toBe(['welcomePage.way' => ['helpers']])
            ->and($fields['splashBlocks'])->toMatchArray(['type' => 'checkboxes', 'label' => 'w4os.setting_splash_blocks'])
            ->and(array_keys($fields['splashBlocks']['options']))->toBe(['logo', 'grid-status', 'grid-info', 'popular-places', 'motd']);
    });
});

describe('what the engine tells a manager on every admin page', function () {
    test('is shown with the messages of the page, where the admin layout has them: asked where the engine says, said in the language of the visitor', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($plugin)->toContain("str_contains(\$output, '<!-- w4os:admin-messages -->') && \$this->adminNotices();")
            ->and($plugin)->toContain("\$site->openApi()->adminOf()['notices']", '\\W4OS\\Views\\Notice::listed($site->engine()->call($asked[\'method\'], $asked[\'path\']))', "\$site->notice(\$notice)).\$button, \$notice['level']")
            ->and((new Contract(EngineContract::document()))->adminOf()['notices'])->toBe(['operation' => 'listNotices', 'method' => 'GET', 'path' => '/notices'])
            // A save's reminder these notices say already: said once, by them
            ->and($plugin)->toContain('$reminders = \\W4OS\\Views\\Notice::unsaid($reminders, $this->lastingNotices());');
    });
});
