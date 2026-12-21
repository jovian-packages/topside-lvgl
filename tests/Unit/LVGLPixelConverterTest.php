<?php

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Muxing\MuxingStep;
use Surface\Muxing\PixelMuxingRouter;
use Surface\Muxing\MuxingServiceProvider;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Jovian\Graphics\LVGL\Providers\LVGLServiceProvider;

/*
 * No window is opened: the painted frame and the converted one are memory from ext-posi.
 */

/**
 * The one step the router finds between two formats with this package's driver named in config.
 */
function lvglStep(PixelFormat $from, PixelFormat $to): MuxingStep
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository(['muxing' => ['drivers' => ['lvgl'], 'routes' => []]]));
    (new MuxingServiceProvider($app))->register();
    (new LVGLServiceProvider($app))->register();

    $route = $app->get(PixelMuxingRouter::class)->route($from, $to);

    expect($route?->steps)->toHaveCount(1)
        ->and($route->steps[0]->driver)->toBe('lvgl');

    return $route->steps[0];
}

it('puts the high byte first in a whole RGB565 frame, then only in the rectangle the next frame changed', function () {
    $step = lvglStep(PixelFormat::RGB565, PixelFormat::RGB565_BE);
    $size = new SurfaceGeometry(4, 3, 1.0, PixelFormat::RGB565_BE);
    $memory = new PixelMemory(posi_mem_alloc(4 * 3 * 2), 4 * 2);
    $row = fn (int $y): string => bin2hex(posi_mem_read($memory->address, 8, $y * 8));

    // Red, green, blue and a mixed color.
    posi_mem_write($memory->address, str_repeat(pack('v*', 0xF800, 0x07E0, 0x001F, 0x3353), 3));

    expect($step->converter->convert($step->conversion, $size, $memory, $memory, new Rect(0.0, 0.0, 4.0, 3.0)))->toBeTrue()
        ->and($row(0))->toBe('f80007e0001f3353')
        ->and($row(1))->toBe('f80007e0001f3353')
        ->and($row(2))->toBe('f80007e0001f3353');

    // The step before this one has written two pixels of two rows afresh.
    foreach ([1, 2] as $y) {
        posi_mem_write($memory->address, pack('v*', 0x3353, 0xF800), $y * 8 + 2);
    }

    expect($step->converter->convert($step->conversion, $size, $memory, $memory, new Rect(1.0, 1.0, 2.0, 2.0)))->toBeTrue()
        ->and($row(0))->toBe('f80007e0001f3353')
        ->and($row(1))->toBe('f8003353f8003353')
        ->and($row(2))->toBe('f8003353f8003353');

    $step->converter->release();
    posi_mem_free($memory->address);
});

it('turns a whole painted frame into one-bit pages, then only the page the next frame changed', function () {
    $step = lvglStep(PixelFormat::ARGB8888, PixelFormat::R1_PAGES);
    $size = new SurfaceGeometry(128, 64, 1.0, PixelFormat::R1_PAGES);
    $pitch = $step->converter->pitch($step->conversion, 128);
    $source = new PixelMemory(posi_mem_alloc(128 * 64 * 4), 128 * 4);
    $target = new PixelMemory(posi_mem_alloc($pitch * 8), $pitch);

    $paint = function (array $pixels) use ($source): void {
        $frame = array_fill(0, 128 * 64, 0xFF000000);

        foreach ($pixels as [$x, $y, $argb]) {
            $frame[$y * 128 + $x] = $argb;
        }

        posi_mem_write($source->address, pack('V*', ...$frame));
    };

    // Every byte of the pages that is lit, by page and column.
    $lit = fn (): array => array_map(ord(...), array_filter(
        str_split(posi_mem_read($target->address, $pitch * 8)),
        fn (string $byte) => $byte !== "\0",
    ));

    // White in the corners and at (3, 1) and (9, 10); a light gray is lit and a dark one is not.
    $paint([
        [0, 0, 0xFFFFFFFF], [127, 63, 0xFFFFFFFF], [3, 1, 0xFFFFFFFF], [9, 10, 0xFFFFFFFF],
        [20, 0, 0xFFC0C0C0], [21, 0, 0xFF404040],
    ]);

    expect($pitch)->toBe(128)
        ->and($step->converter->convert($step->conversion, $size, $source, $target, new Rect(0.0, 0.0, 128.0, 64.0)))->toBeTrue()
        ->and($lit())->toBe([0 => 0x01, 3 => 0x02, 20 => 0x01, 128 + 9 => 0x04, 7 * 128 + 127 => 0x80]);

    // The next frame moves the pixel in the second page, and says only that page's rows changed.
    $paint([[40, 15, 0xFFFFFFFF]]);

    expect($step->converter->convert($step->conversion, $size, $source, $target, new Rect(0.0, 8.0, 128.0, 8.0)))->toBeTrue()
        ->and($lit())->toBe([0 => 0x01, 3 => 0x02, 20 => 0x01, 128 + 40 => 0x80, 7 * 128 + 127 => 0x80]);

    $step->converter->release();
    expect(lv_is_initialized())->toBeFalse();

    posi_mem_free($source->address);
    posi_mem_free($target->address);
});
