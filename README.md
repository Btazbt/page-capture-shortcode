# page-capture-shortcode

A WordPress plugin ("Page Capture Shortcode") that takes a scheduled screenshot of a web page with headless Chrome and shows it with a shortcode.

- Captures a page on a WP-Cron schedule (5, 15, 30 or 60 minutes, or off).
- Has a **Refresh now** button under **Settings > Page Capture**.
- Lets you set the URL, size, full-page mode, JPG quality, render wait, Chrome path, and the output folder and file name inside uploads.
- Writes the image atomically to `wp-content/uploads/page-capture/page-capture.jpg` by default (configurable, always kept inside uploads).
- Shows it with `[page_capture]` (add `link="0"` to drop the link to the live page).

## Requirements
- PHP with `proc_open` and GD (Imagick is optional).
- Headless Chrome or Chromium that the web server user can run.

## Install
Copy the `page-capture-shortcode` folder into `wp-content/plugins/` and activate it.

Note that WP-Cron only runs when the site gets visits.

## Changelog
- **1.1.1**: Default output location is now `wp-content/uploads/page-capture/page-capture.jpg` (sites that saved their own output folder and file name keep them). Removed the `[simplepints_snapshot]` shortcode alias and the migration code for the earlier plugin's options.
- **1.1.0**: Renamed to Page Capture Shortcode. New option, cron and settings names; output folder and file name became settings.
- **1.0.0**: First release.
