<?php

namespace Jovian\Graphics\LVGL\Providers;

use ReflectionException;
use Voyager\Contracts\Core\FrameworkCore;
use Surface\Fonts\FontLoadingManager;
use Surface\Fonts\TextSettingManager;
use Surface\Muxing\PixelMuxerManager;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Graphics\LVGL\Fonts\LVGLText;
use Jovian\Graphics\LVGL\Fonts\LVGLFontLoader;
use Jovian\Graphics\LVGL\Images\LVGLImageBridge;
use Jovian\Graphics\LVGL\Muxing\LVGLPixelConverter;
use Jovian\Graphics\LVGL\Painting\LVGLPaintingBridge;

class LVGLServiceProvider extends ServiceProvider
{
    /**
     * @throws ReflectionException
     */
    public function register(): void
    {
        $this->mergeConfigs();
        $this->registerSingletons();
        $this->registerFontLoader();
        $this->registerTextSetter();
        $this->registerPixelConverter();
    }

    public function boot(): void
    {
        $this->publishConfigs();
    }

    protected function configs(): array
    {
        $dir = dirname(__DIR__, 2).'/config';

        return ['painting.libraries.lvgl' => "{$dir}/lvgl.php"];
    }

    protected function mergeConfigs(): void
    {
        foreach ($this->configs() as $key => $path) {
            $this->mergeConfigFrom($path, $key);
        }
    }

    protected function publishConfigs(): void
    {
        $published = [];
        foreach ($this->configs() as $key => $path) {
            $published[$path] = $this->app->configPath("{$key}.php");
        }

        $this->publishes($published, 'surface-config');
    }

    /**
     * @throws ReflectionException
     */
    protected function registerSingletons(): void
    {
        $this->app->registerSingleton(
            'painting-bridge:lvgl',
            fn(FrameworkCore $app) => new LVGLPaintingBridge($app),
        );

        $this->app->registerSingleton(
            'image-bridge:lvgl',
            fn(FrameworkCore $app) => new LVGLImageBridge($app),
        );
    }

    /**
     * Adds this library's font loading driver to topside's manager, for the code that draws text
     * with this library to ask for by name.
     */
    protected function registerFontLoader(): void
    {
        $this->callAfterResolving(
            FontLoadingManager::class,
            fn(FontLoadingManager $loaders) => $loaders->extend(
                'lvgl',
                fn(FrameworkCore $app) => new LVGLFontLoader($app),
            ),
        );
    }

    /**
     * Adds this library's text setting driver to topside's manager under the painting bridge's name,
     * so an app that paints with this library sets its text with it.
     */
    protected function registerTextSetter(): void
    {
        $this->callAfterResolving(
            TextSettingManager::class,
            fn(TextSettingManager $setters) => $setters->extend(
                'lvgl',
                fn(FrameworkCore $app) => new LVGLText($app),
            ),
        );
    }

    /**
     * Adds this library's pixel converter to topside's manager, for config.muxing.drivers to name.
     */
    protected function registerPixelConverter(): void
    {
        $this->callAfterResolving(
            PixelMuxerManager::class,
            fn(PixelMuxerManager $muxers) => $muxers->extend('lvgl', fn() => new LVGLPixelConverter()),
        );
    }
}
