<?php

namespace Jovian\Graphics\LVGL\Painting;

use WeakMap;
use lv_obj_t;
use lv_area_t;
use lv_layer_t;
use lv_draw_buf_t;
use lv_vector_path_t;
use lv_draw_vector_dsc_t;
use Surface\Fonts\FontLoading;
use Surface\Painting\Painter;
use Surface\Contracts\Fonts\SetParagraph;
use Jovian\Graphics\LVGL\Fonts\LVGLFontFace;
use Jovian\Graphics\LVGL\Fonts\LVGLFontsAPI;
use Surface\Contracts\Painting\DashSupport;
use Surface\Painting\Concerns\TracksDrawingState;
use Surface\Painting\Concerns\PaintsThroughSecondTarget;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\Stroke;
use Surface\Contracts\Drawing\Commands\FillRule;
use Surface\Contracts\Drawing\Commands\GlyphRun;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\ColorStop;
use Surface\Contracts\Drawing\Commands\ImageFilter;
use Surface\Contracts\Drawing\Commands\ImagePattern;
use Surface\Contracts\Drawing\Commands\LinearGradient;
use Surface\Contracts\Drawing\Commands\RadialGradient;

/**
 * Paints through LVGL's software renderer onto a canvas over the target's memory.
 *
 * Every target this painter draws into (the frame's canvas, a layer, a path clip's second target)
 * is the size of the frame and sits at its origin, so one clip in pixels serves them all: before
 * each draw the painter sets the layer's clip area (`lv_layer_t::$_clip_area`) to the current clip
 * bounds, which LVGL copies into the draw and its vector scissor, and draws straight into the layer.
 *
 * A mask, and a pattern on a stroke, go through LVGL's own layer mask: the shape that decides
 * coverage is drawn into a canvas, its alpha is drawn into an A8 buffer, the source is drawn into a
 * child layer, and `lv_draw_layer()` composites the child through that A8 buffer
 * (`bitmap_mask_src`).
 *
 * An image pattern is tiled by the painter over the clip mapped back into the pattern, and no
 * further: LVGL's vector image fill draws one image. PAD extends the image's edge pixels, REPEAT
 * repeats it, and REFLECT repeats a tile of four mirrored copies.
 */
class LVGLPainter extends Painter
{
    use TracksDrawingState;
    use PaintsThroughSecondTarget;

    private ?lv_draw_buf_t $draw_buf = null;

    private ?LVGLFontsAPI $fonts = null;

    private ?lv_obj_t $canvas = null;

    private bool $owns_buf = false;

    private ?lv_layer_t $root_layer = null;

    /** @var list<array{layer: lv_layer_t, canvas: lv_obj_t, buf: lv_draw_buf_t, opacity: float, blend: BlendMode}> */
    private array $layer_stack = [];

    private bool $logged_focal_point = false;

    /** @var array<string, bool> */
    private array $logged_masked_blends = [];

    /** @var list<lv_obj_t> */
    private array $frame_temp_canvases = [];

    /** @var list<lv_draw_buf_t> */
    private array $frame_temp_bufs = [];

    /** @var list<lv_draw_buf_t> */
    private array $frame_temp_views = [];

    /**
     * Tiled pattern buffers made this frame, by pattern and the rectangle they cover.
     *
     * @var WeakMap<ImagePattern, array<string, array{buf: lv_draw_buf_t, x: int, y: int}>>
     */
    private WeakMap $frame_tiles;

    /**
     * Reflected tiles (the image four times, mirrored across each axis) made this frame, by image.
     *
     * @var WeakMap<Image, lv_draw_buf_t>
     */
    private WeakMap $frame_reflections;

    /**
     * The clip of the draw being made, in whole pixels: x1, y1, x2, y2, inclusive.
     *
     * @var array{0: int, 1: int, 2: int, 3: int}
     */
    private array $clip_box = [0, 0, 0, 0];

    private function api(): LVGLPaintingAPI
    {
        /** @var LVGLPaintingAPI $api */
        $api = $this->bridge->api();

        return $api;
    }

    /**
     * The calls that measure text in an LVGL font.
     */
    private function fonts(): LVGLFontsAPI
    {
        return $this->fonts ??= new LVGLFontsAPI();
    }

    private function activeLayer(): lv_layer_t
    {
        $second = $this->activeSecondTarget();

        if (!is_null($second)) {
            return $second['layer'];
        }

        if (!empty($this->layer_stack)) {
            return $this->layer_stack[count($this->layer_stack) - 1]['layer'];
        }

        return $this->root_layer;
    }

    /**
     * The active layer with its clip area set to the current clip bounds, or null when the clips
     * leave nothing to draw.
     */
    private function clippedLayer(): ?lv_layer_t
    {
        $geometry = $this->geometry();
        $clip = $this->trackedClipBounds();
        $x1 = max(0, (int) floor($clip->x));
        $y1 = max(0, (int) floor($clip->y));
        $x2 = min($geometry->width - 1, (int) ceil($clip->x + $clip->width) - 1);
        $y2 = min($geometry->height - 1, (int) ceil($clip->y + $clip->height) - 1);

        if ($clip->width <= 0.0 || $clip->height <= 0.0 || $x2 < $x1 || $y2 < $y1) {
            return null;
        }

        $this->clip_box = [$x1, $y1, $x2, $y2];
        $layer = $this->activeLayer();
        $this->api()->setClipArea($layer, $x1, $y1, $x2, $y2);

        return $layer;
    }

    protected function supportedBlendModes(): array
    {
        return [
            BlendMode::NORMAL,
            BlendMode::MULTIPLY,
            BlendMode::SCREEN,
            BlendMode::ADD,
        ];
    }

