<?php

namespace Jovian\Graphics\LVGL\Painting;

use lv_obj_t;
use lv_font_t;
use lv_area_t;
use lv_layer_t;
use lv_fpoint_t;
use lv_matrix_t;
use lv_display_t;
use lv_draw_buf_t;
use lv_grad_stop_t;
use lv_vector_path_t;
use lv_draw_fill_dsc_t;
use lv_draw_image_dsc_t;
use lv_draw_label_dsc_t;
use lv_draw_vector_dsc_t;
use Surface\Painting\PaintingAPI;
use Jovian\Graphics\LVGL\LVGLLibraryHold;
use Surface\Contracts\Drawing\Commands\Matrix;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\FillRule;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Contracts\Drawing\Commands\StrokeCap;
use Surface\Contracts\Drawing\Commands\StrokeJoin;

/**
 * Holds every ext-lvgl call and reuses value structs across calls.
 */
class LVGLPaintingAPI extends PaintingAPI
{
    private ?lv_fpoint_t $p1 = null;

    private ?lv_fpoint_t $p2 = null;

    private ?lv_fpoint_t $p3 = null;

    private ?lv_matrix_t $matrix = null;

    private ?lv_area_t $area = null;

    public function available(): bool
    {
        return extension_loaded('lvgl');
    }

    private function initStructs(): void
    {
        if (is_null($this->p1)) {
            $this->p1 = new lv_fpoint_t();
            $this->p2 = new lv_fpoint_t();
            $this->p3 = new lv_fpoint_t();
            $this->matrix = new lv_matrix_t();
            $this->area = new lv_area_t();
        }
    }

    public function initLibrary(): lv_display_t
    {
        $this->initStructs();

        return LVGLLibraryHold::take();
    }

    public function deinitLibrary(): void
    {
        LVGLLibraryHold::drop();
    }

    public function createDrawBuf(int $width, int $height, int $cf = LV_COLOR_FORMAT_ARGB8888): ?lv_draw_buf_t
    {
        return lv_draw_buf_create($width, $height, $cf, 0);
    }

    public function initDrawBufOver(int $width, int $height, int $cf, int $stride, int $address): ?lv_draw_buf_t
    {
        $buf = null;

        if (lv_draw_buf_init($buf, $width, $height, $cf, $stride, $address, $stride * $height) !== LV_RESULT_OK) {
            return null;
        }

        return $buf;
    }

    public function drawBufAddress(lv_draw_buf_t $buf): int
    {
        return lv_draw_buf_goto_xy($buf, 0, 0);
    }

    public function drawBufStride(int $width, int $cf = LV_COLOR_FORMAT_ARGB8888): int
    {
        return lv_draw_buf_width_to_stride($width, $cf);
    }

    public function clearDrawBuf(lv_draw_buf_t $buf, ?int $x1 = null, ?int $y1 = null, ?int $x2 = null, ?int $y2 = null): void
    {
        $this->initStructs();

        if (is_null($x1)) {
            lv_draw_buf_clear($buf, null);

            return;
        }

        lv_area_set($this->area, $x1, $y1, $x2, $y2);
        lv_draw_buf_clear($buf, $this->area);
    }

    public function destroyDrawBuf(lv_draw_buf_t $buf): void
    {
        lv_draw_buf_destroy($buf);
    }

    public function createCanvas(lv_draw_buf_t $buf): lv_obj_t
    {
        $canvas = lv_canvas_create(lv_screen_active());
        lv_canvas_set_draw_buf($canvas, $buf);

        return $canvas;
    }

    public function deleteObj(lv_obj_t $obj): void
    {
        lv_obj_delete($obj);
    }

    public function beginCanvasLayer(lv_obj_t $canvas): lv_layer_t
    {
        $layer = null;
        lv_canvas_init_layer($canvas, $layer);

        return $layer;
    }

    public function finishCanvasLayer(lv_obj_t $canvas, lv_layer_t $layer): void
    {
        lv_canvas_finish_layer($canvas, $layer);
    }

