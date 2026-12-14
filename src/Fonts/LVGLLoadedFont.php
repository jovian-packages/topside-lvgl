<?php

namespace Jovian\Graphics\LVGL\Fonts;

use Surface\Fonts\LoadedFont;

/**
 * A font file opened for LVGL. Its handle is the LVGLFontFace that makes the file's lv_font_t at each
 * pixel size. Both of LVGL's loaders open a file's first face (FT_New_Face with index 0 in lv_freetype.c,
 * stbtt_GetFontOffsetForIndex with index 0 in lv_tiny_ttf.c), and neither takes a variable
 * font's named instance, so any other face, and any named instance, is refused before LVGL is asked.
 */
class LVGLLoadedFont extends LoadedFont
{
    protected function open(): ?LVGLFontFace
    {
        $results = null;

        /** @var LVGLFontLoader $loader */
        $loader = $this->loader;

        if ($this->source->face_index === 0 && $this->source->instance === 0) {
            /** @var LVGLFontsAPI $api */
            $api = $loader->api();
            $results = new LVGLFontFace($loader->internalDriver(), $this->source->file, $api);
        }

        return $results;
    }

    protected function close(): void
    {
        /** @var LVGLFontFace $face */
        $face = $this->native;
        $face->close();
    }
}
