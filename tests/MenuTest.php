<?php

use W4OS\Grav\Site;
use W4OS\Views\UserMenu;

/** The menu of the visitor as the engine says it, for a visitor and the routes of a site (Site::userMenu(true): routes, keys). */
function grav_user_menu(array $visitor, array $pages): array
{
    return UserMenu::of((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->menuOf()['items'], $visitor, $pages, fn (string $key) => 'w4os.'.$key);
}

describe('the menu of the site', function () {
    $routes = ['search' => '/search', 'profile' => '/profile', 'account' => '/account', 'register' => '/register', 'login' => '/login', 'forgot' => '/forgot_password', 'dashboard' => '/w4os', 'settings' => '/w4os/settings'];
    $pages = ['profile' => '/profile', 'edit' => '/account', 'logout' => '/account/logout', 'login' => '/login', 'register' => '/register', 'forgot' => '/forgot_password'];
    $admin = [['type' => 'settings', 'route' => '/w4os/settings', 'label' => 'w4os.admin_site_settings']];
    $entry = fn (array $entries, string $type) => array_column($entries, null, 'type')[$type] ?? null;

    test('is one menu of the pages: the search, then the menu of the visitor the engine says: signing in, the registration and a lost password under it', function () use ($routes, $pages, $entry) {
        $menu = Site::menuEntries($routes, grav_user_menu(['signedIn' => false], $pages), []);
        $children = $entry($menu, 'login')['children'];

        expect(array_column($menu, 'type'))->toBe(['search', 'login'])
            ->and($entry($menu, 'login'))->toMatchArray(['route' => '/login', 'label' => 'w4os.log_in'])
            ->and(array_column($children, 'type'))->toBe(['register', 'forgot'])
            ->and(array_column($children, 'route'))->toBe(['/register', '/forgot_password'])
            // A site without the registration: no item for it
            ->and(array_column($entry(Site::menuEntries($routes, grav_user_menu(['signedIn' => false], ['register' => null] + $pages), []), 'login')['children'], 'type'))->toBe(['forgot']);
    });

    test('signed in: the name of the avatar to its profile, the edit of the profile and sign out under it', function () use ($routes, $pages, $entry) {
        $menu = Site::menuEntries($routes, grav_user_menu(['signedIn' => true, 'name' => 'Ada Love', 'avatar' => true], $pages), []);
        $children = $entry($menu, 'profile')['children'];

        expect($entry($menu, 'profile'))->toMatchArray(['route' => '/profile', 'label' => 'Ada Love'])
            ->and(array_column($children, 'type'))->toBe(['account', 'logout'])
            ->and(array_column($children, 'label'))->toBe(['w4os.edit_profile', 'w4os.logout'])
            ->and($children[1]['route'])->toBe('/account/logout')
            // An account without an avatar: no profile to lead to, making one and its sign out in its place
            ->and(array_column(Site::menuEntries($routes, grav_user_menu(['signedIn' => true, 'name' => 'ada', 'avatar' => false], ['profile' => null, 'edit' => null] + $pages), []), 'type'))->toBe(['search', 'register', 'logout']);
    });

    test('has the admin for a manager, its sections under it, the dashboard its own link', function () use ($routes, $pages, $admin, $entry) {
        $menu = Site::menuEntries($routes, grav_user_menu(['signedIn' => true, 'name' => 'Ada Love', 'avatar' => true], $pages), $admin);

        expect(array_column($menu, 'type'))->toBe(['search', 'profile', 'admin'])
            ->and($entry($menu, 'admin'))->toMatchArray(['route' => '/w4os', 'label' => 'w4os.menu_admin', 'children' => $admin]);
    });

    test('titles each entry by its label, for the themes that list the pages by their title (Apple Notes); the admin by its dashboard', function () use ($routes, $pages, $admin, $entry) {
        $menu = Site::menuEntries($routes, grav_user_menu(['signedIn' => true, 'name' => 'Ada Love', 'avatar' => true], $pages), $admin);

        expect(Site::menuTitleKey($entry($menu, 'profile')))->toBe('Ada Love')
            ->and(Site::menuTitleKey($entry($menu, 'search')))->toBe('w4os.search')
            ->and(Site::menuTitleKey($entry($menu, 'admin')))->toBe('w4os.dashboard_title')
            ->and(Site::menuTitleKey($entry($menu, 'profile')['children'][0]))->toBe('w4os.edit_profile')
            // A section of the admin is titled as its page (adminTitles())
            ->and(Site::menuTitleKey(['type' => 'flux', 'label' => 'w4os.flux_menu', 'title' => 'w4os.flux_menu']))->toBe('w4os.flux_menu');
    });

    test('the plugin\'s own entries as its setting says, none under a theme that shows the menus of the visitor itself (w4os_menus)', function () {
        expect(Site::menuShown([], []))->toBeTrue()
            ->and(Site::menuShown(['menu' => false], []))->toBeFalse()
            ->and(Site::menuShown(['menu' => true], ['w4os_menus' => true]))->toBeFalse()
            ->and(Site::menuShown(['menu' => true], ['w4os_menus' => false]))->toBeTrue();
    });
});

describe('the menu of the visitor in the top bar of a theme', function () {
    $render = static function (array $items): string {
        $twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(dirname(__DIR__).'/templates'));
        $twig->addFunction(new Twig\TwigFunction('w4os_user_menu', fn () => $items));

        return trim((string) preg_replace('/\s+/', ' ', preg_replace('/>\s+</', '><', $twig->render('w4os/user-menu.html.twig'))));
    };
    $pages = ['profile' => '/profile/Ada.Love', 'edit' => '/account', 'logout' => '/account/task:login.logout', 'login' => '/login', 'register' => '/register', 'forgot' => '/forgot_password'];

    test('a visitor: Log in to the sign-in page, Register and Forgotten password under it, as dev.w4os.org showed it before', function () use ($render, $pages) {
        $html = $render(UserMenu::of((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->menuOf()['items'], ['signedIn' => false], $pages,
            fn (string $key) => ['log_in' => 'Log in', 'register' => 'Register', 'forgot_title' => 'Forgotten password'][$key] ?? $key));

        // dev.w4os.org, 2026-11-30, before the menu came from the engine (its spaces between the tags left out)
        expect($html)->toBe('<div class="w4os-user-menu"><a class="w4os-user-current" href="/login" aria-haspopup="true"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i> Log in</a><ul class="w4os-user-list"><li><a href="/register">Register</a></li><li><a href="/forgot_password">Forgotten password</a></li></ul></div>');
    });

    test('signed in: the name of the avatar to its profile, Edit profile and Logout under it', function () use ($render, $pages) {
        $html = $render(UserMenu::of((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->menuOf()['items'], ['signedIn' => true, 'name' => 'Ada Love', 'avatar' => true], $pages, fn (string $key) => "[$key]"));

        expect($html)->toBe('<div class="w4os-user-menu"><a class="w4os-user-current" href="/profile/Ada.Love" aria-haspopup="true"><i class="fa-solid fa-user" aria-hidden="true"></i> Ada Love</a><ul class="w4os-user-list"><li><a href="/account">[edit_profile]</a></li><li><a href="/account/task:login.logout">[logout]</a></li></ul></div>');
    });
});
