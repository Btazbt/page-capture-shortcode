# page-capture-shortcode

A WordPress plugin ("Page Capture Shortcode") that takes a scheduled screenshot of a web page with headless Chrome and shows it with a shortcode.

- Captures a page on a WP-Cron schedule (5, 15, 30 or 60 minutes, or off).
- Has a **Refresh now** button under **Settings > Page Capture**.
- Lets you set the URL, size, full-page mode, JPG quality, render wait, Chrome path, and the output folder and file name inside uploads.
- Writes the image atomically to `wp-content/uploads/SimplePintsImage/simplepints.jpg` by default (configurable, always kept inside uploads).
- Shows it with `[page_capture]` (add `link="0"` to drop the link to the live page). The older `[simplepints_snapshot]` shortcode still works as an alias.

## Requirements
- PHP with `proc_open` and GD (Imagick is optional).
- Headless Chrome or Chromium that the web server user can run.

## Install
Copy the `page-capture-shortcode` folder into `wp-content/plugins/` and activate it.

If the earlier "SimplePints Snapshot" plugin was used, activating this plugin copies its saved settings and status (`simplepints_snapshot_options`, `simplepints_snapshot_state`) into `page_capture_options` and `page_capture_state` when those don't exist yet. Then deactivate the old plugin so its scheduled event is cleared.

Note that WP-Cron only runs when the site gets visits.
