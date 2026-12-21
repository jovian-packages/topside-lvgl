# jovian/topside-lvgl

Render [Venusian Topside](https://github.com/VenusianPHP/topside) command buffers into ARGB8888 pixel memory with LVGL. The package also decodes PNG and JPEG files, lays out text and converts pixels for displays that need big-endian RGB565 or one-bit pages.

## Requirements

- Linux or macOS with PHP `~8.4.27 || ^8.5.12`, including PHP 8.6.
- [ext-lvgl](https://github.com/php-io-extensions/lvgl) `^0.12.0`. The extension includes the native rendering library.
- Topside 0.12. No other Jovian package is required.

## Install

Choose the native package for your PHP version and thread mode. These examples use PHP 8.4 NTS.

| Platform | Command |
|---|---|
| macOS with [Homebrew](https://github.com/php-io-extensions/homebrew-tap) | `brew install php-io-extensions/tap/php8.4-lvgl` |
| Debian or Ubuntu with the [APT repository](https://github.com/php-io-extensions/apt) configured | `sudo apt install php8.4-lvgl` |

Check the extension in the PHP that runs your application. Once the Composer release is available, install the driver in your Topside project.

```bash
php --ri lvgl
composer require jovian/topside-lvgl:^0.12.0
```

## Config

Venusian discovers [LVGLServiceProvider](src/Providers/LVGLServiceProvider.php) through Composer. Select the services you need in the application's environment.

| Setting | Effect |
|---|---|
| `DEFAULT_PAINTING_ENGINE=lvgl` | Use LVGL for drawing, font loading and text layout. |
| `DEFAULT_IMAGES_ENGINE=lvgl` | Decode PNG and JPEG files into premultiplied ARGB8888 buffers. |
| `PAINTING_TEXT_LIBRARY=lvgl` | Let LVGL set text and draw masks for a painter that delegates text. |
| `LVGL_INTERNAL_FONT_DRIVER=freetype` | Use LVGL's FreeType loader. Set `tiny` for TinyTTF. |
| `PIXEL_MUXERS=lvgl` | Enable LVGL's pixel conversions. Include `lvgl` in the comma-separated list when using several drivers. |

Both font loaders use the first face of a file and measure text at whole pixel sizes. Named instances are unsupported. The [font driver setting](config/lvgl.php) selects a loader inside LVGL. Neither loader requires a separate PHP FreeType extension.

## Use

For an offscreen frame in the current process, use the registered bridge. This example assumes a bootstrapped application in `$app` and a dedicated bridge lifecycle.

```php
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Drawing\CommandBuffer;

$bridge = $app['painting-bridge:lvgl'];
if (!$bridge->bringOnline()) {
    throw new RuntimeException('LVGL is unavailable.');
}

$painter = $bridge->painter('preview');
try {
    if (!$painter?->prepare(new SurfaceGeometry(320, 180))) {
        throw new RuntimeException('Could not prepare the preview.');
    }

    $frame = new CommandBuffer();
    $frame->paint(0xFF112233);
    $frame->fillRect(16.0, 16.0, 96.0, 48.0, 0xFFFFCC00);
    $frame->finish();

    if (!$painter->render($frame)) {
        throw new RuntimeException('Could not render the preview.');
    }

    $pixels = $painter->memory();
    // Read or copy the pixels here, using $pixels->pitch for the row stride.
} finally {
    $painter?->release();
    $bridge->takeOffline();
}
```

The painter owns this target until release or replacement. If you pass your own `PixelMemory` to `prepare()`, keep it writable and alive for the full lifetime of the target. A bridge refuses to go offline while a painter still holds a target.

For routed painting, use Topside's `Painting::painter()` and await the submitted frame before reading pixels. The process route uses [ext-posi](https://github.com/php-io-extensions/posi) for shared memory. The thread route needs ZTS PHP with `ext-parallel`.

## Rendering and display output

- The painter supports NORMAL, MULTIPLY, SCREEN and ADD for vector drawing. Unsupported blend modes fall back to NORMAL. LVGL centres radial gradients with an off-centre focal point. The painter logs these fallbacks.
- [LVGLPixelConverter](src/Muxing/LVGLPixelConverter.php) swaps RGB565 bytes in place for RGB565_BE. It converts ARGB8888 into a separate R1_PAGES buffer for monochrome displays. Use the converter's pitch for the page buffer. A partial update can affect a whole page.

## Testing

The [test suite](tests/Unit) checks shared scenes, image decoding, both font loaders, paragraph layout, routed rendering and partial pixel conversions. Load `ext-posi` 0.12 alongside LVGL. On Ubuntu install `fonts-dejavu-core`. In a disposable checkout run

```bash
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

See [SECURITY.md](SECURITY.md) for private reporting and [LICENSE](LICENSE) for the MIT license.
