<?php
defined('ABSPATH') || exit;

final class SZ_Logicom_Vault {
    private static function key() {
        return hash('sha256', wp_salt('auth') . '|sz-logicom-bridge-v1', true);
    }
    public static function seal(#[SensitiveParameter] $data) {
        if (!function_exists('openssl_encrypt')) throw new RuntimeException('Απαιτείται OpenSSL.');
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(wp_json_encode($data), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'sz-logicom-v1');
        if ($cipher === false) throw new RuntimeException('Αποτυχία προστασίας στοιχείων σύνδεσης.');
        return base64_encode($iv . $tag . $cipher);
    }
    public static function open(#[SensitiveParameter] $value) {
        if ($value === '') return array();
        if (!function_exists('openssl_decrypt')) throw new RuntimeException('Απαιτείται OpenSSL.');
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Μη έγκυρη αποθήκευση κλειδιών.');
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'sz-logicom-v1');
        if ($plain === false) throw new RuntimeException('Δεν διαβάζονται τα κλειδιά. Αν άλλαξαν τα WordPress salts, αποθηκεύστε τα ξανά.');
        $data = json_decode($plain, true);
        if (!is_array($data)) throw new RuntimeException('Μη έγκυρα στοιχεία σύνδεσης.');
        return $data;
    }
}
