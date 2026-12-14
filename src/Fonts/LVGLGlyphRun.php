<?php

namespace Jovian\Graphics\LVGL\Fonts;

use Surface\Contracts\Fonts\SetLine;
use Surface\Contracts\Drawing\Commands\Path;
use Surface\Contracts\Drawing\Commands\FontSource;

/**
 * A line of text LVGL set. LVGL's label draw maps each character to its glyph, kerns and places it as it
 * draws, so the run is the text, its font and its size; it holds no glyph ids or placements in memory.
 * Only an LVGL painter draws it.
 */
final readonly class LVGLGlyphRun implements SetLine
{
    public function __construct(
        private string $text,
        private int $count,
        private FontSource $font,
        private float $size,
        private float $advance,
        private float $ascent,
        private float $descent,
    ) {}

    /**
     * How many characters the text holds.
     */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * LVGL keeps no glyph ids: it reads the text.
     */
    public function glyphs(): int
    {
        return 0;
    }

    public function glyphStride(): int
    {
        return 0;
    }

    /**
     * LVGL keeps no placements: it places each glyph as it draws.
     */
    public function positions(): int
    {
        return 0;
    }

    public function positionStride(): int
    {
        return 0;
    }

    public function placement(): int
    {
        return 0;
    }

    public function size(): float
    {
        return $this->size;
    }

    public function font(): FontSource
    {
        return $this->font;
    }

    public function library(): string
    {
        return 'lvgl';
    }

    public function text(): string
    {
        return $this->text;
    }

    public function outline(): ?Path
    {
        return null;
    }

    /**
     * How far the line moves along its baseline, in pixels at its size.
     */
    public function advance(): float
    {
        return $this->advance;
    }

    /**
     * How far the font rises above the baseline, in pixels at its size.
     */
    public function ascent(): float
    {
        return $this->ascent;
    }

    /**
     * How far the font drops below the baseline, in pixels at its size.
     */
    public function descent(): float
    {
        return $this->descent;
    }
}
