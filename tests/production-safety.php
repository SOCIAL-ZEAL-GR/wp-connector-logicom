<?php
/** Offline tests for production routing and connection-only authorization. */
$connectionAllowed = ($argv[1] ?? '') === 'connection-test';
if ($connectionAllowed) define('SZ_LOGICOM_PRODUCTION_MODE', 'connection-test');
define('SZ_TEST_UPLOADS', __DIR__ . '/runtime/production-safety-' . ($connectionAllowed ? 'sample' : 'locked'));
require __DIR__ . '/wp-harness.php';

$count = 0;
function check($condition, string $label): void {
    global $count;
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    ++$count;
}
function blocked(callable $action, string $message): void {
    try {
        $action();
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), $message), 'expected error: ' . $message);
        return;
    }
    throw new RuntimeException('Expected operation to be blocked.');
}
function respond(int $code, string $body): void {
    $GLOBALS['http_queue'][] = ['code' => (string) $code, 'body' => $body];
}

SZ_Logicom_Bridge::activate();
check(SZ_Logicom_Bridge::settings()['mode'] === 'demo', 'fresh site stays offline');
$legacy = [
    'mode' => 'staging',
    'vault' => SZ_Logicom_Vault::seal(['consumer_key' => 'legacy-key']),
];
update_option(SZ_Logicom_Bridge::OPT, $legacy);
check(SZ_Logicom_Bridge::settings()['signature_profile'] === 'custom_iv', 'preview vault retains its signature profile');
check(SZ_Logicom_Bridge::settings()['vault'] === $legacy['vault'], 'preview vault remains readable and unchanged');
SZ_Logicom_Bridge::save([
    'mode' => 'production', 'interval' => 15, 'customer_id' => '1234',
    'signature_profile' => 'logicom_php', 'signature_confirmed' => 1, 'replace_keys' => 1,
    'consumer_key' => 'synthetic-consumer', 'consumer_secret' => 'synthetic-secret',
    'access_key' => 'synthetic-passphrase',
]);
check($GLOBALS['http_calls'] === [], 'save does not connect');
check(!wp_next_scheduled(SZ_Logicom_Bridge::TIMER), 'no scheduled production sync');
blocked(fn() => SZ_Logicom_Credentials::fetch([]), 'GetCredentials είναι κλειδωμένη');
check(!SZ_Logicom_Credentials::state(), 'blocked retrieval leaves no attempt marker');
blocked(fn() => SZ_Logicom_Bridge::start(), 'συγχρονισμός Production API είναι κλειδωμένος');
blocked(fn() => (new SZ_Logicom_API(SZ_Logicom_Bridge::settings(true)))->page(), 'συγχρονισμός Production API είναι κλειδωμένος');
SZ_Logicom_Bridge::automatic();
check($GLOBALS['http_calls'] === [] && SZ_Logicom_Bridge::job() === [], 'disabled sync path leaves no requests or jobs');
$feed = SZ_Logicom_Bridge::dir()['path'] . '/logicom.xml';
if (!$connectionAllowed) {
    blocked(fn() => SZ_Logicom_Bridge::test(), 'δοκιμή Production API είναι κλειδωμένη');
    check($GLOBALS['http_calls'] === [] && !is_file($feed), 'locked connection has no external or XML effect');
} else {
    wp_mkdir_p(dirname($feed));
    file_put_contents($feed, '<root>existing synthetic feed</root>');
    $initial = hash_file('sha256', $feed);
    $saved = SZ_Logicom_Bridge::settings();
    $token = 'U3ludGhldGljVG9rZW4=';
    respond(200, json_encode($token));
    respond(200, json_encode(['StatusCode' => 1, 'Status' => 'OK', 'Message' => SZ_Logicom_Catalog::demo('base'), 'NextItemNo' => 'another-page']));
    check(str_contains(SZ_Logicom_Bridge::test(), 'Επιτυχής'), 'connection test validates first page');
    check(count($GLOBALS['http_calls']) === 2 && !$GLOBALS['http_queue'], 'one token request and one products request even with another page');
    [$auth, $products] = $GLOBALS['http_calls'];
    check($auth['url'] === SZ_Logicom_API::PRODUCTION . 'GenerateAccessToken', 'production token URL');
    check(str_starts_with($products['url'], SZ_Logicom_API::PRODUCTION . 'GetProducts?PreviousItemNo=&Currency=EUR'), 'production products URL and first page');
    foreach ([$auth, $products] as $call) {
        check($call['args']['sslverify'] === true && $call['args']['redirection'] === 0, 'TLS verified and no redirects');
    }
    $a = $auth['args']['headers'];
    $p = $products['args']['headers'];
    check(array_keys($a) === ['CustomerID', 'Timestamp', 'BCode', 'GenerateSignature', 'Accept'], 'token headers');
    check(array_keys($p) === ['CustomerID', 'Timestamp', 'Authorization', 'Signature', 'Accept'], 'products headers');
    $encrypt = static fn(string $text): string => base64_encode(@openssl_encrypt(
        $text, 'AES-256-CBC', 'synthetic-passphrase', OPENSSL_RAW_DATA
    ));
    check($a['BCode'] === $encrypt('synthetic-consumer;synthetic-secret'), 'BCode matches provider PHP');
    check($a['GenerateSignature'] === $encrypt('synthetic-consumer1234' . $a['Timestamp'] . ';synthetic-secret'), 'token signature matches provider PHP');
    check($p['Authorization'] === $token && $p['Signature'] === base64_encode($encrypt($token . $p['Timestamp'])), 'raw token and double Base64 product signature');

    $GLOBALS['http_calls'] = [];
    respond(401, 'SYNTHETIC_PRIVATE_RESPONSE');
    blocked(fn() => SZ_Logicom_Bridge::test(), 'GenerateAccessToken: HTTP 401');
    check(count($GLOBALS['http_calls']) === 1, 'token failure stops before products');
    respond(200, '{"unexpected":"SYNTHETIC_PRIVATE_RESPONSE"}');
    blocked(fn() => SZ_Logicom_Bridge::test(), 'GenerateAccessToken: μη αναγνωρίσιμη');
    check(count($GLOBALS['http_calls']) === 2, 'malformed token stops before products');
    respond(200, $token);
    respond(429, 'SYNTHETIC_PRIVATE_RESPONSE');
    blocked(fn() => SZ_Logicom_Bridge::test(), 'GetProducts: HTTP 429');
    check(count($GLOBALS['http_calls']) === 4 && !wp_next_scheduled(SZ_Logicom_Bridge::WORKER), 'connection failure never retries via cron');
    check(hash_file('sha256', $feed) === $initial && SZ_Logicom_Bridge::meta() === [], 'test preserves XML and metadata');
    check(SZ_Logicom_Bridge::job() === [] && SZ_Logicom_Bridge::settings() === $saved, 'test preserves settings and creates no job');
}
echo "PASS: $count production safety assertions.\n";
