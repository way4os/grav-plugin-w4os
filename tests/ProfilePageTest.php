<?php

use W4OS\Grav\Site;

describe('the page of a profile', function () {
    $options = ['t' => fn (string $key, array $vars = []) => "[$key]", 'language' => 'en'];
    $page = [
        'name' => 'Ada Lovelace', 'published' => true, 'open' => 'feed',
        'banner' => ['picture' => null, 'title' => 'Countess', 'fields' => [['name' => 'created', 'label' => 'born', 'type' => 'datetime', 'value' => 1700000000]]],
        'sections' => [
            ['name' => 'feed', 'label' => 'profile_tab_feed', 'items' => 'posts', 'rows' => [['id' => 'p1', 'content' => 'Hello https://example.org', 'created' => 1700000000]]],
            ['name' => 'about', 'label' => 'profile_tab_about', 'fields' => [['name' => 'about', 'label' => 'about', 'type' => 'text', 'value' => 'First programmer.']]],
            ['name' => 'picks', 'label' => 'profile_tab_picks', 'items' => 'picks', 'rows' => [], 'empty' => true],
        ],
    ];

    test('is the engine\'s page drawn by w4os-views, as in w4os-wp: its banner, its tabs, the section asked, else the one it opens on', function () use ($options, $page) {
        $html = Site::profileHtml($page, $options, '', '/profile/Ada.Lovelace');

        expect($html)->toStartWith('<div class="w4os-block w4os-block-profile"><header class="profile-banner">')
            ->toContain('<h1 class="block-title">Ada Lovelace</h1>', '<span class="profile-title">Countess</span>')
            // A tab for each section but the empty ones, the open one marked
            ->toContain('<nav class="w4os-profile-tabs"><ul><li><a href="/profile/Ada.Lovelace?section=feed" aria-current="page">[profile_tab_feed]</a></li><li><a href="/profile/Ada.Lovelace?section=about">[profile_tab_about]</a></li></ul></nav>')
            ->not->toContain('section=picks')
            ->toContain('<section class="profile-section profile-section-feed"><article id="profile-post-p1" class="profile-post">')
            ->and(Site::profileHtml($page, $options, 'about', '/profile/Ada.Lovelace'))->toContain('<section class="profile-section profile-section-about"><dl class="profile-details"><dt>[about]</dt><dd>First programmer.</dd></dl></section>')
            // A section asked that it has not: the one it opens on
            ->and(Site::profileHtml($page, $options, 'nothing', '/profile/Ada.Lovelace'))->toContain('profile-section-feed');
    });

    test('of its own avatar has the form of a post at the top of its stream, the actions of each post in it', function () use ($options, $page) {
        $html = Site::profileHtml($page, $options, '', '/profile/Ada.Lovelace', '<form class="w4os-post-form"></form>', fn (string $id) => "<button value=\"$id\">x</button>");

        expect($html)->toContain('<section class="profile-section profile-section-feed"><form class="w4os-post-form"></form><article id="profile-post-p1" class="profile-post">')
            ->toContain('<button value="p1">x</button></article>')
            // Its stream empty: the form, then what it says of none
            ->and(Site::profileHtml(['sections' => [['name' => 'feed', 'label' => 'profile_tab_feed', 'items' => 'posts', 'rows' => [], 'empty' => true]], 'open' => 'feed'] + $page, $options, '', '/p', '<form></form>'))
            ->toContain('<section class="profile-section profile-section-feed"><form></form><p class="profile-none">[profile_none]</p></section>')
            // Open on another section, its empty stream keeps its tab, where the form is
            ->and(Site::profileHtml(['sections' => [['name' => 'feed', 'label' => 'profile_tab_feed', 'items' => 'posts', 'rows' => [], 'empty' => true], $page['sections'][1]], 'open' => 'about'] + $page, $options, '', '/p', '<form></form>'))
            ->toContain('section=feed">[profile_tab_feed]</a>')
            ->and(Site::profileHtml(['sections' => [['name' => 'feed', 'label' => 'profile_tab_feed', 'items' => 'posts', 'rows' => [], 'empty' => true], $page['sections'][1]], 'open' => 'about'] + $page, $options, '', '/p'))
            ->not->toContain('section=feed');
    });

    test('says a profile not published is private, and an avatar without a page has none', function () use ($options, $page) {
        expect(Site::profileHtml(['published' => false, 'sections' => []] + $page, $options, '', '/p'))->toContain('<p class="profile-private">[profile_private]</p>')->not->toContain('w4os-profile-tabs')
            ->and(Site::profileHtml(null, $options, '', '/p'))->toBe('<div class="w4os-block w4os-block-profile"><p class="profile-missing">[profile_not_found]</p></div>');
    });

    test('is drawn so on the page of the profiles, its tabs the views\' own, styled by them', function () {
        expect((string) file_get_contents(dirname(__DIR__).'/templates/w4os/page.html.twig'))->toContain('w4os_profile(')
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain("'/avatars/'.rawurlencode(", "'/profile'", 'Site::profileHtml(')
            ->and((string) file_get_contents(dirname(__DIR__).'/classes/Site.php'))->toContain('ProfileHtml::opened($page, $asked)', 'ProfileHtml::tabs($page, $open, $here, $options, $compose !== \'\')')
            ->and((string) file_get_contents(dirname(__DIR__).'/vendor/way4os/w4os-views/assets/css/views.css'))->toContain('.w4os-profile-tabs a[aria-current="page"]')
            ->and((string) file_get_contents(dirname(__DIR__).'/css/w4os.css'))->not->toContain('.w4os-profile-tabs');
    });
});
