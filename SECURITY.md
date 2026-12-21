# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories. Fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Use **Report a vulnerability** on this repository's **Security** tab to report it privately. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development. Before 1.0 there is no response-time commitment.

## Security model

- **Files.** LVGL reads PNG, JPEG and font files in the PHP process. Restrict file selection to authorised assets. Use trusted font files with TinyTTF. Limit image dimensions and decoded memory use before accepting uploads.
- **Pixel buffers.** Accept addresses only from trusted application code. Check capacity, dimensions and pitch before lending memory to a painter. Keep the buffer alive until release. RGB565 byte swapping modifies the supplied memory in place. Reserve complete pages for monochrome output.
- **Native lifetime.** The painter, image bridge, font loader and page converter share LVGL on a thread. Let the package manage initialisation and shutdown. Calling `lv_deinit()` directly can invalidate live native handles.
- **Reports.** Include the OS, PHP and extension versions, thread mode and painting route. For text include the internal font driver. For display conversions include the source and target formats, dimensions and pitches. Use redistributable assets and synthetic pixels.
