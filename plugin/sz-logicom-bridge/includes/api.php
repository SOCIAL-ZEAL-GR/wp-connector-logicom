<?php
defined('ABSPATH') || exit;

/** Fixed supplier endpoints; signing follows the supplier's provided PHP example. */
final class SZ_Logicom_API {
    const BASE = 'https://dev-quickconnect.logicompartners.com/api/';
    const PRODUCTION = 'https://quickconnect.logicompartners.com/api/';
    private $s;
    private $key;
    private $iv;
    public function __construct(#[SensitiveParameter] $s) {
        SZ_Logicom_License::assert_valid();
        if (!in_array($s['mode'] ?? '', array('staging', 'production'), true)) throw new RuntimeException('Επιλέξτε Production ή Staging για πραγματική σύνδεση.');
        if ($s['mode'] === 'staging' && !SZ_Logicom_Bridge::staging_allowed()) throw new RuntimeException('Το Staging API επιτρέπεται μόνο σε δοκιμαστικό WordPress.');
        if (empty($s['signature_confirmed'])) throw new RuntimeException('Απαιτείται επιβεβαιωμένο προφίλ υπογραφής από τη Logicom.');
        $this->s = $s;
        foreach (array('customer_id', 'consumer_key', 'consumer_secret', 'access_key') as $k) if (empty($s[$k])) throw new RuntimeException('Λείπουν API credentials. Ολοκληρώστε την αρχική ενεργοποίηση στις Ρυθμίσεις.');
        if (!preg_match('/^\d+$/D', $s['customer_id'])) throw new RuntimeException('Μη έγκυρο CustomerId.');
        if (($s['signature_profile'] ?? 'custom_iv') === 'logicom_php') {
            // Supplier calls openssl_encrypt with the raw passphrase and omitted IV.
            // Explicit zero IV reproduces that result without the empty-IV warning.
            $this->key = $s['access_key'];
            $this->iv = str_repeat("\0", 16);
        } else {
            $this->key = ($s['key_encoding'] ?? 'raw') === 'base64' ? base64_decode($s['access_key'], true) : $s['access_key'];
            $this->iv = base64_decode($s['iv_base64'] ?? '', true);
            if ($this->key === false || strlen($this->key) !== 32 || $this->iv === false || strlen($this->iv) !== 16) throw new RuntimeException('Το προσαρμοσμένο AES προφίλ απαιτεί κλειδί 32 bytes και IV 16 bytes.');
        }
    }
    public static function production_allowed(bool $connection_test = false): bool {
        $mode = defined('SZ_LOGICOM_PRODUCTION_MODE') ? SZ_LOGICOM_PRODUCTION_MODE : '';
        return $mode === 'sync' || ($connection_test && $mode === 'connection-test');
    }

    private function encrypt(#[SensitiveParameter] $text) {
        $v = openssl_encrypt($text, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $this->iv);
        if ($v === false) throw new RuntimeException('Αποτυχία δημιουργίας υπογραφής.');
        return base64_encode($v);
    }
    private function transport($endpoint, #[SensitiveParameter] $headers, $query = array()) {
        if (!in_array($endpoint, array('GenerateAccessToken', 'GetProducts'), true)) throw new RuntimeException('Μη επιτρεπόμενη υπηρεσία σε αυτή την έκδοση.');
        $url = ($this->s['mode'] === 'production' ? self::PRODUCTION : self::BASE) . $endpoint;
        if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $response = wp_safe_remote_get($url, array('headers' => $headers + array('Accept' => 'application/json'), 'timeout' => 25, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 8 * 1024 * 1024));
        if (is_wp_error($response)) throw new RuntimeException('Logicom ' . $endpoint . ': αποτυχία δικτύου.');
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 429 || $code >= 500) throw new SZ_Logicom_Retry('Logicom ' . $endpoint . ': HTTP ' . $code . ' (προσωρινή αδυναμία API).');
        if ($code < 200 || $code >= 300) throw new RuntimeException('Logicom ' . $endpoint . ': HTTP ' . $code . '. Ελέγξτε περιβάλλον, εγκεκριμένη IP και στοιχεία πρόσβασης.');
        return wp_remote_retrieve_body($response);
    }
    public function page($cursor = '') {
        return $this->request_page($cursor, false);
    }

    public function connection_sample() {
        return $this->request_page('', true);
    }

    private function request_page($cursor, bool $connection_test) {
        if ($this->s['mode'] === 'production' && !self::production_allowed($connection_test)) {
            throw new RuntimeException($connection_test
                ? 'Η δοκιμή Production API είναι κλειδωμένη στη ρύθμιση του server.'
                : 'Ο συγχρονισμός Production API είναι κλειδωμένος στη ρύθμιση του server.');
        }
        $t = (string) time();
        $s = $this->s;
        $token = $this->transport('GenerateAccessToken', array('CustomerID' => $s['customer_id'], 'Timestamp' => $t,
            'BCode' => $this->encrypt($s['consumer_key'] . ';' . $s['consumer_secret']),
            'GenerateSignature' => $this->encrypt($s['consumer_key'] . $s['customer_id'] . $t . ';' . $s['consumer_secret'])));
        $decoded = json_decode($token, true);
        if (is_string($decoded)) $token = $decoded;
        $token = trim($token);
        if ($token === '' || strlen($token) > 4096 || !preg_match('/^[A-Za-z0-9+\/=]+$/D', $token)) throw new RuntimeException('Logicom GenerateAccessToken: μη αναγνωρίσιμη μορφή token.');
        $t = (string) time();
        $body = $this->transport('GetProducts', array('CustomerID' => $s['customer_id'], 'Timestamp' => $t, 'Authorization' => $token,
            'Signature' => base64_encode($this->encrypt($token . $t))), array('PreviousItemNo' => $cursor, 'Currency' => 'EUR', 'Brand' => '', 'Category' => '', 'ProductId' => ''));
        $r = json_decode($body, true);
        if (!is_array($r) || (string) ($r['StatusCode'] ?? '') !== '1' || ($r['Status'] ?? '') !== 'OK' || !isset($r['Message']) || !is_array($r['Message'])) throw new RuntimeException('Logicom GetProducts: μη έγκυρη απάντηση προϊόντων.');
        $rows = $r['Message'];
        if (isset($rows['SKU'])) $rows = array($rows);
        if (!array_is_list($rows)) throw new RuntimeException('Μη αναγνωρίσιμη λίστα προϊόντων.');
        $next = $r['NextItemNo'] ?? '';
        if (!is_scalar($next) || strlen((string) $next) > 200 || preg_match('/[\x00-\x1F]/', (string) $next)) throw new RuntimeException('Μη έγκυρος δείκτης σελιδοποίησης.');
        return array('rows' => $rows, 'next' => (string) $next);
    }
}
final class SZ_Logicom_Retry extends RuntimeException {}
