<?php

namespace Jovian\Graphics\LVGL;

use lv_display_t;

/**
 * The one LVGL of this thread, shared by the painting bridge and the image bridge. LVGL does not count
 * lv_init() calls, and one lv_deinit() ends it for every caller, so the first take() starts it and makes
 * its display and the last drop() ends it.
 */
final class LVGLLibraryHold
{
    private static int $holders = 0;

    private static ?lv_display_t $display = null;

    public static function take(): lv_display_t
    {
        if (self::$holders < 1) {
            lv_init();
            lv_tick_set_cb(static fn(): int => 0);
            self::$display = lv_display_create(1, 1);
        }

        self::$holders++;

        return self::$display;
    }

    public static function drop(): void
    {
        if (self::$holders > 0) {
            self::$holders--;

            if (self::$holders < 1) {
                self::$display = null;
                lv_deinit();
            }
        }
    }
}