    public function createChildLayer(lv_layer_t $parent, int $x1, int $y1, int $x2, int $y2): ?lv_layer_t
    {
        $this->initStructs();
        lv_area_set($this->area, $x1, $y1, $x2, $y2);

        return lv_draw_layer_create($parent, LV_COLOR_FORMAT_ARGB8888, $this->area);
    }

    /**
     * Sets the clip LVGL copies into each draw added to the layer next (`lv_layer_t::$_clip_area`).
     */
    public function setClipArea(lv_layer_t $layer, int $x1, int $y1, int $x2, int $y2): void
    {
        $this->initStructs();
        lv_area_set($this->area, $x1, $y1, $x2, $y2);
        $layer->_clip_area = $this->area;
    }

    /**
     * Fills whole pixels with a colour through LVGL's own fill, which covers exactly.
     */
    public function fillArea(lv_layer_t $layer, int $argb, int $x1, int $y1, int $x2, int $y2): void
    {
        $this->initStructs();
        $fill = new lv_draw_fill_dsc_t();
        lv_draw_fill_dsc_init($fill);
        $fill->color = lv_color_make(($argb >> 16) & 0xFF, ($argb >> 8) & 0xFF, $argb & 0xFF);
        $fill->opa = ($argb >> 24) & 0xFF;
        lv_area_set($this->area, $x1, $y1, $x2, $y2);
        lv_draw_fill($layer, $fill, $this->area);
    }

    /**
     * Draws the UTF-8 $text in $font with LVGL's label draw, its box from ($x1, $y1) to ($x2, $y2) in whole
     * pixels, in a colour; LVGL copies the text into the draw task. With LV_TEXT_FLAG_EXPAND, $flag keeps
     * the text on one line; with LV_TEXT_FLAG_NONE, LVGL breaks it into lines as wide as the box, each set
     * across it as $align, an LV_TEXT_ALIGN_* value, says.
     */
    public function drawLabel(
        lv_layer_t $layer,
        lv_font_t $font,
        string $text,
        int $argb,
        int $x1,
        int $y1,
        int $x2,
        int $y2,
        int $flag = LV_TEXT_FLAG_EXPAND,
        int $align = LV_TEXT_ALIGN_LEFT,
    ): void {
        $this->initStructs();
        $dsc = new lv_draw_label_dsc_t();
        lv_draw_label_dsc_init($dsc);
        $dsc->text = $text;
        $dsc->text_local = 1;
        $dsc->font = $font;
        $dsc->color = lv_color_make(($argb >> 16) & 0xFF, ($argb >> 8) & 0xFF, $argb & 0xFF);
        $dsc->opa = ($argb >> 24) & 0xFF;
        $dsc->flag = $flag;
        $dsc->align = $align;
        lv_area_set($this->area, $x1, $y1, $x2, $y2);
        lv_draw_label($layer, $dsc, $this->area);
    }

    /**
     * Draws a child layer onto its parent through an A8 mask the size of the layer, with the
     * image blend modes LVGL has.
     */
    public function drawLayerMasked(
        lv_layer_t $parent,
        lv_layer_t $child,
        lv_draw_buf_t $mask,
        int $x1,
        int $y1,
        int $x2,
        int $y2,
        BlendMode $blend,
    ): void {
        $this->initStructs();
        $dsc = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($dsc);
        $dsc->src = $child;
        $dsc->bitmap_mask_src = $mask;
        $dsc->opa = LV_OPA_COVER;
        $dsc->blend_mode = $this->imageBlend($blend);
        lv_area_set($this->area, $x1, $y1, $x2, $y2);
        lv_draw_layer($parent, $dsc, $this->area);
    }

    /**
     * Whether LVGL's image draw has this blend mode; one it lacks draws as NORMAL.
     */
    public function imageBlends(BlendMode $blend): bool
    {
        return in_array($blend, [BlendMode::NORMAL, BlendMode::MULTIPLY, BlendMode::ADD], true);
    }

    private function imageBlend(BlendMode $blend): int
    {
        return match ($blend) {
            BlendMode::MULTIPLY => LV_BLEND_MODE_MULTIPLY,
            BlendMode::ADD => LV_BLEND_MODE_ADDITIVE,
            default => LV_BLEND_MODE_NORMAL,
        };
    }

