<?php
/** Run WordPress doubles in an isolated copy with an ephemeral test-only issuer. */
if (PHP_SAPI !== 'cli') exit(1);

$root = dirname(__DIR__);
$scratch = sys_get_temp_dir() . '/sz-logicom-test-' . bin2hex(random_bytes(8));
if (!mkdir($scratch, 0700)) throw new RuntimeException('Could not create test workspace.');
function copyTestFile(string $source, string $destination): void {
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) throw new RuntimeException('Could not prepare test directory.');
    if (!copy($source, $destination)) throw new RuntimeException('Could not copy test file.');
}
try {
    $plugin = 'plugin/sz-logicom-bridge';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$plugin", FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile() || $file->isLink() || $file->getFilename() === 'license.json') continue;
        $relative = substr($file->getPathname(), strlen($root) + 1);
        copyTestFile($file->getPathname(), "$scratch/$relative");
    }
    $tests = ['integration.php', 'credentials.php', 'response-formats.php', 'response-history.php', 'production-safety.php'];
    foreach (array_merge(['wp-harness.php'], $tests) as $test) copyTestFile("$root/tests/$test", "$scratch/tests/$test");

    $issuer = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
    if (!$issuer || !openssl_pkey_export($issuer, $privateKey)) throw new RuntimeException('Could not generate synthetic issuer.');
    mkdir("$scratch/private", 0700);
    file_put_contents("$scratch/private/logicom-issuer-private.pem", $privateKey);
    chmod("$scratch/private/logicom-issuer-private.pem", 0600);
    unset($privateKey);
    $publicKey = trim(openssl_pkey_get_details($issuer)['key']);
    $licenseFile = "$scratch/$plugin/includes/license.php";
    $source = preg_replace('/-----BEGIN PUBLIC KEY-----.*?-----END PUBLIC KEY-----/s', $publicKey, file_get_contents($licenseFile), 1, $count);
    if ($count !== 1 || file_put_contents($licenseFile, $source) === false) throw new RuntimeException('Could not configure test-only verifier.');

    mkdir("$scratch/licenses", 0700);
    foreach (['onething', 'brandshop'] as $shop) {
        $host = $shop . '.gr';
        $payload = json_encode([
            'format_version' => 1, 'issuer' => 'SOCIAL-ZEAL.GR', 'product_id' => 'sz-logicom-bridge',
            'license_id' => 'OFFLINE-TEST-' . $shop, 'domains' => [$host, "www.$host", "staging.$host"],
            'issued_at' => time(), 'expires_at' => null,
        ], JSON_THROW_ON_ERROR);
        if (!openssl_sign($payload, $signature, $issuer, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign test license.');
        $document = json_encode([
            'format' => 'social-zeal-license-v1', 'algorithm' => 'RSA-SHA256',
            'payload' => base64_encode($payload), 'signature' => base64_encode($signature),
        ], JSON_THROW_ON_ERROR);
        file_put_contents("$scratch/licenses/$shop.json", $document);
    }
    copyTestFile("$scratch/licenses/onething.json", "$scratch/$plugin/license.json");
    $cases = array_map(static fn($test) => [$test], $tests);
    $cases[] = ['production-safety.php', 'connection-test'];
    foreach ($cases as $case) {
        $test = $case[0];
        $arg = $case[1] ?? null;
        $command = [PHP_BINARY];
        if (php_ini_loaded_file()) array_push($command, '-c', php_ini_loaded_file());
        $command[] = "$scratch/tests/$test";
        if (isset($arg)) $command[] = $arg;
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $scratch);
        if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException("Offline suite failed: $test");
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($scratch);
}