    /**
     * `lv_draw_vector_dsc_set_stroke_dash()` takes a pattern and its count, and no offset, so a
     * shifted dash pattern reaches this painter already cut into the path.
     */
    protected function dashes(): DashSupport
    {
        return DashSupport::NO_OFFSET;
    }

    protected function supportedImageFormats(): array
    {
        return [PixelFormat::ARGB8888];
    }

    protected function resetCaches(): void
    {
        parent::resetCaches();
        $this->frame_tiles = new WeakMap();
        $this->frame_reflections = new WeakMap();
    }

    protected function allocateTarget(SurfaceGeometry $geometry, ?PixelMemory $into): ?PixelMemory
    {
        $api = $this->api();

        if (!is_null($into)) {
            $buf = $api->initDrawBufOver(
                $geometry->width,
                $geometry->height,
                LV_COLOR_FORMAT_ARGB8888,
                $into->pitch,
                $into->address,
            );
            $owns = false;
            $stride = $into->pitch;
        } else {
            $buf = $api->createDrawBuf($geometry->width, $geometry->height, LV_COLOR_FORMAT_ARGB8888);
            $owns = true;
            $stride = $api->drawBufStride($geometry->width, LV_COLOR_FORMAT_ARGB8888);
        }

        if (is_null($buf)) {
            return null;
        }

        $address = $api->drawBufAddress($buf);

        if ($address === 0) {
            if ($owns) {
                $api->destroyDrawBuf($buf);
            }

            return null;
        }

        $canvas = $api->createCanvas($buf);

        if (!is_null($this->canvas)) {
            $api->deleteObj($this->canvas);
        }

        if (!is_null($this->draw_buf) && $this->owns_buf) {
            $api->destroyDrawBuf($this->draw_buf);
        }

        $this->draw_buf = $buf;
        $this->canvas = $canvas;
        $this->owns_buf = $owns;

        return new PixelMemory($address, $stride);
    }

    protected function releasePreviousTarget(): void
    {
        // Replaced in allocateTarget() before creating the new canvas.
    }

    protected function freeTarget(): void
    {
        $this->resetSecondTargets();
        $api = $this->api();

        if (!is_null($this->canvas)) {
            $api->deleteObj($this->canvas);
            $this->canvas = null;
        }

        if (!is_null($this->draw_buf) && $this->owns_buf) {
            $api->destroyDrawBuf($this->draw_buf);
        }

        $this->cleanupFrameTemps();
        $this->draw_buf = null;
        $this->owns_buf = false;
        $this->root_layer = null;
        $this->layer_stack = [];
    }

    protected function beginFrame(Matrix $base, array $changed_points, array $changed_pixels): bool
    {
        $this->resetSecondTargets();
        $api = $this->api();
        $this->layer_stack = [];

        if (empty($changed_points)) {
            $api->clearDrawBuf($this->draw_buf);
            $this->resetDrawingState($base);
        } else {
            $bbox = $this->boundingBox($changed_pixels);

            if (!is_null($bbox)) {
                $api->clearDrawBuf(
                    $this->draw_buf,
                    (int) $bbox->x,
                    (int) $bbox->y,
                    (int) ($bbox->x + $bbox->width - 1),
                    (int) ($bbox->y + $bbox->height - 1),
                );
                $this->resetDrawingState($base, $bbox);
            } else {
                $this->resetDrawingState($base);
            }
        }

        $this->root_layer = $api->beginCanvasLayer($this->canvas);

        return true;
    }

    protected function endFrame(): bool
    {
        $this->finishSecondTargets();

        while (!empty($this->layer_stack)) {
            $this->drawEndLayer();
        }

        $api = $this->api();

        if (!is_null($this->root_layer)) {
            $api->finishCanvasLayer($this->canvas, $this->root_layer);
            $this->root_layer = null;
        }

        $this->cleanupFrameTemps();
        $this->layer_stack = [];

        return true;
    }

    private function cleanupFrameTemps(): void
    {
        $api = $this->api();

        foreach ($this->frame_temp_canvases as $canvas) {
            $api->deleteObj($canvas);
        }

        foreach ($this->frame_temp_bufs as $buf) {
            $api->destroyDrawBuf($buf);
        }

        $this->frame_temp_canvases = [];
        $this->frame_temp_bufs = [];
        $this->frame_temp_views = [];
        $this->frame_tiles = new WeakMap();
        $this->frame_reflections = new WeakMap();
    }

    protected function resolveRepainted(SurfaceGeometry $geometry, array $changed_pixels): array
    {
        $bbox = $this->boundingBox($changed_pixels);

        return is_null($bbox) ? [] : [$bbox];
    }

    protected function pathBegin(): mixed
    {
        return $this->api()->createPath();
    }

    protected function pathMoveTo(mixed $builder, float $x, float $y): void
    {
        $this->api()->pathMoveTo($builder, $x, $y);
    }

    protected function pathLineTo(mixed $builder, float $x, float $y): void
    {
        $this->api()->pathLineTo($builder, $x, $y);
    }

    protected function pathCubicTo(
        mixed $builder,
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $x,
        float $y,
    ): void {
        $this->api()->pathCubicTo($builder, $x1, $y1, $x2, $y2, $x, $y);
    }

    protected function pathClose(mixed $builder): void
    {
        $this->api()->pathClose($builder);
    }

    protected function pathFinish(mixed $builder): mixed
    {
        return $builder;
    }

