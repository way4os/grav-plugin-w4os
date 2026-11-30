<?php

use W4OS\Grav\Site;

describe('registration', function () {
    test('closed, has no page nor link, its address says it is closed; a registration asked before is still confirmed; the managers still create avatars', function () {
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($site)->toContain("if (! \$this->registrationOpen()) {\n            isset(\$routes['register']) && \$routes['register_closed'] = \$routes['register'];\n            unset(\$routes['register']);")
            ->and(Site::titleKey('register_closed'))->toBe('w4os.site_register_closed_title')
            ->and((string) file_get_contents(dirname(__DIR__).'/pages/register_closed.md'))->toContain('w4os: register_closed', 'visible: false')
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os/register_closed.html.twig'))->toContain("'w4os.site_register_closed_text'|t")->not->toContain('<form', '<a ')
            // Its links follow the route (the menu, the login form, the [w4os-register] texts of the pages)
            ->and($plugin)->toContain("\$handlers->add('w4os-register', fn (\$shortcode) => isset(\$this->site()->routes()['register'])")
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os/user-menu.html.twig'))->toContain("{% if w4os_route('register') %}")
            // The link under the login form is one of the links the engine says, shown only while the registration is open
            ->and((string) file_get_contents(dirname(__DIR__).'/templates/w4os/login-links.html.twig'))->toContain("w4os_account_links('signIn')")
            ->and($plugin)->toContain("'open' => isset(\$routes['register'])")
            // The admin's own creation of avatars has a route of its own
            ->and(Site::ADMIN_ROUTES)->toHaveKey('new');
    });

    test('is the engine\'s setting of the grid (registration, with the avatars\' settings), read again once they are saved; none of the site\'s own', function () {
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($site)->toContain("\$kept = self::registrationOf(\$this->engine()->settings('avatars'));", "return \$this->registration()['registration'] !== 'closed';")
            ->and(Site::registrationOf(['registration' => 'closed'])['registration'])->toBe('closed')
            ->and(Site::registrationOf([])['registration'])->toBe('open')
            ->and($plugin)->toContain("\$group === 'avatars' && \$site->forgetRegistration();", "null, \$this->site()->registrationOpen());")
            ->and($plugin)->not->toContain('register.enabled', 'register_open')
            ->and((string) file_get_contents(dirname(__DIR__).'/blueprints.yaml'))->not->toContain('register.enabled')
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.yaml'))->not->toMatch('/^register:\n(  #[^\n]*\n)*  enabled:/m');
    });
});

describe('the map\'s page of the site', function () {
    test('is out of the menu and of its address while the grid has no map', function () {
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');

        expect($site)->toContain("if (\$route === null || \$this->hasMap()) {", "\$page->visible(false);\n            \$page->routable(false);")
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("\$this->site()->hideMapPage();");
    });
});

describe('the about page a grid announces', function () {
    test('leads to the home, for good and in its language, where the site has no page of it', function () {
        expect(Site::ABOUT_ROUTE)->toBe('/about')
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("if (\$this->grav['uri']->path() === Site::ABOUT_ROUTE && \$this->grav['pages']->find(Site::ABOUT_ROUTE) === null) {\n            \$this->grav->redirectLangSafe('/', 301);");
    });
});

describe('a registration page the grid has elsewhere', function () {
    test('is where the registration of the site leads: the page given as a custom URL, never the page of the site itself', function () {
        $elsewhere = fn (array $page) => Site::registrationOf(['registration' => 'open', 'registerPage' => $page])['elsewhere'];

        expect($elsewhere(['way' => 'url', 'url' => ' https://join.example.org/new ']))->toBe('https://join.example.org/new')
            // A page of the site, the page of the helpers, or none given: the registration of the site
            ->and($elsewhere(['way' => 'page', 'url' => 'https://example.org/register']))->toBe('')
            ->and($elsewhere(['way' => 'helpers', 'path' => 'register']))->toBe('')
            ->and($elsewhere(['way' => '', 'url' => 'https://join.example.org/new']))->toBe('')
            ->and(Site::registrationOf([]))->toBe(['registration' => 'open', 'elsewhere' => ''])
            ->and(Site::registrationOf(['registration' => 'closed', 'registerPage' => 'https://join.example.org/new']))->toBe(['registration' => 'closed', 'elsewhere' => ''])
            // The address of the page of the site itself is no other place: nothing to lead to
            ->and(Site::leadsElsewhere('https://example.org/register/', 'https://example.org/register'))->toBeNull()
            ->and(Site::leadsElsewhere('', 'https://example.org/register'))->toBeNull()
            ->and(Site::leadsElsewhere('https://join.example.org/new', 'https://example.org/register'))->toBe('https://join.example.org/new');
    });

    test('is led to by the page of the registration, so every link to it gets there: the menu, the forms of an account, the blocks', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');

        expect($plugin)->toContain("\$type === 'register' && (\$elsewhere = \$this->site()->registrationElsewhere()) !== null", '$this->grav->redirect($elsewhere, 302);')
            // Read with the registration of the grid, kept with it, forgotten with it
            ->and($site)->toContain("return self::leadsElsewhere(\$this->registration()['elsewhere'], \$this->url('register'));", "return \$this->registration()['registration'] !== 'closed';");
    });
});
