<?php
/** RSA domain verifier. Preview PHP is readable; production encoding is a separate release step. */
defined('ABSPATH') || exit;

final class SZ_Logicom_License {
    const PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEA4Sg6bdoXcCiIpSeYAsyY
bIoSImFW13Z79B1MKWtUkXINc376RHtD6FJcH/I+ZuuplabdcFgI1dzY4ZvWEbrO
Y5h5CoPPMA0iWB/LEhgTgK/zBLJMDCRVgAqCg3YiwzxDKx4QkcQ2UYa5gO1dySPt
Bx5Zku+ugB+TTzpRKf/e+yyU3mrc+iNlvlD+jmXNsQJYmFQGeJVkNindTxZUeX9Q
ruDOdd2Rrl+4hdEXfKHwlaiFGRRp9Gc3kaVCnkRhG6RKGxOWjoA8hvyqwmMtXwLL
k9E0ebFm8F1gYZxqp0G55J+sJkjbL0bSz5bA7heRSgSBeDxjhW5J6gSn9ICCtz+L
IiGRhN+zapS0wpXpAKt9Wx9AxFwQxNaHIVAFbY0EjToWXjciqY8qbyqyX4hlDTjs
qDoDRBkXiyXkYtqGSktyo3IJSkZjJblz57h5MPcWa9wrMyxjDOMO/1CdSUg6F9UC
CsSRSlgyicCSYKwTderUB35ViHfTvQGi6EIAk/1LcwWbAgMBAAE=
-----END PUBLIC KEY-----
PEM;

    private static function fail($code, $message) {
        return array('valid' => false, 'code' => $code, 'message' => $message, 'license' => null);
    }

    public static function validate($path, $host, $now = null) {
        if (!function_exists('openssl_verify')) return self::fail('openssl_missing', 'Απαιτείται η επέκταση PHP OpenSSL για τον έλεγχο άδειας.');
        if (!is_readable($path) || !is_file($path)) return self::fail('license_missing', 'Λείπει το αρχείο άδειας license.json. Επικοινωνήστε με τη Social-Zeal.');
        $bytes = file_get_contents($path, false, null, 0, 16385);
        if ($bytes === false || strlen($bytes) > 16384) return self::fail('license_invalid', 'Το αρχείο άδειας δεν έχει έγκυρη μορφή.');
        $document = json_decode($bytes, true);
        if (!is_array($document) || ($document['format'] ?? '') !== 'social-zeal-license-v1' || ($document['algorithm'] ?? '') !== 'RSA-SHA256'
            || !isset($document['payload'], $document['signature']) || !is_string($document['payload']) || !is_string($document['signature'])) {
            return self::fail('license_invalid', 'Το αρχείο άδειας δεν έχει έγκυρη μορφή.');
        }
        $payload_raw = base64_decode($document['payload'], true);
        $signature = base64_decode($document['signature'], true);
        if ($payload_raw === false || $signature === false || openssl_verify($payload_raw, $signature, self::PUBLIC_KEY, OPENSSL_ALGO_SHA256) !== 1) {
            return self::fail('signature_invalid', 'Η ψηφιακή υπογραφή της άδειας δεν είναι έγκυρη.');
        }
        $payload = json_decode($payload_raw, true);
        if (!is_array($payload) || ($payload['format_version'] ?? null) !== 1 || ($payload['product_id'] ?? '') !== 'sz-logicom-bridge'
            || ($payload['issuer'] ?? '') !== 'SOCIAL-ZEAL.GR' || !isset($payload['license_id'], $payload['domains'], $payload['issued_at'])
            || !is_string($payload['license_id']) || !is_array($payload['domains']) || !$payload['domains'] || !is_int($payload['issued_at'])
            || !array_key_exists('expires_at', $payload) || ($payload['expires_at'] !== null && !is_int($payload['expires_at']))) {
            return self::fail('license_scope', 'Η άδεια δεν αντιστοιχεί σε αυτό το προϊόν ή έχει μη έγκυρα στοιχεία.');
        }
        $now = $now === null ? time() : (int) $now;
        if ($payload['issued_at'] > $now + 300) return self::fail('clock', 'Η ημερομηνία του server προηγείται της έκδοσης της άδειας. Ελέγξτε το ρολόι του server.');
        if ($payload['expires_at'] !== null && $payload['expires_at'] <= $now) return self::fail('expired', 'Η άδεια της γέφυρας έχει λήξει.');
        if (!is_string($host)) return self::fail('domain_mismatch', 'Δεν αναγνωρίστηκε έγκυρο domain εγκατάστασης.');
        $host = strtolower(rtrim(trim($host), '.'));
        $allowed = array();
        foreach ($payload['domains'] as $domain) {
            if (!is_string($domain) || !preg_match('/\A[a-z0-9][a-z0-9.-]*[a-z0-9]\z/', $domain)) return self::fail('license_scope', 'Η άδεια περιέχει μη έγκυρο domain.');
            $allowed[] = $domain;
        }
        if (!in_array($host, $allowed, true)) return self::fail('domain_mismatch', 'Η άδεια της γέφυρας δεν ισχύει για αυτό το domain. Επικοινωνήστε με τη Social-Zeal.');
        return array('valid' => true, 'code' => 'licensed', 'message' => 'Έγκυρη υπογεγραμμένη άδεια για ' . $host . '.', 'license' => $payload);
    }

    public static function current() {
        $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
        $result = self::validate(dirname(__DIR__) . '/license.json', $host);
        if (!$result['valid']) return $result;
        if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
            $request_host = wp_parse_url('https://' . $_SERVER['HTTP_HOST'], PHP_URL_HOST);
            $request_result = self::validate(dirname(__DIR__) . '/license.json', $request_host);
            if (!$request_result['valid']) return $request_result;
        }
        return $result;
    }

    public static function assert_valid() {
        $state = self::current();
        if (!$state['valid']) throw new RuntimeException($state['message']);
    }

    public static function notice($message) {
        add_action('admin_notices', static function () use ($message) {
            if (current_user_can('manage_options')) echo '<div class="notice notice-error"><p><strong>Social-Zeal Logicom Bridge:</strong> ' . esc_html($message) . '</p></div>';
        });
    }
}
