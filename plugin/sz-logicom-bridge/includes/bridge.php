<?php
defined('ABSPATH') || exit;

final class SZ_Logicom_Bridge {
    const OPT = 'sz_logicom_settings';
    const JOB = 'sz_logicom_job';
    const META = 'sz_logicom_meta';
    const LOCK = 'sz_logicom_lock';
    const LOGS = 'sz_logicom_logs';
    const WORKER = 'sz_logicom_worker';
    const TIMER = 'sz_logicom_timer';
    public static function defaults() {
        return array('mode' => 'demo', 'scenario' => 'base', 'interval' => 0, 'server_ip' => '', 'customer_id' => '', 'key_encoding' => 'raw', 'signature_profile' => 'logicom_php', 'signature_confirmed' => false, 'vault' => '');
    }
    public static function settings($secrets = false) {
        $stored = (array) get_option(self::OPT, array());
        $s = array_merge(self::defaults(), $stored);
        if (!array_key_exists('signature_profile', $stored) && !empty($stored['vault'])) $s['signature_profile'] = 'custom_iv';
        if ($secrets && $s['vault'] !== '') $s = array_merge($s, SZ_Logicom_Vault::open($s['vault']));
        return $s;
    }
    public static function staging_allowed() {
        return in_array(wp_get_environment_type(), array('local', 'development', 'staging'), true) || (defined('SZ_LOGICOM_ALLOW_STAGING') && SZ_LOGICOM_ALLOW_STAGING === true);
    }
    public static function boot() {
        add_action(self::WORKER, array(__CLASS__, 'work'));
        add_action(self::TIMER, array(__CLASS__, 'automatic'));
        add_filter('cron_schedules', static function ($s) {
            foreach (array(5, 15, 30, 60, 720) as $m) $s['sz_logicom_' . $m] = array('interval' => $m * 60, 'display' => 'Logicom ' . $m . ' min');
            return $s;
        });
    }
    public static function activate() {
        add_option(self::OPT, self::defaults(), '', false);
        self::reschedule();
    }
    public static function deactivate() {
        wp_clear_scheduled_hook(self::WORKER);
        wp_clear_scheduled_hook(self::TIMER);
        // Cancel transient work only; published XML and saved settings are retained.
        $lock = self::acquire();
        if ($lock) {
            try {
                $j = self::job();
                if ($j && $j['status'] === 'running') { $j['status'] = 'cancelled'; $j['message'] = 'Διακοπή λόγω απενεργοποίησης πρόσθετου.'; self::put(self::JOB, $j); self::clean($j); }
            } finally { self::release($lock); }
        }
    }
    private static function put($name, $value) { update_option($name, $value, false); }
    private static function schedule($when) {
        wp_clear_scheduled_hook(self::WORKER);
        if (!wp_schedule_single_event($when, self::WORKER)) throw new RuntimeException('Δεν προγραμματίζεται ο worker. Ελέγξτε το WP-Cron.');
    }
    public static function reschedule() {
        wp_clear_scheduled_hook(self::TIMER);
        $s = self::settings();
        if ($s['mode'] === 'production' && !SZ_Logicom_API::production_allowed()) return;
        $minutes = (int) $s['interval'];
        if (in_array($minutes, array(5, 15, 30, 60, 720), true)) wp_schedule_event(time() + $minutes * 60, 'sz_logicom_' . $minutes, self::TIMER);
    }
    public static function save(#[SensitiveParameter] $input) {
        SZ_Logicom_License::assert_valid();
        $lock = self::acquire();
        if (!$lock) throw new RuntimeException('Εκτελείται εργασία. Δοκιμάστε ξανά σε λίγο.');
        try {
            if ((self::job()['status'] ?? '') === 'running') throw new RuntimeException('Περιμένετε ή ακυρώστε την εργασία πριν αλλάξετε ρυθμίσεις.');
            $old = self::settings();
            $s = self::defaults();
            $s['mode'] = in_array($input['mode'] ?? '', array('demo', 'staging', 'production'), true) ? $input['mode'] : $old['mode'];
            $s['scenario'] = ($input['scenario'] ?? '') === 'changed' ? 'changed' : 'base';
            $minutes = (int) ($input['interval'] ?? 0);
            if (!in_array($minutes, array(0, 5, 15, 30, 60, 720), true)) throw new RuntimeException('Μη έγκυρο διάστημα ενημέρωσης.');
            $s['interval'] = $minutes;
            $server_ip = $input['server_ip'] ?? $old['server_ip'];
            if (!is_string($server_ip)) throw new RuntimeException('Το Server IP πρέπει να είναι μία διεύθυνση IPv4 ή IPv6.');
            $s['server_ip'] = trim($server_ip);
            if ($s['server_ip'] !== '' && filter_var($s['server_ip'], FILTER_VALIDATE_IP) === false) throw new RuntimeException('Μη έγκυρο Server IP. Συμπληρώστε μία IPv4 ή IPv6, χωρίς URL, θύρα ή subnet.');
            $s['customer_id'] = trim((string) ($input['customer_id'] ?? ''));
            if ($s['customer_id'] !== '' && !preg_match('/^\d{1,20}$/D', $s['customer_id'])) throw new RuntimeException('Το CustomerId πρέπει να αποτελείται από ψηφία.');
            $s['key_encoding'] = ($input['key_encoding'] ?? '') === 'base64' ? 'base64' : 'raw';
            $s['signature_profile'] = ($input['signature_profile'] ?? $old['signature_profile']) === 'custom_iv' ? 'custom_iv' : 'logicom_php';
            $s['signature_confirmed'] = !empty($input['signature_confirmed']);
            $secret_names = array('consumer_key', 'consumer_secret', 'access_key', 'iv_base64');
            $replacing = !empty($input['replace_keys']);
            if ($replacing) {
                $keys = array();
                foreach ($secret_names as $k) {
                    $keys[$k] = trim((string) ($input[$k] ?? ''));
                    if (($keys[$k] === '' && ($k !== 'iv_base64' || $s['signature_profile'] === 'custom_iv')) || strlen($keys[$k]) > 4096 || preg_match('/[\x00-\x1F]/', $keys[$k])) throw new RuntimeException('Συμπληρώστε τα τρία κλειδιά και, για προσαρμοσμένο προφίλ, το IV.');
                }
                $s['vault'] = SZ_Logicom_Vault::seal($keys);
            } else $s['vault'] = $old['vault'];
            if (!empty($input['clear_keys'])) { $s['vault'] = ''; $s['signature_confirmed'] = false; }
            if ($s['mode'] === 'staging' && !self::staging_allowed()) throw new RuntimeException('Ορίστε το WordPress ως staging ή το SZ_LOGICOM_ALLOW_STAGING=true στο δοκιμαστικό wp-config.php.');
            if ($s['mode'] !== 'demo' && $s['vault'] !== '' && $s['customer_id'] !== '') {
                $expanded = array_merge($s, SZ_Logicom_Vault::open($s['vault']));
                new SZ_Logicom_API($expanded); // Validate locally; no network calls while saving.
            }
            self::put(self::OPT, $s);
            self::reschedule();
        } finally { self::release($lock); }
    }
    public static function dir() {
        $u = wp_upload_dir();
        if (!empty($u['error'])) throw new RuntimeException('Ο φάκελος uploads δεν είναι διαθέσιμος.');
        return array('path' => rtrim($u['basedir'], '/') . '/XMLs/logicom', 'url' => rtrim($u['baseurl'], '/') . '/XMLs/logicom/logicom.xml');
    }
    public static function job() { return (array) get_option(self::JOB, array()); }
    public static function meta() { return (array) get_option(self::META, array()); }
    public static function logs() { return (array) get_option(self::LOGS, array()); }
    public static function log($status, $message, $extra = array()) {
        $logs = self::logs();
        array_unshift($logs, array_merge(array('time' => time(), 'status' => $status, 'message' => $message), $extra));
        self::put(self::LOGS, array_slice($logs, 0, 200));
    }
    public static function acquire() {
        $now = time();
        $old = get_option(self::LOCK, null);
        if ($old !== null && is_array($old) && (int) $old['until'] < $now) self::release($old);
        $v = array('token' => wp_generate_uuid4(), 'until' => $now + 180);
        return add_option(self::LOCK, $v, '', false) ? $v : false;
    }
    public static function release($value) {
        global $wpdb;
        // Compare-and-delete prevents an old worker from deleting a newer worker's lock.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, maybe_serialize($value)));
        wp_cache_delete(self::LOCK, 'options');
    }
    private static function private_base() {
        return rtrim(get_temp_dir(), '/') . '/sz-logicom-' . substr(hash_hmac('sha256', ABSPATH, wp_salt('auth')), 0, 24);
    }
    public static function start() {
        SZ_Logicom_License::assert_valid();
        $lock = self::acquire();
        if (!$lock) throw new RuntimeException('Εκτελείται ήδη εργασία.');
        try {
            if ((self::job()['status'] ?? '') === 'running') throw new RuntimeException('Υπάρχει ήδη συγχρονισμός σε εξέλιξη.');
            if (!class_exists('XMLWriter') || !class_exists('XMLReader')) throw new RuntimeException('Απαιτούνται οι επεκτάσεις PHP XMLWriter και XMLReader.');
            $s = self::settings(true);
            if ($s['mode'] === 'production' && !SZ_Logicom_API::production_allowed()) throw new RuntimeException('Ο συγχρονισμός Production API είναι κλειδωμένος στη ρύθμιση του server.');
            if ($s['mode'] !== 'demo') new SZ_Logicom_API($s);
            $id = str_replace('-', '', wp_generate_uuid4());
            $work = self::private_base() . '/' . $id;
            if (!wp_mkdir_p($work)) throw new RuntimeException('Δεν δημιουργείται ο προσωρινός φάκελος.');
            @chmod(self::private_base(), 0700); @chmod($work, 0700);
            $j = array('id' => $id, 'mode' => $s['mode'], 'scenario' => $s['scenario'], 'status' => 'running', 'started' => time(), 'updated' => time(), 'count' => 0, 'pages' => 0, 'cursor' => '', 'seen' => array(), 'attempts' => 0, 'retry_at' => 0, 'message' => 'Αναμονή λήψης καταλόγου.');
            self::put(self::JOB, $j);
            self::schedule(time() + 1);
        } finally { self::release($lock); }
    }
    public static function automatic() {
        if (self::settings()['mode'] === 'production' && !SZ_Logicom_API::production_allowed()) return;
        if ((self::job()['status'] ?? '') === 'running') { self::work(); return; }
        try { self::start(); } catch (Throwable $e) { self::log('error', $e->getMessage()); }
    }
    public static function test() {
        SZ_Logicom_License::assert_valid();
        $lock = self::acquire();
        if (!$lock) throw new RuntimeException('Εκτελείται ήδη άλλη εργασία Logicom.');
        try {
            if ((self::job()['status'] ?? '') === 'running') throw new RuntimeException('Ολοκληρώστε ή ακυρώστε τον συγχρονισμό πριν από τον έλεγχο σύνδεσης.');
            $s = self::settings(true);
            $rows = $s['mode'] === 'demo' ? SZ_Logicom_Catalog::demo($s['scenario']) : (new SZ_Logicom_API($s))->connection_sample()['rows'];
            if (!$rows) throw new RuntimeException('Το δείγμα καταλόγου είναι κενό.');
            foreach ($rows as $row) SZ_Logicom_Catalog::normalize($row);
            return $s['mode'] === 'demo'
                ? 'Το Demo είναι έτοιμο. Δεν έγινε καμία εξωτερική κλήση.'
                : 'Επιτυχής δοκιμή της πρώτης σελίδας Logicom (' . $s['mode'] . '). Δεν δημοσιεύτηκε XML.';
        } finally {
            self::release($lock);
        }
    }
    private static function write($path, $data) {
        if (file_put_contents($path, $data, LOCK_EX) !== strlen($data)) throw new RuntimeException('Αποτυχία εγγραφής αρχείου. Το προηγούμενο XML διατηρήθηκε.');
    }
    private static function workdir($j) { return self::private_base() . '/' . $j['id']; }
    public static function work() {
        $lock = self::acquire();
        if (!$lock) return;
        $j = self::job();
        try {
            if (!$j || $j['status'] !== 'running') return;
            if ((int) ($j['retry_at'] ?? 0) > time()) { self::schedule($j['retry_at']); return; }
            SZ_Logicom_License::assert_valid();
            if ($j['pages'] >= 10000 || time() - $j['started'] > 86400) throw new RuntimeException('Υπέρβαση ορίου συγχρονισμού.');
            if (!is_dir(self::workdir($j))) throw new RuntimeException('Χάθηκε ο προσωρινός κατάλογος. Ξεκινήστε νέα λήψη.');
            $s = self::settings(true);
            if ($j['mode'] !== $s['mode']) throw new RuntimeException('Οι ρυθμίσεις άλλαξαν κατά τον συγχρονισμό.');
            if ($j['mode'] === 'demo') {
                $all = SZ_Logicom_Catalog::demo($j['scenario']);
                $offset = $j['pages'] * 2;
                $result = array('rows' => array_slice($all, $offset, 2), 'next' => $offset + 2 < count($all) ? 'demo-page-' . ($j['pages'] + 1) : '');
            } else $result = (new SZ_Logicom_API($s))->page($j['cursor']);
            if (!$result['rows']) throw new RuntimeException('Κενή σελίδα καταλόγου. Το προηγούμενο XML διατηρήθηκε.');
            $next = $result['next'];
            if ($next !== '' && isset($j['seen']['cursor:' . $next])) throw new RuntimeException('Επαναλαμβανόμενη σελιδοποίηση από το API.');
            $rows = array();
            foreach ($result['rows'] as $row) $rows[] = SZ_Logicom_Catalog::normalize($row);
            self::write(self::workdir($j) . '/page-' . $j['pages'] . '.json', wp_json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $j['pages']++; $j['count'] += count($rows); $j['updated'] = time(); $j['attempts'] = 0; $j['retry_at'] = 0;
            if ($j['count'] > 100000) throw new RuntimeException('Ο κατάλογος ξεπέρασε τα 100.000 προϊόντα.');
            $j['cursor'] = $next;
            if ($next !== '') $j['seen']['cursor:' . $next] = true;
            $j['message'] = 'Λήψη ' . $j['count'] . ' προϊόντων σε ' . $j['pages'] . ' σελίδες.';
            if ($next === '') {
                $meta = self::publish($j);
                $j['status'] = 'success'; $j['message'] = 'Ολοκληρώθηκε η δημιουργία XML.';
                self::log('success', $j['message'], array('mode' => $j['mode'], 'count' => $j['count'], 'duration' => time() - $j['started'], 'diff' => $meta['diff']));
                self::clean($j);
                wp_clear_scheduled_hook(self::WORKER);
            } else self::schedule(time() + 3);
            self::put(self::JOB, $j);
        } catch (SZ_Logicom_Retry $e) {
            $j['attempts']++;
            if ($j['attempts'] > 3) self::fail($j, 'Το API δεν ανταποκρίθηκε μετά από 3 επαναλήψεις.');
            else {
                $delay = 60 * (2 ** ($j['attempts'] - 1));
                $j['retry_at'] = time() + $delay; $j['message'] = 'Προσωρινό σφάλμα API. Νέα προσπάθεια σε ' . $delay . ' δευτερόλεπτα.';
                self::put(self::JOB, $j); self::schedule($j['retry_at']);
            }
        } catch (Throwable $e) {
            if ($j) self::fail($j, $e instanceof RuntimeException ? $e->getMessage() : 'Εσωτερικό σφάλμα επεξεργασίας. Ελέγξτε τις απαιτήσεις PHP.');
        } finally { self::release($lock); }
    }
    private static function fail($j, $message) {
        $j['status'] = 'error'; $j['message'] = $message; $j['updated'] = time(); self::put(self::JOB, $j);
        self::log('error', $message, array('mode' => $j['mode'], 'count' => $j['count']));
        self::clean($j); wp_clear_scheduled_hook(self::WORKER);
    }
    public static function cancel() {
        $lock = self::acquire();
        if (!$lock) throw new RuntimeException('Η τρέχουσα παρτίδα εκτελείται. Δοκιμάστε ξανά σε λίγο.');
        try {
            $j = self::job();
            if (($j['status'] ?? '') !== 'running') return;
            $j['status'] = 'cancelled'; $j['message'] = 'Η εργασία ακυρώθηκε. Το τελευταίο XML διατηρήθηκε.'; $j['updated'] = time();
            self::put(self::JOB, $j); self::log('cancelled', $j['message']); self::clean($j); wp_clear_scheduled_hook(self::WORKER);
        } finally { self::release($lock); }
    }
    private static function clean($j) {
        if (!preg_match('/^[a-f0-9]{32}$/D', $j['id'] ?? '')) return;
        $dir = self::workdir($j);
        foreach (glob($dir . '/page-*.json') ?: array() as $p) @unlink($p);
        if (is_dir($dir)) @rmdir($dir);
    }
    private static function publish($j) {
        SZ_Logicom_License::assert_valid();
        $d = self::dir(); $dir = $d['path']; $dest = $dir . '/logicom.xml';
        if (!wp_mkdir_p($dir . '/history')) throw new RuntimeException('Δεν δημιουργείται ο φάκελος XML.');
        if (file_exists($dest)) {
            $r = new XMLReader();
            if (!$r->open($dest, null, LIBXML_NONET)) throw new RuntimeException('Δεν διαβάζεται το υπάρχον XML.');
            $owned = false;
            while ($r->read()) {
                if ($r->nodeType === XMLReader::DOC_TYPE) break;
                if ($r->nodeType === XMLReader::ELEMENT) { $owned = $r->name === 'root' && $r->getAttribute('generator') === 'sz-logicom-bridge'; break; }
            }
            $r->close();
            if (!$owned) throw new RuntimeException('Υπάρχει ξένο αρχείο logicom.xml. Μετακινήστε το πριν από τη δοκιμή.');
        }
        $tmp = $dir . '/.logicom-' . $j['id'] . '.tmp';
        $index_path = $dir . '/.index-' . $j['id'] . '.json';
        $xml = new XMLWriter();
        try {
            if (!$xml->openUri($tmp)) throw new RuntimeException('Αποτυχία ανοίγματος προσωρινού XML.');
            $xml->setIndent(true); $xml->startDocument('1.0', 'UTF-8'); $xml->startElement('root');
            $xml->writeAttribute('generator', 'sz-logicom-bridge'); $xml->writeAttribute('version', SZ_LOGICOM_VERSION);
            $xml->writeAttribute('environment', $j['mode']); $xml->writeAttribute('test_data', $j['mode'] === 'production' ? '0' : '1'); $xml->writeAttribute('generated_at', gmdate('c'));
            $new = array();
            for ($page = 0; $page < $j['pages']; $page++) {
                $rows = json_decode((string) file_get_contents(self::workdir($j) . '/page-' . $page . '.json'), true);
                if (!is_array($rows) || !$rows) throw new RuntimeException('Λείπει τμήμα του προσωρινού καταλόγου.');
                foreach ($rows as $row) {
                    $key = 'sku:' . $row['sku'];
                    if (isset($new[$key])) throw new RuntimeException('Εντοπίστηκε διπλό SKU. Το προηγούμενο XML διατηρήθηκε.');
                    $new[$key] = hash('sha256', wp_json_encode($row));
                    SZ_Logicom_Catalog::write_item($xml, $row);
                }
            }
            if (!$new || count($new) !== $j['count']) throw new RuntimeException('Ασυμφωνία πλήθους προϊόντων.');
            $xml->endElement(); $xml->endDocument(); $xml->flush(); unset($xml);
            $reader = new XMLReader(); $valid_count = 0; $errors = libxml_use_internal_errors(true);
            try {
                if (!$reader->open($tmp, null, LIBXML_NONET)) throw new RuntimeException('Δεν διαβάζεται το νέο XML.');
                while ($reader->read()) if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 1 && $reader->name === 'item') $valid_count++;
                if (libxml_get_errors() || $valid_count !== count($new)) throw new RuntimeException('Αποτυχία ελέγχου εγκυρότητας XML.');
            } finally { $reader->close(); libxml_clear_errors(); libxml_use_internal_errors($errors); }
            $old_meta = self::meta(); $old = array();
            if (($old_meta['mode'] ?? '') === $j['mode'] && !empty($old_meta['index']) && preg_match('/^\.index-[a-f0-9]{32}\.json$/D', $old_meta['index'])) {
                $old = json_decode((string) @file_get_contents($dir . '/' . $old_meta['index']), true);
                if (!is_array($old)) $old = array();
            }
            $diff = array('initial' => !$old, 'added' => 0, 'changed' => 0, 'removed' => 0);
            if ($old) {
                if (count($new) < count($old) * 0.5) throw new RuntimeException('Ο νέος κατάλογος είναι μικρότερος από το 50% του προηγούμενου. Απαιτείται έλεγχος πριν από αντικατάσταση.');
                $diff['added'] = count(array_diff_key($new, $old)); $diff['removed'] = count(array_diff_key($old, $new));
                foreach (array_intersect_key($new, $old) as $sku => $hash) if ($old[$sku] !== $hash) $diff['changed']++;
            }
            self::write($index_path, wp_json_encode($new));
            $stamp = microtime(true);
            $history_name = 'logicom-' . gmdate('Ymd-His', (int) $stamp) . '-' . sprintf('%06d', (int) (($stamp - floor($stamp)) * 1000000)) . '-' . $j['id'] . '.xml';
            if (file_exists($dest) && !copy($dest, $dir . '/history/' . $history_name)) throw new RuntimeException('Αποτυχία διατήρησης προηγούμενης έκδοσης.');
            if (!rename($tmp, $dest)) throw new RuntimeException('Αποτυχία δημοσίευσης XML.');
            @chmod($dest, 0644);
            $meta = array('time' => time(), 'mode' => $j['mode'], 'count' => count($new), 'bytes' => filesize($dest), 'sha256' => hash_file('sha256', $dest), 'index' => basename($index_path), 'diff' => $diff);
            self::put(self::META, $meta);
            if (!empty($old_meta['index']) && preg_match('/^\.index-[a-f0-9]{32}\.json$/D', $old_meta['index']) && $old_meta['index'] !== basename($index_path)) @unlink($dir . '/' . $old_meta['index']);
            $history = glob($dir . '/history/logicom-*.xml') ?: array();
            rsort($history, SORT_STRING);
            foreach (array_slice($history, 10) as $path) @unlink($path);
            return $meta;
        } catch (Throwable $e) { if (isset($xml)) { $xml->flush(); unset($xml); } @unlink($tmp); @unlink($index_path); throw $e; }
    }
}
