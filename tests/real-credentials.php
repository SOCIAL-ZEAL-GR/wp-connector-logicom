<?php
// In the disposable test instance, set SZ_LOGICOM_ALLOW_GET_CREDENTIALS=true.
/** wp eval-file on expendable local QA WordPress; every HTTP call is intercepted. */
if (!defined('SZ_LOGICOM_LOCAL_QA') || !SZ_LOGICOM_LOCAL_QA || wp_get_environment_type()!=='staging') throw new RuntimeException('Local QA only.');
$checks=0; $assert=static function($v,$label)use(&$checks){$checks++;if(!$v)throw new RuntimeException('FAIL '.$label);};
$names=array(SZ_Logicom_Bridge::OPT,SZ_Logicom_Credentials::STATE,SZ_Logicom_Credentials::BACKUP,SZ_Logicom_Credentials::ARCHIVE);
$before=array();foreach($names as $name)$before[$name]=get_option($name,null);
$https=$_SERVER['HTTPS']??null; $_SERVER['HTTPS']='on'; wp_set_current_user(1);
$calls=array();
$filter=static function($pre,$args,$url)use(&$calls){
 $calls[]=array('url'=>$url,'args'=>$args);
 if($url!==SZ_Logicom_Credentials::ENDPOINT) throw new RuntimeException('Unexpected outbound HTTP blocked by local QA.');
 return array('headers'=>array('content-type'=>'application/json'),'response'=>array('code'=>200,'message'=>'OK'),'body'=>json_encode(array('CustomerID'=>'1422','ConsumerKey'=>'MOCK-ONLY-CK','ConsumerSecret'=>'MOCK-ONLY-CS','AccessTokenKey'=>'MOCK-ONLY-LONG-RAW-ACCESS-TOKEN-KEY')),'cookies'=>array(),'filename'=>null);
};
add_filter('pre_http_request',$filter,PHP_INT_MIN,3);
try {
 foreach($names as $name)delete_option($name);
 SZ_Logicom_Bridge::activate();
 SZ_Logicom_Credentials::fetch(array('bootstrap_username'=>'MOCK-ONLY-USER','bootstrap_password'=>'MOCK-ONLY-PASSWORD','bootstrap_server_ip'=>'38.190.177.132','ip_confirmed'=>1));
 $assert(count($calls)===1&&$calls[0]['url']===SZ_Logicom_Credentials::ENDPOINT,'single intercepted GET');
 $assert(SZ_Logicom_Credentials::state()['status']==='stored','real persisted activation');
 $assert(SZ_Logicom_Bridge::settings(true)['consumer_secret']==='MOCK-ONLY-CS','real WP encrypted roundtrip');
 $assert(get_option(SZ_Logicom_Bridge::LOCK,null)===null,'real SQL shared lock released');
 foreach($names as $name){
  $row=$GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare("SELECT option_value,autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name=%s",$name),ARRAY_A);
  $assert($row&&!str_contains($row['option_value'],'MOCK-ONLY-PASSWORD')&&!str_contains($row['option_value'],'MOCK-ONLY-CS'),'no plaintext in actual DB');
  $assert(in_array($row['autoload'],array('off','no','auto-off'),true),'sensitive options not autoloaded');
 }
 $settings=SZ_Logicom_Bridge::settings(); $settings['vault']=''; update_option(SZ_Logicom_Bridge::OPT,$settings,false);
 SZ_Logicom_Credentials::recover();
 $assert(count($calls)===1&&SZ_Logicom_Bridge::settings(true)['consumer_secret']==='MOCK-ONLY-CS','real offline recovery no HTTP');
 $assert(!wp_next_scheduled(SZ_Logicom_Bridge::TIMER),'bootstrap leaves scheduling manual');
 // A v1.0.0 backup rejected as non-JSON must remain usable after replacement.
 $old=array('id'=>'MOCK-LEGACY-XML','status'=>'received','http_status'=>200,'started'=>time());
 $xml='<Credentials xmlns="urn:mock"><CustomerID>1422</CustomerID><ConsumerKey>MOCK-XML-CK</ConsumerKey><ConsumerSecret>MOCK-XML-CS</ConsumerSecret><AccessTokenKey>MOCK-XML-KEY</AccessTokenKey></Credentials>';
 $encrypted=SZ_Logicom_Vault::seal(array('id'=>$old['id'],'http_status'=>200,'body_base64'=>base64_encode($xml)));
 delete_option(SZ_Logicom_Bridge::OPT);update_option(SZ_Logicom_Credentials::STATE,$old,false);update_option(SZ_Logicom_Credentials::BACKUP,$encrypted,false);
 SZ_Logicom_Bridge::activate();
 $diagnostic=SZ_Logicom_Credentials::diagnostic();
 $assert($diagnostic['format']==='xml'&&$diagnostic['credentials_recognized']&&count($calls)===1,'legacy XML diagnosed locally');
 SZ_Logicom_Credentials::recover();
 $assert(SZ_Logicom_Bridge::settings(true)['consumer_key']==='MOCK-XML-CK'&&count($calls)===1,'legacy XML recovered in real WP without another HTTP request');
 $assert(get_option(SZ_Logicom_Credentials::BACKUP)===$encrypted,'legacy encrypted backup unchanged');
} finally {
 remove_filter('pre_http_request',$filter,PHP_INT_MIN);
 foreach($before as $name=>$value){if($value===null)delete_option($name);else update_option($name,$value,false);}
 SZ_Logicom_Bridge::reschedule();
 if($https===null)unset($_SERVER['HTTPS']);else $_SERVER['HTTPS']=$https;
}
echo 'PASS: '.$checks." real WordPress activation assertions; all supplier responses mocked, no live API calls.\n";
