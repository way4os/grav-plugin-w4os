<?php

describe('once the page is sent', function () {
    test('the engine the plugin bundles does what waited for its answers (a health checked again after a save)', function () {
        $plugin = (string) file_get_contents(dirname(__DIR__).'/w4os.php');
        $site = (string) file_get_contents(dirname(__DIR__).'/classes/Site.php');

        expect($plugin)->toContain("'onShutdown' => ['onShutdown', 0]", '$this->site?->finishEngine();')
            ->and($site)->toContain('$this->bundled?->finish();')
            ->and(method_exists(\W4OS\Engine\Client\Bundled::class, 'finish'))->toBeTrue();
    });
});