    /**
     * The image as a draw buffer laid over its memory, with its size, so no size is guessed. An image
     * is premultiplied already; the flag keeps LVGL's decoder from multiplying it again, or in place.
     *
     * @return array{buf: lv_draw_buf_t, width: int, height: int}|null
     */
    protected function buildImage(Image $image): mixed
    {
        $memory = $image->memory();
        $buf = $this->api()->initDrawBufOver(
            $image->width(),
            $image->height(),
            LV_COLOR_FORMAT_ARGB8888,
            $memory->pitch,
            $memory->address,
        );

        if (is_null($buf)) {
            return null;
        }

        lv_draw_buf_set_flag($buf, LV_IMAGE_FLAGS_PREMULTIPLIED);

        return ['buf' => $buf, 'width' => $image->width(), 'height' => $image->height()];
    }

    protected function glyphLibrary(): string
    {
        return 'lvgl';
    }

    /**
     * A run LVGL set is its text, drawn in the font LVGL's font loading driver opens at the run's size in
     * whole pixels, its box as wide as LVGL measures the text and one line high; a paragraph's box is as wide
     * as the paragraph, as tall as LVGL measures its lines there, and LVGL breaks and aligns the lines in it. A run given as an outline is
     * filled as a path.
     */
    protected function buildGlyphRun(GlyphRun $run): mixed
    {
        if (is_null($run->library())) {
            return ['kind' => 'outline', 'path' => $this->resolvePath($run->outline())];
        }

        $results = ['kind' => 'none'];
        $text = $run->text();

        if ($run->count() > 0 && !is_null($text)) {
            /** @var LVGLFontFace|null $face */
            $face = FontLoading::driver('lvgl')?->load($run->font())?->native();
            $font = $face?->at((int) round($run->size()));

            if (is_null($font)) {
                $this->bridge->logFailure(
                    "Painter [{$this->name}] did not draw a glyph run: its font [{$run->font()->file}] did not open in LVGL.",
                );
            } elseif ($run instanceof SetParagraph) {
                $width = (int) floor($run->width());

                $results = [
                    'kind' => 'text',
                    'font' => $font,
                    'text' => $text,
                    'width' => $width,
                    'height' => $this->fonts()->wrappedSize($font, $text, $width)['height'],
                    'ascent' => $this->fonts()->ascent($font),
                    'flag' => LV_TEXT_FLAG_NONE,
                    'align' => $this->fonts()->textAlign($run->align()),
                ];
            } else {
                $results = [
                    'kind' => 'text',
                    'font' => $font,
                    'text' => $text,
                    'width' => $this->fonts()->textWidth($font, $text),
                    'height' => $font->line_height,
                    'ascent' => $this->fonts()->ascent($font),
                    'flag' => LV_TEXT_FLAG_EXPAND,
                    'align' => LV_TEXT_ALIGN_LEFT,
                ];
            }
        }

        return $results;
    }

    /**
     * A colour drawn NORMAL fills the clip through LVGL's own fill; anything else fills the clip
     * mapped back into user space, so a gradient or pattern keeps its own coordinates.
     */
    protected function drawPaint(mixed $source, BlendMode $blend): void
    {
        $layer = $this->clippedLayer();

        if (is_null($layer)) {
            return;
        }

        $api = $this->api();

        if (is_int($source) && $blend === BlendMode::NORMAL) {
            [$x1, $y1, $x2, $y2] = $this->clip_box;
            $api->fillArea($layer, $source, $x1, $y1, $x2, $y2);

            return;
        }

        $cover = $this->coverPath();

        if (is_null($cover)) {
            return;
        }

        $this->fillPath($layer, $cover, $source, FillRule::NON_ZERO, $blend, $this->currentTransform());
        $api->deletePath($cover);
    }

    /**
     * A colour drawn NORMAL over a rectangle that lands on whole pixels goes through LVGL's own
     * fill, which covers a pixel exactly; LVGL's vector fill leaves an opaque colour at 254.
     */
    protected function drawFillRect(
        float $x,
        float $y,
        float $width,
        float $height,
        mixed $source,
        BlendMode $blend,
    ): void {
        $layer = $this->clippedLayer();

        if (is_null($layer)) {
            return;
        }

        $api = $this->api();
        $transform = $this->currentTransform();

        if (is_int($source) && $blend === BlendMode::NORMAL && $transform->keepsRectsAxisAligned()) {
            $pixels = $this->mapRect(new Rect($x, $y, $width, $height), $transform);

            if ($this->landsOnWholePixels($pixels)) {
                [$cx1, $cy1, $cx2, $cy2] = $this->clip_box;
                $x1 = max($cx1, (int) round($pixels->x));
                $y1 = max($cy1, (int) round($pixels->y));
                $x2 = min($cx2, (int) round($pixels->x + $pixels->width) - 1);
                $y2 = min($cy2, (int) round($pixels->y + $pixels->height) - 1);

                if ($x2 >= $x1 && $y2 >= $y1) {
                    $api->fillArea($layer, $source, $x1, $y1, $x2, $y2);
                }

                return;
            }
        }

        $path = $api->createPath();
        $api->pathAppendRect($path, $x, $y, $width, $height);
        $this->fillPath($layer, $path, $source, FillRule::NON_ZERO, $blend, $transform);
        $api->deletePath($path);
    }

    protected function drawFill(mixed $path, mixed $source, FillRule $rule, BlendMode $blend): void
    {
        $layer = $this->clippedLayer();

        if (!is_null($layer)) {
            $this->fillPath($layer, $path, $source, $rule, $blend, $this->currentTransform());
        }
    }

