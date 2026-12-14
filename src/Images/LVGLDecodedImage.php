<?php

namespace Jovian\Graphics\LVGL\Images;

use lv_draw_buf_t;
use Surface\Images\DecodedImage;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Images\StateMachines\ImageLoaded;

/**
 * An image file decoded by LVGL. Its draw buffer owns the pixels.
 */
class LVGLDecodedImage extends DecodedImage
{
    protected ?lv_draw_buf_t $native = null;

    protected function decode(): ?ImageLoaded
    {
        $results = null;
        /** @var LVGLImagesAPI $api */
        $api = $this->bridge->api();

        if ($this->fits()) {
            $size = $api->size($this->path);
            $buf = is_null($size) ? null : $api->decode($this->path, $size[0], $size[1]);

            if (!is_null($buf)) {
                $this->native = $buf;
                $results = new ImageLoaded($size[0], $size[1], new PixelMemory($api->address($buf), $api->stride($size[0])));
            }
        }

        return $results;
    }

    protected function free(): void
    {
        if (!is_null($this->native)) {
            /** @var LVGLImagesAPI $api */
            $api = $this->bridge->api();
            $api->destroy($this->native);
            $this->native = null;
        }
    }

    /**
     * LVGL's file system copies a path into 256 bytes, and its image header holds 16 bits a side, so a
     * longer path would open another file and a larger image would be cut down. The size comes from the
     * file's header alone.
     */
    private function fits(): bool
    {
        $results = true;

        if (strlen($this->path) > 255) {
            $this->bridge->logFailure("Image [{$this->path}] was refused: LVGL opens a path of at most 255 bytes.");
            $results = false;
        } else {
            $size = @getimagesize($this->path);

            if ($size !== false && ($size[0] > 65535 || $size[1] > 65535)) {
                $this->bridge->logFailure("Image [{$this->path}] was refused: LVGL holds at most 65535 pixels a side.");
                $results = false;
            }
        }

        return $results;
    }
}
