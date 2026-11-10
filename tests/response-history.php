<?php
set_error_handler(static function($n,$m,$f,$l){if(!(error_reporting()&$n))return false;throw new ErrorException($m,0,$n,$f,$l);});
define('SZ_LOGICOM_ALLOW_GET_CREDENTIALS', true);
require __DIR__.'/wp-harness.php';
$count=0;
function ok($v,$label){global $count;$count++;if(!$v)throw new RuntimeException('FAIL '.$label);}
function rejects($f,$label){try{$f();}catch(Throwable $e){ok(true,$label);return;}ok(false,$label);}
function reset_case(){ $GLOBALS['opts']=array();$GLOBALS['http_calls']=array();$GLOBALS['http_queue']=array();$GLOBALS['fail_option']='';SZ_Logicom_Bridge::activate(); }
function seed_legacy($id,$body,$code=200){
 $state=array('id'=>$id,'status'=>'received','http_status'=>$code,'started'=>time());
 $record=array('id'=>$id,'http_status'=>$code,'received'=>time(),'body_base64'=>base64_encode($body));
 update_option(SZ_Logicom_Credentials::STATE,$state,false);update_option(SZ_Logicom_Credentials::BACKUP,SZ_Logicom_Vault::seal($record),false);
}
$keys=array('CustomerID'=>'1422','ConsumerKey'=>'HISTORY-SECRET-CK','ConsumerSecret'=>'HISTORY-SECRET-CS','AccessTokenKey'=>'HISTORY-SECRET-ACCESS');
$input=array('bootstrap_username'=>'NEW-ISSUED-TEST-USERNAME','bootstrap_password'=>'NEW-ISSUED-TEST-PASSWORD','bootstrap_server_ip'=>'38.190.177.132','ip_confirmed'=>1,'credentials_reissued'=>1);
reset_case();seed_legacy('legacy-200',json_encode($keys));$legacy=get_option(SZ_Logicom_Credentials::BACKUP);
$GLOBALS['http_queue'][]=array('code'=>400,'body'=>json_encode('Invalid password'));
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'new error reported');
$responses=SZ_Logicom_Credentials::responses();
ok(count($responses)===2&&count(array_filter($responses,fn($r)=>$r['http_status']===200))===1,'legacy200 preserved beside new400');
$archive=get_option(SZ_Logicom_Credentials::ARCHIVE);ok(in_array($legacy,$archive,true),'exact legacy ciphertext retained');
$diag=SZ_Logicom_Credentials::diagnostic();ok($diag['provider_error_category']==='invalid_password'&&$diag['body_bytes']===18,'synthetic 18-byte known error classified safely');
ok($diag['saved_response_count']===2&&$diag['saved_http_200_count']===1,'diagnosis counts existing responses');
$GLOBALS['http_queue'][]=array('code'=>400,'body'=>json_encode('User is inactive'));
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'second provider reset error reported');
ok(count(SZ_Logicom_Credentials::responses())===3,'every new response appended');
ok(SZ_Logicom_Credentials::diagnostic()['provider_error_category']==='account_inactive','exact account error classified');
ok(count($GLOBALS['http_calls'])===2,'one HTTP per explicit fetch, none from diagnostics');
$GLOBALS['plugin_page']='sz-logicom-settings';ob_start();SZ_Logicom_Admin::settings_page();$html=ob_get_clean();
ok(str_contains($html,'value="legacy-200"')&&str_contains($html,'value="recover"'),'older200 offered for explicit recovery');
foreach($keys as $value)ok(!str_contains($html,$value),'archived keys never rendered');
SZ_Logicom_Credentials::recover('legacy-200');
ok(SZ_Logicom_Bridge::settings(true)['consumer_secret']===$keys['ConsumerSecret']&&count($GLOBALS['http_calls'])===2,'recover older200 without HTTP');
ok(in_array($legacy,get_option(SZ_Logicom_Credentials::ARCHIVE),true),'recovery leaves original ciphertext intact');
ok(!str_contains(serialize($GLOBALS['opts']),$keys['ConsumerSecret']),'archive encrypted in options');
// A failed history write must stop the request before it can consume provider access.
reset_case();seed_legacy('legacy-before-db-failure',json_encode($keys));$legacy=get_option(SZ_Logicom_Credentials::BACKUP);
$GLOBALS['fail_option']=SZ_Logicom_Credentials::ARCHIVE;rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'cannot overwrite before preserving old copy');
ok(!$GLOBALS['http_calls']&&get_option(SZ_Logicom_Credentials::BACKUP)===$legacy,'archive failure causes zero HTTP, backup unchanged');
// If updating latest pointer fails after receiving HTTP200, the archive is usable.
reset_case();$GLOBALS['http_queue'][]=array('code'=>200,'body'=>json_encode($keys));$GLOBALS['fail_option']=SZ_Logicom_Credentials::BACKUP;
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'latest pointer write failure reported');$GLOBALS['fail_option']='';
ok(count(SZ_Logicom_Credentials::responses())===1,'new200 saved in archive before pointer write');
ok(SZ_Logicom_Credentials::has_backup()&&SZ_Logicom_Credentials::diagnostic()['http_status']===200,'archive-only reply is discoverable by UI and diagnosis');
ob_start();SZ_Logicom_Admin::settings_page();$html=ob_get_clean();ok(str_contains($html,'value="recover"'),'archive-only recovery is available in settings');
SZ_Logicom_Credentials::recover();ok(count($GLOBALS['http_calls'])===1&&SZ_Logicom_Bridge::settings(true)['consumer_key']===$keys['ConsumerKey'],'archive recovers despite missing latest pointer');
// No false recovery button for the reported screenshot situation: only400 exists.
reset_case();seed_legacy('only400',json_encode('PRIVATE-UNKNOWN-MESSAGE-SENTINEL'),400);
$diag=SZ_Logicom_Credentials::diagnostic();$serialized=json_encode($diag);
ok($diag['saved_http_200_count']===0&&$diag['provider_error_category']==='unclassified_provider_error','unknown400 has no guessed cause');
ok(!str_contains($serialized,'PRIVATE-UNKNOWN-MESSAGE-SENTINEL'),'unknown provider message not echoed');
ob_start();SZ_Logicom_Admin::settings_page();$html=ob_get_clean();
ok(!str_contains($html,'value="recover"')&&str_contains($html,'Δεν υπάρχει αποθηκευμένη απάντηση HTTP 200'),'no unusable recovery action for400-only');
rejects(fn()=>SZ_Logicom_Credentials::recover(),'400-only cannot install keys');ok(!$GLOBALS['http_calls'],'400 recovery/diagnosis offline');
// Multiple successes require selecting the desired response rather than silently changing account.
reset_case();seed_legacy('earlier200',json_encode($keys));$GLOBALS['http_queue'][]=array('code'=>200,'body'=>json_encode(array('not_credentials'=>'synthetic')));
rejects(fn()=>SZ_Logicom_Credentials::fetch($input),'unrecognized200 retained');
rejects(fn()=>SZ_Logicom_Credentials::recover('unknown-id'),'unknown history selection blocked');
SZ_Logicom_Credentials::recover('earlier200');ok(count($GLOBALS['http_calls'])===1&&SZ_Logicom_Credentials::state()['status']==='stored','selected earlier account can be restored');
echo 'PASS: '.$count." history/error/UI assertions; all provider responses synthetic.\n";
