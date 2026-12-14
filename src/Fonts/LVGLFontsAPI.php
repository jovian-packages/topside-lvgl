<?php

namespace Jovian\Graphics\LVGL\Fonts;

use lv_font_t;
use lv_point_t;
use Surface\Fonts\FontsAPI;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Jovian\Graphics\LVGL\LVGLLibraryHold;

/**
 * Holds every ext-lvgl call this package's font work makes: opening a font file with one of LVGL's two
 * loaders at a pixel size, and measuring text in it.
 */
class LVGLFontsAPI extends FontsAPI
{
    private ?lv_point_t $size = null;

    public function available(): bool
    {
        return extension_loaded('lvgl');
    }

    /**
     * LVGL's FreeType module runs inside lv_init(), so the loader holds the thread's LVGL while it is
     * online, as the painting and image bridges do.
     */
    public function takeLibrary(): void
    {
        LVGLLibraryHold::take();
    }

    public function dropLibrary(): void
    {
        LVGLLibraryHold::drop();
    }

    /**
     * The first face of $file at $size pixels, opened by LVGL's FreeType module with its default render
     * mode and style; null when FreeType refuses the file or the size.
     */
    public function openFreeType(string $file, int $size): ?lv_font_t
    {
        return lv_freetype_font_create($file, LV_FREETYPE_FONT_RENDER_MODE_BITMAP, $size, LV_FREETYPE_FONT_STYLE_NORMAL);
    }

    public function deleteFreeType(lv_font_t $font): void
    {
        lv_freetype_font_delete($font);
    }

    /**
     * The first face of $file at $size pixels, opened by TinyTTF through LVGL's POSIX file system; null
     * when TinyTTF refuses the file.
     */
    public function openTiny(string $file, int $size): ?lv_font_t
    {
        return lv_tiny_ttf_create_file("A:{$file}", $size);
    }

    public function destroyTiny(lv_font_t $font): void
    {
        lv_tiny_ttf_destroy($font);
    }

    /**
     * How wide the UTF-8 $text is on one line in $font, in pixels, as LVGL measures it.
     */
    public function textWidth(lv_font_t $font, string $text): int
    {
        if (is_null($this->size)) {
            $this->size = new lv_point_t();
        }

        lv_text_get_size($this->size, $text, $font, 0, 0, 0, LV_TEXT_FLAG_EXPAND);

        return $this->size->x;
    }

    /**
     * How wide the widest line and how tall all the lines of the UTF-8 $text are, in pixels, as LVGL
     * breaks it into lines no wider than $width in $font: between words, inside a word wider than
     * the width on its own, and at each line break in the text. The lines sit one line height apart.
     *
     * @return array{width: int, height: int}
     */
    public function wrappedSize(lv_font_t $font, string $text, int $width): array
    {
        if (is_null($this->size)) {
            $this->size = new lv_point_t();
        }

        lv_text_get_size($this->size, $text, $font, 0, 0, $width, LV_TEXT_FLAG_NONE);

        return ['width' => $this->size->x, 'height' => $this->size->y];
    }

    /**
     * LVGL's alignment of each line across a label's box, for $align.
     */
    public function textAlign(TextAlign $align): int
    {
        return match ($align) {
            TextAlign::LEFT => LV_TEXT_ALIGN_LEFT,
            TextAlign::CENTER => LV_TEXT_ALIGN_CENTER,
            TextAlign::RIGHT => LV_TEXT_ALIGN_RIGHT,
        };
    }

    /**
     * How far the font rises above its base line, in pixels: its line height less the part below the
     * base line.
     */
    public function ascent(lv_font_t $font): int
    {
        return $font->line_height - $font->base_line;
    }

    /**
     * How far the font drops below its base line, in pixels.
     */
    public function descent(lv_font_t $font): int
    {
        return $font->base_line;
    }
}
