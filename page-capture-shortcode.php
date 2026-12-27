<?php
/**
 * Plugin Name:       Page Capture Shortcode
 * Description:       Keeps a fresh picture of a web page by calling headless Chrome from WP-Cron. Show it with [page_capture].
 * Version:           1.1.4
 * Requires PHP:      7.4
 * Author:            Brian C Thompson
 * License:           GPL-2.0-or-later
 * Text Domain:       page-capture-shortcode
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Page_Capture_Shortcode
{
    const OPT       = 'page_capture_options';
    const STATE     = 'page_capture_state';
    const HOOK      = 'page_capture_capture';
    const HOOK_FIRST = 'page_capture_first_run';
    const LOCK      = 'page_capture_lock';
    const PAGE_SLUG = 'page-capture';
    const SUBDIR    = 'page-capture';       // example output folder inside uploads (not applied automatically)
    const BASENAME  = 'page-capture';       // example output file name, without extension (not applied automatically)

    const TIMEOUT   = 60;   // seconds Chrome may run before it is killed
    const LOCK_TTL  = 150;  // seconds before a stuck lock is considered stale

    /* ------------------------------------------------------------------ */
    /* Boot                                                                */
    /* ------------------------------------------------------------------ */

    public static function init()
    {
        add_filter('cron_schedules', [__CLASS__, 'cron_schedules']);
        add_action(self::HOOK, [__CLASS__, 'cron_run']);
        add_action(self::HOOK_FIRST, [__CLASS__, 'cron_run']);
        add_action('init', [__CLASS__, 'maybe_sync_schedule']);
        add_action('update_option_' . self::OPT, [__CLASS__, 'sync_schedule']);
        add_action('add_option_' . self::OPT, [__CLASS__, 'sync_schedule']);
        add_shortcode('page_capture', [__CLASS__, 'shortcode']);

        if (is_admin()) {
            add_action('admin_menu', [__CLASS__, 'admin_menu']);
            add_action('admin_init', [__CLASS__, 'register_settings']);
            add_action('admin_post_page_capture_refresh', [__CLASS__, 'handle_refresh']);
            add_filter('plugin_action_links_' . plugin_basename(__FILE__), [__CLASS__, 'action_links']);
        }
    }

    public static function defaults()
    {
        return [
            'url'         => '',
            'width'       => 1920,
            'height'      => 1080,
            'full_page'   => 1,
            'full_max'    => 5000,
            'quality'     => 85,
            'interval'    => 15,
            'wait'        => 6,
            'chrome_path' => '',
            'out_dir'     => '',
            'out_name'    => '',
        ];
    }

    public static function options()
    {
        $saved = get_option(self::OPT, []);
        $o = wp_parse_args(is_array($saved) ? $saved : [], self::defaults());
        // Read-time only. A saved page_capture_options row is never rewritten here.
        foreach (['url', 'out_dir', 'out_name'] as $key) {
            if (!is_string($o[$key] ?? null)) {
                $o[$key] = '';
            }
        }
        return $o;
    }

    public static function state()
    {
        $s = get_option(self::STATE, []);
        return is_array($s) ? $s : [];
    }

    public static function intervals()
    {
        return [
            0  => 'Off (manual refresh only)',
            5  => 'Every 5 minutes',
            15 => 'Every 15 minutes',
            30 => 'Every 30 minutes',
            60 => 'Every 60 minutes',
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Activation / WP-Cron                                                */
    /* ------------------------------------------------------------------ */

    public static function activate()
    {
        if (get_option(self::OPT, null) === null) {
            add_option(self::OPT, self::defaults());
        }
        self::sync_schedule();
        // Take a first picture shortly after activation, once a URL and output path are set.
        $o = self::options();
        if (!self::required_settings_blank($o) && !wp_next_scheduled(self::HOOK_FIRST)) {
            wp_schedule_single_event(time() + 20, self::HOOK_FIRST);
        }
    }

    public static function deactivate()
    {
        wp_clear_scheduled_hook(self::HOOK);
        wp_clear_scheduled_hook(self::HOOK_FIRST);
        self::clear_lock();
    }

    public static function cron_schedules($schedules)
    {
        foreach ([5, 15, 30, 60] as $m) {
            $schedules['page_capture_' . $m . 'min'] = [
                'interval' => $m * 60,
                'display'  => sprintf('Page Capture Shortcode: every %d minutes', $m),
            ];
        }
        return $schedules;
    }

    public static function maybe_sync_schedule()
    {
        if (is_admin() || (function_exists('wp_doing_cron') && wp_doing_cron()) || (defined('WP_CLI') && WP_CLI)) {
            self::sync_schedule();
        }
    }

    /** Make the WP-Cron event match the interval setting (reschedules on change). */
    public static function sync_schedule()
    {
        $o       = self::options();
        $minutes = (int) $o['interval'];
        $want    = in_array($minutes, [5, 15, 30, 60], true) ? 'page_capture_' . $minutes . 'min' : false;
        $have    = wp_get_schedule(self::HOOK);

        if ($want === false) {
            if ($have !== false) {
                wp_clear_scheduled_hook(self::HOOK);
            }
            return;
        }
        if ($have === $want && wp_next_scheduled(self::HOOK)) {
            return;
        }
        wp_clear_scheduled_hook(self::HOOK);
        wp_schedule_event(time() + $minutes * 60, $want, self::HOOK);
    }

    public static function cron_run()
    {
        self::capture('cron');
    }

    /* ------------------------------------------------------------------ */
    /* Locking (atomic via add_option)                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Drop the capture lock from the options table and from the object cache.
     *
     * delete_option() returns false without touching the cache when the
     * options table has no matching row. A leftover page_capture_lock value
     * in a persistent object cache (Redis, Memcached) would then make every
     * later add_option() / get_option() keep seeing a lock that is already gone.
     */
    private static function clear_lock()
    {
        delete_option(self::LOCK);
        self::forget_lock_cache();
    }

    /**
     * Remove page_capture_lock from the options cache group, including a copy
     * stored in alloptions, and drop a notoptions flag that would hide the
     * real database state from the next get_option() / add_option() call.
     */
    private static function forget_lock_cache()
    {
        wp_cache_delete(self::LOCK, 'options');

        $alloptions = wp_cache_get('alloptions', 'options');
        if (is_array($alloptions) && array_key_exists(self::LOCK, $alloptions)) {
            unset($alloptions[self::LOCK]);
            wp_cache_set('alloptions', $alloptions, 'options');
        }

        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[self::LOCK])) {
            unset($notoptions[self::LOCK]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }

    private static function acquire_lock()
    {
        if (add_option(self::LOCK, time(), '', 'no')) {
            return true;
        }

        // add_option() trusts get_option(), which can return a leftover cache
        // value after the database row is already gone. Refresh the cache and
        // try once more before treating the lock as held.
        self::forget_lock_cache();
        if (add_option(self::LOCK, time(), '', 'no')) {
            return true;
        }

        $started = (int) get_option(self::LOCK, 0);
        if ($started && (time() - $started) > self::LOCK_TTL) {
            self::clear_lock();
            return (bool) add_option(self::LOCK, time(), '', 'no');
        }
        return false;
    }

    private static function release_lock()
    {
        self::clear_lock();
    }

    /* ------------------------------------------------------------------ */
    /* Capture                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Take a snapshot now. Returns ['ok'=>bool,'message'=>string,...].
     * Safe to call from WP-Cron, admin-post, or `wp eval`. Never called on page load.
     */
    public static function capture($source = 'manual')
    {
        if (!self::acquire_lock()) {
            return ['ok' => false, 'message' => 'Another capture is already running. Try again in a minute.', 'busy' => true];
        }

        $started = microtime(true);
        try {
            $res = self::do_capture(self::options());
        } catch (Throwable $e) {
            $res = ['ok' => false, 'message' => 'Unexpected error: ' . $e->getMessage()];
        }
        self::release_lock();

        $state                 = self::state();
        $state['last_attempt'] = time();
        $state['last_source']  = $source;
        $state['last_seconds'] = round(microtime(true) - $started, 1);
        if (!empty($res['ok'])) {
            $state['last_success'] = time();
            $state['last_error']   = '';
            $state['last_warning'] = $res['warning'] ?? '';
            $state['image_file']   = $res['file'];
            $state['image_w']      = $res['width'];
            $state['image_h']      = $res['height'];
            $state['image_bytes']  = $res['bytes'];
        } else {
            $state['last_error'] = $res['message'];
        }
        update_option(self::STATE, $state, false);

        if (!empty($res['ok'])) {
            self::clear_boost_page_cache();
        }

        return $res;
    }

    /**
     * Drop cached HTML that still has the previous image URL.
     *
     * Runs after every successful capture (WP-Cron and Refresh now). When Jetpack
     * Boost is active and its page cache module is on, clears just the published
     * pages that contain [page_capture]. If that list is not reliable (the
     * shortcode is in a widget, a template, or another place without its own
     * public URL, or it cannot be found — clears the whole cache instead.
     * Does nothing when Boost is missing, the module is off, or the
     * page_capture_clear_page_cache filter returns false.
     */
    private static function clear_boost_page_cache()
    {
        if (!apply_filters('page_capture_clear_page_cache', true)) {
            return;
        }
        if (!self::boost_page_cache_enabled()) {
            return;
        }

        try {
            $ids = self::shortcode_page_ids();
            if (is_array($ids) && $ids && self::boost_clear_posts($ids)) {
                return;
            }
            self::boost_clear_all();
        } catch (Throwable $e) {
            // A cache clear must not turn a successful capture into a failure.
        }
    }

    /**
     * True when Jetpack Boost is loaded and its page cache module is enabled.
     * Reads Boost's own status API, then the option names that API writes.
     */
    private static function boost_page_cache_enabled()
    {
        if (!defined('JETPACK_BOOST_VERSION')) {
            return false;
        }

        $status_class = 'Automattic\\Jetpack_Boost\\Lib\\Status';
        if (class_exists($status_class)) {
            try {
                $status = new $status_class('page_cache');
                if (is_object($status) && method_exists($status, 'is_enabled')) {
                    return (bool) $status->is_enabled();
                }
                if (is_object($status) && method_exists($status, 'get')) {
                    return (bool) $status->get();
                }
            } catch (Throwable $e) {
                return false;
            }
        }

        return (bool) get_option('jetpack_boost_status_page-cache')
            || (bool) get_option('jetpack_boost_status_page_cache');
    }

    /**
     * Published, viewable post IDs whose content contains the shortcode.
     * Null when the shortcode is absent from post content, or also appears in a
     * widget or in content that is not a single public URL.
     *
     * @return int[]|null
     */
    private static function shortcode_page_ids()
    {
        global $wpdb;
        if (!isset($wpdb->posts, $wpdb->options)) {
            return null;
        }

        $like = '%' . $wpdb->esc_like('[page_capture') . '%';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE %s",
            $like
        ));
        if (!is_array($rows) || !$rows) {
            return null;
        }

        $in_widget = $wpdb->get_var($wpdb->prepare(
            "SELECT option_id FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s LIMIT 1",
            $wpdb->esc_like('widget_') . '%',
            $like
        ));
        if ($in_widget) {
            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            $type = isset($row->post_type) ? (string) $row->post_type : '';
            if ($type === '' || !function_exists('is_post_type_viewable') || !is_post_type_viewable($type)) {
                return null;
            }
            $ids[] = (int) $row->ID;
        }
        return $ids ? $ids : null;
    }

    /**
     * Clear Boost's cache for specific posts. Returns false when this Boost
     * install has no per-post clear, so the caller can clear everything.
     *
     * @param int[] $ids
     */
    private static function boost_clear_posts(array $ids)
    {
        if (has_action('jetpack_boost_clear_page_cache_post')) {
            foreach ($ids as $id) {
                do_action('jetpack_boost_clear_page_cache_post', (int) $id);
            }
            return true;
        }

        $cache = self::boost_cache_instance();
        if (!$cache || !method_exists($cache, 'delete_post_cache')) {
            return false;
        }
        foreach ($ids as $id) {
            $post = get_post((int) $id);
            if ($post) {
                $cache->delete_post_cache($post);
            }
        }
        return true;
    }

    private static function boost_clear_all()
    {
        if (has_action('jetpack_boost_clear_page_cache_all')) {
            do_action('jetpack_boost_clear_page_cache_all');
            return;
        }

        $cache = self::boost_cache_instance();
        if ($cache && method_exists($cache, 'delete_recursive')) {
            $cache->delete_recursive(home_url());
        }
    }

    /**
     * Boost_Cache is loaded by the page-cache drop-in, not by the autoloader.
     * class_exists is false when that file was never included.
     */
    private static function boost_cache_instance()
    {
        $class = 'Automattic\\Jetpack_Boost\\Modules\\Optimizations\\Page_Cache\\Pre_WordPress\\Boost_Cache';
        if (!class_exists($class)) {
            return null;
        }
        return new $class();
    }

    private static function fail($msg)
    {
        return ['ok' => false, 'message' => $msg];
    }

    /** True when the page URL, output folder, or output file name is still blank. */
    private static function required_settings_blank(array $o)
    {
        foreach (['url', 'out_dir', 'out_name'] as $key) {
            if (trim((string) ($o[$key] ?? '')) === '') {
                return true;
            }
        }
        return false;
    }

    /** Example image path shown in settings and status messages. Not a fallback location. */
    private static function example_output_path()
    {
        return 'wp-content/uploads/' . self::SUBDIR . '/' . self::BASENAME . '.jpg';
    }

    private static function blank_settings_message()
    {
        return 'Set the page URL, output folder, and output file name before capturing. '
            . 'Example: https://example.com/page/ with folder ' . self::SUBDIR
            . ' and file name ' . self::BASENAME
            . ', which saves ' . self::example_output_path() . '.';
    }

    /**
     * True when $dir is a folder inside uploads, and not the uploads folder itself.
     * A directory that does not exist yet is allowed when its path is still inside uploads.
     */
    private static function path_is_uploads_subdir($dir)
    {
        $dirs = wp_upload_dir(null, false);
        $root = isset($dirs['basedir']) ? rtrim(str_replace('\\', '/', (string) $dirs['basedir']), '/') : '';
        $dir  = rtrim(str_replace('\\', '/', (string) $dir), '/');
        if ($root === '' || $dir === '' || $dir === $root) {
            return false;
        }
        if (strpos($dir . '/', $root . '/') !== 0) {
            return false;
        }
        $real_root = realpath($root);
        $real_dir  = realpath($dir);
        if ($real_root !== false && $real_dir !== false) {
            $rr = rtrim(str_replace('\\', '/', $real_root), '/');
            $rd = str_replace('\\', '/', $real_dir);
            if ($rd === $rr || strpos($rd . '/', $rr . '/') !== 0) {
                return false;
            }
        }
        return true;
    }

    private static function do_capture(array $o)
    {
        // 1. Validate settings before Chrome starts and before any file is created.
        if (self::required_settings_blank($o)) {
            return self::fail(self::blank_settings_message());
        }

        $url   = trim((string) $o['url']);
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
            || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            return self::fail('The target URL must be a valid http or https address.');
        }

        $loc = self::output_location($o);
        if (!$loc || empty($loc['name']) || !self::path_is_uploads_subdir($loc['dir'] ?? '')) {
            return self::fail('The output folder or file name setting is not a safe path inside the uploads folder.');
        }
        $dir  = $loc['dir'];
        $base = $loc['name'];

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!function_exists('proc_open') || in_array('proc_open', $disabled, true)) {
            return self::fail('PHP proc_open() is disabled on this server, so Chrome cannot be started.');
        }

        $chrome = self::resolve_chrome($o['chrome_path'] ?? '');
        if (!$chrome) {
            return self::fail('Chrome was not found or is not executable by the web server user. Set the Chrome path in the settings.');
        }

        if (!wp_mkdir_p($dir) || !is_writable($dir)) {
            return self::fail('Cannot write to ' . $dir);
        }

        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }
        @set_time_limit(self::TIMEOUT + 60);

        $w    = max(320, min(3840, (int) $o['width']));
        $h    = max(200, min(10000, (int) $o['height']));
        $full = !empty($o['full_page']);
        $cap  = max($h, min(10000, (int) $o['full_max']));
        $wait = max(0, min(30, (int) $o['wait']));

        // 2. Private working directory.
        $tmp = rtrim(get_temp_dir(), '/\\') . '/pcs-' . wp_generate_password(10, false, false);
        if (!@mkdir($tmp, 0700) && !is_dir($tmp)) {
            return self::fail('Cannot create a temporary directory in ' . get_temp_dir());
        }
        $png = $tmp . '/shot.png';

        try {
            // 3. Full page: Chrome's screenshot flag only shoots the window, so measure the page first.
            $capH    = $h;
            $warning = '';
            if ($full) {
                list($pageH, $why) = self::measure_page_height($chrome, $url, $w, $h, $wait, $tmp);
                if ($pageH) {
                    $capH = (int) max($h, min($cap, $pageH));
                    if ($pageH > $cap) {
                        $warning = 'Page is ' . $pageH . 'px tall; cut off at the maximum of ' . $cap . 'px.';
                    }
                } else {
                    $warning = 'Could not measure the page height (' . $why . '); used the window height instead.';
                }
            }

            // 4. Run Chrome for the screenshot.
            $args = [
                '--headless=new',
                '--disable-gpu',
                '--no-sandbox',
                '--hide-scrollbars',
                '--disable-dev-shm-usage',
                '--disable-extensions',
                '--disable-crash-reporter',
                '--no-first-run',
                '--force-device-scale-factor=1',
                '--user-data-dir=' . $tmp . '/profile',
                '--window-size=' . $w . ',' . $capH,
                '--virtual-time-budget=' . ($wait * 1000),
                '--screenshot=' . $png,
                $url,
            ];
            $run = self::run_chrome($chrome, $args, $tmp);

            if (!is_file($png) || filesize($png) < 100) {
                $msg = 'Chrome did not produce a screenshot';
                $msg .= $run['timed_out'] ? ' (killed after ' . self::TIMEOUT . ' seconds).' : ' (exit code ' . $run['exit'] . ').';
                if ($run['output'] !== '') {
                    $msg .= ' Output: ' . $run['output'];
                }
                return self::fail($msg);
            }

            // 5. Convert to JPG and write atomically.
            $res = self::store_image($png, $dir, (int) $o['quality'], $base);
            if (!empty($res['ok']) && $warning !== '') {
                $res['warning'] = $warning;
                $res['message'] .= ' ' . $warning;
            }
            return $res;
        } finally {
            self::rrmdir($tmp);
        }
    }

    /** Start Chrome with proc_open; kills it after TIMEOUT seconds. */
    private static function run_chrome($chrome, array $args, $tmp)
    {
        $cmd = 'exec ';
        $timeout_bin = null;
        foreach (['/usr/bin/timeout', '/bin/timeout'] as $t) {
            if (is_executable($t)) {
                $timeout_bin = $t;
                break;
            }
        }
        if ($timeout_bin) {
            $cmd .= escapeshellarg($timeout_bin) . ' -k 5 ' . (int) self::TIMEOUT . ' ';
        }
        $cmd .= escapeshellarg($chrome);
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }

        $env = [
            'PATH'            => '/usr/local/bin:/usr/bin:/bin',
            'HOME'            => $tmp,
            'TMPDIR'          => $tmp,
            'XDG_CONFIG_HOME' => $tmp . '/xdg-config',
            'XDG_CACHE_HOME'  => $tmp . '/xdg-cache',
        ];
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $spec, $pipes, $tmp, $env);
        if (!is_resource($proc)) {
            return ['exit' => -1, 'timed_out' => false, 'output' => 'proc_open failed to start Chrome.'];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out       = '';
        $exit      = null;
        $timed_out = false;
        $deadline  = microtime(true) + self::TIMEOUT + 10;

        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $out .= (string) stream_get_contents($pipes[2]);
            if (strlen($out) > 65536) {
                $out = substr($out, -32768);
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exit = $st['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                $timed_out = true;
                proc_terminate($proc, 9);
                break;
            }
            usleep(100000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        $out .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($exit === null || $exit === -1) {
            $exit = $code;
        }
        if ($exit === 124 || $exit === 137) {
            $timed_out = true;
        }

        return ['exit' => $exit, 'timed_out' => $timed_out, 'output' => self::tidy_output($out)];
    }

    private static function tidy_output($out)
    {
        $keep = [];
        foreach (preg_split('/\r?\n/', (string) $out) as $line) {
            $line = trim($line);
            if ($line === '' || stripos($line, 'dbus') !== false || stripos($line, 'bus.cc') !== false) {
                continue;
            }
            $keep[] = $line;
        }
        $text = implode(' | ', array_slice($keep, -6));
        return strlen($text) > 700 ? '...' . substr($text, -700) : $text;
    }

    /** Convert PNG to JPG (GD, then Imagick). Falls back to serving the PNG. */
    private static function store_image($png, $dir, $quality, $base)
    {
        $base = trim((string) $base);
        $dir  = rtrim(str_replace('\\', '/', (string) $dir), '/');
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $base) || !self::path_is_uploads_subdir($dir)) {
            return self::fail('Set an output folder and file name inside the uploads folder before capturing. The image is never saved in the uploads folder itself.');
        }

        $quality = max(30, min(100, (int) $quality));
        $size    = @getimagesize($png);
        if (!$size || $size[2] !== IMAGETYPE_PNG) {
            return self::fail('Chrome produced a file that is not a valid PNG.');
        }
        $tmpname = $dir . '/.' . $base . '.tmp-' . wp_generate_password(8, false, false);

        if (function_exists('imagecreatefrompng') && function_exists('imagejpeg')) {
            $im = @imagecreatefrompng($png);
            if ($im) {
                $iw = imagesx($im);
                $ih = imagesy($im);
                $oh = $ih;
                $out = imagecreatetruecolor($iw, $oh);
                imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
                imagecopy($out, $im, 0, 0, 0, 0, $iw, $oh);
                imageinterlace($out, true);
                $ok = imagejpeg($out, $tmpname, $quality);
                imagedestroy($im);
                imagedestroy($out);
                if ($ok) {
                    return self::finish($tmpname, $dir . '/' . $base . '.jpg', 'jpg', $iw, $oh, $base);
                }
                @unlink($tmpname);
            }
        }

        if (class_exists('Imagick')) {
            try {
                $im = new Imagick($png);
                $im->setImageBackgroundColor('white');
                $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality($quality);
                $im->setInterlaceScheme(Imagick::INTERLACE_PLANE);
                $im->writeImage('jpeg:' . $tmpname);
                $iw = $im->getImageWidth();
                $ih = $im->getImageHeight();
                $im->clear();
                return self::finish($tmpname, $dir . '/' . $base . '.jpg', 'jpg', $iw, $ih, $base);
            } catch (Throwable $e) {
                @unlink($tmpname);
            }
        }

        // No image library: keep the PNG as-is.
        if (!@copy($png, $tmpname)) {
            return self::fail('Could not copy the PNG into the uploads folder.');
        }
        return self::finish($tmpname, $dir . '/' . $base . '.png', 'png', $size[0], $size[1], $base);
    }

    private static function finish($tmpname, $final, $ext, $w, $h, $base)
    {
        $base  = trim((string) $base);
        $final = str_replace('\\', '/', (string) $final);
        $dir   = rtrim(dirname($final), '/');
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $base) || !self::path_is_uploads_subdir($dir)) {
            if (is_string($tmpname) && $tmpname !== '') {
                @unlink($tmpname);
            }
            return self::fail('Set an output folder and file name inside the uploads folder before capturing. The image is never saved in the uploads folder itself.');
        }

        @chmod($tmpname, 0644);
        if (!@rename($tmpname, $final)) {
            @unlink($tmpname);
            return self::fail('Could not move the new image into place.');
        }
        // Remove the other format so only one file is ever served.
        $other = $dir . '/' . $base . ($ext === 'jpg' ? '.png' : '.jpg');
        if (is_file($other)) {
            @unlink($other);
        }
        clearstatcache(true, $final);
        $bytes = (int) filesize($final);
        return [
            'ok'      => true,
            'message' => sprintf('Saved %s (%d x %d, %s).', basename($final), $w, $h, size_format($bytes)),
            'file'    => basename($final),
            'width'   => $w,
            'height'  => $h,
            'bytes'   => $bytes,
        ];
    }

    /**
     * Ask Chrome how tall the page really is, using the DevTools pipe (--remote-debugging-pipe).
     * Returns [height|0, reason-if-failed].
     */
    private static function measure_page_height($chrome, $url, $w, $h, $wait, $tmp)
    {
        $cmd = 'exec ';
        foreach (['/usr/bin/timeout', '/bin/timeout'] as $t) {
            if (is_executable($t)) {
                $cmd .= escapeshellarg($t) . ' -k 5 45 ';
                break;
            }
        }
        $args = [
            '--headless=new', '--disable-gpu', '--no-sandbox', '--hide-scrollbars', '--disable-dev-shm-usage',
            '--disable-extensions', '--disable-crash-reporter', '--no-first-run', '--force-device-scale-factor=1',
            '--user-data-dir=' . $tmp . '/profile-measure',
            '--window-size=' . $w . ',' . $h,
            '--remote-debugging-pipe',
            'about:blank',
        ];
        $cmd .= escapeshellarg($chrome);
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        $env  = [
            'PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => $tmp, 'TMPDIR' => $tmp,
            'XDG_CONFIG_HOME' => $tmp . '/xdg-config', 'XDG_CACHE_HOME' => $tmp . '/xdg-cache',
        ];
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
            3 => ['pipe', 'r'], // Chrome reads DevTools commands here
            4 => ['pipe', 'w'], // Chrome writes DevTools replies here
        ];
        $proc = @proc_open($cmd, $spec, $pipes, $tmp, $env);
        if (!is_resource($proc)) {
            return [0, 'could not start Chrome'];
        }
        $wp = $pipes[3];
        $rp = $pipes[4];
        stream_set_blocking($rp, false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buf      = '';
        $id       = 0;
        $events   = [];
        $deadline = microtime(true) + 40;

        // Read until a reply with this id arrives (or $until passes). Returns the decoded reply or null.
        $pump = function ($wantId, $until) use ($rp, &$buf, &$events) {
            while (true) {
                while (($pos = strpos($buf, "\0")) !== false) {
                    $msg = json_decode(substr($buf, 0, $pos), true);
                    $buf = substr($buf, $pos + 1);
                    if (!is_array($msg)) {
                        continue;
                    }
                    if (isset($msg['id']) && $msg['id'] === $wantId) {
                        return $msg;
                    }
                    if (isset($msg['method'])) {
                        $events[$msg['method']] = true;
                    }
                }
                if (microtime(true) >= $until) {
                    return null;
                }
                $r = [$rp];
                $wr = $ex = null;
                if (@stream_select($r, $wr, $ex, 0, 200000)) {
                    $chunk = fread($rp, 65536);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($rp)) {
                            return null;
                        }
                    } else {
                        $buf .= $chunk;
                    }
                }
            }
        };
        $call = function ($method, $params = [], $session = null, $timeout = 15) use (&$id, $wp, $pump, $deadline) {
            $id++;
            $m = ['id' => $id, 'method' => $method, 'params' => (object) $params];
            if ($session) {
                $m['sessionId'] = $session;
            }
            if (@fwrite($wp, json_encode($m) . "\0") === false) {
                return null;
            }
            @fflush($wp);
            return $pump($id, min($deadline, microtime(true) + $timeout));
        };

        $height = 0;
        $why    = 'no reply from Chrome';
        $target = $call('Target.createTarget', ['url' => 'about:blank']);
        $tid    = $target['result']['targetId'] ?? null;
        if ($tid) {
            $att = $call('Target.attachToTarget', ['targetId' => $tid, 'flatten' => true]);
            $sid = $att['result']['sessionId'] ?? null;
            if ($sid) {
                $call('Page.enable', [], $sid);
                $call('Emulation.setDeviceMetricsOverride', ['width' => (int) $w, 'height' => (int) $h, 'deviceScaleFactor' => 1, 'mobile' => false], $sid);
                $nav = $call('Page.navigate', ['url' => $url], $sid, 20);
                if (!empty($nav['result']['errorText'])) {
                    $why = 'navigation failed: ' . $nav['result']['errorText'];
                } else {
                    // Wait for the load event, then give the page its render wait.
                    $loadBy = min($deadline, microtime(true) + 25);
                    while (empty($events['Page.loadEventFired']) && microtime(true) < $loadBy) {
                        $pump(-1, microtime(true) + 0.3);
                    }
                    $pump(-1, min($deadline, microtime(true) + $wait));
                    $ev = $call('Runtime.evaluate', [
                        'expression'    => 'Math.max(document.documentElement ? document.documentElement.scrollHeight : 0, document.body ? document.body.scrollHeight : 0)',
                        'returnByValue' => true,
                    ], $sid);
                    $val = $ev['result']['result']['value'] ?? null;
                    if (is_numeric($val) && $val > 0) {
                        $height = (int) ceil($val);
                        $why    = '';
                    } else {
                        $why = 'page height was not returned';
                    }
                }
            } else {
                $why = 'could not attach to the page';
            }
        } else {
            $why = 'could not open a page';
        }

        // Shut Chrome down.
        $id++;
        @fwrite($wp, json_encode(['id' => $id, 'method' => 'Browser.close']) . "\0");
        @fflush($wp);
        usleep(300000);
        foreach ([3, 4, 1, 2] as $fd) {
            if (isset($pipes[$fd]) && is_resource($pipes[$fd])) {
                @fclose($pipes[$fd]);
            }
        }
        $st = proc_get_status($proc);
        if ($st['running']) {
            proc_terminate($proc);
            usleep(500000);
            $st = proc_get_status($proc);
            if ($st['running']) {
                proc_terminate($proc, 9);
            }
        }
        proc_close($proc);

        return [$height, $why];
    }

    private static function rrmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir() && !$f->isLink()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }
        @rmdir($dir);
    }

    /* ------------------------------------------------------------------ */
    /* Chrome detection                                                    */
    /* ------------------------------------------------------------------ */

    public static function detect_chrome()
    {
        $found = [];
        $roots = array_filter([getenv('PUPPETEER_CACHE_DIR') ?: '', '/opt/puppeteer-cache']);
        foreach (array_unique($roots) as $root) {
            foreach (glob(rtrim($root, '/') . '/chrome/linux-*/chrome-linux64/chrome') ?: [] as $p) {
                $found[] = $p;
            }
        }
        natsort($found);
        $found = array_reverse(array_values($found)); // newest version first
        foreach (['/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome-stable', '/usr/bin/google-chrome'] as $p) {
            $found[] = $p;
        }
        foreach ($found as $p) {
            if (is_file($p) && is_executable($p)) {
                return $p;
            }
        }
        return '';
    }

    public static function resolve_chrome($setting)
    {
        $setting = trim((string) $setting);
        if ($setting !== '') {
            return (is_file($setting) && is_executable($setting)) ? $setting : '';
        }
        return self::detect_chrome();
    }

    /* ------------------------------------------------------------------ */
    /* Output file                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Clean an output folder relative to uploads.
     * Returns '' when blank, or null if the value is not a safe relative path.
     * Allowed: letters, digits, dot, dash, underscore, with "/" between folders.
     * No "..", no absolute paths, no drive letters. Blank is not the uploads folder itself.
     */
    public static function clean_output_dir($in)
    {
        if (!is_scalar($in)) {
            return null;
        }
        $in = trim(str_replace('\\', '/', wp_unslash((string) $in)));
        if (strpos($in, "\0") !== false || preg_match('#^[a-zA-Z]:#', $in)) {
            return null;
        }
        $in = trim($in, '/');
        if ($in === '') {
            return '';
        }
        $parts = [];
        foreach (explode('/', $in) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $seg)) {
                return null;
            }
            $parts[] = $seg;
        }
        return implode('/', $parts);
    }

    /**
     * Clean an output file name (no folders; a .jpg/.png extension is dropped).
     * Returns '' when blank, or null if unsafe.
     */
    public static function clean_output_name($in)
    {
        if (!is_scalar($in)) {
            return null;
        }
        $in = trim(wp_unslash((string) $in));
        $stripped = preg_replace('/\.(jpe?g|png)$/i', '', $in);
        if (!is_string($stripped)) {
            return null;
        }
        if ($stripped === '') {
            return '';
        }
        if ($stripped === '.' || $stripped === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $stripped)) {
            return null;
        }
        return $stripped;
    }

    /**
     * Resolve where the image is saved.
     * Returns ['dir','url_base','name'] inside the uploads folder, or null when the
     * folder or file name is blank or not a safe path. Never returns the uploads folder itself.
     */
    public static function output_location($o = null)
    {
        if ($o === null) {
            $o = self::options();
        }
        $sub  = self::clean_output_dir($o['out_dir'] ?? '');
        $name = self::clean_output_name($o['out_name'] ?? '');
        if (!is_string($sub) || $sub === '' || !is_string($name) || $name === '') {
            return null;
        }
        $dirs     = wp_upload_dir(null, false);
        $base     = isset($dirs['basedir']) ? rtrim(str_replace('\\', '/', (string) $dirs['basedir']), '/') : '';
        $base_url = isset($dirs['baseurl']) ? rtrim((string) $dirs['baseurl'], '/') : '';
        if ($base === '') {
            return null;
        }
        $dir = $base . '/' . $sub;
        if (!self::path_is_uploads_subdir($dir)) {
            return null;
        }
        return [
            'dir'      => $dir,
            'url_base' => ($base_url === '' ? '' : $base_url . '/' . $sub),
            'name'     => $name,
        ];
    }

    public static function image_info()
    {
        $loc = self::output_location();
        if (!$loc) {
            return null;
        }
        foreach ([$loc['name'] . '.jpg', $loc['name'] . '.png'] as $n) {
            $path = $loc['dir'] . '/' . $n;
            if (is_file($path)) {
                $size = @getimagesize($path);
                return [
                    'path'  => $path,
                    'url'   => $loc['url_base'] . '/' . $n,
                    'mtime' => (int) filemtime($path),
                    'bytes' => (int) filesize($path),
                    'w'     => $size ? (int) $size[0] : 0,
                    'h'     => $size ? (int) $size[1] : 0,
                ];
            }
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Shortcode (read-only; never captures)                               */
    /* ------------------------------------------------------------------ */

    public static function shortcode($atts)
    {
        $a = shortcode_atts([
            'link'  => '1',
            'alt'   => 'Captured web page',
            'class' => '',
        ], $atts, 'page_capture');

        $o   = self::options();
        $img = self::image_info();
        if (!$img) {
            if (current_user_can('manage_options')) {
                if (self::required_settings_blank($o)) {
                    return '<p><em>Page Capture Shortcode: set a page URL, output folder, and file name under Settings &rarr; Page Capture before capturing. Example: https://example.com/page/ saved as '
                        . esc_html(self::example_output_path()) . '.</em></p>';
                }
                return '<p><em>Page Capture Shortcode: no image yet. Open Settings &rarr; Page Capture and press &ldquo;Refresh now&rdquo;.</em></p>';
            }
            return '';
        }

        $tag  = '<img src="' . esc_url($img['url'] . '?v=' . $img['mtime']) . '"'
              . ' alt="' . esc_attr($a['alt']) . '"'
              . ($img['w'] && $img['h'] ? ' width="' . (int) $img['w'] . '" height="' . (int) $img['h'] . '"' : '')
              . ' loading="lazy" decoding="async" style="max-width:100%;height:auto;display:block;">';

        if (filter_var($a['link'], FILTER_VALIDATE_BOOLEAN) && !empty($o['url'])) {
            $tag = '<a href="' . esc_url($o['url']) . '" target="_blank" rel="noopener">' . $tag . '</a>';
        }
        $class = trim('page-capture ' . preg_replace('/[^A-Za-z0-9_\- ]/', '', (string) $a['class']));
        return '<div class="' . esc_attr($class) . '">' . $tag . '</div>';
    }

    /* ------------------------------------------------------------------ */
    /* Admin                                                               */
    /* ------------------------------------------------------------------ */

    public static function action_links($links)
    {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=' . self::PAGE_SLUG)) . '">Settings</a>');
        return $links;
    }

    public static function admin_menu()
    {
        add_options_page('Page Capture Shortcode', 'Page Capture', 'manage_options', self::PAGE_SLUG, [__CLASS__, 'render_page']);
    }

    public static function register_settings()
    {
        register_setting('page_capture_group', self::OPT, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize'],
            'default'           => self::defaults(),
        ]);
    }

    public static function sanitize($in)
    {
        $in  = is_array($in) ? $in : [];
        $old = self::options();
        $out = $old;

        if (array_key_exists('url', $in)) {
            $raw = trim(is_scalar($in['url']) ? (string) $in['url'] : '');
            if ($raw === '') {
                $out['url'] = '';
            } else {
                $url   = esc_url_raw($raw, ['http', 'https']);
                $parts = ($url !== '') ? wp_parse_url($url) : null;
                if ($url !== '' && is_array($parts) && !empty($parts['host'])) {
                    $out['url'] = $url;
                } else {
                    self::settings_error('pcs_url', 'The target URL must be a valid http or https address. The previous value was kept.');
                }
            }
        }

        $out['width']     = max(320, min(3840, (int) ($in['width'] ?? $old['width'])));
        $out['height']    = max(200, min(10000, (int) ($in['height'] ?? $old['height'])));
        $out['full_page'] = empty($in['full_page']) ? 0 : 1;
        $out['full_max']  = max(1000, min(10000, (int) ($in['full_max'] ?? $old['full_max'])));
        $out['quality']   = max(30, min(100, (int) ($in['quality'] ?? $old['quality'])));
        $out['wait']      = max(0, min(30, (int) ($in['wait'] ?? $old['wait'])));

        $iv = (int) ($in['interval'] ?? $old['interval']);
        $out['interval'] = array_key_exists($iv, self::intervals()) ? $iv : (int) $old['interval'];

        $cp = isset($in['chrome_path']) ? trim(wp_unslash((string) $in['chrome_path'])) : '';
        if ($cp === '') {
            $out['chrome_path'] = '';
        } elseif (strpos($cp, "\0") === false && $cp[0] === '/' && is_file($cp) && is_executable($cp)) {
            $out['chrome_path'] = $cp;
        } else {
            $out['chrome_path'] = (string) $old['chrome_path'];
            self::settings_error('pcs_chrome', 'That Chrome path does not exist or is not executable. The previous value was kept.');
        }
        if (array_key_exists('out_dir', $in)) {
            $od = self::clean_output_dir($in['out_dir']);
            if ($od === null) {
                self::settings_error('pcs_out_dir', 'The output folder must be a folder inside uploads, using only letters, digits, dot, dash and underscore. ".." and absolute paths are not allowed. The previous value was kept.');
            } else {
                $out['out_dir'] = $od;
            }
        }
        if (array_key_exists('out_name', $in)) {
            $on = self::clean_output_name($in['out_name']);
            if ($on === null) {
                self::settings_error('pcs_out_name', 'The output file name must use only letters, digits, dot, dash and underscore, with no folders. The previous value was kept.');
            } else {
                $out['out_name'] = $on;
            }
        }
        return $out;
    }

    private static function settings_error($code, $message)
    {
        if (function_exists('add_settings_error')) {
            add_settings_error(self::OPT, $code, $message);
        }
    }

    public static function handle_refresh()
    {
        if (!current_user_can('manage_options')) {
            wp_die('You do not have permission to do that.', 'Forbidden', ['response' => 403]);
        }
        check_admin_referer('page_capture_refresh');

        $res = self::capture('manual');
        set_transient('page_capture_notice_' . get_current_user_id(), $res, 120);
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE_SLUG));
        exit;
    }

    private static function fmt_time($ts)
    {
        if (!$ts) {
            return 'never';
        }
        $ago = human_time_diff($ts, time());
        return wp_date('Y-m-d g:i:s A T', $ts) . ' (' . $ago . ' ago)';
    }

    public static function render_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $o      = self::options();
        $state  = self::state();
        $img    = self::image_info();
        $chrome = self::resolve_chrome($o['chrome_path']);
        $detect = self::detect_chrome();
        $next   = wp_next_scheduled(self::HOOK);

        $nkey = 'page_capture_notice_' . get_current_user_id();
        $note = get_transient($nkey);
        if ($note) {
            delete_transient($nkey);
        }
        ?>
        <div class="wrap">
            <h1>Page Capture Shortcode</h1>

            <?php if (self::required_settings_blank($o)) : ?>
                <div class="notice notice-warning">
                    <p><strong>Setup needed.</strong> Set the page URL, output folder, and output file name before capturing.
                        Nothing is written to the uploads folder until all three are filled in.
                        Example: <code>https://example.com/page/</code> with folder <code><?php echo esc_html(self::SUBDIR); ?></code>
                        and file name <code><?php echo esc_html(self::BASENAME); ?></code>
                        saves <code><?php echo esc_html(self::example_output_path()); ?></code>.</p>
                </div>
            <?php endif; ?>

            <?php if (is_array($note)) : ?>
                <div class="notice notice-<?php echo !empty($note['ok']) ? 'success' : 'error'; ?> is-dismissible">
                    <p><strong><?php echo !empty($note['ok']) ? 'Snapshot updated.' : 'Snapshot failed.'; ?></strong>
                        <?php echo esc_html($note['message']); ?></p>
                </div>
            <?php endif; ?>
            <?php settings_errors(self::OPT); ?>

            <h2>Status</h2>
            <table class="widefat striped" style="max-width:860px">
                <tbody>
                <tr><th style="width:200px">Last updated</th><td><?php echo esc_html($img ? self::fmt_time($img['mtime']) : 'never'); ?></td></tr>
                <tr><th>Last attempt</th><td><?php echo esc_html(self::fmt_time($state['last_attempt'] ?? 0)); ?>
                    <?php if (!empty($state['last_source'])) { echo ' &middot; ' . esc_html($state['last_source']); } ?>
                    <?php if (isset($state['last_seconds'])) { echo ' &middot; took ' . esc_html($state['last_seconds']) . 's'; } ?></td></tr>
                <tr><th>Last error</th><td><?php echo !empty($state['last_error']) ? '<span style="color:#b32d2e">' . esc_html($state['last_error']) . '</span>' : 'none'; ?></td></tr>
                <?php if (!empty($state['last_warning'])) : ?>
                <tr><th>Note</th><td><?php echo esc_html($state['last_warning']); ?></td></tr>
                <?php endif; ?>
                <tr><th>Image</th><td><?php
                    $loc = self::output_location($o);
                    if ($img) {
                        echo esc_html(basename($img['path']) . ' — ' . $img['w'] . ' x ' . $img['h'] . ', ' . size_format($img['bytes']));
                        echo '<br><a href="' . esc_url($img['url']) . '" target="_blank" rel="noopener">' . esc_html($img['url']) . '</a>';
                    } else {
                        echo 'none yet';
                        $sub = self::clean_output_dir($o['out_dir'] ?? '');
                        if ($loc && is_string($sub) && $sub !== '' && !empty($loc['name'])) {
                            echo ' &middot; will be saved as <code>' . esc_html('wp-content/uploads/' . $sub . '/' . $loc['name'] . '.jpg') . '</code>';
                        } elseif (self::required_settings_blank($o)) {
                            echo ' &middot; set an output folder and file name before capturing (example: <code>' . esc_html(self::example_output_path()) . '</code>)';
                        } else {
                            echo ' &middot; the output folder or file name is not a safe path inside the uploads folder';
                        }
                    }
                    ?></td></tr>
                <tr><th>Next scheduled run</th><td><?php echo $next ? esc_html(wp_date('Y-m-d g:i:s A T', $next)) : 'not scheduled (manual only)'; ?>
                    <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) { echo ' <em>(WP-Cron is disabled in wp-config, so runs only happen if something else calls wp-cron.php)</em>'; } ?></td></tr>
                <tr><th>Chrome in use</th><td><code><?php echo esc_html($chrome ?: 'not found'); ?></code>
                    <?php if ($o['chrome_path'] === '') { echo ' <em>(auto-detected)</em>'; } ?></td></tr>
                </tbody>
            </table>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:16px 0">
                <input type="hidden" name="action" value="page_capture_refresh">
                <?php wp_nonce_field('page_capture_refresh'); ?>
                <?php submit_button('Refresh now', 'primary', 'submit', false); ?>
                <span class="description">Takes a new picture right away. This can take 10 to 60 seconds. When Jetpack Boost&rsquo;s page cache is on, cached pages that show this image are cleared too.</span>
            </form>

            <?php if ($img) : ?>
                <h2>Preview</h2>
                <p><a href="<?php echo esc_url($img['url'] . '?v=' . $img['mtime']); ?>" target="_blank" rel="noopener">
                    <img src="<?php echo esc_url($img['url'] . '?v=' . $img['mtime']); ?>" alt="Current snapshot"
                         style="max-width:480px;max-height:400px;height:auto;border:1px solid #c3c4c7;background:#fff"></a></p>
            <?php endif; ?>

            <h2>Settings</h2>
            <p>Fill in the page URL, output folder, and output file name before capturing.
                Example: <code>https://example.com/page/</code>, folder <code><?php echo esc_html(self::SUBDIR); ?></code>,
                file name <code><?php echo esc_html(self::BASENAME); ?></code>
                (saves <code><?php echo esc_html(self::example_output_path()); ?></code>).</p>
            <form method="post" action="options.php">
                <?php settings_fields('page_capture_group'); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="pcs_url">Page to capture</label></th>
                        <td><input type="url" id="pcs_url" class="regular-text code" name="<?php echo esc_attr(self::OPT); ?>[url]" value="<?php echo esc_attr($o['url']); ?>" placeholder="https://example.com/page/">
                            <p class="description">Required before capturing. A full http:// or https:// address, for example <code>https://example.com/page/</code>.</p></td></tr>
                    <tr><th scope="row">Window size</th>
                        <td><input type="number" min="320" max="3840" name="<?php echo esc_attr(self::OPT); ?>[width]" value="<?php echo (int) $o['width']; ?>" style="width:90px"> &times;
                            <input type="number" min="200" max="10000" name="<?php echo esc_attr(self::OPT); ?>[height]" value="<?php echo (int) $o['height']; ?>" style="width:90px"> px
                            <p class="description">Width &times; height (default 1920 &times; 1080).</p></td></tr>
                    <tr><th scope="row">Full page</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr(self::OPT); ?>[full_page]" value="1" <?php checked(!empty($o['full_page'])); ?>> Capture the whole page, not just the window</label>
                            <p class="description">Chrome's screenshot flag can only shoot the window, so with this on the plugin first asks Chrome how tall the page is, then captures that height (up to the maximum below). If measuring fails it falls back to the window height.</p>
                            <label>Maximum full-page height <input type="number" min="1000" max="10000" name="<?php echo esc_attr(self::OPT); ?>[full_max]" value="<?php echo (int) $o['full_max']; ?>" style="width:90px"> px</label></td></tr>
                    <tr><th scope="row"><label for="pcs_q">JPG quality</label></th>
                        <td><input type="number" id="pcs_q" min="30" max="100" name="<?php echo esc_attr(self::OPT); ?>[quality]" value="<?php echo (int) $o['quality']; ?>" style="width:70px"> <span class="description">30 to 100 (default 85)</span></td></tr>
                    <tr><th scope="row"><label for="pcs_iv">Refresh interval</label></th>
                        <td><select id="pcs_iv" name="<?php echo esc_attr(self::OPT); ?>[interval]">
                                <?php foreach (self::intervals() as $m => $label) : ?>
                                    <option value="<?php echo (int) $m; ?>" <?php selected((int) $o['interval'], (int) $m); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">Uses WP-Cron, which runs when someone visits the site. Saving a new interval reschedules it.</p></td></tr>
                    <tr><th scope="row"><label for="pcs_wait">Page render wait</label></th>
                        <td><input type="number" id="pcs_wait" min="0" max="30" name="<?php echo esc_attr(self::OPT); ?>[wait]" value="<?php echo (int) $o['wait']; ?>" style="width:70px"> seconds
                            <span class="description">Virtual time Chrome gives the page to finish loading (default 6).</span></td></tr>
                    <tr><th scope="row"><label for="pcs_chrome">Chrome path</label></th>
                        <td><input type="text" id="pcs_chrome" class="regular-text code" name="<?php echo esc_attr(self::OPT); ?>[chrome_path]" value="<?php echo esc_attr($o['chrome_path']); ?>" placeholder="<?php echo esc_attr($detect ?: '/usr/bin/chromium'); ?>">
                            <p class="description">Leave blank to auto-detect<?php echo $detect ? ' (' . esc_html($detect) . ')' : ''; ?>.</p></td></tr>
                    <tr><th scope="row"><label for="pcs_out_dir">Output folder</label></th>
                        <td><code>wp-content/uploads/</code> <input type="text" id="pcs_out_dir" class="regular-text code" name="<?php echo esc_attr(self::OPT); ?>[out_dir]" value="<?php echo esc_attr($o['out_dir']); ?>" placeholder="<?php echo esc_attr(self::SUBDIR); ?>" style="width:220px">
                            <p class="description">Required before capturing. Folder inside uploads, for example <code><?php echo esc_html(self::SUBDIR); ?></code>.
                                With file name <code><?php echo esc_html(self::BASENAME); ?></code> the image is <code><?php echo esc_html(self::example_output_path()); ?></code>.
                                Letters, digits, dot, dash, and underscore only. No &ldquo;..&rdquo; or absolute paths. A blank folder is not written in the uploads folder itself.</p></td></tr>
                    <tr><th scope="row"><label for="pcs_out_name">Output file name</label></th>
                        <td><input type="text" id="pcs_out_name" class="regular-text code" name="<?php echo esc_attr(self::OPT); ?>[out_name]" value="<?php echo esc_attr($o['out_name']); ?>" placeholder="<?php echo esc_attr(self::BASENAME); ?>" style="width:220px"> .jpg
                            <p class="description">Required before capturing. Name without an extension, for example <code><?php echo esc_html(self::BASENAME); ?></code>.
                                Together with folder <code><?php echo esc_html(self::SUBDIR); ?></code> this saves <code><?php echo esc_html(self::example_output_path()); ?></code>.
                                If no image library is available the file is saved as .png.</p></td></tr>
                </table>
                <?php submit_button('Save settings'); ?>
            </form>

            <h2>Show it on a page</h2>
            <p>Add the shortcode <code>[page_capture]</code> to a page or a Shortcode block. Options:
                <code>link="0"</code> to remove the link to the live page, <code>alt="..."</code>, <code>class="..."</code>.
                The shortcode only displays the saved picture; it never takes a new one while a page loads.</p>
        </div>
        <?php
    }
}

Page_Capture_Shortcode::init();
register_activation_hook(__FILE__, ['Page_Capture_Shortcode', 'activate']);
register_deactivation_hook(__FILE__, ['Page_Capture_Shortcode', 'deactivate']);