    /**
     * A colour or a gradient is LVGL's own stroke source. A pattern is filled over the clip and kept
     * only where the stroke is, through the layer mask, with the stroke drawn opaque as the mask.
     *
     * The mask stroke is drawn with two opaque white gradient stops, not a colour: LVGL hands a
     * gradient stop's alpha to its renderer as it is (`lv_draw_sw_vector.c`, `_setup_gradient()`),
     * while a solid colour's alpha is mixed with `LV_OPA_MIX2`, which turns 255 into 254
     * (`lv_color_to_tvg()`), and the masked composite would take a second step off that.
     */
    protected function drawStroke(mixed $path, mixed $stroke, mixed $source, BlendMode $blend): void
    {
        /** @var Stroke $stroke */
        $transform = $this->currentTransform();

        if ($source instanceof ImagePattern) {
            $cover = $this->coverPath();

            if (is_null($cover)) {
                return;
            }

            $opaque = new LinearGradient(0.0, 0.0, 1.0, 0.0, [new ColorStop(0.0, 0xFF << 24 | 0xFFFFFF), new ColorStop(1.0, 0xFF << 24 | 0xFFFFFF)]);

            $this->drawThroughMask(
                fn(lv_layer_t $layer) => $this->strokePath($layer, $path, $stroke, $opaque, BlendMode::NORMAL, $transform),
                fn(lv_layer_t $layer) => $this->fillPath($layer, $cover, $source, FillRule::NON_ZERO, BlendMode::NORMAL, $transform),
                $blend,
            );
            $this->api()->deletePath($cover);

            return;
        }

        $layer = $this->clippedLayer();

        if (!is_null($layer)) {
            $this->strokePath($layer, $path, $stroke, $source, $blend, $transform);
        }
    }

    protected function drawGlyphs(mixed $run, float $x, float $y, mixed $source, BlendMode $blend): void
    {
        if ($run['kind'] === 'text') {
            $this->drawText($run, $x, $y, $source, $blend);
        } elseif ($run['kind'] === 'outline') {
            $layer = $this->clippedLayer();

            if (is_null($layer)) {
                return;
            }

            $transform = $this->currentTransform()->multiply(new Matrix(1.0, 0.0, 0.0, 1.0, $x, $y));
            $this->fillPath($layer, $run['path'], $source, FillRule::NON_ZERO, $blend, $transform);
        }
    }

    /**
     * A run's text with its baseline at ($x, $y). LVGL's label draw takes a box in whole pixels, a colour and
     * no transform, so a colour drawn NORMAL under a transform that only moves it by whole pixels is drawn
     * by the label draw straight into the layer. Anything else is drawn as a mask is: the label drawn once
     * in white into a frame buffer of its own, whose coverage keeps the source where the text is, under the
     * current transform.
     *
     * @param array{kind: 'text', font: \lv_font_t, text: string, width: int, height: int, ascent: int, flag: int, align: int} $run
     */
    private function drawText(array $run, float $x, float $y, mixed $source, BlendMode $blend): void
    {
        if ($run['width'] < 1 || $run['height'] < 1) {
            return;
        }

        $top = $y - $run['ascent'];
        $t = $this->currentTransform();
        $left = $t->x0 + $x;
        $up = $t->y0 + $top;
        $moves_only = $t->xx == 1.0 && $t->yy == 1.0 && $t->xy == 0.0 && $t->yx == 0.0;

        if (is_int($source) && $blend === BlendMode::NORMAL && $moves_only && $left == round($left) && $up == round($up)) {
            $layer = $this->clippedLayer();

            if (!is_null($layer)) {
                $x1 = (int) round($left);
                $y1 = (int) round($up);
                $this->api()->drawLabel($layer, $run['font'], $run['text'], $source, $x1, $y1, $x1 + $run['width'] - 1, $y1 + $run['height'] - 1, $run['flag'], $run['align']);
            }

            return;
        }

        $api = $this->api();
        $buf = $api->createDrawBuf($run['width'], $run['height'], LV_COLOR_FORMAT_ARGB8888);
        $api->clearDrawBuf($buf);
        $canvas = $api->createCanvas($buf);
        $layer = $api->beginCanvasLayer($canvas);
        $api->drawLabel($layer, $run['font'], $run['text'], 0xFF << 24 | 0xFFFFFF, 0, 0, $run['width'] - 1, $run['height'] - 1, $run['flag'], $run['align']);
        $api->finishCanvasLayer($canvas, $layer);
        $this->frame_temp_canvases[] = $canvas;
        $this->frame_temp_bufs[] = $buf;

        $this->drawMask(['buf' => $buf, 'width' => $run['width'], 'height' => $run['height']], $x, $top, $source, $blend);
    }

    protected function drawImageNative(
        mixed $image,
        Rect $from,
        Rect $onto,
        float $opacity,
        ImageFilter $filter,
        BlendMode $blend,
    ): void {
        /** @var array{buf: lv_draw_buf_t, width: int, height: int} $image */
        $layer = $this->clippedLayer();

        if (is_null($layer)) {
            return;
        }

        $api = $this->api();
        $path = $api->createPath();
        $api->pathAppendRect($path, $onto->x, $onto->y, $onto->width, $onto->height);

        $sx = $from->width > 0.0 ? $onto->width / $from->width : 1.0;
        $sy = $from->height > 0.0 ? $onto->height / $from->height : 1.0;
        $fill_matrix = new Matrix(
            $sx,
            0.0,
            0.0,
            $sy,
            $onto->x - ($from->x * $sx),
            $onto->y - ($from->y * $sy),
        );

        $dsc = $api->createVectorDsc($layer);
        $api->setVectorBlend($dsc, $blend);
        $api->setVectorTransform($dsc, $this->currentTransform());
        $api->setVectorFillImage($dsc, $image['buf'], $opacity, $fill_matrix, false);
        $api->drawVectorPath($dsc, $path);
        $api->deleteVectorDsc($dsc);
        $api->deletePath($path);
    }

