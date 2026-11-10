<?php
defined('ABSPATH') || exit;

final class SZ_Logicom_Admin {
    private static function e($s) { return esc_html((string) $s); }
    private static function check() { if (!current_user_can('manage_options')) wp_die('Δεν έχετε δικαίωμα πρόσβασης.', '', array('response' => 403)); }
    public static function boot() {
        SZ_Social_Zeal_Admin::boot();
        SZ_Social_Zeal_Admin::register_module('sz-logicom', array('title' => 'Logicom', 'description' => 'Αρχική ενεργοποίηση Quick-Connect, API → XML και ιστορικό συγχρονισμών.', 'version' => SZ_LOGICOM_VERSION));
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
        foreach (self::pages() as $slug => $label) add_submenu_page('social-zeal', 'Logicom | ' . $label, $slug === 'sz-logicom' ? 'Logicom' : 'Logicom | ' . $label, 'manage_options', $slug, array(__CLASS__, $slug === 'sz-logicom' ? 'overview' : ($slug === 'sz-logicom-settings' ? 'settings_page' : 'logs_page')));
    }
    public static function assets($hook) {
        if ($hook === 'toplevel_page_social-zeal' || strpos($hook, 'sz-logicom') !== false) wp_enqueue_style('sz-logicom', plugins_url('assets/admin.css', SZ_LOGICOM_FILE), array(), SZ_LOGICOM_VERSION);
        if (strpos($hook, 'sz-logicom') !== false) wp_enqueue_script('sz-logicom', plugins_url('assets/admin.js', SZ_LOGICOM_FILE), array(), SZ_LOGICOM_VERSION, true);
    }
    private static function header($title) {
        self::check();
        $s = SZ_Logicom_Bridge::settings();
        echo '<div class="wrap sz-oktabit sz-logicom" data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '" data-nonce="' . esc_attr(wp_create_nonce('sz_logicom_tick')) . '"><div class="sz-heading"><div><span class="sz-brand">SOCIAL-ZEAL.GR</span><h1>Logicom | ' . self::e($title) . '</h1><p>Ανεξάρτητη γέφυρα καταλόγου · API → XML</p></div><span class="sz-version">v' . self::e(SZ_LOGICOM_VERSION) . '</span></div>';
        if ($s['mode'] === 'demo') echo '<div class="sz-test-banner"><strong>DEMO</strong><span>Συνθετικά προϊόντα για δοκιμές. Μην συνδέσετε το Demo XML με ενεργό importer.</span></div>';
        elseif ($s['vault'] === '' || $s['customer_id'] === '') echo '<div class="sz-test-banner"><strong>Μη συνδεδεμένο</strong><span>Ανοίξτε τις Ρυθμίσεις για αρχική ενεργοποίηση με το Username και Password της Logicom.</span></div>';
        elseif ($s['mode'] === 'staging') echo '<div class="sz-test-banner"><strong>STAGING API</strong><span>Σύνδεση στο δοκιμαστικό περιβάλλον της Logicom.</span></div>';
        elseif (!SZ_Logicom_API::production_allowed(true)) echo '<div class="sz-test-banner"><strong>Production API κλειδωμένο</strong><span>Οι εξωτερικές κλήσεις απαιτούν ρητή ρύθμιση στον server.</span></div>';
        elseif (!SZ_Logicom_API::production_allowed()) echo '<div class="sz-test-banner"><strong>Production API · Έλεγχος σύνδεσης</strong><span>Επιτρέπεται δοκιμή μίας σελίδας χωρίς δημοσίευση XML. Ο συγχρονισμός παραμένει κλειδωμένος.</span></div>';
        else echo '<div class="sz-license sz-license-ok"><strong>Production API</strong> · Ο συγχρονισμός έχει επιτραπεί στη ρύθμιση του server.</div>';
        echo '<a class="sz-back" href="' . esc_url(admin_url('admin.php?page=social-zeal')) . '">← Όλες οι γέφυρες</a><nav class="sz-tabs" aria-label="Επιλογές Logicom">';
        global $plugin_page;
        foreach (self::pages() as $slug => $label) echo '<a class="sz-tab' . ($plugin_page === $slug ? ' sz-tab-active' : '') . '" ' . ($plugin_page === $slug ? 'aria-current="page"' : '') . ' href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">' . self::e($label) . '</a>';
        echo '</nav>';
        $license = SZ_Logicom_License::current();
        echo '<div class="sz-license ' . ($license['valid'] ? 'sz-license-ok' : 'sz-license-error') . '"><strong>Άδεια / Domain:</strong> ' . self::e($license['message']) . '</div>';
        $notice = get_transient('sz_logicom_notice_' . get_current_user_id());
        if ($notice) { delete_transient('sz_logicom_notice_' . get_current_user_id()); echo '<div class="notice notice-' . ($notice['ok'] ? 'success' : 'error') . ' inline"><p>' . self::e($notice['message']) . '</p></div>'; }
    }
    private static function footer() { echo '<p class="sz-footer">Developed by <a href="https://social-zeal.gr" target="_blank" rel="noopener noreferrer">SOCIAL-ZEAL.GR</a> · Logicom Quick-Connect</p></div>'; }
    private static function date($time) { return $time ? wp_date('d/m/Y H:i:s', $time) : '—'; }
    private static function form_start($verb) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="sz_logicom_action"><input type="hidden" name="verb" value="' . esc_attr($verb) . '">'; wp_nonce_field('sz_logicom_action');
    }
    private static function button($verb, $label, $primary = false) {
        self::form_start($verb);
        $disabled = false;
        if (in_array($verb, array('start', 'test'), true)) {
            $s = SZ_Logicom_Bridge::settings();
            $disabled = !SZ_Logicom_License::current()['valid']
                || ($s['mode'] === 'production' && !SZ_Logicom_API::production_allowed($verb === 'test'));
        } echo '<button class="button' . ($primary ? ' button-primary' : '') . '"' . ($disabled ? ' disabled' : '') . '>' . self::e($label) . '</button></form>'; }
    public static function overview() {
        self::header('Επισκόπηση');
        $s = SZ_Logicom_Bridge::settings(); $m = SZ_Logicom_Bridge::meta(); $j = SZ_Logicom_Bridge::job();
        $running = ($j['status'] ?? '') === 'running'; $diff = $m['diff'] ?? array(); $d = SZ_Logicom_Bridge::dir();
        echo '<div class="sz-grid"><section class="sz-card"><h2>Κατάλογος XML</h2><div class="sz-number">' . self::e($m['count'] ?? 0) . ' <small>προϊόντα</small></div><p>Τελευταία επιτυχία<br><strong>' . self::e(self::date($m['time'] ?? 0)) . '</strong></p><span class="sz-pill">' . self::e(strtoupper($m['mode'] ?? $s['mode'])) . '</span></section>';
        echo '<section class="sz-card"><h2>Τελευταίες αλλαγές</h2><div class="sz-diff"><span><b>' . self::e($diff['added'] ?? '—') . '</b>Προσθήκες</span><span><b>' . self::e($diff['changed'] ?? '—') . '</b>Αλλαγές</span><span><b>' . self::e($diff['removed'] ?? '—') . '</b>Αφαιρέσεις</span></div><p>' . (!empty($diff['initial']) ? 'Αρχική λήψη — δημιουργήθηκε βάση σύγκρισης.' : 'Σύγκριση με τον προηγούμενο πλήρη κατάλογο.') . '</p></section>';
        echo '<section class="sz-card"><h2>Προγραμματισμός</h2><div class="sz-number">' . ($s['interval'] ? self::e($s['interval']) . ' <small>λεπτά</small>' : '<small>Χειροκίνητα</small>') . '</div><p>Επόμενη εκτέλεση<br><strong>' . self::e(self::date(wp_next_scheduled(SZ_Logicom_Bridge::TIMER))) . '</strong></p><p class="description">Οι αυτόματες εργασίες χρησιμοποιούν το WP-Cron.</p></section></div>';
        if (($m['mode'] ?? '') === 'demo' && $s['mode'] !== 'demo') echo '<div class="sz-test-banner"><strong>Προηγούμενο XML: DEMO</strong><span>Το υπάρχον αρχείο έχει δοκιμαστικά δεδομένα. Περιμένετε επιτυχή πλήρη λήψη από το πραγματικό API πριν το συνδέσετε με importer.</span></div>';
        echo '<section class="sz-card"><h2>Συγχρονισμός καταλόγου</h2><p>' . ($s['mode'] === 'demo' ? 'Το Demo δημιουργεί 6 συνθετικά προϊόντα χωρίς εξωτερική σύνδεση. Το σενάριο «Με αλλαγές» επιτρέπει δοκιμή του ιστορικού.' : 'Μετά την αρχική ενεργοποίηση, ελέγξτε τη σύνδεση και δημιουργήστε τον πλήρη κατάλογο XML. Η αποθήκευση κλειδιών δεν ξεκινά αυτόματα συγχρονισμό.') . '</p><div class="sz-actions">';
        if ($running) self::button('cancel', 'Ακύρωση εργασίας'); else self::button('start', 'Δημιουργία / Ενημέρωση XML', true);
        self::button('test', 'Έλεγχος σύνδεσης');
        echo '</div><div id="sz-lg-progress" class="sz-progress" data-running="' . ($running ? '1' : '0') . '"><span class="sz-pill">' . self::e($j['status'] ?? 'Έτοιμο') . '</span><p id="sz-lg-message" role="status">' . self::e($j['message'] ?? 'Δεν έχει εκτελεστεί ακόμη συγχρονισμός.') . '</p><small id="sz-lg-count">' . self::e($j['count'] ?? 0) . ' προϊόντα · ' . self::e($j['pages'] ?? 0) . ' σελίδες</small></div><p class="description">Η λήψη γίνεται σε παρτίδες. Όσο η σελίδα είναι ανοιχτή, προχωρά και μέσω του panel. Αν την κλείσετε, συνεχίζει με WP-Cron όταν αυτό εκτελεστεί.</p></section>';
        echo '<section class="sz-card"><h2>Σταθερό URL XML</h2><div class="sz-copy-row"><input aria-label="URL XML" id="sz-lg-url" type="text" readonly value="' . esc_attr($d['url']) . '"><button type="button" class="button" id="sz-lg-copy">Αντιγραφή URL</button>';
        if ($m && is_file($d['path'] . '/logicom.xml')) echo '<a class="button" href="' . esc_url($d['url']) . '" target="_blank" rel="noopener noreferrer">Άνοιγμα XML ↗</a>';
        echo '</div><p class="description">Το αρχείο δημιουργείται μετά την πρώτη επιτυχημένη πλήρη λήψη. Είναι προσβάσιμο από το URL του και περιέχει τιμές αγοράς. Ελέγξτε το περιεχόμενο πριν το συνδέσετε με importer.</p><p><strong>Ιστορικό:</strong> έως 10 προηγούμενα XML στον υποφάκελο <code>history/</code>.</p></section>';
        self::footer();
    }
    private static function activation_panel($s) {
        $state = SZ_Logicom_Credentials::state();
        $configured = $s['vault'] !== '' && $s['customer_id'] !== '';
        $licensed = SZ_Logicom_License::current()['valid'];
        $backup = SZ_Logicom_Credentials::has_backup();
        echo '<section class="sz-card"><h2>1. Αρχική ενεργοποίηση Logicom</h2><p>Η εφάπαξ αρχική κλήση γίνεται από τον server του site. Η πλήρης απάντηση διατηρείται κρυπτογραφημένη και το πρόσθετο αναγνωρίζει τα τέσσερα API credentials σε JSON ή XML.</p>';
        if ($configured) echo '<div class="sz-license sz-license-ok"><strong>Τα API credentials έχουν καταχωριστεί.</strong> Δεν απαιτείται νέα κλήση GetCredentials. Επιστρέψτε στην Επισκόπηση για έλεγχο σύνδεσης.</div>';
        if ($state) echo '<p>Τελευταία προσπάθεια: <strong>' . self::e(self::date($state['started'] ?? 0)) . '</strong> · Κατάσταση: <strong>' . self::e($state['status'] ?? '') . '</strong>' . (isset($state['http_status']) ? ' · HTTP ' . self::e($state['http_status']) : '') . '</p>';
        if (!is_ssl()) echo '<div class="notice notice-error inline"><p>Ανοίξτε το διαχειριστικό με HTTPS για ενεργοποίηση ή ανάκτηση.</p></div>';
        if ($backup && (!$configured || ($state['status'] ?? '') !== 'stored')) {
            $responses = array(); $diagnostic = null; $local_error = '';
            if (is_ssl() && $licensed) {
                try { $responses = SZ_Logicom_Credentials::responses(); $diagnostic = SZ_Logicom_Credentials::diagnostic(); }
                catch (Throwable $e) { $local_error = $e instanceof RuntimeException ? $e->getMessage() : 'Δεν διαβάζεται το αντίγραφο.'; }
            }
            $successful = array_filter($responses, static fn($r) => $r['http_status'] === 200);
            if ($successful) {
                echo '<div class="sz-test-banner"><strong>Υπάρχει αποθηκευμένη απάντηση HTTP 200</strong><span>Η ανάκτηση ελέγχει το τοπικό αντίγραφο. Δεν κάνει νέα κλήση στη Logicom.</span></div>';
                self::form_start('recover');
                echo '<label>Αποθηκευμένη απάντηση <select name="response_id">';
                foreach ($successful as $r) echo '<option value="' . esc_attr($r['id']) . '">' . self::e(self::date($r['received'])) . ' · HTTP 200</option>';
                echo '</select></label><p><button class="button button-primary">Ανάκτηση από αποθηκευμένη απάντηση</button></p></form>';
            } elseif (is_ssl() && $licensed && !$local_error) {
                echo '<div class="notice notice-error inline"><p><strong>Δεν υπάρχει αποθηκευμένη απάντηση HTTP 200.</strong> Το τωρινό αντίγραφο είναι απόρριψη και δεν μπορεί να δώσει credentials. Μην κάνετε νέα κλήση πριν από έλεγχο / επανέκδοση από τη Logicom.</p></div>';
            }
            if (!empty($diagnostic['provider_error_message'])) echo '<p><strong>Αναγνωρισμένο μήνυμα προμηθευτή:</strong> ' . self::e($diagnostic['provider_error_message']) . '</p>';
            if ($responses) {
                echo '<p><strong>Διαθέσιμα τοπικά αντίγραφα:</strong></p><ul>';
                foreach ($responses as $r) echo '<li>' . self::e(self::date($r['received'])) . ' · HTTP ' . self::e($r['http_status']) . '</li>';
                echo '</ul>';
            }
            if (is_ssl() && $licensed) {
                echo '<details open><summary><strong>Διάγνωση χωρίς κωδικούς</strong></summary><p>Περιλαμβάνει μορφή, μέγεθος, αναμενόμενα ονόματα πεδίων και κατηγορία αναγνωρισμένου σφάλματος. Δεν εμφανίζει κλειδιά ή αυθαίρετο περιεχόμενο της απάντησης. Το μηδέν νέων κλήσεων αφορά μόνο αυτή τη διάγνωση.</p>';
                if ($diagnostic !== null) echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f6f7f7;padding:12px" dir="ltr">' . self::e(wp_json_encode($diagnostic, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre>';
                elseif ($local_error) echo '<p>' . self::e($local_error) . '</p>';
                echo '</details>';
            }
        }
        if (!$configured && !SZ_Logicom_Credentials::retrieval_allowed()) {
            echo '<p class="description">Η εφάπαξ ανάκτηση GetCredentials είναι κλειδωμένη στη ρύθμιση του server. Μπορείτε να καταχωρίσετε ήδη αποθηκευμένα REST API credentials παρακάτω.</p>';
        }
        if (!$configured && SZ_Logicom_Credentials::retrieval_allowed()) {
            if ($state) echo '<details style="margin-top:20px"><summary>Νέα κλήση μόνο μετά από reset από τη Logicom</summary><p>Μην κάνετε νέα κλήση για πρόβλημα αναγνώρισης μορφής. Πρώτα ελέγξτε την αποθηκευμένη απάντηση. Αν δεν υπάρχει αξιοποιήσιμο αντίγραφο, ζητήστε έλεγχο ή επανέκδοση από τη Logicom.</p>';
            else echo '<p>Καταχωρίστε το αρχικό Username και Password που έστειλε η Logicom.</p>';
            self::form_start('bootstrap');
            echo '<div class="sz-fields"><label>Logicom Username<input type="password" name="bootstrap_username" value="" autocomplete="off" required maxlength="4096"></label><label>Logicom Password<input type="password" name="bootstrap_password" value="" autocomplete="new-password" required maxlength="4096"></label><label>Server IP<input type="text" name="bootstrap_server_ip" value="' . esc_attr($s['server_ip']) . '" placeholder="38.190.177.132" maxlength="45" required autocomplete="off"></label></div><p class="description">Δημόσια εξερχόμενη IP που έχει εγκρίνει η Logicom. Η καταχώρισή της δεν αλλάζει την IP ή το routing του server.</p><p><label><input type="checkbox" name="ip_confirmed" value="1" required> Επιβεβαιώνω ότι η Logicom έχει εγκρίνει την παραπάνω εξερχόμενη IP του server.</label></p>';
            if ($state) echo '<p><label><input type="checkbox" name="credentials_reissued" value="1" required> Η Logicom επανεξέδωσε ή επανέφερε την αρχική πρόσβαση και ζητώ νέα προσπάθεια.</label></p>';
            echo '<button class="button' . (!$state ? ' button-primary' : '') . '"' . ((!is_ssl() || !$licensed) ? ' disabled' : '') . '>Ανάκτηση και αποθήκευση API credentials</button><p class="description">Μία HTTP κλήση, χωρίς αυτόματες επαναλήψεις. Το αρχικό Username και Password δεν αποθηκεύονται. Κλειδιά και πλήρης απάντηση προστατεύονται με τα WordPress salts.</p></form>';
            if ($state) echo '</details>';
        }
        echo '</section>';
    }
    public static function settings_page() {
        self::header('Ρυθμίσεις'); $s = SZ_Logicom_Bridge::settings(); self::activation_panel($s); self::form_start('save');
        echo '<section class="sz-card"><h2>2. Λειτουργία και πρόγραμμα</h2><div class="sz-fields"><label>Περιβάλλον API<select name="mode">';
        foreach (array('production' => 'Production — πραγματικός λογαριασμός Logicom', 'staging' => 'Staging — δοκιμαστικό API Logicom', 'demo' => 'Demo — συνθετικά προϊόντα') as $v => $label) echo '<option value="' . $v . '" ' . selected($s['mode'], $v, false) . '>' . self::e($label) . '</option>';
        echo '</select></label><label>Αυτόματη ενημέρωση<select name="interval">';
        foreach (array(0 => 'Χειροκίνητα', 5 => 'Κάθε 5 λεπτά', 15 => 'Κάθε 15 λεπτά', 30 => 'Κάθε 30 λεπτά', 60 => 'Κάθε 1 ώρα', 720 => 'Κάθε 12 ώρες') as $v => $label) echo '<option value="' . $v . '" ' . selected((int) $s['interval'], $v, false) . '>' . self::e($label) . '</option>';
        echo '</select></label><label>Server IP<input type="text" name="server_ip" value="' . esc_attr($s['server_ip']) . '" maxlength="45" autocomplete="off" placeholder="38.190.177.132"></label></div><p class="description">Αρχικά λειτουργεί χειροκίνητα. Για αξιόπιστο ωράριο απαιτείται server cron. Ορίστε συχνότητα σύμφωνα με τα όρια κλήσεων της Logicom. Το Server IP είναι η διεύθυνση αναφοράς για την έγκριση πρόσβασης και δεν δεσμεύει την εξερχόμενη σύνδεση.</p></section>';
        echo '<section class="sz-card"><h2>3. Αποθηκευμένη σύνδεση</h2><p>CustomerId: <strong>' . self::e($s['customer_id'] !== '' ? $s['customer_id'] : 'Δεν έχει οριστεί') . '</strong> · Κλειδιά: <strong>' . ($s['vault'] !== '' ? '•••••••• — κρυπτογραφημένα' : 'Δεν έχουν οριστεί') . '</strong></p><p>Endpoint: <code>' . self::e($s['mode'] === 'staging' ? SZ_Logicom_API::BASE : SZ_Logicom_API::PRODUCTION) . '</code></p><p class="description">Η αρχική ενεργοποίηση συμπληρώνει αυτά τα στοιχεία αυτόματα. Μετά από αλλαγή των WordPress salts, τα κρυπτογραφημένα στοιχεία δεν διαβάζονται χωρίς τα προηγούμενα salts. Κρατήστε ασφαλές αντίγραφο εγκατάστασης και βάσης.</p><details><summary>Προχωρημένες ρυθμίσεις / χειροκίνητη καταχώριση</summary><div class="sz-fields"><label>CustomerId<input type="text" name="customer_id" inputmode="numeric" value="' . esc_attr($s['customer_id']) . '"></label><label>Προφίλ υπογραφής<select name="signature_profile"><option value="logicom_php" ' . selected($s['signature_profile'], 'logicom_php', false) . '>Παράδειγμα PHP της Logicom — raw key / συμβατό IV</option><option value="custom_iv" ' . selected($s['signature_profile'], 'custom_iv', false) . '>Προσαρμοσμένο κλειδί 32 bytes / IV 16 bytes</option></select></label><label>Μορφή κλειδιού για προσαρμοσμένο προφίλ<select name="key_encoding"><option value="raw" ' . selected($s['key_encoding'], 'raw', false) . '>Raw</option><option value="base64" ' . selected($s['key_encoding'], 'base64', false) . '>Base64</option></select></label></div><p>Τα πεδία κλειδιών παραμένουν κενά. Για χειροκίνητη αλλαγή συμπληρώστε και τα τρία κλειδιά.</p><div class="sz-fields">';
        foreach (array('consumer_key' => 'ConsumerKey', 'consumer_secret' => 'ConsumerSecret', 'access_key' => 'AccessTokenKey', 'iv_base64' => 'IV Base64 — μόνο για προσαρμοσμένο προφίλ') as $name => $label) echo '<label>' . self::e($label) . '<input type="password" autocomplete="new-password" name="' . $name . '" value="" maxlength="4096"></label>';
        echo '</div><p><label><input type="checkbox" name="replace_keys" value="1"> Αντικατάσταση των αποθηκευμένων API κλειδιών</label></p><p><label><input type="checkbox" name="signature_confirmed" value="1" ' . checked($s['signature_confirmed'], true, false) . '> Χρήση του επιβεβαιωμένου προφίλ υπογραφής της Logicom.</label></p><p><label><input type="checkbox" name="clear_keys" value="1"> Διαγραφή ενεργών API κλειδιών (η προηγούμενη κρυπτογραφημένη απάντηση διατηρείται για ανάκτηση).</label></p></details></section>';
        echo '<section class="sz-card"><h2>Διαγνωστικό Demo</h2><label>Σενάριο Demo <select name="scenario"><option value="base" ' . selected($s['scenario'], 'base', false) . '>Αρχικός κατάλογος</option><option value="changed" ' . selected($s['scenario'], 'changed', false) . '>Με αλλαγές: +1 / ~2 / −1</option></select></label><p class="description">Χρησιμοποιείται μόνο όταν το περιβάλλον είναι Demo. Δεν αποστέλλει κλήσεις στον προμηθευτή.</p></section><button class="button button-primary">Αποθήκευση ρυθμίσεων</button></form>';
        echo '<section class="sz-card" style="margin-top:24px"><h2>Άδεια χρήσης ανά domain</h2>';
        $license = SZ_Logicom_License::current();
        echo '<p>Domain εγκατάστασης: <code>' . self::e(wp_parse_url(home_url('/'), PHP_URL_HOST)) . '</code></p><p>Κατάσταση: <strong>' . self::e($license['code']) . '</strong></p>';
        if ($license['valid']) echo '<p>License ID: <code>' . self::e($license['license']['license_id']) . '</code></p><p>Domains: ' . self::e(implode(' · ', $license['license']['domains'])) . '</p><p>Λήξη: ' . self::e($license['license']['expires_at'] ? self::date($license['license']['expires_at']) : 'Χωρίς ημερομηνία λήξης') . '</p>';
        echo '<p class="description">Το πακέτο περιλαμβάνει υπογεγραμμένη άδεια ανά domain. Δεν περιλαμβάνει ionCube encoding ή online ενεργοποίηση / ανάκληση αδειών. Ο PHP κώδικας αυτής της έκδοσης είναι αναγνώσιμος.</p></section>';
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
            if ($verb === 'bootstrap') $message = SZ_Logicom_Credentials::fetch(wp_unslash($_POST));
            elseif ($verb === 'recover') $message = SZ_Logicom_Credentials::recover(wp_unslash($_POST['response_id'] ?? ''));
            elseif ($verb === 'save') { SZ_Logicom_Bridge::save(wp_unslash($_POST)); $message = 'Οι ρυθμίσεις αποθηκεύτηκαν.'; }
            elseif ($verb === 'start') { SZ_Logicom_Bridge::start(); $message = 'Η εργασία ξεκίνησε.'; }
            elseif ($verb === 'cancel') { SZ_Logicom_Bridge::cancel(); $message = 'Η εργασία ακυρώθηκε.'; }
            elseif ($verb === 'test') $message = SZ_Logicom_Bridge::test();
            else throw new RuntimeException('Μη έγκυρη ενέργεια.');
        } catch (Throwable $e) { $ok = false; $message = $e instanceof RuntimeException ? $e->getMessage() : 'Αποτυχία ενέργειας. Ελέγξτε τις επεκτάσεις PHP.'; }
        set_transient('sz_logicom_notice_' . get_current_user_id(), array('ok' => $ok, 'message' => $message), 90);
        wp_safe_redirect(admin_url('admin.php?page=' . (in_array($verb, array('save', 'bootstrap', 'recover'), true) ? 'sz-logicom-settings' : 'sz-logicom'))); exit;
    }
    public static function tick() {
        self::check(); check_ajax_referer('sz_logicom_tick', 'nonce');
        SZ_Logicom_Bridge::work(); $j = SZ_Logicom_Bridge::job();
        wp_send_json_success(array('status' => $j['status'] ?? 'idle', 'message' => $j['message'] ?? '', 'count' => $j['count'] ?? 0, 'pages' => $j['pages'] ?? 0));
    }
}
