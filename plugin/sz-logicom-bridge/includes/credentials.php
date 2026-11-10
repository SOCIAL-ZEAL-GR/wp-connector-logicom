<?php
defined('ABSPATH') || exit;

/** One-shot account bootstrap. Never called by cron or while rendering a page. */
final class SZ_Logicom_Credentials {
    const ENDPOINT = 'https://quickconnect.logicompartners.com/api/GetCredentials';
    const STATE = 'sz_logicom_activation';
    const BACKUP = 'sz_logicom_activation_backup';
    const ARCHIVE = 'sz_logicom_activation_archive';

    private static function persist($name, $value) {
        update_option($name, $value, false);
        if (get_option($name, null) !== $value) throw new RuntimeException('Δεν επιβεβαιώθηκε η αποθήκευση στη βάση δεδομένων. Μην επαναλάβετε την αρχική κλήση.');
    }
    public static function state() { return (array) get_option(self::STATE, array()); }
    public static function has_backup() { return get_option(self::BACKUP, '') !== '' || (bool) get_option(self::ARCHIVE, array()); }
    private static function archive(#[SensitiveParameter] $blob) {
        if ($blob === '') return;
        $record = SZ_Logicom_Vault::open($blob);
        if (!is_string($record['id'] ?? null) || $record['id'] === '' || !isset($record['http_status'], $record['body_base64'])) throw new RuntimeException('Δεν επιβεβαιώθηκε το αντίγραφο απάντησης. Δεν επιτρέπεται αντικατάστασή του.');
        $archive = (array) get_option(self::ARCHIVE, array());
        $key = hash('sha256', $record['id']);
        if (isset($archive[$key])) {
            if (SZ_Logicom_Vault::open($archive[$key]) !== $record) throw new RuntimeException('Σύγκρουση ταυτότητας απάντησης. Τα αντίγραφα διατηρήθηκαν.');
            return;
        }
        $archive[$key] = $blob;
        self::persist(self::ARCHIVE, $archive);
    }
    private static function records() {
        $blobs = (array) get_option(self::ARCHIVE, array());
        $current = (string) get_option(self::BACKUP, '');
        if ($current !== '') $blobs[] = $current;
        $records = array();
        foreach ($blobs as $blob) {
            $record = SZ_Logicom_Vault::open($blob);
            if (!is_string($record['id'] ?? null) || !isset($record['http_status'], $record['body_base64'])) throw new RuntimeException('Δεν διαβάζεται το ιστορικό απαντήσεων.');
            $records[$record['id']] = $record;
        }
        uasort($records, static fn($a, $b) => ($b['received'] ?? 0) <=> ($a['received'] ?? 0));
        return $records;
    }
    public static function responses() {
        self::authorize();
        $out = array();
        foreach (self::records() as $id => $record) $out[] = array('id' => $id, 'http_status' => (int) $record['http_status'], 'received' => (int) ($record['received'] ?? 0));
        return $out;
    }
    private static function authorize() {
        if (!current_user_can('manage_options')) throw new RuntimeException('Δεν έχετε δικαίωμα ενεργοποίησης.');
        SZ_Logicom_License::assert_valid();
        if (!is_ssl()) throw new RuntimeException('Η αρχική ενεργοποίηση επιτρέπεται μόνο από HTTPS σύνδεση στο διαχειριστικό.');
    }
    private static function field($key) {
        $key = strtolower((string) preg_replace('/[^a-zA-Z]/', '', (string) $key));
        return in_array($key, array('customerid', 'consumerkey', 'consumersecret', 'accesstokenkey'), true) ? $key : '';
    }
    private static function text(#[SensitiveParameter] $body, &$info) {
        if (!is_string($body) || strlen($body) > 1048576) throw new RuntimeException('Μη έγκυρο μέγεθος αποθηκευμένης απάντησης.');
        $info['encoding'] = 'utf-8';
        if (str_starts_with($body, "\xEF\xBB\xBF")) { $body = substr($body, 3); $info['encoding'] = 'utf-8-bom'; }
        elseif (str_starts_with($body, "\xFF\xFE") || str_starts_with($body, "\xFE\xFF")) {
            $encoding = str_starts_with($body, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            $info['encoding'] = strtolower($encoding);
            if (!function_exists('iconv')) throw new RuntimeException('Για αυτή την κωδικοποίηση απάντησης απαιτείται PHP iconv.');
            $body = @iconv($encoding, 'UTF-8', substr($body, 2));
            if ($body === false) throw new RuntimeException('Δεν διαβάζεται η κωδικοποίηση της αποθηκευμένης απάντησης.');
            $body = preg_replace('/^(<\?xml[^>]*encoding\s*=\s*["\'])UTF-16(?:LE|BE)?(["\'])/i', '$1UTF-8$2', $body, 1);
        }
        return trim($body);
    }
    private static function decode(#[SensitiveParameter] $body, &$info, $level = 0) {
        if ($level > 3) throw new RuntimeException('Υπέρβαση ορίου εμφώλευσης απάντησης.');
        $text = self::text($body, $info);
        if ($text === '') { $info['format'] = 'empty'; throw new RuntimeException('Η αποθηκευμένη απάντηση είναι κενή. Μην επαναλάβετε το GetCredentials.'); }
        $value = $text;
        for ($i = 0; $i < 4; $i++) {
            $decoded = json_decode($value, true, 64, JSON_BIGINT_AS_STRING);
            if (json_last_error() !== JSON_ERROR_NONE) break;
            $info['format'] = 'json';
            if (is_array($decoded)) return $decoded;
            if (!is_string($decoded)) break;
            $value = trim($decoded);
        }
        // ASP.NET may return XML, including an XML <string> containing JSON.
        if ($value !== '' && $value[0] === '<') $text = $value;
        if (preg_match('~^<\\s*(?:!DOCTYPE\\s+html|html\\b)~i', $text)) {
            $info['format'] = 'html';
            throw new RuntimeException('Η αποθηκευμένη απάντηση είναι HTML και όχι αναγνωρισμένο σύνολο API credentials. Το HTTP 200 δεν επιβεβαιώνει την ενεργοποίηση. Δεν έγινε νέα κλήση.');
        }
        if ($text[0] !== '<') {
            if ($info['format'] === 'json') throw new RuntimeException('Η απάντηση είναι JSON χωρίς αναγνωρισμένη δομή των τεσσάρων credentials.');
            if ($info['format'] !== 'json') $info['format'] = 'text-or-binary';
            throw new RuntimeException('Η αποθηκευμένη απάντηση δεν αναγνωρίζεται ως JSON ή XML credentials. Ανοίξτε τη διάγνωση χωρίς κωδικούς. Μην επαναλάβετε το GetCredentials.');
        }
        $info['format'] = 'xml';
        if (preg_match('/<!\\s*(?:DOCTYPE|ENTITY)\\b/i', $text)) throw new RuntimeException('Απάντηση XML με DTD ή entities δεν επιτρέπεται.');
        if (!class_exists('DOMDocument')) throw new RuntimeException('Για XML απάντηση απαιτείται η επέκταση PHP DOM.');
        $doc = new DOMDocument(); $doc->resolveExternals = false; $doc->substituteEntities = false;
        $previous = libxml_use_internal_errors(true);
        try { $valid = $doc->loadXML($text, LIBXML_NONET); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        if (!$valid || !$doc->documentElement) throw new RuntimeException('Η αποθηκευμένη XML απάντηση δεν είναι έγκυρη. Το αντίγραφο διατηρήθηκε.');
        $root = $doc->documentElement;
        if (strtolower($root->localName) === 'html') { $info['format'] = 'html'; throw new RuntimeException('Η αποθηκευμένη απάντηση είναι HTML. Δεν επιβεβαιώνει API credentials. Δεν έγινε νέα κλήση.'); }
        if (strtolower($root->localName) === 'string') return self::decode($root->textContent, $info, $level + 1);
        $rows = array(); $elements = $doc->getElementsByTagName('*');
        if ($elements->length > 5000) throw new RuntimeException('Υπέρβαση ορίου δομής XML απάντησης.');
        foreach ($elements as $node) {
            $fields = array();
            foreach ($node->childNodes as $child) {
                if (!($child instanceof DOMElement)) continue;
                $key = self::field($child->localName);
                if ($key === '') continue;
                $info['fields_found'][$key] = true;
                if (array_key_exists($key, $fields)) throw new RuntimeException('Αμφίσημα πεδία κλειδιών στην XML απάντηση.');
                foreach ($child->childNodes as $part) if ($part instanceof DOMElement) throw new RuntimeException('Μη έγκυρη σύνθετη τιμή XML κλειδιού.');
                $fields[$key] = $child->textContent;
            }
            if (count($fields) === 4) $rows[] = $fields;
        }
        return $rows;
    }
    private static function parse_payload(#[SensitiveParameter] $body, &$info) {
        $info += array('format' => 'unknown', 'encoding' => 'unknown', 'fields_found' => array());
        $decoded = self::decode($body, $info);
        $queue = array(array($decoded, 0)); $candidates = array(); $visited = 0;
        while ($queue) {
            if (++$visited > 5000) throw new RuntimeException('Υπέρβαση ορίου δομής απάντησης.');
            list($node, $depth) = array_shift($queue);
            $fields = array();
            foreach ($node as $key => $value) {
                $normalized = self::field($key);
                if ($normalized !== '') {
                    $info['fields_found'][$normalized] = true;
                    if (array_key_exists($normalized, $fields)) throw new RuntimeException('Αμφίσημη απάντηση κλειδιών. Διατηρήθηκε το κρυπτογραφημένο αντίγραφο.');
                    $fields[$normalized] = $value;
                }
                if (is_array($value)) {
                    if ($depth >= 16) throw new RuntimeException('Υπέρβαση ορίου εμφώλευσης απάντησης.');
                    $queue[] = array($value, $depth + 1);
                }
            }
            if (count($fields) === 4) $candidates[] = $fields;
            if (count($queue) > 1000) throw new RuntimeException('Μη αναγνωρίσιμη δομή απάντησης. Διατηρήθηκε το κρυπτογραφημένο αντίγραφο.');
        }
        if (count($candidates) !== 1) throw new RuntimeException('Δεν εντοπίστηκε ένα μοναδικό σύνολο των τεσσάρων API credentials. Διατηρήθηκε το κρυπτογραφημένο αντίγραφο· μην επαναλάβετε την κλήση.');
        $f = $candidates[0];
        if ((!is_string($f['customerid']) && !is_int($f['customerid'])) || !preg_match('/^\\d{1,20}$/D', (string) $f['customerid'])) throw new RuntimeException('Η απάντηση περιέχει μη έγκυρο CustomerId. Το αντίγραφο διατηρήθηκε.');
        foreach (array('consumerkey', 'consumersecret', 'accesstokenkey') as $key) {
            if (!is_string($f[$key]) || $f[$key] === '' || strlen($f[$key]) > 4096 || preg_match('/[\\x00-\\x1F\\x7F]/', $f[$key])) throw new RuntimeException('Μη έγκυρη μορφή κλειδιών. Το αντίγραφο διατηρήθηκε.');
        }
        return array('customer_id' => (string) $f['customerid'], 'consumer_key' => $f['consumerkey'], 'consumer_secret' => $f['consumersecret'], 'access_key' => $f['accesstokenkey'], 'iv_base64' => '');
    }
    public static function parse(#[SensitiveParameter] $body) {
        $info = array();
        return self::parse_payload($body, $info);
    }
    /** Only exact known error phrases are mapped; arbitrary provider text is never echoed. */
    private static function provider_error(#[SensitiveParameter] $body, $status) {
        if ($status < 400) return 'not_applicable';
        $value = trim($body);
        for ($i = 0; $i < 3; $i++) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) break;
            if (is_string($decoded)) { $value = $decoded; continue; }
            if (is_array($decoded)) {
                $value = $decoded['Message'] ?? $decoded['message'] ?? $decoded['Error'] ?? $decoded['error'] ?? '';
                if (!is_string($value)) return 'unclassified_provider_error';
                continue;
            }
            return 'unclassified_provider_error';
        }
        $value = strtolower(rtrim(trim($value), '.'));
        $known = array(
            'invalid username' => 'invalid_username', 'invalid user name' => 'invalid_username', 'user not found' => 'user_not_found',
            'invalid password' => 'invalid_password', 'invalid credentials' => 'invalid_credentials',
            'invalid username or password' => 'invalid_credentials', 'authentication failed' => 'invalid_credentials',
            'user is inactive' => 'account_inactive', 'user is disabled' => 'account_disabled', 'access denied' => 'access_denied',
            'unauthorized' => 'unauthorized', 'bad request' => 'bad_request', 'ip not allowed' => 'ip_not_allowed',
            'ip not whitelisted' => 'ip_not_whitelisted', 'ip address is not whitelisted' => 'ip_not_whitelisted',
            'credentials already retrieved' => 'credentials_already_retrieved', 'credentials already used' => 'credentials_already_retrieved',
            'expired' => 'access_expired', 'user expired' => 'access_expired', 'request expired' => 'access_expired'
        );
        return $known[$value] ?? 'unclassified_provider_error';
    }
    private static function error_label($category) {
        $labels = array('invalid_username' => 'Μη έγκυρο Username.', 'user_not_found' => 'Δεν βρέθηκε ο χρήστης.',
            'invalid_password' => 'Μη έγκυρο Password.', 'invalid_credentials' => 'Μη έγκυρα στοιχεία πρόσβασης.',
            'account_inactive' => 'Ανενεργός λογαριασμός.', 'account_disabled' => 'Απενεργοποιημένος λογαριασμός.',
            'access_denied' => 'Η πρόσβαση απορρίφθηκε.', 'unauthorized' => 'Η πρόσβαση δεν εγκρίθηκε.',
            'bad_request' => 'Ο προμηθευτής δήλωσε μη έγκυρο αίτημα.', 'ip_not_allowed' => 'Μη επιτρεπόμενη IP.',
            'ip_not_whitelisted' => 'Η IP δεν είναι στη whitelist.', 'credentials_already_retrieved' => 'Τα credentials έχουν ήδη ανακτηθεί.',
            'access_expired' => 'Η αρχική πρόσβαση έχει λήξει.', 'unclassified_provider_error' => 'Ο λόγος απόρριψης δεν αντιστοιχεί σε αναγνωρισμένο ασφαλές μήνυμα. Απαιτείται έλεγχος από τη Logicom.');
        return $labels[$category] ?? '';
    }
    /** Strictly metadata, fixed error categories and known names; never arbitrary response text. */
    public static function diagnostic() {
        self::authorize();
        $state = self::state();
        $records = self::records();
        $record = $records[$state['id'] ?? ''] ?? SZ_Logicom_Vault::open((string) get_option(self::BACKUP, ''));
        if (!$record) throw new RuntimeException('Δεν υπάρχει διαθέσιμο τοπικό αντίγραφο.');
        $body = base64_decode($record['body_base64'] ?? '', true);
        if ($body === false) throw new RuntimeException('Δεν διαβάζεται το αντίγραφο.');
        $info = array(); $recognized = false; $error = '';
        try { self::parse_payload($body, $info); $recognized = true; }
        catch (RuntimeException $e) { $error = $e->getMessage(); }
        $status = (int) ($record['http_status'] ?? 0);
        $responses = self::responses();
        $provider_error = self::provider_error($body, $status);
        if ($status >= 400) $error = 'Η Logicom απέρριψε την κλήση με HTTP ' . $status . '. Δεν υπάρχουν επιβεβαιωμένα credentials στην τελευταία απάντηση. Δεν έγινε νέα κλήση.';
        return array('plugin_version' => SZ_LOGICOM_VERSION, 'http_status' => $status,
            'body_bytes' => strlen($body), 'format' => $info['format'] ?? 'unknown', 'encoding' => $info['encoding'] ?? 'unknown',
            'credential_fields_found' => array_keys($info['fields_found'] ?? array()), 'credentials_recognized' => $recognized,
            'provider_error_category' => $provider_error, 'provider_error_message' => self::error_label($provider_error),
            'saved_response_count' => count($responses), 'saved_http_200_count' => count(array_filter($responses, static fn($r) => $r['http_status'] === 200)),
            'message' => $error, 'source' => 'local-encrypted-backup', 'new_http_requests_in_this_diagnostic' => 0);
    }
    private static function install(#[SensitiveParameter] $body, $state) {
        $keys = self::parse($body);
        $s = SZ_Logicom_Bridge::settings();
        $s['customer_id'] = $keys['customer_id'];
        $s['vault'] = SZ_Logicom_Vault::seal(array_diff_key($keys, array('customer_id' => true)));
        $s['signature_profile'] = 'logicom_php';
        $s['key_encoding'] = 'raw';
        $s['signature_confirmed'] = true;
        $s['mode'] = 'production';
        $s['interval'] = 0;
        if (!empty($state['server_ip'])) $s['server_ip'] = $state['server_ip'];
        self::persist(SZ_Logicom_Bridge::OPT, $s);
        SZ_Logicom_Bridge::reschedule();
        $state['status'] = 'stored'; $state['updated'] = time();
        self::persist(self::STATE, $state);
        return 'Τα API credentials αποθηκεύτηκαν κρυπτογραφημένα. Ο έλεγχος σύνδεσης και ο συγχρονισμός απαιτούν αντίστοιχη έγκριση Production στη ρύθμιση του server.';
    }
    public static function retrieval_allowed(): bool {
        return defined('SZ_LOGICOM_ALLOW_GET_CREDENTIALS') && SZ_LOGICOM_ALLOW_GET_CREDENTIALS === true;
    }

