<?php

describe('the Twig of the plugin', function () {
    test('never uses a value of its own before it has it (a closure takes what it uses when it is made)', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        $made = strpos($plugin, '$pictureTag = $this->pictureTag(...);');

        expect($made)->not->toBeFalse()
            ->and(strpos($plugin, '$pictureTag'))->toBe($made);
    });
});

describe('a site not connected to its grid', function () {
    test('says so on the pages of the plugin, a plain line to a visitor, where to set it to an administrator of the site (Unconnected)', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');

        expect($plugin)->toContain("isset(\$page->header()->w4os) && ! \$this->site()->engine()->ready() && \$this->grav['messages']->add(\\W4OS\\Views\\Notice::html(\$this->unconnectedText()), 'warning');")
            ->and($plugin)->toContain("\\W4OS\\Views\\Unconnected::text((bool) \$admin, 'user/config/plugins/w4os.yaml")
            // A failure of a call for it: the same plain words, never its status nor what was asked
            ->and($plugin)->toContain("\\W4OS\\Views\\Unconnected::is(\$e) => \$this->site()->translate('w4os.site_not_connected'),");
    });

    test('has its terms page a setting of every site (termsPage), kept where it was (register.terms), a route of before linked too', function () {
        expect(W4OS\Grav\Site::SITE_SETTINGS['termsPage'])->toBe('register.terms')
            ->and(W4OS\Grav\Site::siteValues(['register' => ['terms' => '/terms']])['termsPage'])->toBe('/terms')
            ->and((string) file_get_contents(dirname(__DIR__).'/w4os.php'))->toContain('$href = (string) $this->site()->pageHref($chosen);');
    });
});
