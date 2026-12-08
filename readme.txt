=== SimplePints Snapshot ===
Contributors: Brian C Thompson
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later

Keeps a picture of the SimplePints page up to date using headless Chrome and WP-Cron.

Settings: Settings > SimplePints Snapshot (URL, size, full page, JPG quality, interval, Refresh now, Chrome path).
Shortcode: [simplepints_snapshot link="1"]
Output: wp-content/uploads/SimplePintsImage/simplepints.jpg (PNG if no image library is available)

Full page: Chrome's --screenshot flag only captures the window. With "Full page" on, the plugin first
opens the page through Chrome's DevTools pipe to read its real height, then takes the screenshot with a window
that tall (capped at the configured maximum). If measuring fails it falls back to the window height.
