<?php

namespace Jovian\Graphics\LVGL\Fonts;

use Surface\Fonts\FontLoading;
use Voyager\Contracts\Core\FrameworkCore;
use Surface\Fonts\TextParagraph;
use Surface\Contracts\Fonts\OpensFonts;
use Surface\Contracts\Fonts\SetsParagraphs;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Surface\Contracts\Fonts\LoadedFont;
use Surface\Contracts\Fonts\TextSettingDriver;
use Surface\Contracts\Drawing\Commands\FontSource;

/**
 * Sets text with LVGL. The font is opened by LVGL's own font loading driver, with the internal font
 * driver config names, and the line is measured in it at its size in whole pixels, the sizes LVGL opens
 * fonts at; LVGL maps the text to glyphs as its label draw runs, so the run that comes back is the text,
 * which an LVGL painter draws.
 */
class LVGLText implements TextSettingDriver, OpensFonts, SetsParagraphs
{
    /**
     * The fonts open() opened, by file and face.
     *
     * @var array<string, LoadedFont>
     */
    protected array $opened = [];

    protected LVGLFontsAPI $api;

    public function __construct(
        protected FrameworkCore $app,
    ) {
        $this->api = new LVGLFontsAPI();
    }

    /**
     * The UTF-8 $text set on one line in the face $font names, at $size; null when the text is not UTF-8,
     * the font does not open in LVGL, or LVGL refuses it at that size.
     */
    public function line(string $text, FontSource $font, float $size): ?LVGLGlyphRun
    {
        $results = null;
        $count = preg_match_all('/./su', $text);

        if ($count === false) {
            $this->logFailure('Text was not set: it is not UTF-8, which LVGL reads.');
        } else {
            $loaded = FontLoading::driver('lvgl')?->load($font);

            /** @var LVGLFontFace|null $face */
            $face = $loaded?->native();
            $lv_font = $face?->at((int) round($size));

            if (is_null($loaded)) {
                $this->logFailure("Text was not set: font [{$font->file}] did not open in LVGL.");
            } elseif (is_null($lv_font)) {
                $this->logFailure("Text was not set: LVGL refused font [{$font->file}] at size [{$size}].");
            } else {
                $results = new LVGLGlyphRun(
                    $text,
                    $count,
                    $loaded->source(),
                    $size,
                    (float) $this->api->textWidth($lv_font, $text),
                    (float) $this->api->ascent($lv_font),
                    (float) $this->api->descent($lv_font),
                );
            }
        }

        return $results;
    }

    /**
     * The UTF-8 $text set in the face $font names, at $size in whole pixels, into lines no wider than
     * $width in whole pixels, by LVGL: it breaks the lines and measures their height, one line height
     * apart, as its label draw sets them. Null when the text is not UTF-8, the font does not open in
     * LVGL, or LVGL refuses it at that size.
     */
    public function paragraph(string $text, FontSource $font, float $size, float $width, TextAlign $align = TextAlign::LEFT): ?TextParagraph
    {
        $results = null;
        $count = preg_match_all('/./su', $text);

        if ($count === false) {
            $this->logFailure('Text was not set in a paragraph: it is not UTF-8, which LVGL reads.');
        } else {
            $loaded = FontLoading::driver('lvgl')?->load($font);

            /** @var LVGLFontFace|null $face */
            $face = $loaded?->native();
            $lv_font = $face?->at((int) round($size));

            if (is_null($loaded)) {
                $this->logFailure("Text was not set in a paragraph: font [{$font->file}] did not open in LVGL.");
            } elseif (is_null($lv_font)) {
                $this->logFailure("Text was not set in a paragraph: LVGL refused font [{$font->file}] at size [{$size}].");
            } else {
                $wrapped = $this->api->wrappedSize($lv_font, $text, (int) floor($width));

                $results = new TextParagraph(
                    'lvgl',
                    $text,
                    $count,
                    $loaded->source(),
                    $size,
                    $width,
                    $align,
                    (float) $wrapped['height'],
                    intdiv($wrapped['height'], max(1, $lv_font->line_height)),
                    (float) $this->api->ascent($lv_font),
                );
            }
        }

        return $results;
    }

    /**
     * Opens the face $font names with LVGL's font loading driver, which sets every line in it.
     */
    public function open(FontSource $font): bool
    {
        $loaded = FontLoading::driver('lvgl')?->load($font);

        if (!is_null($loaded)) {
            $this->opened[$font->key()] = $loaded;
        }

        return !is_null($loaded);
    }

    /**
     * Closes the face open() opened for $font in LVGL.
     */
    public function close(FontSource $font): void
    {
        $key = $font->key();
        ($this->opened[$key] ?? null)?->release();
        unset($this->opened[$key]);
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function logFailure(string $message, array $context = []): void
    {
        if ($this->app->has('log')) {
            $this->app->make('log')->warning($message, $context);
        }
    }
}
