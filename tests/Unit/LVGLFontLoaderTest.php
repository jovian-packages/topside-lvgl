<?php

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Fonts\FontLoading;
use Surface\Fonts\FontsServiceProvider;
use Surface\Contracts\Drawing\Commands\FontSource;
use Surface\Painting\Testing\SceneLog as RecordingLog;
use Jovian\Graphics\LVGL\Fonts\LVGLFontFace;
use Jovian\Graphics\LVGL\Fonts\LVGLFontLoader;
use Jovian\Graphics\LVGL\Providers\LVGLServiceProvider;

/**
 * A single-face font file each machine family installs.
 */
function lvglSystemFont(): FontSource
{
    return device_os_family() === 'mac'
        ? new FontSource('/System/Library/Fonts/Supplemental/Arial.ttf')
        : new FontSource('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf');
}

function makeLVGLFontApp(string $driver): RenderedInstance
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([
        'painting' => ['libraries' => ['lvgl' => ['internal_font_driver' => $driver]]],
    ]));
    $app->registerInstance('log', new RecordingLog());

    return $app;
}

it('opens a system font for lvgl once with its internal font driver, makes it at a pixel size, refuses any face but the first, and closes it on release', function (string $driver) {
    $app = makeLVGLFontApp($driver);
    $source = lvglSystemFont();
    $loader = new LVGLFontLoader($app);
    $log = $app->make('log');

    expect($loader->load($source))->toBeNull()
        ->and($log->logged('its library is offline'))->toBeTrue()
        ->and($loader->bringOnline())->toBeTrue();

    $font = $loader->load($source);
    $face = $font->native();
    $at32 = $face->at(32);

    expect($face)->toBeInstanceOf(LVGLFontFace::class)
        ->and($face->driver())->toBe($driver)
        ->and($at32)->toBeInstanceOf(lv_font_t::class)
        ->and($face->at(32))->toBe($at32)
        ->and($face->at(16)->line_height)->toBeLessThan($at32->line_height)
        ->and($face->at(0))->toBeNull()
        ->and($font->source()->file)->toBe(realpath($source->file))
        ->and($loader->load($source))->toBe($font)
        ->and($loader->load(new FontSource($source->file, 1)))->toBeNull()
        ->and($log->logged('face [1] instance [0] was not loaded: its library refused it.'))->toBeTrue()
        ->and($loader->load(new FontSource($source->file, 0, [], 1)))->toBeNull()
        ->and($log->logged('face [0] instance [1] was not loaded: its library refused it.'))->toBeTrue()
        ->and($loader->takeOffline())->toBeFalse();

    $font->release();

    expect($font->loaded())->toBeFalse()
        ->and($at32->pointer())->toBe(0)
        ->and($loader->takeOffline())->toBeTrue()
        ->and($loader->online())->toBeFalse();
})->with(['freetype', 'tiny']);

it('stays offline when its internal font driver is neither freetype nor tiny, and says why', function () {
    $app = makeLVGLFontApp('pango');
    $loader = new LVGLFontLoader($app);

    expect($loader->bringOnline())->toBeFalse()
        ->and($app->make('log')->logged("internal font driver [pango] is neither 'freetype' nor 'tiny'"))->toBeTrue();
});

it('is added to topside\'s font loading manager by its provider, as "lvgl"', function () {
    $app = makeLVGLFontApp('freetype');
    (new FontsServiceProvider($app))->register();
    (new LVGLServiceProvider($app))->register();

    $loader = FontLoading::driver('lvgl');
    $font = $loader->load(lvglSystemFont());

    expect($loader)->toBeInstanceOf(LVGLFontLoader::class)
        ->and($loader->online())->toBeTrue()
        ->and($font->native()->at(24))->toBeInstanceOf(lv_font_t::class);

    $font->release();

    expect($loader->takeOffline())->toBeTrue();
});
