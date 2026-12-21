---
okf_version: "0.2"
---

# jovian/topside-lvgl

[LVGLServiceProvider](../src/Providers/LVGLServiceProvider.php) registers painting, images, font loading, text setting and pixel conversion as `lvgl`.

- [Library lifetime](../src/LVGLLibraryHold.php) is shared by the package on each thread. The first holder initialises LVGL and creates a display. The last holder shuts it down.
- [Painting](../src/Painting/LVGLPainter.php) uses an owned or borrowed ARGB8888 buffer. Topside supplies the command buffer and manages routing.
- [Images](../src/Images/LVGLImagesAPI.php) opens files through LVGL's POSIX drive, checks decoding and draws into a premultiplied buffer.
- [Text](../src/Fonts/LVGLText.php) measures UTF-8 lines and paragraphs with FreeType or TinyTTF. LVGL maps text to glyphs when drawing the label.
- [Pixel conversion](../src/Muxing/LVGLPixelConverter.php) handles RGB565 byte order and one-bit pages independently of the painting driver.
- [Testing](runbooks/testing.md) covers local setup, routed workers and CI. See the [log](log.md) for changes.

## Earlier architecture

The [engine notes](architecture/engine.md) and [driver design](design/driver.md) document the earlier implementation. Use the source links above for 0.12.