    /**
     * @param list<array{0: float, 1: float}> $points
     */
    public function polygonPath(array $points): lv_vector_path_t
    {
        $path = $this->createPath();
        $this->pathMoveTo($path, $points[0][0], $points[0][1]);

        foreach (array_slice($points, 1) as [$x, $y]) {
            $this->pathLineTo($path, $x, $y);
        }

        $this->pathClose($path);

        return $path;
    }

    public function drawPremultipliedBuf(
        lv_layer_t $parent,
        lv_draw_buf_t $premul_buf,
        int $x1,
        int $y1,
        int $x2,
        int $y2,
        float $opacity,
        BlendMode $blend,
    ): void {
        $this->initStructs();
        $dsc = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($dsc);
        $dsc->src = $premul_buf;
        $dsc->opa = (int) round(max(0.0, min(1.0, $opacity)) * 255.0);
        $dsc->blend_mode = $this->imageBlend($blend);
        lv_area_set($this->area, $x1, $y1, $x2, $y2);
        lv_draw_image($parent, $dsc, $this->area);
    }

    public function createPath(): lv_vector_path_t
    {
        return lv_vector_path_create(LV_VECTOR_PATH_QUALITY_HIGH);
    }

    public function pathMoveTo(lv_vector_path_t $path, float $x, float $y): void
    {
        $this->initStructs();
        $this->p1->x = $x;
        $this->p1->y = $y;
        lv_vector_path_move_to($path, $this->p1);
    }

    public function pathLineTo(lv_vector_path_t $path, float $x, float $y): void
    {
        $this->initStructs();
        $this->p1->x = $x;
        $this->p1->y = $y;
        lv_vector_path_line_to($path, $this->p1);
    }

    public function pathCubicTo(
        lv_vector_path_t $path,
        float $x1,
        float $y1,
        float $x2,
        float $y2,
        float $x,
        float $y,
    ): void {
        $this->initStructs();
        $this->p1->x = $x1;
        $this->p1->y = $y1;
        $this->p2->x = $x2;
        $this->p2->y = $y2;
        $this->p3->x = $x;
        $this->p3->y = $y;
        lv_vector_path_cubic_to($path, $this->p1, $this->p2, $this->p3);
    }

    public function pathClose(lv_vector_path_t $path): void
    {
        lv_vector_path_close($path);
    }

    public function pathAppendRect(lv_vector_path_t $path, float $x, float $y, float $w, float $h): void
    {
        lv_vector_path_append_rectangle($path, $x, $y, $w, $h, 0.0, 0.0);
    }

    public function deletePath(lv_vector_path_t $path): void
    {
        lv_vector_path_delete($path);
    }

    public function createVectorDsc(lv_layer_t $layer): lv_draw_vector_dsc_t
    {
        return lv_draw_vector_dsc_create($layer);
    }

    public function deleteVectorDsc(lv_draw_vector_dsc_t $dsc): void
    {
        lv_draw_vector_dsc_delete($dsc);
    }

    public function setVectorTransform(lv_draw_vector_dsc_t $dsc, Matrix $matrix): void
    {
        $this->initStructs();
        $this->matrix->m = [
            $matrix->xx,
            $matrix->xy,
            $matrix->x0,
            $matrix->yx,
            $matrix->yy,
            $matrix->y0,
            0.0,
            0.0,
            1.0,
        ];
        lv_draw_vector_dsc_set_transform($dsc, $this->matrix);
    }

    public function setVectorBlend(lv_draw_vector_dsc_t $dsc, BlendMode $blend): void
    {
        lv_draw_vector_dsc_set_blend_mode($dsc, match ($blend) {
            BlendMode::MULTIPLY => LV_VECTOR_BLEND_MULTIPLY,
            BlendMode::SCREEN => LV_VECTOR_BLEND_SCREEN,
            BlendMode::ADD => LV_VECTOR_BLEND_ADDITIVE,
            default => LV_VECTOR_BLEND_SRC_OVER,
        });
    }

