=== Page Capture Shortcode ===
Contributors: Brian C Thompson
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later

Keeps a picture of a web page up to date using headless Chrome and WP-Cron.

Settings: Settings > Page Capture (URL, size, full page, JPG quality, interval, Refresh now, Chrome path,
output folder and file name inside uploads).
Shortcode: [page_capture link="1"]  (the older [simplepints_snapshot] still works as an alias)
Output (default): wp-content/uploads/SimplePintsImage/simplepints.jpg (PNG if no image library is available)

Upgrading from "SimplePints Snapshot": on activation, the old simplepints_snapshot_options and
simplepints_snapshot_state values are copied into page_capture_options and page_capture_state,
if those don't exist yet.

Full page: Chrome's --screenshot flag only captures the window. With "Full page" on, the plugin first
opens the page through Chrome's DevTools pipe to read its real height, then takes the screenshot with a window
that tall (capped at the configured maximum). If measuring fails it falls back to the window height.
