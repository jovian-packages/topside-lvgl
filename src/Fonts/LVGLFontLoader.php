<?php

namespace Jovian\Graphics\LVGL\Fonts;

use Surface\Fonts\FontLoader;
use Surface\Fonts\LoadedFont;
use Surface\Contracts\Drawing\Commands\FontSource;

/**
 * Opens font files for LVGL with the loader config.painting.libraries.lvgl.internal_font_driver names:
 * LVGL's FreeType module ('freetype') or TinyTTF ('tiny').
 */
class LVGLFontLoader extends FontLoader
{
    public function bringOnline(): bool
    {
        $results = $this->online();

        if (!$results) {
            /** @var LVGLFontsAPI $api */
            $api = $this->api;
            $driver = $this->internalDriver();

            if (!$api->available()) {
                $this->logFailure('LVGL font library is not available: ext-lvgl is not loaded.');
            } elseif (!in_array($driver, ['freetype', 'tiny'], true)) {
                $this->logFailure("LVGL font library did not come online: internal font driver [{$driver}] is neither 'freetype' nor 'tiny'.");
            } else {
                $api->takeLibrary();
                $results = $this->occupy(true);
            }
        }

        return $results;
    }

    public function takeOffline(): bool
    {
        $results = true;

        if ($this->fontsLoaded()) {
            $this->logFailure('LVGL font library refused to go offline: a font is still open.');
            $results = false;
        } elseif ($this->occupied()) {
            /** @var LVGLFontsAPI $api */
            $api = $this->api;
            $api->dropLibrary();
            $this->occupy(false);
        }

        return $results;
    }

    /**
     * The LVGL loader that opens this driver's fonts: 'freetype' or 'tiny'.
     */
    public function internalDriver(): string
    {
        return (string) ($this->app['config']['painting.libraries.lvgl.internal_font_driver'] ?? 'freetype');
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new LVGLFontsAPI();
    }

    protected function factoryFont(FontSource $source): ?LoadedFont
    {
        return new LVGLLoadedFont($source, $this);
    }
}
