# Agent guidance — jovian/topside-lvgl

1. Read [the package index](.okf/index.md) and the relevant Topside 0.12 contracts first. Keep the painting, images, font loading, text setting and pixel conversion registrations independently usable under `lvgl`.
2. Use ext-lvgl directly through the package API classes. Check the extension stubs before changing native calls. FreeType and TinyTTF are LVGL loaders. Keep sibling Jovian packages out of runtime, fixtures and CI.
3. Preserve [LVGLLibraryHold](src/LVGLLibraryHold.php) across all users on a thread. Balance each take with a drop. Keep borrowed buffers alive until release and preserve the painting-side providers for routed text.
4. Keep ARGB8888 painting separate from pixel conversion. Preserve in-place RGB565 byte swapping, page alignment and unchanged pixels during partial updates.
5. Follow [the test runbook](.okf/runbooks/testing.md) in disposable copies. Use Topside scenes, real files and observable rendering results. Avoid machine-specific expectations, performance thresholds and artificial edge cases. Keep generated dependencies and lock files out of the checkout.
6. Keep three jobs, Sequoia, Noble Arm64 and Noble x86, each with PHP 8.4, 8.5 and 8.6, NTS and ZTS. Take the extensions from brew and apt. Check LVGL and POSI before Composer and make them available to child processes. Preserve branch-only pushes, exact-commit reuse on main, superseded-run cancellation and fresh manual runs.
7. Keep the README, knowledge notes and log aligned with behaviour changes. Update SECURITY.md when file access, native lifetimes or memory handling change.
