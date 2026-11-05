<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../plugin/sz-logicom-bridge/includes/license.php';
$o = getopt('', array('license:', 'domain:'));
if (empty($o['license']) || empty($o['domain'])) { fwrite(STDERR, "Use --license=FILE --domain=EXACT_HOST\n"); exit(1); }
$r = SZ_Logicom_License::validate($o['license'], $o['domain']);
echo json_encode(array('valid' => $r['valid'], 'code' => $r['code'], 'message' => $r['message']), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit($r['valid'] ? 0 : 1);
