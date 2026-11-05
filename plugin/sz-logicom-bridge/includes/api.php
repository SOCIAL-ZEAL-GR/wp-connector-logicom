<?php
defined('ABSPATH') || exit;

/** Staging-only implementation of the manual's signing profile; requires provider confirmation. */
final class SZ_Logicom_API {
    const BASE = 'https://dev-quickconnect.logicompartners.com/api/';
    private $s;
    private $key;
    private $iv;
    public function __construct($s) {
        SZ_Logicom_License::assert_valid();
        if (!SZ_Logicom_Bridge::staging_allowed()) throw new RuntimeException('Το Staging API επιτρέπεται μόνο σε δοκιμαστικό WordPress.');
        if (empty($s['signature_confirmed'])) throw new RuntimeException('Απαιτείται επιβεβαιωμένο προφίλ υπογραφής από τη Logicom.');
        $this->s = $s;
        foreach (array('customer_id', 'consumer_key', 'consumer_secret', 'access_key', 'iv_base64') as $k) if (empty($s[$k])) throw new RuntimeException('Λείπουν στοιχεία πρόσβασης Staging.');
        if (!preg_match('/^\d+$/D', $s['customer_id'])) throw new RuntimeException('Μη έγκυρο CustomerId.');
        $this->key = ($s['key_encoding'] ?? 'raw') === 'base64' ? base64_decode($s['access_key'], true) : $s['access_key'];
        $this->iv = base64_decode($s['iv_base64'], true);
        if ($this->key === false || strlen($this->key) !== 32 || $this->iv === false || strlen($this->iv) !== 16) throw new RuntimeException('Το AES προφίλ απαιτεί κλειδί 32 bytes και IV 16 bytes. Ζητήστε επιβεβαιωμένο δείγμα από τη Logicom.');
    }
    private function encrypt($text) {
        $v = openssl_encrypt($text, 'aes-256-cbc', $this->key, OPENSSL_RAW_DATA, $this->iv);
        if ($v === false) throw new RuntimeException('Αποτυχία δημιουργίας υπογραφής.');
        return base64_encode($v);
    }
    private function transport($endpoint, $headers, $query = array()) {
        if (!in_array($endpoint, array('GenerateAccessToken', 'GetProducts'), true)) throw new RuntimeException('Μη επιτρεπόμενη υπηρεσία σε αυτή την έκδοση.');
        $url = self::BASE . $endpoint;
        if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $response = wp_safe_remote_get($url, array('headers' => $headers + array('Accept' => 'application/json'), 'timeout' => 25, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 8 * 1024 * 1024));
        if (is_wp_error($response)) throw new RuntimeException('Αποτυχία δικτύου προς Logicom Staging. Το προηγούμενο XML διατηρήθηκε.');
        $code = wp_remote_retrieve_response_code($response);
        if ($code === 429 || $code >= 500) throw new SZ_Logicom_Retry('Προσωρινή αδυναμία API. Θα γίνει νέα προσπάθεια.');
        if ($code < 200 || $code >= 300) throw new RuntimeException('Το Logicom Staging επέστρεψε HTTP ' . (int) $code . '. Ελέγξτε IP και στοιχεία πρόσβασης.');
        return wp_remote_retrieve_body($response);
    }
    public function page($cursor = '') {
        $t = (string) time();
        $s = $this->s;
        $token = $this->transport('GenerateAccessToken', array('CustomerID' => $s['customer_id'], 'Timestamp' => $t,
            'BCode' => $this->encrypt($s['consumer_key'] . ';' . $s['consumer_secret']),
            'GenerateSignature' => $this->encrypt($s['consumer_key'] . $s['customer_id'] . $t . ';' . $s['consumer_secret'])));
        $decoded = json_decode($token, true);
        if (is_string($decoded)) $token = $decoded;
        $token = trim($token);
        if ($token === '' || strlen($token) > 4096 || !preg_match('/^[A-Za-z0-9+\/=]+$/D', $token)) throw new RuntimeException('Μη αναγνωρίσιμη απάντηση token. Χρειάζεται έλεγχος του προφίλ Staging.');
        $t = (string) time();
        $body = $this->transport('GetProducts', array('CustomerID' => $s['customer_id'], 'Timestamp' => $t, 'Authorization' => $token,
            'Signature' => base64_encode($this->encrypt($token . $t))), array('PreviousItemNo' => $cursor, 'Currency' => 'EUR', 'Brand' => '', 'Category' => '', 'ProductId' => ''));
        $r = json_decode($body, true);
        if (!is_array($r) || (string) ($r['StatusCode'] ?? '') !== '1' || ($r['Status'] ?? '') !== 'OK' || !isset($r['Message']) || !is_array($r['Message'])) throw new RuntimeException('Μη έγκυρη απάντηση προϊόντων από το Staging API.');
        $rows = $r['Message'];
        if (isset($rows['SKU'])) $rows = array($rows);
        if (!array_is_list($rows)) throw new RuntimeException('Μη αναγνωρίσιμη λίστα προϊόντων.');
        $next = $r['NextItemNo'] ?? '';
        if (!is_scalar($next) || strlen((string) $next) > 200 || preg_match('/[\x00-\x1F]/', (string) $next)) throw new RuntimeException('Μη έγκυρος δείκτης σελιδοποίησης.');
        return array('rows' => $rows, 'next' => (string) $next);
    }
}
final class SZ_Logicom_Retry extends RuntimeException {}
