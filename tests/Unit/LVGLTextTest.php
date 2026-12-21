<?php

use Surface\Fonts\Text;
use Surface\Fonts\FontLoading;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Painting\Testing\WatchedScript;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Toolkits\UI\TextAlign;
use Surface\Contracts\Drawing\Commands\Source;
use Surface\Contracts\Drawing\Commands\ColorStop;
use Surface\Contracts\Drawing\Commands\FontSource;
use Surface\Contracts\Drawing\Commands\LinearGradient;
use Surface\Painting\Testing\SceneLog as RecordingLog;
use Jovian\Graphics\LVGL\Fonts\LVGLText;
use Jovian\Graphics\LVGL\Painting\LVGLPaintingBridge;

require_once dirname(__DIR__).'/Fixtures/text-check.php';

/**
 * The line painted by an LVGL painter in this process in $source, its font opened by $driver, as read out
 * of its target; with $paragraph, the paragraph aligned that way in place of the line.
 */
function paintLVGLLineHere(string $driver, int|Source $source = 0xFFFFFFFF, ?TextAlign $paragraph = null): array
{
    $log = new RecordingLog();
    $app = makeLVGLTextApp($driver, $log);
    $run = is_null($paragraph) ? lvglTextLine() : lvglTextParagraph($paragraph);
    $bridge = new LVGLPaintingBridge($app);
    $pitch = LVGL_TEXT_WIDTH * 4;
    $target = posi_mem_alloc($pitch * LVGL_TEXT_HEIGHT);
    $result = ['run' => $run, 'log' => $log, 'painted' => false, 'pixels' => ''];

    expect($bridge->bringOnline())->toBeTrue();
    $painter = $bridge->painter('text');

    try {
        $prepared = $painter->prepare(
            new SurfaceGeometry(LVGL_TEXT_WIDTH, LVGL_TEXT_HEIGHT),
            PixelFormat::ARGB8888,
            new PixelMemory($target, $pitch),
        );

        if ($prepared && !is_null($run)) {
            $result['painted'] = $painter->render(lvglTextBuffer($run, $source));
            $result['pixels'] = lvglTextPixels($painter->memory());
        }
    } finally {
        $painter->release();
        $bridge->takeOffline();
        posi_mem_free($target);
    }

    return $result;
}

it('sets a line in the app\'s font with lvgl, and its painter draws it inside the line\'s box', function (string $driver) {
    $here = paintLVGLLineHere($driver);
    $run = $here['run'];

    expect($run)->not->toBeNull()
        ->and($run->library())->toBe('lvgl')
        ->and($run->text())->toBe('Hamburgefonstiv')
        ->and($run->outline())->toBeNull()
        ->and($run->glyphs())->toBe(0)
        ->and($run->count())->toBe(strlen('Hamburgefonstiv'))
        ->and($run->advance())->toBeGreaterThan(0.0)
        ->and($run->ascent())->toBeGreaterThan(0.0)
        ->and($run->descent())->toBeGreaterThan(0.0)
        ->and($here['painted'])->toBeTrue()
        ->and($here['log']->warnings())->toBe([]);

    $ink = lvglTextInk($here['pixels'], $run);

    expect($ink['inside'])->toBeGreaterThan(0)
        ->and($ink['outside'])->toBe(0);
})->with(['freetype', 'tiny']);

it('fills the line with a gradient through the label\'s coverage, inside the line\'s box', function (string $driver) {
    $gradient = new LinearGradient(8.0, 0.0, 300.0, 0.0, [new ColorStop(0.0, 0xFFFF0000), new ColorStop(1.0, 0xFF0000FF)]);
    $here = paintLVGLLineHere($driver, $gradient);
    $ink = lvglTextInk($here['pixels'], $here['run']);

    expect($here['painted'])->toBeTrue()
        ->and($here['log']->warnings())->toBe([])
        ->and($ink['inside'])->toBeGreaterThan(0)
        ->and($ink['outside'])->toBe(0);
})->with(['freetype', 'tiny']);

