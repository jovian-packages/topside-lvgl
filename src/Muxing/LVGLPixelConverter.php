<?php

namespace Jovian\Graphics\LVGL\Muxing;

use lv_obj_t;
use lv_draw_buf_t;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Muxing\PixelConverter;
use Surface\Contracts\Muxing\PixelConversion;
use Jovian\Graphics\LVGL\Painting\LVGLPaintingAPI;

/**
 * Converts pixels with LVGL: RGB565 has its two bytes swapped where it lies, and ARGB8888 is drawn into
 * a one-bit canvas whose rows are then turned into pages. A pixel is lit when LVGL finds it brighter
 * than half. Only the canvas needs LVGL started, so it is started at the first frame drawn into one.
 */
class LVGLPixelConverter implements PixelConverter
{
    private readonly LVGLPaintingAPI $api;

    private bool $holding = false;

    /** The one-bit canvas and its memory, kept while frames keep the size they were made for. */
    private ?lv_obj_t $canvas = null;

    private ?lv_draw_buf_t $bits = null;

    /** @var array{int, int} the canvas's columns and rows, whole bytes and whole pages */
    private array $canvas_size = [0, 0];

    public function __construct()
    {
        $this->api = new LVGLPaintingAPI();
    }

    public function conversions(): array
    {
        return [
            new PixelConversion(PixelFormat::RGB565, PixelFormat::RGB565_BE, true),
            new PixelConversion(PixelFormat::ARGB8888, PixelFormat::R1_PAGES),
        ];
    }

    /**
     * Asked for pages only, which LVGL writes in runs of eight columns, a byte each.
     */
    public function pitch(PixelConversion $conversion, int $width): int
    {
        return $this->wholeEights($width);
    }

    public function convert(
        PixelConversion $conversion,
        SurfaceGeometry $size,
        PixelMemory $source,
        PixelMemory $target,
        Rect $area,
    ): bool {
        return match ($conversion->to) {
            PixelFormat::RGB565_BE => $this->swap($size, $target, $area),
            PixelFormat::R1_PAGES => $this->pages($size, $source, $target, $area),
            default => false,
        };
    }

    public function release(): void
    {
        $this->dropCanvas();

        if ($this->holding) {
            $this->holding = false;
            $this->api->deinitLibrary();
        }
    }

    /**
     * Swaps the bytes of each pixel of $area: in one call where its rows follow one another in memory,
     * otherwise a row at a time.
     */
    private function swap(SurfaceGeometry $size, PixelMemory $memory, Rect $area): bool
    {
        $width = (int) $area->width;
        $height = (int) $area->height;
        $address = $memory->address + (int) $area->y * $memory->pitch + (int) $area->x * 2;

        if ($width === $size->width && $memory->pitch === $width * 2) {
            lv_draw_rgb565_swap($address, $width * $height);
        } else {
            for ($row = 0; $row < $height; $row++) {
                lv_draw_rgb565_swap($address + $row * $memory->pitch, $width);
            }
        }

        return true;
    }

    /**
     * Draws the rows of $area, whole, into the canvas, then writes each page they make.
     */
    private function pages(SurfaceGeometry $size, PixelMemory $source, PixelMemory $target, Rect $area): bool
    {
        $top = (int) $area->y;
        $height = (int) $area->height;
        $columns = $this->wholeEights($size->width);
        $bottom = $top + $this->wholeEights($height);

        if ($target->pitch < $columns || !$this->canvas($columns, $this->wholeEights($size->height))) {
            return false;
        }

        $painted = $this->api->initDrawBufOver(
            $size->width, $height, LV_COLOR_FORMAT_ARGB8888, $source->pitch, $source->address + $top * $source->pitch,
        );

        if (is_null($painted)) {
            return false;
        }

        lv_draw_buf_set_flag($painted, LV_IMAGE_FLAGS_PREMULTIPLIED);

        $this->api->clearDrawBuf($this->bits, 0, $top, $columns - 1, $bottom - 1);
        $layer = $this->api->beginCanvasLayer($this->canvas);
        $this->api->drawPremultipliedBuf(
            $layer, $painted, 0, $top, $size->width - 1, $top + $height - 1, 1.0, BlendMode::NORMAL,
        );
        $this->api->finishCanvasLayer($this->canvas, $layer);

        $bits = $this->api->drawBufAddress($this->bits);
        $stride = intdiv($columns, 8);

        for ($row = $top; $row < $bottom; $row += 8) {
            lv_draw_i1_convert_to_vtiled(
                $bits + $row * $stride, $columns, $columns, 8,
                $target->address + intdiv($row, 8) * $target->pitch, $columns, true,
            );
        }

        return true;
    }

    /**
     * Has a canvas of this size ready, starting LVGL for the first one.
     */
    private function canvas(int $columns, int $rows): bool
    {
        if (!is_null($this->canvas) && $this->canvas_size === [$columns, $rows]) {
            return true;
        }

        if (!$this->holding) {
            $this->api->initLibrary();
            $this->holding = true;
        }

        $this->dropCanvas();

        // The page call reads rows that follow one another with no padding.
        $this->bits = lv_draw_buf_create($columns, $rows, LV_COLOR_FORMAT_I1, intdiv($columns, 8));

        if (is_null($this->bits)) {
            return false;
        }

        $this->canvas = $this->api->createCanvas($this->bits);
        $this->canvas_size = [$columns, $rows];

        return true;
    }

    private function dropCanvas(): void
    {
        if (!is_null($this->canvas)) {
            lv_obj_delete($this->canvas);
            $this->canvas = null;
        }

        if (!is_null($this->bits)) {
            $this->api->destroyDrawBuf($this->bits);
            $this->bits = null;
        }
    }

    private function wholeEights(int $pixels): int
    {
        return intdiv($pixels + 7, 8) * 8;
    }
}
