# page-capture-shortcode

A WordPress plugin ("Page Capture Shortcode") that takes a scheduled screenshot of a web page with headless Chrome and shows it with a shortcode.

- Captures a page on a WP-Cron schedule (5, 15, 30 or 60 minutes, or off).
- Has a **Refresh now** button under **Settings > Page Capture**.
- Lets you set the URL, size, full-page mode, JPG quality, render wait, Chrome path, and the output folder and file name inside uploads.
- Writes the image atomically inside `wp-content/uploads/` after you set a folder and file name (for example `wp-content/uploads/page-capture/page-capture.jpg`). A blank folder or file name is never written into the uploads folder itself.
- Shows it with `[page_capture]` (add `link="0"` to drop the link to the live page). The image URL includes `?v=` set to the capture time.
- After each successful capture (the schedule and **Refresh now**), clears the Jetpack Boost page cache when Boost is active and its page cache module is on. Published pages that contain the shortcode are cleared on their own when that list is reliable; otherwise the whole cache is cleared. Nothing happens when Boost is inactive or the module is off. The `page_capture_clear_page_cache` filter (default `true`) turns the clear off.

## Requirements
- PHP with `proc_open` and GD (Imagick is optional).
- Headless Chrome or Chromium that the web server user can run.

## Install
Copy the `page-capture-shortcode` folder into `wp-content/plugins/` and activate it.

Note that WP-Cron only runs when the site gets visits.

## Changelog
- **1.1.4**: Capture lock acquire, stale-lock recovery, and release now clear a leftover `page_capture_lock` value from the object cache when the matching options-table row is already gone, so a stale lock cannot block scheduled or manual captures.
- **1.1.3**: Page URL, output folder, and output file name now start blank. Set them before capturing (example: `https://example.com/page/` saved as `wp-content/uploads/page-capture/page-capture.jpg`). Saved settings on existing sites are left as they are. A blank folder or file name is never written into the uploads folder itself.
- **1.1.2**: After a successful capture, clear the Jetpack Boost page cache when that module is on. Filter: `page_capture_clear_page_cache`.
- **1.1.1**: Default output location is now `wp-content/uploads/page-capture/page-capture.jpg` (sites that saved their own output folder and file name keep them). Removed the earlier shortcode alias and the migration code for the earlier plugin's options.
- **1.1.0**: Renamed to Page Capture Shortcode. New option, cron and settings names; output folder and file name became settings.
- **1.0.0**: First release.
