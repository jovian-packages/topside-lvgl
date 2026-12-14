<?php

namespace Jovian\Graphics\LVGL\Images;

use Surface\Images\DecodedImage;
use Surface\Images\ImagesLibraryConnectionBridge;

class LVGLImageBridge extends ImagesLibraryConnectionBridge
{
    public function bringOnline(): bool
    {
        /** @var LVGLImagesAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('LVGL image library is not available: ext-lvgl is not loaded.');

            return false;
        }

        if ($this->occupied()) {
            return true;
        }

        $api->takeLibrary();

        return $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->imagesLoaded()) {
            $this->logFailure('LVGL image library refused to go offline: an image still holds its pixels.');

            return false;
        }

        /** @var LVGLImagesAPI $api */
        $api = $this->api;
        $api->dropLibrary();
        $this->occupy(false);

        return true;
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new LVGLImagesAPI();
    }

    protected function factoryImage(string $path): ?DecodedImage
    {
        return new LVGLDecodedImage($path, $this);
    }
}
