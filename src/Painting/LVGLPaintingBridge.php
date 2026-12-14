<?php

namespace Jovian\Graphics\LVGL\Painting;

use lv_display_t;
use Surface\Fonts\FontsServiceProvider;
use Surface\Painting\PaintingLibraryConnectionBridge;
use Jovian\Graphics\LVGL\Providers\LVGLServiceProvider;
use Surface\Contracts\Painting\Painter as PainterContract;

class LVGLPaintingBridge extends PaintingLibraryConnectionBridge
{
    private ?lv_display_t $display = null;

    public function bringOnline(): bool
    {
        /** @var LVGLPaintingAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('LVGL painting library is not available: ext-lvgl is not loaded.');

            return false;
        }

        if ($this->occupied()) {
            return true;
        }

        $this->display = $api->initLibrary();

        return $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->paintersPrepared()) {
            $this->logFailure('LVGL painting library refused to go offline: a painter still holds a target.');

            return false;
        }

        /** @var LVGLPaintingAPI $api */
        $api = $this->api;
        $this->display = null;
        $api->deinitLibrary();
        $this->occupy(false);

        return true;
    }

    /**
     * An LVGL painter opens the font of each run it draws through LVGL's font loading driver, which this
     * package's provider adds to the Fonts component's manager.
     */
    public static function paintingSideProviders(): array
    {
        return [FontsServiceProvider::class, LVGLServiceProvider::class];
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new LVGLPaintingAPI();
    }

    protected function factoryPainter(string $name): ?PainterContract
    {
        return new LVGLPainter($name, $this);
    }
}
