---
type: Runbook
title: Testing
description: Verify LVGL painting, image decoding, fonts, text and pixel conversions with Topside 0.12.
resource: tests/
tags: [lvgl, pest]
status: draft
generated: { by: codex, at: 2026-12-21T19:03:35+00:00 }
---

# Local suite

Use PHP CLI with ext-lvgl and ext-posi 0.12.x. POSI provides the native test buffers and the process route's shared memory. The standard posix module alone cannot supply these functions. Enable both extensions in scanned INI files so child PHP processes load them too.

Install `fonts-dejavu-core` on Ubuntu for DejaVu Sans. The macOS fixture uses Arial. The extension provides both LVGL font loaders. No separate PHP FreeType module or display hardware is needed.

From the package root, use a disposable copy for each PHP version.

```bash
php --ri lvgl
php --ri posi
workbench="$(mktemp -d)"
cp -R composer.json phpunit.xml config src tests "$workbench/"
cd "$workbench"
composer update --prefer-stable --no-interaction --no-progress
php -d memory_limit=128M vendor/bin/pest --ci
```

Check shared scenes, target ownership, PNG and JPEG decoding, both font loaders, text and partial pixel conversions. Process tests run on NTS. Without ext-parallel the thread scene and two thread line cases skip. Paragraph tests still check process output. Use ZTS with ext-parallel for all routes. Discard the workbench afterwards.

# CI

[tests.yml](../../.github/workflows/tests.yml) runs three Ubuntu 24.04 jobs on PHP 8.4, 8.5 and 8.6. It installs the PNG, JPEG and FreeType development libraries and the test font. Each job builds LVGL and POSI from 0.12.x, checks both loaded versions and resolves published Composer packages.

On pushes to main, each job checks the latest default-branch push for the same workflow and exact commit. Only a verified success skips the build and tests. Pull requests and manual dispatches run fresh tests. Superseded runs cancel per event and ref. Tags skip the suite.
