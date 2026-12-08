# page-capture-shortcode

A WordPress plugin that takes a scheduled screenshot of a web page with headless Chrome and shows it with a shortcode.

- Captures a page on a WP-Cron schedule (5, 15, 30 or 60 minutes, or off).
- Has a **Refresh now** button under **Settings > SimplePints Snapshot**.
- Lets you set the URL, size, full-page mode, JPG quality, render wait and Chrome path.
- Writes the image atomically to `wp-content/uploads/SimplePintsImage/simplepints.jpg`.
- Shows it with `[simplepints_snapshot]` (add `link="0"` to drop the link to the live page).

## Requirements
- PHP with `proc_open` and GD (Imagick is optional).
- Headless Chrome or Chromium that the web server user can run.

## Install
Copy the plugin folder into `wp-content/plugins/` and activate it.

Note that WP-Cron only runs when the site gets visits.
