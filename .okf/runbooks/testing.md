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

[tests.yml](../../.github/workflows/tests.yml) runs three jobs: Sequoia, Noble Arm64 and Noble x86. Each runs PHP 8.4, 8.5 and 8.6, NTS and ZTS, through `.github/scripts/cells.sh` on macOS and `.github/scripts/linux-cells.sh` in an `ubuntu:noble` container. Sequoia runs on the runner the variable `RUNNER_MACOS_15` names. Pull requests, and every run while the variable is unset, use GitHub's own. The extensions come from php-io-extensions/tap on macOS and from the php-io-extensions apt repository on Noble. ZTS PHPs load parallel, so the painting-thread tests run there, and any skip on ZTS fails that PHP. Every PHP runs even after one fails.

A push to main reuses the latest default-branch push result only when that run succeeded at the exact commit. Pull requests and manual dispatches always run fresh tests. Superseded runs are cancelled by event and ref. Tags do not trigger this workflow.
