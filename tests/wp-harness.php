<?php
/** Deterministic WordPress doubles. This is NOT a substitute for a real WordPress staging install. */
define('ABSPATH', __DIR__ . '/site/');
if (!defined('SZ_TEST_UPLOADS')) define('SZ_TEST_UPLOADS', __DIR__ . '/runtime/uploads');
$GLOBALS['opts'] = array(); $GLOBALS['hooks'] = array(); $GLOBALS['cron'] = array(); $GLOBALS['transients'] = array();
$GLOBALS['host'] = 'staging.onething.gr'; $GLOBALS['env'] = 'staging'; $GLOBALS['cap'] = true; $GLOBALS['nonce_ok'] = true;
$GLOBALS['http_queue'] = array(); $GLOBALS['http_calls'] = array(); $GLOBALS['menu'] = array(); $GLOBALS['submenu'] = array();
class FakeDB {
    public $options = 'wp_options';
    public function prepare($sql, ...$values) { return $values; }
    public function query($args) {
        if (isset($GLOBALS['opts'][$args[0]]) && serialize($GLOBALS['opts'][$args[0]]) === $args[1]) { unset($GLOBALS['opts'][$args[0]]); return 1; }
        return 0;
    }
}
$GLOBALS['wpdb'] = new FakeDB();
function get_option($k, $default = false) { return $GLOBALS['opts'][$k] ?? $default; }
function add_option($k, $v, $unused = '', $autoload = null) { if (array_key_exists($k, $GLOBALS['opts'])) return false; $GLOBALS['opts'][$k] = $v; return true; }
function update_option($k, $v, $autoload = null) { if (($GLOBALS['fail_option'] ?? '') === $k) return false; $GLOBALS['opts'][$k] = $v; return true; }
function wp_cache_delete(...$args) {}
function maybe_serialize($v) { return serialize($v); }
function wp_salt($v) { return 'TEST_ONLY_SALT_NOT_A_PRODUCTION_SECRET_' . $v; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags | JSON_THROW_ON_ERROR); }
function wp_generate_uuid4() { $r = bin2hex(random_bytes(16)); return substr($r,0,8).'-'.substr($r,8,4).'-'.substr($r,12,4).'-'.substr($r,16,4).'-'.substr($r,20); }
function wp_get_environment_type() { return $GLOBALS['env']; }
function is_ssl() { return $GLOBALS['ssl'] ?? true; }
function get_temp_dir() { return __DIR__ . '/runtime/private/'; }
function wp_mkdir_p($p) { return is_dir($p) || mkdir($p, 0777, true); }
function wp_upload_dir() { return array('basedir' => SZ_TEST_UPLOADS, 'baseurl' => 'https://' . $GLOBALS['host'] . '/wp-content/uploads', 'error' => false); }
function home_url($s = '') { return 'https://' . $GLOBALS['host'] . $s; }
function wp_parse_url($v, $component = -1) { return parse_url($v, $component); }
function wp_clear_scheduled_hook($k) { unset($GLOBALS['cron'][$k]); return 1; }
function wp_schedule_single_event($t, $k) { $GLOBALS['cron'][$k] = $t; return true; }
function wp_schedule_event($t, $recurrence, $k) { $GLOBALS['cron'][$k] = $t; return true; }
function wp_next_scheduled($k) { return $GLOBALS['cron'][$k] ?? false; }
function add_action($k, $v, $priority = 10, $args = 1) { $GLOBALS['hooks'][$k][$priority][] = $v; }
function add_filter(...$args) { add_action(...$args); }
function register_activation_hook(...$a) {}
function register_deactivation_hook(...$a) {}
function plugin_basename($p) { return basename(dirname($p)) . '/' . basename($p); }
function wp_safe_remote_get($url, $args) {
    $GLOBALS['http_calls'][] = array('url' => $url, 'args' => $args);
    if (!$GLOBALS['http_queue']) throw new RuntimeException('Unexpected network request in test.');
    return array_shift($GLOBALS['http_queue']);
}
function is_wp_error($v) { return $v instanceof WP_Error; }
class WP_Error {}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function current_user_can($cap) { return $GLOBALS['cap']; }
function wp_die(...$a) { throw new RuntimeException('WP_DIE'); }
function check_admin_referer($a) { if (!$GLOBALS['nonce_ok']) throw new RuntimeException('BAD_NONCE'); }
function check_ajax_referer(...$a) { check_admin_referer('x'); }
function wp_create_nonce($a) { return 'TEST_NONCE'; }
function wp_nonce_field($a) { echo '<input type="hidden" name="_wpnonce" value="TEST_NONCE">'; }
function get_current_user_id() { return 1; }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $ttl) { $GLOBALS['transients'][$k] = $v; }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); }
function esc_html($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_attr($v) { return esc_html($v); }
function esc_url($v) { return esc_html($v); }
function admin_url($s = '') { return '/wp-admin/' . $s; }
function plugins_url($s, $file) { return '/assets/' . $s; }
function selected($a, $b, $echo = true) { $v = (string)$a === (string)$b ? ' selected="selected"' : ''; if($echo) echo $v; return $v; }
function checked($a, $b, $echo = true) { $v = (bool)$a === (bool)$b ? ' checked="checked"' : ''; if($echo) echo $v; return $v; }
function wp_date($f, $t) { return (new DateTimeImmutable('@' . (int)$t))->setTimezone(new DateTimeZone('Europe/Athens'))->format($f); }
function add_menu_page($title, $label, $cap, $slug, ...$rest) { $GLOBALS['menu'][] = array($label, $cap, $slug); }
function add_submenu_page($parent, $title, $label, $cap, $slug, $callback) { $GLOBALS['submenu'][$parent][$slug] = array($label,$cap,$callback); }
function remove_submenu_page($parent, $slug) { unset($GLOBALS['submenu'][$parent][$slug]); }
function wp_enqueue_style(...$a) {}
function wp_enqueue_script(...$a) {}
function wp_unslash($v) { return $v; }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_-]/','',strtolower($v)); }
function wp_send_json_success($v) { throw new RuntimeException('JSON_SUCCESS'); }
require __DIR__ . '/../plugin/sz-logicom-bridge/sz-logicom-bridge.php';
