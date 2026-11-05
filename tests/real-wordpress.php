<?php
/** Run only in an expendable, local WordPress via: wp eval-file tests/real-wordpress.php */
if (!defined('ABSPATH') || wp_get_environment_type() !== 'staging' || !defined('SZ_LOGICOM_LOCAL_QA') || SZ_LOGICOM_LOCAL_QA !== true) throw new RuntimeException('Enable SZ_LOGICOM_LOCAL_QA only on an expendable local QA installation.');
$checks = 0;
$assert = static function ($v, $label) use (&$checks) { $checks++; if (!$v) throw new RuntimeException('FAIL '.$label); };
SZ_Logicom_Bridge::save(array('mode'=>'demo','scenario'=>'base','interval'=>0));
SZ_Logicom_Bridge::start();
for($i=0;$i<4;$i++) SZ_Logicom_Bridge::work();
$assert(SZ_Logicom_Bridge::job()['status']==='success','real WordPress job');
$assert(SZ_Logicom_Bridge::meta()['count']===6,'real file count');
$assert(get_option('sz_logicom_lock',null)===null,'SQL compare/delete lock released');
SZ_Logicom_Bridge::save(array('mode'=>'demo','scenario'=>'changed','interval'=>15));
$assert((bool)wp_next_scheduled(SZ_Logicom_Bridge::TIMER),'real recurring schedule');
SZ_Logicom_Bridge::start();
for($i=0;$i<4;$i++) SZ_Logicom_Bridge::work();
$d=SZ_Logicom_Bridge::meta()['diff'];
$assert($d['added']===1&&$d['changed']===2&&$d['removed']===1,'real catalog delta');
$assert(!wp_next_scheduled(SZ_Logicom_Bridge::WORKER),'worker cleared on success');
SZ_Logicom_Bridge::save(array('mode'=>'demo','scenario'=>'changed','interval'=>0));
$assert(!wp_next_scheduled(SZ_Logicom_Bridge::TIMER),'recurring schedule removed');
$autoload=$GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name=%s",SZ_Logicom_Bridge::OPT));
$assert(in_array($autoload,array('off','no','auto-off'),true),'settings not autoloaded');
$file=SZ_Logicom_Bridge::dir()['path'].'/logicom.xml';
$hash=hash_file('sha256',$file);
SZ_Logicom_Bridge::start(); SZ_Logicom_Bridge::cancel();
$assert(hash_file('sha256',$file)===$hash,'cancel preserves actual file');
$assert(SZ_Logicom_License::current()['valid'],'real WP home_url license');
echo 'PASS: '.$checks.' real WordPress assertions; WordPress '.$GLOBALS['wp_version'].' / PHP '.PHP_VERSION." / SQLite.\n";
