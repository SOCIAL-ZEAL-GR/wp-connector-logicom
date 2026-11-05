<?php
defined('ABSPATH') || exit;

final class SZ_Logicom_Admin {
    private static function e($s) { return esc_html((string) $s); }
    private static function check() { if (!current_user_can('manage_options')) wp_die('Δεν έχετε δικαίωμα πρόσβασης.', '', array('response' => 403)); }
    public static function boot() {
        SZ_Social_Zeal_Admin::boot();
        SZ_Social_Zeal_Admin::register_module('sz-logicom', array('title' => 'Logicom', 'description' => 'API → XML, δοκιμαστικός κατάλογος και ιστορικό συγχρονισμών.', 'version' => SZ_LOGICOM_VERSION));
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_head', static function () { foreach (array('sz-logicom-settings', 'sz-logicom-logs') as $slug) remove_submenu_page('social-zeal', $slug); }, 0);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_post_sz_logicom_action', array(__CLASS__, 'action'));
        add_action('wp_ajax_sz_logicom_tick', array(__CLASS__, 'tick'));
        add_filter('parent_file', static function ($p) { global $plugin_page; return isset(self::pages()[$plugin_page ?? '']) ? 'social-zeal' : $p; });
        add_filter('submenu_file', static function ($p) { global $plugin_page; return isset(self::pages()[$plugin_page ?? '']) ? 'sz-logicom' : $p; });
        add_filter('plugin_action_links_' . plugin_basename(SZ_LOGICOM_FILE), static function ($links) { array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=sz-logicom-settings')) . '">Ρυθμίσεις</a>'); return $links; });
    }
    private static function pages() { return array('sz-logicom' => 'Επισκόπηση', 'sz-logicom-settings' => 'Ρυθμίσεις', 'sz-logicom-logs' => 'Ιστορικό & Logs'); }
    public static function menu() {
        foreach (self::pages() as $slug => $label) add_submenu_page('social-zeal', 'Logicom — ' . $label, $slug === 'sz-logicom' ? 'Logicom' : 'Logicom — ' . $label, 'manage_options', $slug, array(__CLASS__, $slug === 'sz-logicom' ? 'overview' : ($slug === 'sz-logicom-settings' ? 'settings_page' : 'logs_page')));
    }
    public static function assets($hook) {
        if ($hook === 'toplevel_page_social-zeal' || strpos($hook, 'sz-logicom') !== false) wp_enqueue_style('sz-logicom', plugins_url('assets/admin.css', SZ_LOGICOM_FILE), array(), SZ_LOGICOM_VERSION);
        if (strpos($hook, 'sz-logicom') !== false) wp_enqueue_script('sz-logicom', plugins_url('assets/admin.js', SZ_LOGICOM_FILE), array(), SZ_LOGICOM_VERSION, true);
    }
    private static function header($title) {
        self::check();
        $s = SZ_Logicom_Bridge::settings();
        echo '<div class="wrap sz-oktabit sz-logicom" data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-nonce="' . esc_attr(wp_create_nonce('sz_logicom_tick')) . '"><div class="sz-heading"><div><span class="sz-brand">SOCIAL-ZEAL.GR</span><h1>Logicom — ' . self::e($title) . '</h1><p>Ανεξάρτητη γέφυρα καταλόγου · API → XML</p></div><span class="sz-version">v' . self::e(SZ_LOGICOM_VERSION) . '</span></div>';
        echo '<div class="sz-test-banner"><strong>TEST PREVIEW · ' . ($s['mode'] === 'demo' ? 'DEMO' : 'STAGING') . '</strong><span>Δοκιμαστικό περιβάλλον. Το XML δεν προορίζεται για παραγωγική εισαγωγή.</span></div>';
        echo '<a class="sz-back" href="' . esc_url(admin_url('admin.php?page=social-zeal')) . '">← Όλες οι γέφυρες</a><nav class="sz-tabs" aria-label="Επιλογές Logicom">';
        global $plugin_page;
        foreach (self::pages() as $slug => $label) echo '<a class="sz-tab' . ($plugin_page === $slug ? ' sz-tab-active' : '') . '" ' . ($plugin_page === $slug ? 'aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">' . self::e($label) . '</a>';
        echo '</nav>';
        $license = SZ_Logicom_License::current();
        echo '<div class="sz-license ' . ($license['valid'] ? 'sz-license-ok' : 'sz-license-error') . '"><strong>Άδεια / Domain:</strong> ' . self::e($license['message']) . '</div>';
        $notice = get_transient('sz_logicom_notice_' . get_current_user_id());
        if ($notice) { delete_transient('sz_logicom_notice_' . get_current_user_id()); echo '<div class="notice notice-' . ($notice['ok'] ? 'success' : 'error') . ' inline"><p>' . self::e($notice['message']) . '</p></div>'; }
    }
    private static function footer() { echo '<p class="sz-footer">Developed by <a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">SOCIAL-ZEAL.GR</a> · Demo / Staging μόνο</p></div>'; }
    private static function date($time) { return $time ? wp_date('d/m/Y H:i:s', $time) : '—'; }
    private static function form_start($verb) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sz_logicom_action"><input type="hidden" name="verb" value="' . esc_attr($verb) . '">'; wp_nonce_field('sz_logicom_action');
    }
    private static function button($verb, $label, $primary = false) { self::form_start($verb); $disabled = in_array($verb, array('start', 'test'), true) && !SZ_Logicom_License::current()['valid']; echo '<button class="button' . ($primary ? ' button-primary' : '') . '"' . ($disabled ? ' disabled' : '') . '>' . self::e($label) . '</button></form>'; }
    public static function overview() {
        self::header('Επισκόπηση');
        $s = SZ_Logicom_Bridge::settings(); $m = SZ_Logicom_Bridge::meta(); $j = SZ_Logicom_Bridge::job();
        $running = ($j['status'] ?? '') === 'running'; $diff = $m['diff'] ?? array(); $d = SZ_Logicom_Bridge::dir();
        echo '<div class="sz-grid"><section class="sz-card"><h2>Κατάλογος XML</h2><div class="sz-number">' . self::e($m['count'] ?? 0) . ' <small>προϊόντα</small></div><p>Τελευταία επιτυχία<br><strong>' . self::e(self::date($m['time'] ?? 0)) . '</strong></p><span class="sz-pill">' . self::e(strtoupper($m['mode'] ?? $s['mode'])) . '</span></section>';
        echo '<section class="sz-card"><h2>Τελευταίες αλλαγές</h2><div class="sz-diff"><span><b>' . self::e($diff['added'] ?? '—') . '</b>Προσθήκες</span><span><b>' . self::e($diff['changed'] ?? '—') . '</b>Αλλαγές</span><span><b>' . self::e($diff['removed'] ?? '—') . '</b>Αφαιρέσεις</span></div><p>' . (!empty($diff['initial']) ? 'Αρχική λήψη — δημιουργήθηκε βάση σύγκρισης.' : 'Σύγκριση με τον προηγούμενο πλήρη κατάλογο.') . '</p></section>';
        echo '<section class="sz-card"><h2>Προγραμματισμός</h2><div class="sz-number">' . ($s['interval'] ? self::e($s['interval']) . ' <small>λεπτά</small>' : '<small>Χειροκίνητα</small>') . '</div><p>Επόμενη εκτέλεση<br><strong>' . self::e(self::date(wp_next_scheduled(SZ_Logicom_Bridge::TIMER))) . '</strong></p><p class="description">Οι αυτόματες εργασίες χρησιμοποιούν το WP-Cron.</p></section></div>';
        echo '<section class="sz-card"><h2>Συγχρονισμός καταλόγου</h2><p>Στο Demo δημιουργούνται 6 συνθετικά προϊόντα, χωρίς σύνδεση με τη Logicom. Στις Ρυθμίσεις επιλέξτε «Με αλλαγές» για να ελέγξετε το ιστορικό.</p><div class="sz-actions">';
        if ($running) self::button('cancel', 'Ακύρωση εργασίας'); else self::button('start', 'Δημιουργία / Ενημέρωση XML', true);
        self::button('test', 'Έλεγχος σύνδεσης');
        echo '</div><div id="sz-lg-progress" class="sz-progress" data-running="' . ($running ? '1' : '0') . '"><span class="sz-pill">' . self::e($j['status'] ?? 'Έτοιμο') . '</span><p id="sz-lg-message" role="status">' . self::e($j['message'] ?? 'Δεν έχει εκτελεστεί ακόμη συγχρονισμός.') . '</p><small id="sz-lg-count">' . self::e($j['count'] ?? 0) . ' προϊόντα · ' . self::e($j['pages'] ?? 0) . ' σελίδες</small></div><p class="description">Η λήψη γίνεται σε παρτίδες. Όσο η σελίδα είναι ανοιχτή, προχωρά και μέσω του panel. Αν την κλείσετε, συνεχίζει με WP-Cron όταν αυτό εκτελεστεί.</p></section>';
        echo '<section class="sz-card"><h2>Σταθερό URL XML</h2><div class="sz-copy-row"><input aria-label="URL XML" id="sz-lg-url" type="text" readonly value="' . esc_attr($d['url']) . '"><button type="button" class="button" id="sz-lg-copy">Αντιγραφή URL</button>';
        if ($m && is_file($d['path'] . '/logicom.xml')) echo '<a class="button" href="' . esc_url($d['url']) . '" target="_blank" rel="noopener noreferrer">Άνοιγμα XML ↗</a>';
        echo '</div><p class="description">Το αρχείο δημιουργείται μετά την πρώτη επιτυχημένη λήψη. Είναι προσβάσιμο από το URL του και περιέχει δοκιμαστικά δεδομένα και τιμές αγοράς. Μην το συνδέσετε με ενεργό importer.</p><p><strong>Ιστορικό:</strong> έως 10 προηγούμενα XML στον υποφάκελο <code>history/</code>.</p></section>';
        self::footer();
    }
    public static function settings_page() {
        self::header('Ρυθμίσεις'); $s = SZ_Logicom_Bridge::settings(); self::form_start('save');
        echo '<section class="sz-card"><h2>Περιβάλλον και πρόγραμμα</h2><div class="sz-fields"><label>Περιβάλλον<select name="mode">';
        foreach (array('demo' => 'Demo — χωρίς εξωτερική σύνδεση', 'staging' => 'Logicom Staging — πειραματικό API') as $v => $label) echo '<option value="' . $v . '" ' . selected($s['mode'], $v, false) . '>' . self::e($label) . '</option>';
        echo '</select></label><label>Σενάριο Demo<select name="scenario"><option value="base" ' . selected($s['scenario'], 'base', false) . '>Αρχικός κατάλογος</option><option value="changed" ' . selected($s['scenario'], 'changed', false) . '>Με αλλαγές: +1 / ~2 / −1</option></select></label><label>Αυτόματη ενημέρωση<select name="interval">';
        foreach (array(0 => 'Χειροκίνητα', 5 => 'Κάθε 5 λεπτά', 15 => 'Κάθε 15 λεπτά', 30 => 'Κάθε 30 λεπτά', 60 => 'Κάθε 1 ώρα', 720 => 'Κάθε 12 ώρες') as $v => $label) echo '<option value="' . $v . '" ' . selected((int) $s['interval'], $v, false) . '>' . self::e($label) . '</option>';
        echo '</select></label></div><p class="description">Αρχική ρύθμιση: Demo / χειροκίνητα. Για αξιόπιστο ωράριο απαιτείται server cron. Το API χρησιμοποιείται μόνο με συμφωνημένα όρια κλήσεων.</p></section>';
        echo '<section class="sz-card"><h2>Πρόσβαση Logicom Staging</h2><p>Κατάσταση WordPress: <strong>' . self::e(wp_get_environment_type()) . '</strong> · Πρόσβαση Staging: <strong>' . (SZ_Logicom_Bridge::staging_allowed() ? 'επιτρέπεται' : 'κλειδωμένη') . '</strong></p><p class="description">Πριν από πραγματική δοκιμή: ενεργοποίηση λογαριασμού, δήλωση IP και επιβεβαιωμένο δείγμα υπογραφής από τη Logicom. Το PDF δεν προσδιορίζει πλήρως το IV. Η υλοποίηση AES είναι πειραματική μέχρι την επιβεβαίωση.</p><p><code>' . self::e(SZ_Logicom_API::BASE) . '</code></p><div class="sz-fields"><label>CustomerId<input type="text" name="customer_id" inputmode="numeric" value="' . esc_attr($s['customer_id']) . '"></label><label>Μορφή AccessTokenKey<select name="key_encoding"><option value="raw" ' . selected($s['key_encoding'], 'raw', false) . '>Raw — ακριβώς 32 bytes</option><option value="base64" ' . selected($s['key_encoding'], 'base64', false) . '>Base64 — αποκωδικοποίηση σε 32 bytes</option></select></label></div><p>Αποθηκευμένα κλειδιά: <strong>' . ($s['vault'] !== '' ? '•••••••• — προστατευμένα' : 'Δεν έχουν οριστεί') . '</strong></p><details><summary>Καταχώριση / αντικατάσταση κλειδιών</summary><p>Τα πεδία παραμένουν κενά. Για αλλαγή απαιτούνται όλα τα στοιχεία.</p><div class="sz-fields">';
        foreach (array('consumer_key' => 'ConsumerKey', 'consumer_secret' => 'ConsumerSecret', 'access_key' => 'AccessTokenKey', 'iv_base64' => 'IV σε Base64 — 16 bytes μετά την αποκωδικοποίηση') as $name => $label) echo '<label>' . self::e($label) . '<input type="password" autocomplete="new-password" name="' . $name . '" value="" maxlength="4096"></label>';
        echo '</div><p><label><input type="checkbox" name="replace_keys" value="1"> Αντικατάσταση των αποθηκευμένων κλειδιών</label></p></details><p><label><input type="checkbox" name="signature_confirmed" value="1" ' . checked($s['signature_confirmed'], true, false) . '> Έχω επιβεβαιώσει με τη Logicom το IV, τη μορφή κλειδιού και το προφίλ υπογραφής του εγχειριδίου.</label></p><p><label><input type="checkbox" name="clear_keys" value="1"> Διαγραφή αποθηκευμένων κλειδιών</label></p><p class="description">Τα κλειδιά προστατεύονται με AES-256-GCM και τα WordPress salts. Δεν περιλαμβάνονται στο XML ή στα logs. Η προεπισκόπηση δεν ανακτά αυτόματα credentials και δεν αποστέλλει παραγγελίες.</p></section><button class="button button-primary">Αποθήκευση ρυθμίσεων</button></form>';
        echo '<section class="sz-card" style="margin-top:24px"><h2>Άδεια χρήσης ανά domain</h2>';
        $license = SZ_Logicom_License::current();
        echo '<p>Domain εγκατάστασης: <code>' . self::e(wp_parse_url(home_url('/'), PHP_URL_HOST)) . '</code></p><p>Κατάσταση: <strong>' . self::e($license['code']) . '</strong></p>';
        if ($license['valid']) {
            echo '<p>License ID: <code>' . self::e($license['license']['license_id']) . '</code></p><p>Επιτρεπόμενα domains: ' . self::e(implode(' · ', $license['license']['domains'])) . '</p><p>Λήξη: ' . self::e($license['license']['expires_at'] ? self::date($license['license']['expires_at']) : 'Χωρίς ημερομηνία λήξης') . '</p>';
        }
        echo '<p class="description">Το ZIP περιέχει υπογεγραμμένο license.json. Για νέο domain ή ανανέωση εκδίδεται νέο αρχείο από τη SOCIAL-ZEAL.GR και αντικαθίσταται το license.json μέσω διαχείρισης αρχείων / SFTP. Το ιδιωτικό κλειδί έκδοσης δεν περιλαμβάνεται στο πρόσθετο. Η Preview δεν περιλαμβάνει ionCube ή online ενεργοποίηση / ανάκληση.</p></section>';
        self::footer();
    }
    public static function logs_page() {
        self::header('Ιστορικό & Logs');
        $logs = SZ_Logicom_Bridge::logs(); $per = (int) ($_GET['per_page'] ?? 10); if (!in_array($per, array(10, 20, 50, 100), true)) $per = 10;
        $pages = max(1, (int) ceil(count($logs) / $per)); $page = min($pages, max(1, (int) ($_GET['paged'] ?? 1)));
        echo '<section class="sz-card"><h2>Εκτελέσεις συγχρονισμού</h2><p>Διατηρούνται έως 200 εγγραφές. Τα HTTP σώματα και τα κλειδιά δεν καταγράφονται.</p><form method="get" class="sz-log-toolbar"><input type="hidden" name="page" value="sz-logicom-logs"><label>Ανά σελίδα <select name="per_page">';
        foreach (array(10, 20, 50, 100) as $n) echo '<option ' . selected($n, $per, false) . '>' . $n . '</option>';
        echo '</select></label><button class="button">Εφαρμογή</button></form><div class="sz-table-scroll"><table class="widefat striped"><thead><tr><th>Ώρα</th><th>Περιβάλλον</th><th>Κατάσταση</th><th>Προϊόντα</th><th>Προσθήκες</th><th>Αλλαγές</th><th>Αφαιρέσεις</th><th>Διάρκεια</th><th>Μήνυμα</th></tr></thead><tbody>';
        foreach (array_slice($logs, ($page - 1) * $per, $per) as $l) {
            $diff = $l['diff'] ?? array(); $initial = !empty($diff['initial']);
            echo '<tr><td>' . self::e(self::date($l['time'])) . '</td><td>' . self::e(strtoupper($l['mode'] ?? '—')) . '</td><td>' . self::e(array('success' => 'Επιτυχία', 'error' => 'Σφάλμα', 'cancelled' => 'Ακύρωση')[$l['status']] ?? $l['status']) . '</td><td>' . self::e($l['count'] ?? '—') . '</td>';
            foreach (array('added', 'changed', 'removed') as $k) echo '<td>' . self::e($initial ? 'Αρχική' : ($diff[$k] ?? '—')) . '</td>';
            echo '<td>' . self::e(isset($l['duration']) ? $l['duration'] . 's' : '—') . '</td><td>' . self::e($l['message']) . '</td></tr>';
        }
        if (!$logs) echo '<tr><td colspan="9">Δεν υπάρχουν ακόμη εκτελέσεις.</td></tr>';
        echo '</tbody></table></div><div class="tablenav-pages">';
        for ($i = 1; $i <= $pages; $i++) echo '<a ' . ($page === $i ? 'aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=sz-logicom-logs&per_page=' . $per . '&paged=' . $i)) . '">' . $i . '</a>';
        echo '</div></section>'; self::footer();
    }
    public static function action() {
        self::check(); check_admin_referer('sz_logicom_action');
        $verb = sanitize_key($_POST['verb'] ?? ''); $ok = true; $message = '';
        try {
            if ($verb === 'save') { SZ_Logicom_Bridge::save(wp_unslash($_POST)); $message = 'Οι ρυθμίσεις αποθηκεύτηκαν.'; }
            elseif ($verb === 'start') { SZ_Logicom_Bridge::start(); $message = 'Η εργασία ξεκίνησε.'; }
            elseif ($verb === 'cancel') { SZ_Logicom_Bridge::cancel(); $message = 'Η εργασία ακυρώθηκε.'; }
            elseif ($verb === 'test') $message = SZ_Logicom_Bridge::test();
            else throw new RuntimeException('Μη έγκυρη ενέργεια.');
        } catch (Throwable $e) { $ok = false; $message = $e instanceof RuntimeException ? $e->getMessage() : 'Αποτυχία ενέργειας. Ελέγξτε τις επεκτάσεις PHP.'; }
        set_transient('sz_logicom_notice_' . get_current_user_id(), array('ok' => $ok, 'message' => $message), 90);
        wp_safe_redirect(admin_url('admin.php?page=' . ($verb === 'save' ? 'sz-logicom-settings' : 'sz-logicom'))); exit;
    }
    public static function tick() {
        self::check(); check_ajax_referer('sz_logicom_tick', 'nonce');
        SZ_Logicom_Bridge::work(); $j = SZ_Logicom_Bridge::job();
        wp_send_json_success(array('status' => $j['status'] ?? 'idle', 'message' => $j['message'] ?? '', 'count' => $j['count'] ?? 0, 'pages' => $j['pages'] ?? 0));
    }
}
