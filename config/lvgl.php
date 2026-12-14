<?php

return [
    /*
    |----------------------------------------------------------------------
    | Internal Font Driver
    |----------------------------------------------------------------------
    |
    | Which of LVGL's own font loaders opens a font file for LVGL: 'freetype'
    | (LVGL's FreeType module, the system's FreeType) or 'tiny' (TinyTTF,
    | LVGL's copy of stb_truetype). Either one makes the lv_font_t only LVGL
    | can draw with, and both open the first face of a file.
    |
    */
    'internal_font_driver' => env('LVGL_INTERNAL_FONT_DRIVER', 'freetype'),
];