    /**
     * The source drawn over the mask's rectangle, kept where the mask is: the mask image under the
     * current transform decides coverage through the layer mask.
     *
     * A colour source fills the child layer's clip through LVGL's own fill, which covers exactly;
     * the mask is zero outside its rectangle, so the coverage is the same as filling the rectangle.
     */
    protected function drawMask(mixed $mask, float $x, float $y, mixed $source, BlendMode $blend): void
    {
        /** @var array{buf: lv_draw_buf_t, width: int, height: int} $mask */
        $api = $this->api();
        $transform = $this->currentTransform();
        $rect = $api->createPath();
        $api->pathAppendRect($rect, $x, $y, (float) $mask['width'], (float) $mask['height']);
        $placed = new Matrix(1.0, 0.0, 0.0, 1.0, $x, $y);

        $this->drawThroughMask(
            function (lv_layer_t $layer) use ($api, $rect, $mask, $placed, $transform): void {
                $dsc = $api->createVectorDsc($layer);
                $api->setVectorTransform($dsc, $transform);
                $api->setVectorFillImage($dsc, $mask['buf'], 1.0, $placed, false);
                $api->drawVectorPath($dsc, $rect);
                $api->deleteVectorDsc($dsc);
            },
            function (lv_layer_t $layer) use ($api, $rect, $source, $transform): void {
                if (is_int($source)) {
                    [$x1, $y1, $x2, $y2] = $this->clip_box;
                    $api->fillArea($layer, $source, $x1, $y1, $x2, $y2);

                    return;
                }

                $this->fillPath($layer, $rect, $source, FillRule::NON_ZERO, BlendMode::NORMAL, $transform);
            },
            $blend,
        );

        $api->deletePath($rect);
    }

    protected function drawSave(): void
    {
        $this->pushDrawingState();
        $this->recordSecondTargetSave();
    }

    protected function drawRestore(): void
    {
        $this->restoreSecondTargetsForSave();
        $this->popDrawingState();
    }

    protected function drawTransform(Matrix $matrix): void
    {
        $this->concatDrawingTransform($matrix);
    }

    protected function drawClipRect(float $x, float $y, float $width, float $height): void
    {
        $this->pushDrawingClipRect($x, $y, $width, $height);
    }

    protected function drawClipPath(mixed $path, FillRule $rule): void
    {
        $geometry = $this->geometry();
        $bounds = new Rect(0.0, 0.0, (float) $geometry->width, (float) $geometry->height);

        $this->pushPathClipTarget($bounds, ['path' => $path, 'transform' => $this->currentTransform()], $rule);
    }

    protected function drawBeginLayer(float $opacity, BlendMode $blend): void
    {
        $geometry = $this->geometry();
        $api = $this->api();
        $buf = $api->createDrawBuf($geometry->width, $geometry->height, LV_COLOR_FORMAT_ARGB8888);
        $api->clearDrawBuf($buf);
        $canvas = $api->createCanvas($buf);
        $layer = $api->beginCanvasLayer($canvas);

        $this->pushLayerDrawingState($opacity, $blend);
        $this->layer_stack[] = [
            'layer' => $layer,
            'canvas' => $canvas,
            'buf' => $buf,
            'opacity' => $opacity,
            'blend' => $blend,
        ];
    }

    /**
     * The layer is composited onto its parent through the clip of the scope around it.
     */
    protected function drawEndLayer(): void
    {
        if (empty($this->layer_stack)) {
            return;
        }

        $entry = array_pop($this->layer_stack);
        $this->popLayerDrawingState();
        $api = $this->api();
        $api->finishCanvasLayer($entry['canvas'], $entry['layer']);
        $this->frame_temp_canvases[] = $entry['canvas'];
        $this->frame_temp_bufs[] = $entry['buf'];

        $parent = $this->clippedLayer();

        if (is_null($parent)) {
            return;
        }

        $geometry = $this->geometry();
        $premul = $this->premultipliedView($entry['buf'], $geometry->width, $geometry->height);
        $api->drawPremultipliedBuf(
            $parent,
            $premul,
            0,
            0,
            $geometry->width - 1,
            $geometry->height - 1,
            $entry['opacity'],
            $entry['blend'],
        );
    }

    protected function openSecondTarget(Rect $bounds): mixed
    {
        $api = $this->api();
        $w = max(1, (int) ceil($bounds->width));
        $h = max(1, (int) ceil($bounds->height));

        $buf = $api->createDrawBuf($w, $h, LV_COLOR_FORMAT_ARGB8888);
        $api->clearDrawBuf($buf);
        $canvas = $api->createCanvas($buf);
        $layer = $api->beginCanvasLayer($canvas);

        return ['buf' => $buf, 'canvas' => $canvas, 'layer' => $layer, 'w' => $w, 'h' => $h];
    }

    /**
     * The target is drawn onto its parent as an image filling the clip path, under the clip of the
     * scope around it.
     */
    protected function compositeSecondTarget(
        mixed $target,
        Rect $bounds,
        float $opacity,
        BlendMode $blend,
        mixed $clip_path,
        ?FillRule $clip_rule,
    ): void {
        $api = $this->api();
        $api->finishCanvasLayer($target['canvas'], $target['layer']);
        lv_draw_buf_set_flag($target['buf'], LV_IMAGE_FLAGS_PREMULTIPLIED);

        $parent = $this->clippedLayer();

        if (is_null($parent)) {
            return;
        }

        $dsc = $api->createVectorDsc($parent);
        $api->setVectorBlend($dsc, $blend);
        $api->setVectorFillRule($dsc, $clip_rule ?? FillRule::NON_ZERO);
        $api->setVectorTransform($dsc, $clip_path['transform']);
        $api->setVectorFillImage(
            $dsc,
            $target['buf'],
            $opacity,
            $clip_path['transform']->inverse() ?? Matrix::identity(),
            false,
        );
        $api->drawVectorPath($dsc, $clip_path['path']);
        $api->deleteVectorDsc($dsc);
    }

