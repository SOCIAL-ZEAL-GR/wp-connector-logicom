<?php
/** wp eval-file tests/real-admin.php on an expendable local WordPress. */
if (!defined('SZ_LOGICOM_LOCAL_QA') || !SZ_LOGICOM_LOCAL_QA) throw new RuntimeException('Local QA only.');
wp_set_current_user(1);
$_SERVER['HTTP_HOST']='staging.onething.gr:8092';
$_SERVER['REQUEST_URI']='/wp-admin/admin.php?page=sz-logicom';
global $menu, $submenu, $admin_page_hooks, $plugin_page, $_registered_pages;
$menu=array();$submenu=array();$admin_page_hooks=array();
require_once ABSPATH.'wp-admin/includes/plugin.php';
do_action('admin_menu');
$roots=array_filter($menu,static function($m){return $m[2]==='social-zeal';});
if(count($roots)!==1) throw new RuntimeException('Shared root menu duplicated');
$slugs=array_column($submenu['social-zeal'],2);
foreach(array('sz-oktabit','sz-logicom','sz-logicom-settings','sz-logicom-logs') as $slug) if(!in_array($slug,$slugs,true)) throw new RuntimeException('Missing menu '.$slug);
foreach(array('sz-logicom'=>'overview','sz-logicom-settings'=>'settings_page','sz-logicom-logs'=>'logs_page') as $slug=>$callback){
 $plugin_page=$slug; ob_start(); SZ_Logicom_Admin::$callback(); $html=ob_get_clean();
 if(!str_contains($html,'Logicom')||!str_contains($html,'sz-license-ok')) throw new RuntimeException('Render failed '.$slug);
 if(preg_match('/value="(?:CK-TEST|CS-TEST)/',$html))throw new RuntimeException('Secret leaked');
}
wp_scripts(); wp_styles(); ob_start();
do_action('admin_head'); ob_end_clean();
$visible=array_column($submenu['social-zeal'],2);
if(in_array('sz-logicom-settings',$visible,true)||in_array('sz-logicom-logs',$visible,true))throw new RuntimeException('Secondary menus not hidden');
foreach(array('sz-logicom-settings','sz-logicom-logs') as $slug){
 $hook=get_plugin_page_hookname($slug,'social-zeal');
 if(!isset($_registered_pages[$hook]))throw new RuntimeException('Hidden page registration lost');
}
echo "PASS: real admin rendering, single shared root, both bridges, hidden tabs registered.\n";