    public static function fetch(#[SensitiveParameter] $input) {
        self::authorize();
        if (!self::retrieval_allowed()) throw new RuntimeException('Η εφάπαξ ανάκτηση GetCredentials είναι κλειδωμένη στη ρύθμιση του server.');
        $lock = SZ_Logicom_Bridge::acquire();
        if (!$lock) throw new RuntimeException('Εκτελείται άλλη εργασία. Δοκιμάστε ξανά όταν ολοκληρωθεί.');
        try {
            if ((SZ_Logicom_Bridge::job()['status'] ?? '') === 'running') throw new RuntimeException('Ολοκληρώστε ή ακυρώστε τον συγχρονισμό πριν από αρχική ενεργοποίηση.');
            $s = SZ_Logicom_Bridge::settings();
            if ($s['vault'] !== '' && $s['customer_id'] !== '') throw new RuntimeException('Υπάρχουν ήδη αποθηκευμένα API credentials. Χρησιμοποιήστε τον έλεγχο σύνδεσης αντί για νέα ανάκτηση.');
            $username = $input['bootstrap_username'] ?? '';
            $password = $input['bootstrap_password'] ?? '';
            $server_ip = $input['bootstrap_server_ip'] ?? $s['server_ip'];
            foreach (array($username, $password) as $value) if (!is_string($value) || $value === '' || strlen($value) > 4096 || preg_match('/[\x00-\x1F\x7F]/', $value)) throw new RuntimeException('Συμπληρώστε έγκυρο Username και Password. Δεν έγινε κλήση.');
            if (!is_string($server_ip) || filter_var(trim($server_ip), FILTER_VALIDATE_IP) === false) throw new RuntimeException('Συμπληρώστε το εγκεκριμένο δημόσιο Server IP. Δεν έγινε κλήση.');
            if (empty($input['ip_confirmed'])) throw new RuntimeException('Επιβεβαιώστε ότι ο server πραγματοποιεί κλήσεις από την IP που έχει εγκρίνει η Logicom. Δεν έγινε κλήση.');
            $old = self::state();
            if ($old && empty($input['credentials_reissued'])) throw new RuntimeException('Υπάρχει προηγούμενη προσπάθεια. Χρησιμοποιήστε την ανάκτηση από το αποθηκευμένο αντίγραφο. Νέα HTTP κλήση επιτρέπεται μόνο αφού η Logicom επανεκδώσει ή επαναφέρει τα αρχικά στοιχεία.');
            // Archive the legacy pointer BEFORE any new request can overwrite it.
            self::archive((string) get_option(self::BACKUP, ''));
            // Verify local encryption before consuming the one-time supplier request.
            $probe = array('probe' => wp_generate_uuid4());
            if (SZ_Logicom_Vault::open(SZ_Logicom_Vault::seal($probe)) !== $probe) throw new RuntimeException('Δεν είναι διαθέσιμη η κρυπτογραφημένη αποθήκευση. Δεν έγινε κλήση.');
            $state = array('id' => wp_generate_uuid4(), 'status' => 'attempting', 'started' => time(), 'updated' => time(), 'server_ip' => trim($server_ip));
            // Durable marker before dispatch: double submits/timeouts cannot trigger silent retries.
            self::persist(self::STATE, $state);
            $response = wp_safe_remote_get(self::ENDPOINT, array('headers' => array('Username' => $username, 'Password' => $password, 'Accept' => 'application/json', 'Connection' => 'close'),
                'timeout' => 30, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 1048576, 'cookies' => array()));
            unset($username, $password, $input);
            if (is_wp_error($response)) {
                $state['status'] = 'uncertain'; $state['updated'] = time(); self::persist(self::STATE, $state);
                throw new RuntimeException('Η κλήση δεν ολοκληρώθηκε καθαρά. Ενδέχεται να παραλήφθηκε από τη Logicom. Δεν θα γίνει αυτόματη επανάληψη· απαιτείται έλεγχος ή reset από τη Logicom.');
            }
            $code = (int) wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $record = array('id' => $state['id'], 'http_status' => $code, 'received' => time(), 'started' => $state['started'], 'server_ip' => $state['server_ip'], 'body_base64' => base64_encode($body));
            // Preserve the entire response before JSON parsing, including non-200 responses.
            $backup = SZ_Logicom_Vault::seal($record);
            self::archive($backup);
            self::persist(self::BACKUP, $backup);
            $verified = SZ_Logicom_Vault::open((string) get_option(self::BACKUP, ''));
            if (!hash_equals($record['body_base64'], $verified['body_base64'] ?? '')) throw new RuntimeException('Δεν επαληθεύτηκε το κρυπτογραφημένο αντίγραφο. Μην επαναλάβετε την κλήση.');
            $state['status'] = 'received'; $state['http_status'] = $code; $state['updated'] = time();
            self::persist(self::STATE, $state);
            if ($code !== 200) throw new RuntimeException('Το GetCredentials επέστρεψε HTTP ' . $code . '. Η απάντηση αποθηκεύτηκε κρυπτογραφημένη. Δεν έγινε επανάληψη. Ελέγξτε IP, στοιχεία και χρονικό όριο με τη Logicom.');
            return self::install($body, $state);
        } finally { SZ_Logicom_Bridge::release($lock); }
    }
    public static function recover($response_id = '') {
        self::authorize();
        $lock = SZ_Logicom_Bridge::acquire();
        if (!$lock) throw new RuntimeException('Εκτελείται άλλη εργασία.');
        try {
            if ((SZ_Logicom_Bridge::job()['status'] ?? '') === 'running') throw new RuntimeException('Ολοκληρώστε ή ακυρώστε την εργασία πριν από ανάκτηση κλειδιών.');
            $state = self::state(); $records = self::records();
            if (!is_string($response_id)) throw new RuntimeException('Μη έγκυρη επιλογή αντιγράφου.');
            if ($response_id === '') {
                $eligible = array_filter($records, static fn($r) => (int) $r['http_status'] === 200);
                if (isset($eligible[$state['id'] ?? ''])) $response_id = $state['id'];
                elseif (count($eligible) === 1) $response_id = array_key_first($eligible);
                else throw new RuntimeException('Επιλέξτε αποθηκευμένη απάντηση HTTP 200. Αν δεν υπάρχει, απαιτείται έλεγχος / επανέκδοση από τη Logicom. Δεν έγινε HTTP κλήση.');
            }
            $record = $records[$response_id] ?? array();
            if ((int) ($record['http_status'] ?? 0) !== 200) throw new RuntimeException('Το επιλεγμένο αντίγραφο δεν είναι απάντηση HTTP 200. Δεν έγινε HTTP κλήση.');
            if ($record['id'] !== ($state['id'] ?? '')) $state = array('id' => $record['id'], 'status' => 'received', 'http_status' => 200, 'started' => (int) ($record['started'] ?? $record['received'] ?? 0), 'server_ip' => $record['server_ip'] ?? '');
            $body = base64_decode($record['body_base64'] ?? '', true);
            if ($body === false) throw new RuntimeException('Μη έγκυρο αντίγραφο. Δεν έγινε HTTP κλήση.');
            return self::install($body, $state);
        } finally { SZ_Logicom_Bridge::release($lock); }
    }
}
