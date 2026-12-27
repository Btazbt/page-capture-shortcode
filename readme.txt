=== Page Capture Shortcode ===
Contributors: Brian C Thompson
Requires PHP: 7.4
Stable tag: 1.1.4
License: GPLv2 or later

Keeps a picture of a web page up to date using headless Chrome and WP-Cron.

Settings: Settings > Page Capture (URL, size, full page, JPG quality, interval, Refresh now, Chrome path,
output folder and file name inside uploads).
Shortcode: [page_capture link="1"]
Output: set a folder and file name inside uploads before capturing, for example
wp-content/uploads/page-capture/page-capture.jpg (PNG if no image library is available).
A blank folder or file name is never written into the uploads folder itself.

Full page: Chrome's --screenshot flag only captures the window. With "Full page" on, the plugin first
opens the page through Chrome's DevTools pipe to read its real height, then takes the screenshot with a window
that tall (capped at the configured maximum). If measuring fails it falls back to the window height.

After a successful capture, the Jetpack Boost page cache is cleared when Boost is active and its page
cache module is on. Pages that contain [page_capture] are cleared on their own when that list is reliable;
otherwise the whole cache is cleared. Filter page_capture_clear_page_cache (default true) turns this off.

== Changelog ==

= 1.1.4 =
* Capture lock acquire, stale-lock recovery, and release now clear a leftover
  page_capture_lock value from the object cache when the matching options-table
  row is already gone, so a stale lock cannot block scheduled or manual captures.

= 1.1.3 =
* Page URL, output folder, and output file name now start blank. Set all three before capturing.
  Example: https://example.com/page/ saved to wp-content/uploads/page-capture/page-capture.jpg.
* Sites that already saved these settings keep them. A blank folder or file name is not written
  into the uploads folder itself.

= 1.1.2 =
* After a successful capture, clear the Jetpack Boost page cache when that module is on, so a cached
  page does not keep the previous image URL. Filter: page_capture_clear_page_cache.

= 1.1.1 =
* Default output location is now wp-content/uploads/page-capture/page-capture.jpg.
  Sites that saved their own output folder and file name keep them.
* Removed the earlier shortcode alias. Use [page_capture].
* Removed the migration code that copied settings from the earlier plugin.

= 1.1.0 =
* Renamed to Page Capture Shortcode. New option, cron and settings names; output folder and file name became settings.

= 1.0.0 =
* First release.