    protected function closeSecondTarget(mixed $target): void
    {
        $this->frame_temp_canvases[] = $target['canvas'];
        $this->frame_temp_bufs[] = $target['buf'];
    }

    /**
     * Draws $source into a child layer of the active layer and composites it through the alpha of
     * what $shape draws, using LVGL's layer mask: the shape is drawn into a canvas, its alpha into
     * an A8 buffer the size of the frame, and `lv_draw_layer()` masks the child with that buffer.
     *
     * @param callable(lv_layer_t): void $shape
     * @param callable(lv_layer_t): void $source
     */
    private function drawThroughMask(callable $shape, callable $source, BlendMode $blend): void
    {
        $layer = $this->clippedLayer();

        if (is_null($layer)) {
            return;
        }

        $api = $this->api();
        $geometry = $this->geometry();
        $w = $geometry->width;
        $h = $geometry->height;
        [$x1, $y1, $x2, $y2] = $this->clip_box;

        if (!$api->imageBlends($blend) && !isset($this->logged_masked_blends[$blend->name])) {
            $this->logged_masked_blends[$blend->name] = true;
            $this->bridge->logFailure(
                "Painter [{$this->name}] does not support blend mode [{$blend->name}] through a mask; drawing as NORMAL.",
            );
        }

        $shape_buf = $api->createDrawBuf($w, $h, LV_COLOR_FORMAT_ARGB8888);
        $api->clearDrawBuf($shape_buf);
        $shape_canvas = $api->createCanvas($shape_buf);
        $shape_layer = $api->beginCanvasLayer($shape_canvas);
        $api->setClipArea($shape_layer, $x1, $y1, $x2, $y2);
        $shape($shape_layer);
        $api->finishCanvasLayer($shape_canvas, $shape_layer);

        $alpha_buf = $api->createDrawBuf($w, $h, LV_COLOR_FORMAT_A8);
        $api->clearDrawBuf($alpha_buf);
        $alpha_canvas = $api->createCanvas($alpha_buf);
        $alpha_layer = $api->beginCanvasLayer($alpha_canvas);
        $api->drawPremultipliedBuf($alpha_layer, $shape_buf, 0, 0, $w - 1, $h - 1, 1.0, BlendMode::NORMAL);
        $api->finishCanvasLayer($alpha_canvas, $alpha_layer);

        $child = $api->createChildLayer($layer, 0, 0, $w - 1, $h - 1);

        if (!is_null($child)) {
            $api->setClipArea($child, $x1, $y1, $x2, $y2);
            $source($child);
            $api->drawLayerMasked($layer, $child, $alpha_buf, 0, 0, $w - 1, $h - 1, $blend);
        }

        $this->frame_temp_canvases[] = $shape_canvas;
        $this->frame_temp_canvases[] = $alpha_canvas;
        $this->frame_temp_bufs[] = $shape_buf;
        $this->frame_temp_bufs[] = $alpha_buf;
    }

    private function fillPath(
        lv_layer_t $layer,
        lv_vector_path_t $path,
        mixed $source,
        FillRule $rule,
        BlendMode $blend,
        Matrix $transform,
    ): void {
        $api = $this->api();
        $dsc = $api->createVectorDsc($layer);
        $api->setVectorBlend($dsc, $blend);
        $api->setVectorFillRule($dsc, $rule);
        $api->setVectorTransform($dsc, $transform);

        if ($this->applyFillSource($dsc, $source)) {
            $api->drawVectorPath($dsc, $path);
        }

        $api->deleteVectorDsc($dsc);
    }

    /**
     * @param int|LinearGradient|RadialGradient $source
     */
    private function strokePath(
        lv_layer_t $layer,
        lv_vector_path_t $path,
        Stroke $stroke,
        mixed $source,
        BlendMode $blend,
        Matrix $transform,
    ): void {
        $api = $this->api();
        $dsc = $api->createVectorDsc($layer);
        $api->setVectorBlend($dsc, $blend);
        $api->setVectorTransform($dsc, $transform);
        $api->setVectorStroke($dsc, $stroke->width, $stroke->cap, $stroke->join, $stroke->miter_limit, $stroke->dashes);

        if (is_int($source)) {
            $api->setVectorStrokeColor($dsc, $source);
        } elseif ($source instanceof LinearGradient) {
            $api->setVectorStrokeLinearGradient(
                $dsc,
                $source->x0,
                $source->y0,
                $source->x1,
                $source->y1,
                $source->spread,
                $this->stops($source),
            );
        } elseif ($source instanceof RadialGradient) {
            $this->logFocalPoint($source);
            $api->setVectorStrokeRadialGradient(
                $dsc,
                $source->cx,
                $source->cy,
                $source->radius,
                $source->spread,
                $this->stops($source),
            );
        }

        $api->drawVectorPath($dsc, $path);
        $api->deleteVectorDsc($dsc);
    }

