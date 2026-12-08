=== Page Capture Shortcode ===
Contributors: Brian C Thompson
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later

Keeps a picture of a web page up to date using headless Chrome and WP-Cron.

Settings: Settings > Page Capture (URL, size, full page, JPG quality, interval, Refresh now, Chrome path,
output folder and file name inside uploads).
Shortcode: [page_capture link="1"]
Output (default): wp-content/uploads/page-capture/page-capture.jpg (PNG if no image library is available)

Full page: Chrome's --screenshot flag only captures the window. With "Full page" on, the plugin first
opens the page through Chrome's DevTools pipe to read its real height, then takes the screenshot with a window
that tall (capped at the configured maximum). If measuring fails it falls back to the window height.

== Changelog ==

= 1.1.1 =
* Default output location is now wp-content/uploads/page-capture/page-capture.jpg.
  Sites that saved their own output folder and file name keep them.
* Removed the [simplepints_snapshot] shortcode alias. Use [page_capture].
* Removed the migration code that copied settings from the earlier plugin.

= 1.1.0 =
* Renamed to Page Capture Shortcode. New option, cron and settings names; output folder and file name became settings.

= 1.0.0 =
* First release.
