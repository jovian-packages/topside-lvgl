<?php

namespace Jovian\Graphics\LVGL\Images;

use lv_area_t;
use lv_draw_buf_t;
use lv_image_header_t;
use lv_draw_image_dsc_t;
use Surface\Images\ImagesAPI;
use Jovian\Graphics\LVGL\LVGLLibraryHold;

/**
 * Holds every ext-lvgl call the image decoder makes. LVGL opens a file through its POSIX file system,
 * drive A, and decodes it with its libpng or libjpeg-turbo decoder.
 */
class LVGLImagesAPI extends ImagesAPI
{
    public function available(): bool
    {
        return extension_loaded('lvgl');
    }

    public function takeLibrary(): void
    {
        LVGLLibraryHold::take();
    }

    public function dropLibrary(): void
    {
        LVGLLibraryHold::drop();
    }

    /**
     * The file's width and height as LVGL's decoder reads them; null when no decoder takes the file.
     *
     * @return array{0: int, 1: int}|null
     */
    public function size(string $path): ?array
    {
        $header = new lv_image_header_t();
        $results = null;

        if (lv_image_decoder_get_info($this->source($path), $header) === LV_RESULT_OK) {
            $results = [$header->w, $header->h];
        }

        return $results;
    }

    /**
     * Whether a decoder decodes the whole file. A canvas draw reports nothing, so a file cut short
     * would otherwise come back as a clear image.
     */
    public function decodes(string $path): bool
    {
        $session = null;
        $results = lv_image_decoder_open($session, $this->source($path), null) === LV_RESULT_OK;
        lv_image_decoder_close($session);

        return $results;
    }

    /**
     * The file drawn once into a cleared ARGB8888 draw buffer of its size through a canvas, then
     * premultiplied in place; null when LVGL cannot decode the file or make the buffer.
     */
    public function decode(string $path, int $width, int $height): ?lv_draw_buf_t
    {
        $buf = $this->decodes($path) ? lv_draw_buf_create($width, $height, LV_COLOR_FORMAT_ARGB8888, 0) : null;

        if (!is_null($buf)) {
            lv_draw_buf_clear($buf, null);
            $canvas = lv_canvas_create(lv_screen_active());
            lv_canvas_set_draw_buf($canvas, $buf);
            $layer = null;
            lv_canvas_init_layer($canvas, $layer);
            $dsc = new lv_draw_image_dsc_t();
            lv_draw_image_dsc_init($dsc);
            $dsc->src = $this->source($path);
            $area = new lv_area_t();
            lv_area_set($area, 0, 0, $width - 1, $height - 1);
            lv_draw_image($layer, $dsc, $area);
            lv_canvas_finish_layer($canvas, $layer);
            lv_obj_delete($canvas);
            lv_draw_buf_premultiply($buf);
        }

        return $buf;
    }

    public function address(lv_draw_buf_t $buf): int
    {
        return lv_draw_buf_goto_xy($buf, 0, 0);
    }

    public function stride(int $width): int
    {
        return lv_draw_buf_width_to_stride($width, LV_COLOR_FORMAT_ARGB8888);
    }

    public function destroy(lv_draw_buf_t $buf): void
    {
        lv_draw_buf_destroy($buf);
    }

    private function source(string $path): string
    {
        return "A:{$path}";
    }
}
