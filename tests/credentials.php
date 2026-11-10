<?php
/** Synthetic credentials only. No external requests are permitted by the harness. */
set_error_handler(static function ($severity,$message,$file,$line) { if (!(error_reporting() & $severity)) return false; throw new ErrorException($message,0,$severity,$file,$line); });
define('SZ_LOGICOM_ALLOW_GET_CREDENTIALS', true);
define('SZ_LOGICOM_PRODUCTION_MODE', 'sync');
require __DIR__ . '/wp-harness.php';
$count=0;
function ok($v,$label) { global $count; $count++; if (!$v) throw new RuntimeException('FAIL: '.$label); }
function rejects($f,$label) { try {$f();} catch(Throwable $e) {ok(true,$label); return;} ok(false,$label); }
function reset_fixture() {
    $GLOBALS['opts']=array(); $GLOBALS['cron']=array(); $GLOBALS['http_calls']=array(); $GLOBALS['http_queue']=array();
    $GLOBALS['fail_option']=''; $GLOBALS['ssl']=true; $GLOBALS['cap']=true; $GLOBALS['host']='staging.onething.gr';
    SZ_Logicom_Bridge::activate();
}
function response($body,$code=200) { $GLOBALS['http_queue'][]=array('body'=>is_string($body)?$body:json_encode($body),'code'=>$code); }
$keys=array('CustomerId'=>'1422','ConsumerKey'=>'TEST-CK','ConsumerSecret'=>'TEST-CS','AccessTokenKey'=>'SYNTHETIC-RAW-KEY-LONGER-THAN-32-BYTES');
$input=array('bootstrap_username'=>'SYNTHETIC-BOOTSTRAP-USER','bootstrap_password'=>'TEST-Password-with-spaces! ','bootstrap_server_ip'=>'38.190.177.132','ip_confirmed'=>1);
reset_fixture();
ok(!$GLOBALS['http_calls']&&!wp_next_scheduled(SZ_Logicom_Bridge::TIMER),'activation is offline and manual');
$GLOBALS['plugin_page']='sz-logicom-settings'; ob_start(); SZ_Logicom_Admin::settings_page(); $html=ob_get_clean();
ok(str_contains($html,'name="bootstrap_username"')&&str_contains($html,'name="bootstrap_password"'),'settings render initial fields');
ok(!$GLOBALS['http_calls'],'render never fetches credentials');
$dom=new DOMDocument(); @$dom->loadHTML('<?xml encoding="UTF-8">'.$html); $xp=new DOMXPath($dom);
ok($xp->query('//form//form')->length===0,'forms never nested');
ok($xp->query('//input[@name="bootstrap_password"]')->item(0)->getAttribute('value')==='','no secret in HTML');
$GLOBALS['ssl']=false; rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'HTTP bootstrap blocked');
$GLOBALS['ssl']=true; $GLOBALS['cap']=false; rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'nonadmin blocked');
$GLOBALS['cap']=true; $GLOBALS['host']='unlicensed.test'; rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'unlicensed domain blocked'); $GLOBALS['host']='staging.onething.gr';
foreach(array(array('bootstrap_username'=>''),array('bootstrap_password'=>"x\r\nHeader: bad"),array('bootstrap_server_ip'=>'https://38.190.177.132'),array('ip_confirmed'=>0)) as $bad) rejects(fn()=>SZ_Logicom_Credentials::fetch(array_merge($input,$bad)),'invalid input blocked');
ok(!$GLOBALS['http_calls']&&!SZ_Logicom_Credentials::state(),'preflight failures consume no attempt');
$lock=SZ_Logicom_Bridge::acquire(); rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'concurrent bootstrap blocked'); SZ_Logicom_Bridge::release($lock);
$GLOBALS['fail_option']=SZ_Logicom_Credentials::STATE; rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'cannot dispatch without durable marker'); $GLOBALS['fail_option']='';
ok(!$GLOBALS['http_calls'],'persistence failure prevents HTTP');
response(array('Message'=>$keys)); SZ_Logicom_Credentials::fetch($input);
$s=SZ_Logicom_Bridge::settings(true); $call=$GLOBALS['http_calls'][0];
ok(count($GLOBALS['http_calls'])===1&&$call['url']===SZ_Logicom_Credentials::ENDPOINT,'one fixed production GET');
ok($call['args']['headers']['Username']===$input['bootstrap_username']&&$call['args']['headers']['Password']===$input['bootstrap_password'],'exact headers preserve password whitespace');
ok(!isset($call['args']['headers']['Authorization'])&&$call['args']['sslverify']===true&&$call['args']['redirection']===0,'no guessed Basic auth or redirects, TLS verified');
ok($s['customer_id']==='1422'&&$s['consumer_key']===$keys['ConsumerKey']&&$s['consumer_secret']===$keys['ConsumerSecret']&&$s['access_key']===$keys['AccessTokenKey'],'four credentials installed');
ok($s['mode']==='production'&&$s['signature_profile']==='logicom_php'&&$s['key_encoding']==='raw'&&$s['signature_confirmed']&&$s['interval']===0,'supplier PHP profile, production, manual');
$serialized=serialize($GLOBALS['opts']);
ok(!str_contains($serialized,$input['bootstrap_password'])&&!str_contains($serialized,$input['bootstrap_username'])&&!str_contains($serialized,$keys['ConsumerSecret']),'bootstrap inputs not saved; secrets encrypted');
ok(SZ_Logicom_Credentials::state()['status']==='stored'&&!wp_next_scheduled(SZ_Logicom_Bridge::TIMER),'success persisted without auto sync');
$backup=SZ_Logicom_Vault::open(get_option(SZ_Logicom_Credentials::BACKUP));
ok(json_decode(base64_decode($backup['body_base64']),true)['Message']===$keys,'entire response recoverable from encrypted copy');
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'second successful retrieval refused');
ok(count($GLOBALS['http_calls'])===1,'no HTTP on repeat');
response('VGVzdFRva2Vu'); response(array('StatusCode'=>1,'Status'=>'OK','Message'=>SZ_Logicom_Catalog::demo(),'NextItemNo'=>''));
(new SZ_Logicom_API($s))->page();
$tokenCall=$GLOBALS['http_calls'][1]; $productsCall=$GLOBALS['http_calls'][2]; $t=$tokenCall['args']['headers']['Timestamp'];
// Reference reproduces the supplier's omitted-IV example, including raw passphrase semantics.
$encrypt=static fn($v)=>base64_encode(@openssl_encrypt($v,'AES-256-CBC',$keys['AccessTokenKey'],OPENSSL_RAW_DATA));
ok($tokenCall['url']===SZ_Logicom_API::PRODUCTION.'GenerateAccessToken','real-account token endpoint selected');
ok($tokenCall['args']['headers']['BCode']===$encrypt('TEST-CK;TEST-CS'),'BCode matches exact supplier PHP sample');
ok($tokenCall['args']['headers']['GenerateSignature']===$encrypt('TEST-CK1422'.$t.';TEST-CS'),'token signing matches supplied sample');
$t=$productsCall['args']['headers']['Timestamp'];
ok($productsCall['args']['headers']['Signature']===base64_encode($encrypt('VGVzdFRva2Vu'.$t)),'product signature double Base64');
ok($productsCall['args']['headers']['Authorization']==='VGVzdFRva2Vu','raw Authorization token');
// Production XML must be labelled separately from diagnostic data.
response('VGVzdFRva2Vu'); response(array('StatusCode'=>1,'Status'=>'OK','Message'=>SZ_Logicom_Catalog::demo(),'NextItemNo'=>''));
SZ_Logicom_Bridge::start(); SZ_Logicom_Bridge::work();
ok(SZ_Logicom_Bridge::job()['status']==='success','mock production catalog completes');
$xml=file_get_contents(SZ_Logicom_Bridge::dir()['path'].'/logicom.xml');
ok(str_contains($xml,'environment="production"')&&str_contains($xml,'test_data="0"'),'production XML attributes');
// Database failure after HTTP: recovery must use the existing encrypted reply.
reset_fixture(); response($keys); $GLOBALS['fail_option']=SZ_Logicom_Bridge::OPT;
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'settings write failure reported');
ok(SZ_Logicom_Credentials::has_backup()&&count($GLOBALS['http_calls'])===1,'response survives settings failure');
$GLOBALS['fail_option']=''; SZ_Logicom_Credentials::recover();
ok(SZ_Logicom_Bridge::settings(true)['consumer_key']===$keys['ConsumerKey']&&count($GLOBALS['http_calls'])===1,'offline recovery restores keys without HTTP');
// Malformed response: save first, fail safely, no automatic second call.
reset_fixture(); response('<html>UNRECOGNIZED-REPLY</html>'); rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'malformed response rejected');
ok(base64_decode(SZ_Logicom_Vault::open(get_option(SZ_Logicom_Credentials::BACKUP))['body_base64'])==='<html>UNRECOGNIZED-REPLY</html>','malformed response preserved before parsing');
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'malformed reply cannot be retried silently');
rejects(fn()=>SZ_Logicom_Credentials::recover(),'malformed backup fails offline');
ok(count($GLOBALS['http_calls'])===1&&!SZ_Logicom_Bridge::settings()['vault'],'malformed payload never activates connection');
reset_fixture(); $GLOBALS['http_queue'][]=new WP_Error(); rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'network uncertainty reported');
ok(SZ_Logicom_Credentials::state()['status']==='uncertain','uncertain result recorded');
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'timeout never blindly retried');
ok(count($GLOBALS['http_calls'])===1,'one HTTP on timeout');
reset_fixture(); response('Provider error',401); rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'401 reported safely');
rejects(fn()=>SZ_Logicom_Credentials::recover(),'non200 cannot install');
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'401 no automatic retry');
response($keys); SZ_Logicom_Credentials::fetch(array_merge($input,array('credentials_reissued'=>1)));
ok(count($GLOBALS['http_calls'])===2&&SZ_Logicom_Credentials::state()['status']==='stored','explicit provider reset allows one new attempt');
foreach(array(json_encode(array($keys,$keys)),json_encode(array_merge($keys,array('ConsumerSecret'=>array('bad')))),json_encode(array_merge($keys,array('CustomerId'=>'notnumeric')))) as $bad) rejects(fn()=>SZ_Logicom_Credentials::parse($bad),'ambiguous or invalid credentials rejected');
ok(SZ_Logicom_Credentials::parse(json_encode(json_encode(array('data'=>$keys))))['customer_id']==='1422','JSON wrapped response supported');
reset_fixture(); $old=SZ_Logicom_Bridge::defaults(); unset($old['signature_profile']); $old['mode']='demo'; $old['vault']=SZ_Logicom_Vault::seal(array('consumer_key'=>'old')); update_option(SZ_Logicom_Bridge::OPT,$old);
ok(SZ_Logicom_Bridge::settings()['signature_profile']==='custom_iv'&&SZ_Logicom_Bridge::settings()['mode']==='demo','existing preview profile and mode retained');
echo 'PASS: '.$count.' activation/signing assertions (synthetic provider responses only; PHP '.PHP_VERSION.").\n";
