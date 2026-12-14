<?php

/*
 * The app and the scene check this package's tests share, the routed-scenes child included.
 */

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Painting\Testing\SceneCheck;
use Surface\Painting\Testing\SamplePoint;
use Surface\Contracts\Drawing\Commands\BlendMode;

function makeLVGLApp(?object $log = null): RenderedInstance
{
    $app = new RenderedInstance(dirname(__DIR__, 2));
    $app->registerInstance('config', new Repository([]));

    if (!is_null($log)) {
        $app->registerInstance('log', $log);
    }

    return $app;
}

/**
 * Every shared scene, with what this library cannot draw declared.
 */
function lVGLSceneCheck(): SceneCheck
{
    return (new SceneCheck(
        fn(int $bytes) => posi_mem_alloc($bytes),
        fn(int $address, string $bytes) => posi_mem_write($address, $bytes),
        fn(int $address, int $bytes, int $offset) => posi_mem_read($address, $bytes, $offset),
        fn(int $address) => posi_mem_free($address),
    ))
        // LVGL's vector blend modes are NORMAL, MULTIPLY, SCREEN and ADD; the others draw as NORMAL.
        ->fallback('blend_modes', 'does not support blend mode', fn(SamplePoint $point) => !in_array(
            $point->blend_mode,
            [BlendMode::NORMAL, BlendMode::MULTIPLY, BlendMode::SCREEN, BlendMode::ADD],
            true,
        ))
        // LVGL's radial gradient has no focal point: it is drawn centred.
        ->fallback('radial_gradient_focal', 'focal point');
}