    public function setVectorRawBlend(lv_draw_vector_dsc_t $dsc, int $blend): void
    {
        lv_draw_vector_dsc_set_blend_mode($dsc, $blend);
    }

    public function setVectorFillRule(lv_draw_vector_dsc_t $dsc, FillRule $rule): void
    {
        lv_draw_vector_dsc_set_fill_rule(
            $dsc,
            $rule === FillRule::EVEN_ODD ? LV_VECTOR_FILL_EVENODD : LV_VECTOR_FILL_NONZERO,
        );
    }

    public function setVectorFillColor(lv_draw_vector_dsc_t $dsc, int $argb): void
    {
        $a = ($argb >> 24) & 0xFF;
        $r = ($argb >> 16) & 0xFF;
        $g = ($argb >> 8) & 0xFF;
        $b = $argb & 0xFF;
        lv_draw_vector_dsc_set_fill_color($dsc, lv_color_make($r, $g, $b));
        lv_draw_vector_dsc_set_fill_opa($dsc, $a);
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     */
    public function setVectorFillLinearGradient(
        lv_draw_vector_dsc_t $dsc,
        float $x0,
        float $y0,
        float $x1,
        float $y1,
        Spread $spread,
        array $stops,
    ): void {
        lv_draw_vector_dsc_set_fill_units($dsc, LV_VECTOR_FILL_UNITS_USER_SPACE_ON_USE);
        lv_draw_vector_dsc_set_fill_linear_gradient($dsc, $x0, $y0, $x1, $y1);
        lv_draw_vector_dsc_set_fill_gradient_spread($dsc, $this->spread($spread));
        $lv_stops = $this->buildStops($stops);
        lv_draw_vector_dsc_set_fill_gradient_color_stops($dsc, $lv_stops, count($lv_stops));
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     */
    public function setVectorFillRadialGradient(
        lv_draw_vector_dsc_t $dsc,
        float $cx,
        float $cy,
        float $radius,
        Spread $spread,
        array $stops,
    ): void {
        lv_draw_vector_dsc_set_fill_units($dsc, LV_VECTOR_FILL_UNITS_USER_SPACE_ON_USE);
        lv_draw_vector_dsc_set_fill_radial_gradient($dsc, $cx, $cy, $radius);
        lv_draw_vector_dsc_set_fill_gradient_spread($dsc, $this->spread($spread));
        $lv_stops = $this->buildStops($stops);
        lv_draw_vector_dsc_set_fill_gradient_color_stops($dsc, $lv_stops, count($lv_stops));
    }

    public function setVectorFillImage(
        lv_draw_vector_dsc_t $dsc,
        lv_draw_buf_t $buf,
        float $opacity,
        Matrix $matrix,
        bool $tile,
    ): void {
        $this->initStructs();
        $img = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($img);
        $img->src = $buf;
        $img->opa = (int) round(max(0.0, min(1.0, $opacity)) * 255.0);
        $img->tile = $tile ? 1 : 0;

        lv_draw_vector_dsc_set_fill_units($dsc, LV_VECTOR_FILL_UNITS_USER_SPACE_ON_USE);
        lv_draw_vector_dsc_set_fill_image($dsc, $img);
        lv_draw_vector_dsc_set_fill_opa($dsc, (int) round(max(0.0, min(1.0, $opacity)) * 255.0));

        $this->matrix->m = [
            $matrix->xx,
            $matrix->xy,
            $matrix->x0,
            $matrix->yx,
            $matrix->yy,
            $matrix->y0,
            0.0,
            0.0,
            1.0,
        ];
        lv_draw_vector_dsc_set_fill_transform($dsc, $this->matrix);
    }

    public function setVectorStrokeColor(lv_draw_vector_dsc_t $dsc, int $argb): void
    {
        $a = ($argb >> 24) & 0xFF;
        $r = ($argb >> 16) & 0xFF;
        $g = ($argb >> 8) & 0xFF;
        $b = $argb & 0xFF;
        lv_draw_vector_dsc_set_stroke_color($dsc, lv_color_make($r, $g, $b));
        lv_draw_vector_dsc_set_stroke_opa($dsc, $a);
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     */
    public function setVectorStrokeLinearGradient(
        lv_draw_vector_dsc_t $dsc,
        float $x0,
        float $y0,
        float $x1,
        float $y1,
        Spread $spread,
        array $stops,
    ): void {
        lv_draw_vector_dsc_set_stroke_opa($dsc, LV_OPA_COVER);
        lv_draw_vector_dsc_set_stroke_linear_gradient($dsc, $x0, $y0, $x1, $y1);
        lv_draw_vector_dsc_set_stroke_gradient_spread($dsc, $this->spread($spread));
        $lv_stops = $this->buildStops($stops);
        lv_draw_vector_dsc_set_stroke_gradient_color_stops($dsc, $lv_stops, count($lv_stops));
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     */
    public function setVectorStrokeRadialGradient(
        lv_draw_vector_dsc_t $dsc,
        float $cx,
        float $cy,
        float $radius,
        Spread $spread,
        array $stops,
    ): void {
        lv_draw_vector_dsc_set_stroke_opa($dsc, LV_OPA_COVER);
        lv_draw_vector_dsc_set_stroke_radial_gradient($dsc, $cx, $cy, $radius);
        lv_draw_vector_dsc_set_stroke_gradient_spread($dsc, $this->spread($spread));
        $lv_stops = $this->buildStops($stops);
        lv_draw_vector_dsc_set_stroke_gradient_color_stops($dsc, $lv_stops, count($lv_stops));
    }

    /**
     * The stroke's shape, with no fill. Its source is set by one of the setVectorStroke* calls.
     *
     * @param list<float> $dashes
     */
    public function setVectorStroke(
        lv_draw_vector_dsc_t $dsc,
        float $width,
        StrokeCap $cap,
        StrokeJoin $join,
        float $miter_limit,
        array $dashes,
    ): void {
        lv_draw_vector_dsc_set_fill_opa($dsc, LV_OPA_TRANSP);
        lv_draw_vector_dsc_set_stroke_width($dsc, $width);
        lv_draw_vector_dsc_set_stroke_cap($dsc, match ($cap) {
            StrokeCap::BUTT => LV_VECTOR_STROKE_CAP_BUTT,
            StrokeCap::ROUND => LV_VECTOR_STROKE_CAP_ROUND,
            StrokeCap::SQUARE => LV_VECTOR_STROKE_CAP_SQUARE,
        });
        lv_draw_vector_dsc_set_stroke_join($dsc, match ($join) {
            StrokeJoin::MITER => LV_VECTOR_STROKE_JOIN_MITER,
            StrokeJoin::ROUND => LV_VECTOR_STROKE_JOIN_ROUND,
            StrokeJoin::BEVEL => LV_VECTOR_STROKE_JOIN_BEVEL,
        });
        lv_draw_vector_dsc_set_stroke_miter_limit($dsc, (int) round($miter_limit));

        if (!empty($dashes)) {
            lv_draw_vector_dsc_set_stroke_dash($dsc, $dashes, count($dashes));
        }
    }

    public function drawVectorPath(lv_draw_vector_dsc_t $dsc, lv_vector_path_t $path): void
    {
        lv_draw_vector_dsc_add_path($dsc, $path);
        lv_draw_vector($dsc);
    }

    /**
     * @param list<array{offset: float, color: int}> $stops
     * @return list<lv_grad_stop_t>
     */
    private function buildStops(array $stops): array
    {
        $results = [];

        foreach ($stops as $stop) {
            $c = $stop['color'];
            $s = new lv_grad_stop_t();
            $s->color = lv_color_make(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF);
            $s->opa = ($c >> 24) & 0xFF;
            $s->frac = (int) round(max(0.0, min(1.0, $stop['offset'])) * 255.0);
            $results[] = $s;
        }

        return $results;
    }

    private function spread(Spread $spread): int
    {
        return match ($spread) {
            Spread::PAD => LV_VECTOR_GRADIENT_SPREAD_PAD,
            Spread::REPEAT => LV_VECTOR_GRADIENT_SPREAD_REPEAT,
            Spread::REFLECT => LV_VECTOR_GRADIENT_SPREAD_REFLECT,
        };
    }
}
