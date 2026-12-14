<?php

namespace Jovian\Graphics\LVGL\Fonts;

use lv_font_t;

/**
 * A font file opened for LVGL by the internal font driver config names. LVGL opens a font at a pixel size,
 * in either loader, so each size is an lv_font_t made from the file the first time it is asked for, and
 * kept until the face is closed. Only LVGL draws with them.
 */
class LVGLFontFace
{
    /** @var array<int, lv_font_t> */
    private array $sizes = [];

    public function __construct(
        private readonly string $driver,
        private readonly string $file,
        private readonly LVGLFontsAPI $api,
    ) {}

    /**
     * The font at $size pixels; null when the size is under one pixel or LVGL's loader refuses the file.
     */
    public function at(int $size): ?lv_font_t
    {
        $results = $this->sizes[$size] ?? null;

        if (is_null($results) && $size >= 1) {
            $results = $this->driver === 'tiny'
                ? $this->api->openTiny($this->file, $size)
                : $this->api->openFreeType($this->file, $size);

            if (!is_null($results)) {
                $this->sizes[$size] = $results;
            }
        }

        return $results;
    }

    /**
     * The internal font driver that opens this face: 'freetype' or 'tiny'.
     */
    public function driver(): string
    {
        return $this->driver;
    }

    /**
     * Frees every size made from the file, in the loader that made it.
     */
    public function close(): void
    {
        foreach ($this->sizes as $font) {
            if ($this->driver === 'tiny') {
                $this->api->destroyTiny($font);
            } else {
                $this->api->deleteFreeType($font);
            }
        }

        $this->sizes = [];
    }
}