    /**
     * Sets the fill source. False when there is nothing to fill with: a pattern whose image cannot
     * be read, or whose area is empty.
     */
    private function applyFillSource(lv_draw_vector_dsc_t $dsc, mixed $source): bool
    {
        $api = $this->api();

        if (is_int($source)) {
            $api->setVectorFillColor($dsc, $source);

            return true;
        }

        if ($source instanceof LinearGradient) {
            $api->setVectorFillLinearGradient(
                $dsc,
                $source->x0,
                $source->y0,
                $source->x1,
                $source->y1,
                $source->spread,
                $this->stops($source),
            );

            return true;
        }

        if ($source instanceof RadialGradient) {
            $this->logFocalPoint($source);
            $api->setVectorFillRadialGradient(
                $dsc,
                $source->cx,
                $source->cy,
                $source->radius,
                $source->spread,
                $this->stops($source),
            );

            return true;
        }

        if ($source instanceof ImagePattern) {
            $tiled = $this->tiledPattern($source);

            if (is_null($tiled)) {
                return false;
            }

            $placed = $source->matrix->multiply(new Matrix(1.0, 0.0, 0.0, 1.0, (float) $tiled['x'], (float) $tiled['y']));
            $api->setVectorFillImage($dsc, $tiled['buf'], 1.0, $placed, false);

            return true;
        }

        return false;
    }

    /**
     * The pattern's image laid out over the clip mapped back into the pattern, kept for the frame
     * per pattern and rectangle. The buffer's top left sits at (x, y) in pattern pixels.
     *
     * @return array{buf: lv_draw_buf_t, x: int, y: int}|null
     */
    private function tiledPattern(ImagePattern $pattern): ?array
    {
        $image = $this->resolveImage($pattern->image);
        $bounds = $this->patternBounds($pattern);

        if (is_null($image) || is_null($bounds)) {
            return null;
        }

        $iw = max(1, $image['width']);
        $ih = max(1, $image['height']);
        $x0 = (int) floor($bounds->x) - 1;
        $y0 = (int) floor($bounds->y) - 1;
        $x1 = (int) ceil($bounds->x + $bounds->width) + 1;
        $y1 = (int) ceil($bounds->y + $bounds->height) + 1;

        if ($pattern->spread === Spread::PAD) {
            $x0 = min($x0, 0);
            $y0 = min($y0, 0);
            $x1 = max($x1, $iw);
            $y1 = max($y1, $ih);
        } else {
            $period_w = $pattern->spread === Spread::REFLECT ? 2 * $iw : $iw;
            $period_h = $pattern->spread === Spread::REFLECT ? 2 * $ih : $ih;
            $x0 = intdiv($x0 - ($x0 < 0 ? $period_w - 1 : 0), $period_w) * $period_w;
            $y0 = intdiv($y0 - ($y0 < 0 ? $period_h - 1 : 0), $period_h) * $period_h;
        }

        $key = "{$x0},{$y0},{$x1},{$y1}";
        $made = $this->frame_tiles[$pattern] ?? [];

        if (isset($made[$key])) {
            return $made[$key];
        }

        $api = $this->api();
        $buf = $api->createDrawBuf($x1 - $x0, $y1 - $y0, LV_COLOR_FORMAT_ARGB8888);
        $api->clearDrawBuf($buf);

        if ($pattern->spread === Spread::PAD) {
            $this->padInto($buf, $image['buf'], $iw, $ih, -$x0, -$y0, $x1 - $x0, $y1 - $y0);
        } else {
            $tile = $pattern->spread === Spread::REFLECT
                ? $this->reflectedTile($pattern->image, $image['buf'], $iw, $ih)
                : $image['buf'];
            $tw = $pattern->spread === Spread::REFLECT ? 2 * $iw : $iw;
            $th = $pattern->spread === Spread::REFLECT ? 2 * $ih : $ih;
            $this->tileInto($buf, $tile, $tw, $th, $x1 - $x0, $y1 - $y0);
        }

        $this->frame_temp_bufs[] = $buf;
        $made[$key] = ['buf' => $buf, 'x' => $x0, 'y' => $y0];
        $this->frame_tiles[$pattern] = $made;

        return $made[$key];
    }

    private function tileInto(lv_draw_buf_t $into, lv_draw_buf_t $tile, int $tw, int $th, int $w, int $h): void
    {
        $dst = new lv_area_t();
        $src = new lv_area_t();

        for ($ty = 0; $ty < $h; $ty += $th) {
            $ch = min($th, $h - $ty);

            for ($tx = 0; $tx < $w; $tx += $tw) {
                $cw = min($tw, $w - $tx);
                lv_area_set($dst, $tx, $ty, $tx + $cw - 1, $ty + $ch - 1);
                lv_area_set($src, 0, 0, $cw - 1, $ch - 1);
                lv_draw_buf_copy($into, $dst, $tile, $src);
            }
        }
    }

    /**
     * Places the image at (ox, oy) and extends its edge pixels to the buffer's edges, doubling each
     * copied strip so a side takes a handful of copies.
     */
    private function padInto(lv_draw_buf_t $into, lv_draw_buf_t $image, int $iw, int $ih, int $ox, int $oy, int $w, int $h): void
    {
        $dst = new lv_area_t();
        $src = new lv_area_t();
        $copy = function (int $sx, int $sy, int $dx, int $dy, int $cw, int $ch, lv_draw_buf_t $from) use ($into, $dst, $src): void {
            lv_area_set($dst, $dx, $dy, $dx + $cw - 1, $dy + $ch - 1);
            lv_area_set($src, $sx, $sy, $sx + $cw - 1, $sy + $ch - 1);
            lv_draw_buf_copy($into, $dst, $from, $src);
        };

        $copy(0, 0, $ox, $oy, $iw, $ih, $image);

        for ($done = 0; $done < $ox;) {
            $n = max(1, min($done, $ox - $done));
            $from = $done === 0 ? $ox : $ox - $done;
            $copy($from, $oy, $ox - $done - $n, $oy, $n, $ih, $into);
            $done += $n;
        }

        $right = $ox + $iw;

        for ($done = 0; $right + $done < $w;) {
            $n = max(1, min($done, $w - $right - $done));
            $from = $done === 0 ? $right - 1 : $right;
            $copy($from, $oy, $right + $done, $oy, $n, $ih, $into);
            $done += $n;
        }

        for ($done = 0; $done < $oy;) {
            $n = max(1, min($done, $oy - $done));
            $from = $done === 0 ? $oy : $oy - $done;
            $copy(0, $from, 0, $oy - $done - $n, $w, $n, $into);
            $done += $n;
        }

        $bottom = $oy + $ih;

        for ($done = 0; $bottom + $done < $h;) {
            $n = max(1, min($done, $h - $bottom - $done));
            $from = $done === 0 ? $bottom - 1 : $bottom;
            $copy(0, $from, 0, $bottom + $done, $w, $n, $into);
            $done += $n;
        }
    }