it('paints the line through the thread route as it paints it here', function (string $driver) {
    $here = md5(paintLVGLLineHere($driver)['pixels']);
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-text.php', ['thread', $driver], 60.0);

    expect($run['timed_out'])->toBeFalse('The thread route hung.')
        ->and($run['result'])->toBe(['error' => null, 'pixels' => $here], $run['output']);
})->with(['freetype', 'tiny'])->skip(! extension_loaded('parallel'), 'the thread route runs in a parallel\\Runtime, which needs ext-parallel on a thread-safe PHP');

it('paints the line through the process route as it paints it here', function (string $driver) {
    $here = md5(paintLVGLLineHere($driver)['pixels']);
    $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-text.php', ['process', $driver], 60.0);

    expect($run['timed_out'])->toBeFalse('The process route hung.')
        ->and($run['result'])->toBe(['error' => null, 'pixels' => $here], $run['output']);
})->with(['freetype', 'tiny']);

it('sets a paragraph to a width with lvgl, and its painter draws its lines inside the paragraph\'s box, aligned', function (string $driver) {
    $here = paintLVGLLineHere($driver, paragraph: TextAlign::LEFT);
    $right = paintLVGLLineHere($driver, paragraph: TextAlign::RIGHT);
    $paragraph = $here['run'];

    expect($paragraph)->not->toBeNull()
        ->and($paragraph->library())->toBe('lvgl')
        ->and($paragraph->width())->toBe(120.0)
        ->and($paragraph->align())->toBe(TextAlign::LEFT)
        ->and($paragraph->lines())->toBeGreaterThan(2)
        ->and($paragraph->ascent())->toBeGreaterThan(0.0)
        ->and($paragraph->height())->toBeGreaterThan($paragraph->lines() * 9.0)
        ->and($right['run']->lines())->toBe($paragraph->lines())
        ->and($here['painted'])->toBeTrue()
        ->and($right['painted'])->toBeTrue()
        ->and($here['log']->warnings())->toBe([]);

    $ink = lvglParagraphInk($here['pixels'], $paragraph);
    $right_ink = lvglParagraphInk($right['pixels'], $right['run']);

    // Each line's glyphs ink rows of their own, and a right-aligned line starts further in.
    expect($ink['inside'])->toBeGreaterThan(0)
        ->and($ink['outside'])->toBe(0)
        ->and($ink['rows'])->toBeGreaterThan($paragraph->lines() * 5)
        ->and($right_ink['outside'])->toBe(0)
        ->and($right_ink['left'])->toBeGreaterThan($ink['left']);
})->with(['freetype', 'tiny']);

it('paints the paragraph through the thread and process routes as it paints it here', function (string $driver) {
    $here = md5(paintLVGLLineHere($driver, paragraph: TextAlign::LEFT)['pixels']);

    // The thread route runs in a parallel\Runtime, which needs ext-parallel on a thread-safe PHP.
    $routes = extension_loaded('parallel') ? ['thread', 'process'] : ['process'];

    foreach ($routes as $route) {
        $run = WatchedScript::run(dirname(__DIR__).'/Fixtures/routed-text.php', [$route, $driver, 'paragraph'], 60.0);

        expect($run['timed_out'])->toBeFalse("The {$route} route hung.")
            ->and($run['result'])->toBe(['error' => null, 'pixels' => $here], $run['output']);
    }
})->with(['freetype', 'tiny']);

it('sets no line when the font\'s file is not there, and says why', function () {
    $log = new RecordingLog();
    $text = new LVGLText(makeLVGLTextApp('freetype', $log));

    expect($text->line('Hamburgefonstiv', new FontSource('/no/such/font.ttf'), 32.0))->toBeNull()
        ->and($log->logged('Font [/no/such/font.ttf] was not loaded: there is no file there.'))->toBeTrue()
        ->and($log->logged('Text was not set: font [/no/such/font.ttf] did not open in LVGL.'))->toBeTrue();
});

it('opens the app\'s font in lvgl as the app boots, before any line is set, and lets it go on close', function () {
    $log = new RecordingLog();
    makeLVGLTextApp('freetype', $log);
    $loader = FontLoading::driver('lvgl');

    // A font loading driver with a font open refuses to go offline.
    expect($loader->takeOffline())->toBeFalse()
        ->and($log->logged('LVGL font library refused to go offline: a font is still open.'))->toBeTrue();

    Text::close();

    expect($loader->takeOffline())->toBeTrue();
});
