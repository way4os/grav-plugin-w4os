<?php

use W4OS\Grav\Site;

describe('a teleport link of the site', function () {
    test('asks the engine the links of its destination for a browser and for the viewer', function () {
        $place = ['tpUri' => 'speculoos.world:8002/Grand Place/128/128/21', 'browser' => [['format' => 8, 'link' => 'hop://speculoos.world:8002/Grand%20Place/128/128/21', 'label' => 'link_menu_hop']], 'viewer' => [['format' => 32, 'link' => 'secondlife:///app/teleport/speculoos.world:8002:Grand%20Place/128/128/21', 'label' => 'link_menu_apptp']]];
        $engine = fakeEngine([[200, ['data' => ['type' => 'place', 'id' => $place['tpUri'], 'attributes' => $place]]]], $log);

        expect($engine->place('speculoos.world:8002:Grand Place/128/128/21'))->toMatchArray($place)
            ->and(urldecode((string) $log[0]['url']))->toContain('/place?destination=speculoos.world:8002:Grand Place/128/128/21');
    });

    test('shows the name of its place: its region, a grid alone its address', function () {
        expect(W4OS\Views\TeleportLink::placeName('speculoos.world:8002/Grand Place/128/128/21'))->toBe('Grand Place')
            ->and(W4OS\Views\TeleportLink::placeName('hop://speculoos.world:8002/Grand%20Place/128/128/21'))->toBe('Grand Place')
            ->and(W4OS\Views\TeleportLink::placeName('speculoos.world:8002:Grand Place'))->toBe('Grand Place')
            ->and(W4OS\Views\TeleportLink::placeName('demo.w4os.org:3405'))->toBe('demo.w4os.org:3405');
    });

    test('is a shortcode and a Twig function of the site, its style and script from the views on every page of the site', function () {
        $php = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        // A shortcode of every site, the engine's (x-shortcodes part teleport), no longer the plugin's own
        expect(array_column((new W4OS\Views\Contract(W4OS\Engine\Api\Contract::document()))->shortcodesOf(), 'part', 'name')['tp-link'] ?? null)->toBe('teleport')
            ->and(array_column(Site::OWN_SHORTCODES, 'name'))->not->toContain('tp-link', 'getting-started', 'hypergrid-visit')
            // On every page, the admin's too, whatever the page shows or the setting of the built-in styles says
            ->and(strpos($php, "\$views = \\W4OS\\Views\\Assets::page(\$this->site()->client());"))->toBeLessThan(strpos($php, "        if (\$site) {\n            // Its styles"))
            ->and($php)->not->toContain("built_in_css', true) && \$this->grav['assets']->addCss('plugin://w4os/vendor/way4os/w4os-views")
            ->and($php)->toContain("\$handlers->add('tp-link'", "new \\Twig\\TwigFunction('w4os_tp_link'", "foreach (\$views['js'] as \$file)", "foreach (\$views['css'] as \$file)", "addJs('plugin://w4os/vendor/way4os/w4os-views/assets/'.\$file", "addCss('plugin://w4os/vendor/way4os/w4os-views/assets/'.\$file")
            // Its style and script the views' own (one source for every bridge), none left in the plugin
            ->and(dirname(__DIR__).'/vendor/way4os/w4os-views/assets/'.\W4OS\Views\TeleportLink::ASSETS['js'][0])->toBeFile()
            ->and(dirname(__DIR__).'/vendor/way4os/w4os-views/assets/'.\W4OS\Views\TeleportLink::ASSETS['css'][0])->toBeFile()
            ->and(dirname(__DIR__).'/js/tp-link.js')->not->toBeFile()
            ->and((string) file_get_contents(dirname(__DIR__).'/css/w4os.css'))->not->toContain('.w4os-tp')
            // The list with its detail of a search (ListDetailView), its style and script the views' own too, with the files of every page
            ->and(W4OS\Views\Assets::page('browser')['js'])->toContain(\W4OS\Views\ListDetailView::ASSETS['js'][0])
            ->and($php)->not->toContain("ListDetailView::ASSETS['js'] as \$file")
            ->and(dirname(__DIR__).'/vendor/way4os/w4os-views/assets/'.\W4OS\Views\ListDetailView::ASSETS['js'][0])->toBeFile()
            ->and(dirname(__DIR__).'/vendor/way4os/w4os-views/assets/'.\W4OS\Views\ListDetailView::ASSETS['css'][0])->toBeFile()
            ->and(W4OS\Views\TeleportLink::viewerPattern())->toContain('Firestorm')->not->toStartWith('/');
    });
});
