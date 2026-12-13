<?php
use Csgs\Seo\{HomeWidget,SearchConsole,SearchConsoleClient,Analytics,AnalyticsClient,SearchConsoleStore,AnalyticsStore};
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
SearchConsoleStore::install();
AnalyticsStore::install();
wp_set_current_user(1);
function checkHome($ok,$name) { if (!$ok) throw new RuntimeException($name); }
$api=new Analytics(new AnalyticsClient());
$widget=new HomeWidget(new SearchConsole(new SearchConsoleClient()),$api);
function drawHome($widget) { ob_start();$widget->render();return ob_get_clean(); }
add_filter('pre_http_request',static function(){throw new RuntimeException('HTTP');});
global $wpdb;
$wpdb->query('START TRANSACTION');
try {
    $key='sx_home_summary_v1';
    delete_option($key);
    checkHome(str_contains(drawHome($widget),'Aguardando'),'empty');
    add_filter('pre_option_'.SearchConsole::SITE,'__return_empty_string');
    $dataset=bin2hex(random_bytes(16));
    $config=$api->config();
    $option='csgs_ga4_state_'.($config['property']??'').'_' .($config['stream']??'');
    add_filter('pre_option_'.$option,fn()=>['daily'=>['dataset'=>$dataset,'start'=>'2099-01-01','end'=>'2099-01-30']]);
    foreach (['organic'=>7,'prevorganic'=>5,'total'=>999] as $type=>$amount)
        AnalyticsStore::put($dataset,$type,[['a','2099-01-01','','',1000,$amount,1]]);
    $rows=[];
    for ($i=0;$i<60;$i++) {
        $date=gmdate('Y-m-d',strtotime("2099-01-01 UTC +$i days"));
        $rows[]=[$date,'/test','alpha','BR',$i<30?1:2,10,$i<30?4:2];
        $rows[]=[$date,'/test','beta','BR',0,30,$i<30?3:6];
    }
    SearchConsoleStore::metrics(SearchConsoleStore::LEGACY,$rows);
    $t=hrtime(true);
    do_action('sx_home_refresh');
    $cache=get_option($key);
    echo 'worker ms ',(hrtime(true)-$t)/1e6,' cache bytes ',strlen(serialize($cache)),PHP_EOL;
    $s=$cache['search'];
    checkHome($s['now']['clicks']==60 && $s['now']['position_value']==5 && $s['now']['ctr']==5 && $s['now']['terms']==2,'aggregation');
    checkHome($s['previous']['clicks']==30 && count($s['series'])===30,'previous');
    checkHome($s['improved']===1 && $s['declined']===1,'terms');
    checkHome($cache['ga'][2]==7 && $cache['ga'][3]==5,'GA4');
    $cache['failed']=3;
    $cache['missing']=12;
    $cache['speed']=['Celular'=>[88,'2026-12-01']];
    update_option($key,$cache,false);
    wp_cache_delete($key,'options');
    $queries=$wpdb->num_queries;
    $t=hrtime(true);
    $html=drawHome($widget);
    echo 'cold ms ',(hrtime(true)-$t)/1e6,' queries ',$wpdb->num_queries-$queries,' bytes ',strlen($html),PHP_EOL;
    foreach (['+100','+40','Sessões orgânicas','12 URLs','3 URLs','Celular'] as $match) checkHome(str_contains($html,$match),$match);
    checkHome(!preg_match('/<(script|iframe|img)\b/i',$html),'external resources');
    $queries=$wpdb->num_queries;
    $samples=[];
    for ($i=0;$i<100;$i++) {
        $t=hrtime(true);
        drawHome($widget);
        $samples[]=(hrtime(true)-$t)/1e6;
    }
    sort($samples);
    echo 'warm p95 ms ',$samples[94],' queries ',$wpdb->num_queries-$queries,PHP_EOL;
    checkHome($wpdb->num_queries===$queries,'warm queries');
    add_filter('user_has_cap',static function($caps){foreach($caps as $k=>$v) if(str_starts_with($k,'seo_maxxing_')) $caps[$k]=false;return $caps;},PHP_INT_MAX);
    $html=drawHome($widget);
    checkHome(!preg_match('/Cliques|Sessões|Celular|URLs|Search Console/',$html),'permissions');
    wp_set_current_user(0);
    checkHome(drawHome($widget)==='','anonymous');
    echo "PASS widget73\n";
} finally { $wpdb->query('ROLLBACK'); }

