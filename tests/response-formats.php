<?php
/** Regression: HTTP 200 saved by v1.0.0, rejected as non-JSON; recover offline. */
set_error_handler(static function($n,$m,$f,$l){if(!(error_reporting()&$n))return false;throw new ErrorException($m,0,$n,$f,$l);});
define('SZ_LOGICOM_ALLOW_GET_CREDENTIALS', true);
require __DIR__.'/wp-harness.php';
$count=0;
function ok($v,$label){global $count;$count++;if(!$v)throw new RuntimeException('FAIL '.$label);}
function rejects($f,$label){try{$f();}catch(Throwable $e){ok(true,$label);return;}ok(false,$label);}
function seed_backup($body,$code=200){
 $GLOBALS['opts']=array();$GLOBALS['cron']=array();SZ_Logicom_Bridge::activate();
 $state=array('id'=>'SYNTHETIC-OLD-ATTEMPT','status'=>'received','http_status'=>$code,'started'=>time(),'server_ip'=>'38.190.177.132');
 update_option(SZ_Logicom_Credentials::STATE,$state,false);
 update_option(SZ_Logicom_Credentials::BACKUP,SZ_Logicom_Vault::seal(array('id'=>$state['id'],'http_status'=>$code,'received'=>time(),'body_base64'=>base64_encode($body))),false);
}
$keys=array('CustomerId'=>'1422','ConsumerKey'=>'SYNTHETIC-CK','ConsumerSecret'=>'SECRET-<>&"-VALUE','AccessTokenKey'=>'SYNTHETIC-RAW-ACCESS-KEY');
$xml='<Credentials>';foreach($keys as $k=>$v)$xml.='<'.$k.'>'.htmlspecialchars($v,ENT_XML1|ENT_QUOTES,'UTF-8').'</'.$k.'>';$xml.='</Credentials>';
$json=json_encode($keys);
$formats=array('json'=>$json,'utf8_bom'=>"\xEF\xBB\xBF".$json,'double_json'=>json_encode($json),'xml'=>$xml,
 'namespaced_xml'=>str_replace(array('<Credentials>','</Credentials>'),array('<Credentials xmlns="urn:logicom:test">','</Credentials>'),$xml),
 'nested_xml'=>'<Envelope><Body><Result>'.$xml.'</Result></Body></Envelope>',
 'xml_string_json'=>'<string xmlns="http://schemas.microsoft.com/2003/10/Serialization/">'.htmlspecialchars($json,ENT_XML1|ENT_QUOTES,'UTF-8').'</string>',
 'json_string_xml'=>json_encode($xml));
if(function_exists('iconv')){
 $formats['utf16le_json']="\xFF\xFE".iconv('UTF-8','UTF-16LE',$json);
 $formats['utf16be_xml']="\xFE\xFF".iconv('UTF-8','UTF-16BE','<?xml version="1.0" encoding="UTF-16"?>'.$xml);
}
foreach($formats as $label=>$body){
 $parsed=SZ_Logicom_Credentials::parse($body);
 ok($parsed['customer_id']==='1422'&&$parsed['consumer_key']===$keys['ConsumerKey']&&$parsed['consumer_secret']===$keys['ConsumerSecret']&&$parsed['access_key']===$keys['AccessTokenKey'],'values preserved: '.$label);
 seed_backup($body);$backup=get_option(SZ_Logicom_Credentials::BACKUP);SZ_Logicom_Bridge::activate();
 ok(get_option(SZ_Logicom_Credentials::BACKUP)===$backup,'update/activate preserves old backup: '.$label);
 SZ_Logicom_Credentials::recover();
 ok(SZ_Logicom_Credentials::state()['status']==='stored'&&SZ_Logicom_Bridge::settings(true)['consumer_secret']===$keys['ConsumerSecret'],'offline recovery: '.$label);
 ok(get_option(SZ_Logicom_Credentials::BACKUP)===$backup&&!$GLOBALS['http_calls'],'no HTTP or backup change: '.$label);
}
foreach(array('',"{broken",'<html><body>PRIVATE-PAYLOAD-SENTINEL</body></html>','<Error>PRIVATE-PAYLOAD-SENTINEL</Error>',
 '<!DOCTYPE x [<!ENTITY secret SYSTEM "file:///etc/passwd">]><x>&secret;</x>',
 '<All>'.$xml.$xml.'</All>',str_replace('</Credentials>','<Consumer_Key>different</Consumer_Key></Credentials>',$xml),
 '<Credentials><CustomerId>1422</CustomerId><ConsumerKey><bad>value</bad></ConsumerKey><ConsumerSecret>x</ConsumerSecret><AccessTokenKey>y</AccessTokenKey></Credentials>') as $bad){
 seed_backup($bad);$backup=get_option(SZ_Logicom_Credentials::BACKUP);
 rejects(fn()=>SZ_Logicom_Credentials::recover(),'invalid/unsafe body blocked');
 $d=SZ_Logicom_Credentials::diagnostic();$out=json_encode($d);
 ok(!$d['credentials_recognized']&&!str_contains($out,'PRIVATE-PAYLOAD-SENTINEL')&&!str_contains($out,'file:///etc/passwd'),'diagnostic never exposes response content');
 ok(!$GLOBALS['http_calls']&&get_option(SZ_Logicom_Credentials::BACKUP)===$backup&&!SZ_Logicom_Bridge::settings()['vault'],'invalid body keeps backup and no HTTP');
}
seed_backup($xml);$d=SZ_Logicom_Credentials::diagnostic();$out=json_encode($d);
ok($d['format']==='xml'&&$d['credentials_recognized']&&count($d['credential_fields_found'])===4,'safe diagnostic identifies XML fields');
foreach($keys as $value)ok(!str_contains($out,$value),'credential value excluded from diagnostic');
ok(!$GLOBALS['http_calls']&&SZ_Logicom_Credentials::state()['status']==='received'&&!SZ_Logicom_Bridge::settings()['vault'],'diagnostic does not mutate state or install keys');
$GLOBALS['plugin_page']='sz-logicom-settings';ob_start();SZ_Logicom_Admin::settings_page();$html=ob_get_clean();
ok(str_contains($html,'Διάγνωση χωρίς κωδικούς')&&strpos($html,'value="recover"')<strpos($html,'value="bootstrap"'),'local recovery is first action');
foreach($keys as $value)ok(!str_contains($html,$value),'response values excluded from admin HTML');
$dom=new DOMDocument();@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new DOMXPath($dom);
ok($xpath->query('//form//form')->length===0,'recovery/diagnostic forms not nested');
ok($xpath->query('//details[not(@open)]//input[@name="credentials_reissued"]')->length===1,'new HTTP hidden behind reset details');
$GLOBALS['cap']=false;rejects(fn()=>SZ_Logicom_Credentials::diagnostic(),'diagnostic admin-only');$GLOBALS['cap']=true;
$GLOBALS['ssl']=false;rejects(fn()=>SZ_Logicom_Credentials::diagnostic(),'diagnostic HTTPS-only');$GLOBALS['ssl']=true;
seed_backup($xml,401);rejects(fn()=>SZ_Logicom_Credentials::recover(),'valid-shaped credentials do not override non200');
echo 'PASS: '.$count." saved-response/format/diagnostic assertions; no live HTTP.\n";