    /**
     * The image four times in a tile twice its size, mirrored across each axis, drawn by LVGL and
     * kept for the frame per image.
     */
    private function reflectedTile(Image $image, lv_draw_buf_t $buf, int $iw, int $ih): lv_draw_buf_t
    {
        if (isset($this->frame_reflections[$image])) {
            return $this->frame_reflections[$image];
        }

        $api = $this->api();
        $tile = $api->createDrawBuf(2 * $iw, 2 * $ih, LV_COLOR_FORMAT_ARGB8888);
        $api->clearDrawBuf($tile);
        $canvas = $api->createCanvas($tile);
        $layer = $api->beginCanvasLayer($canvas);
        $quarters = [
            [new Matrix(1.0, 0.0, 0.0, 1.0, 0.0, 0.0), 0, 0],
            [new Matrix(-1.0, 0.0, 0.0, 1.0, (float) (2 * $iw), 0.0), $iw, 0],
            [new Matrix(1.0, 0.0, 0.0, -1.0, 0.0, (float) (2 * $ih)), 0, $ih],
            [new Matrix(-1.0, 0.0, 0.0, -1.0, (float) (2 * $iw), (float) (2 * $ih)), $iw, $ih],
        ];

        foreach ($quarters as [$mirror, $qx, $qy]) {
            $path = $api->createPath();
            $api->pathAppendRect($path, (float) $qx, (float) $qy, (float) $iw, (float) $ih);
            $dsc = $api->createVectorDsc($layer);
            $api->setVectorRawBlend($dsc, LV_VECTOR_BLEND_NONE);
            $api->setVectorTransform($dsc, Matrix::identity());
            $api->setVectorFillImage($dsc, $buf, 1.0, $mirror, false);
            $api->drawVectorPath($dsc, $path);
            $api->deleteVectorDsc($dsc);
            $api->deletePath($path);
        }

        $api->finishCanvasLayer($canvas, $layer);
        $this->frame_temp_canvases[] = $canvas;
        $this->frame_temp_bufs[] = $tile;
        $this->frame_reflections[$image] = $tile;

        return $tile;
    }

    /**
     * The current clip bounds as a polygon in user space, for a fill that must cover the clip.
     */
    private function coverPath(): ?lv_vector_path_t
    {
        $inverse = $this->currentTransform()->inverse();

        if (is_null($inverse)) {
            return null;
        }

        [$x1, $y1, $x2, $y2] = $this->clip_box;
        $corners = [[$x1, $y1], [$x2 + 1, $y1], [$x2 + 1, $y2 + 1], [$x1, $y2 + 1]];

        return $this->api()->polygonPath(array_map(
            fn(array $corner) => $inverse->apply((float) $corner[0], (float) $corner[1]),
            $corners,
        ));
    }

    private function premultipliedView(lv_draw_buf_t $buf, int $w, int $h): lv_draw_buf_t
    {
        $api = $this->api();
        $view = $api->initDrawBufOver(
            $w,
            $h,
            LV_COLOR_FORMAT_ARGB8888_PREMULTIPLIED,
            $api->drawBufStride($w, LV_COLOR_FORMAT_ARGB8888),
            $api->drawBufAddress($buf),
        );
        $this->frame_temp_views[] = $view;

        return $view;
    }

    /**
     * @return list<array{offset: float, color: int}>
     */
    private function stops(LinearGradient|RadialGradient $gradient): array
    {
        return array_map(fn($s) => ['offset' => $s->offset, 'color' => $s->color], $gradient->stops);
    }

    private function logFocalPoint(RadialGradient $source): void
    {
        if (($source->fx != $source->cx || $source->fy != $source->cy) && !$this->logged_focal_point) {
            $this->logged_focal_point = true;
            $this->bridge->logFailure(
                "Painter [{$this->name}] does not support off-center radial gradient focal points; centering at ({$source->cx}, {$source->cy}).",
            );
        }
    }

    private function landsOnWholePixels(Rect $rect): bool
    {
        foreach ([$rect->x, $rect->y, $rect->x + $rect->width, $rect->y + $rect->height] as $edge) {
            if (abs($edge - round($edge)) > 1e-6) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<Rect> $rects
     */
    private function boundingBox(array $rects): ?Rect
    {
        if (empty($rects)) {
            return null;
        }

        $x0 = $rects[0]->x;
        $y0 = $rects[0]->y;
        $x1 = $rects[0]->x + $rects[0]->width;
        $y1 = $rects[0]->y + $rects[0]->height;

        foreach ($rects as $rect) {
            $x0 = min($x0, $rect->x);
            $y0 = min($y0, $rect->y);
            $x1 = max($x1, $rect->x + $rect->width);
            $y1 = max($y1, $rect->y + $rect->height);
        }

        return new Rect($x0, $y0, $x1 - $x0, $y1 - $y0);
    }
}
