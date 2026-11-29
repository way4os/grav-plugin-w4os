<?php

namespace W4OS\Grav;

/**
 * The libraries the plugin bundles (its vendor folder: the engine, the helpers, the view models): loaded once, and whether they
 * are there. The engine a site bundles is the engine's own (W4OS\Engine\Client\Bundled), the helpers inside a site the helpers'
 * own (W4OS\Helpers\Embedded): the same for every bridge.
 */
final class Bundled
{
    /** The libraries the plugin bundles, loaded once; whether the engine is there. */
    public static function library(): bool
    {
        static $loaded = null;
        if ($loaded === null) {
            $autoload = dirname(__DIR__).'/vendor/autoload.php';
            is_file($autoload) && require_once $autoload;
            $loaded = class_exists(\W4OS\Engine\Models\Grid::class);
        }

        return $loaded;
    }

    /** Whether the plugin has its vendor folder (the release zip, or composer install). */
    public static function available(): bool
    {
        return class_exists(\W4OS\Engine\Client\Bundled::class) && class_exists(\W4OS\Helpers\Embedded::class);
    }
}
