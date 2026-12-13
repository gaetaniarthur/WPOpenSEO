<?php
use Csgs\Seo\{ReportData,SeoReports,ServiceStore,AnalyticsStore,Analytics,SearchConsoleStore,SearchConsole,WorkStore,
    Settings,RankTracker,PageSpeed,AnalyzerSignals,AnalyzerHistory,Trends,ChangeJournal,TransferPackage,Restore};
if (getenv('SX54_DISPOSABLE')!=='1' || DB_NAME!=='sx54' || !WP_HTTP_BLOCK_EXTERNAL) exit(2);
global $wpdb;
wp_set_current_user(1);
function sc54($ok,$msg) { if (!$ok) throw new RuntimeException($msg); }
function block54(callable $f,$msg) {try { $f(); } catch(Throwable $e) {return;} throw new RuntimeException($msg); }
function reply54($obj,$code=200,$headers=[]) {
    return ['response'=>['code'=>$code,'message'=>'Fixture'],'headers'=>$headers,'body'=>is_array($obj)?wp_json_encode($obj):$obj,'cookies'=>[]];
}
update_option('timezone_string','America/Sao_Paulo');
$windows=ReportData::windows(15,'2024-03-03');
sc54($windows['previous']===['2024-02-03','2024-02-17'] && $windows['current']===['2024-02-18','2024-03-03'],'ano bissexto');
foreach ([7,15,30] as $days) {
    $w=ReportData::windows($days);
    sc54(strtotime($w['current'][1])-strtotime($w['previous'][0])===(2*$days-1)*DAY_IN_SECONDS,'contiguidade');
}
$monthly=['first'=>'2024-01-31','frequency'=>'monthly','hour'=>8];
sc54(SeoReports::slot($monthly,strtotime('2024-02-29 15:00 UTC'))->format('Y-m-d H:i')==='2024-02-29 08:00','fevereiro');
sc54(SeoReports::slot($monthly,strtotime('2024-03-31 15:00 UTC'))->format('Y-m-d H:i')==='2024-03-31 08:00','março');
sc54(SeoReports::slot(['first'=>'2024-01-01','frequency'=>'fortnight','hour'=>17],strtotime('2024-01-16 18:00 UTC'))->format('Y-m-d')==='2024-01-01','fuso');
$conf=['enabled'=>1,'recipients'=>'mail1@example.invalid, mail2@example.invalid; mail3@example.invalid, MAIL1@example.invalid',
    'brand'=>'Laboratório','subject'=>'{site} de {inicio} a {fim}','intro'=>'Teste <script>alert(1)</script>','footer'=>'Rodapé',
    'first'=>wp_date('Y-m-d'),'hour'=>0,'days'=>30,'frequency'=>'weekly','sections'=>array_keys(SeoReports::SECTIONS)];
SeoReports::configure($conf);
$now=SeoReports::preview();
sc54(str_contains($now['html'],'Sem dados') && !str_contains($now['html'],'<script>'),'ausência sem zeros e segurança');
SearchConsoleStore::install();
AnalyticsStore::install();
SearchConsoleStore::metrics(SearchConsoleStore::LEGACY,[[$w['current'][1],'https://example.org/','legado','bra',111,111,1,'mobile']]);
AnalyticsStore::put(AnalyticsStore::LEGACY,'legacy',[['54',$w['current'][1],'/','',22,null,null]]);
$empty54=ReportData::read(SeoReports::config());
$historic54=ReportData::read(['source'=>'legacy']+SeoReports::config());
sc54(!isset($empty54['current']['views']) && !isset($empty54['current']['clicks'])
    && $historic54['current']['views']===22 && $historic54['current']['clicks']===111
    && $historic54['current']['sessions']===null,'não misturar conexões atuais e históricas');
RankTracker::add('café','Testes');
update_option(SearchConsole::SITE,'sc-domain:example.org');
$scope=hash('sha256','sc-domain:example.org');
update_option('csgs_gsc_status_'.$scope,['metrics'=>['success'=>time()-7200]]);
update_option(Analytics::CONFIG,['property'=>'77','stream'=>'11','timezone'=>'America/Sao_Paulo','auto'=>false]);
update_option('csgs_ga4_state_77_11',['daily'=>['dataset'=>'ok54','completed'=>time()],'job'=>['dataset'=>'partial54']]);
$metrics=$sets=[];
for ($i=1;$i<=60;++$i) {
    $day=wp_date('Y-m-d',strtotime('-'.$i.' days',current_time('timestamp',true)));
    $day=(new DateTimeImmutable('today',wp_timezone()))->modify("-$i days")->format('Y-m-d');
    $phase=$i<=30?'':'prev';
    $metrics[]=[$day,'https://example.org/servicos/','café','bra',$i<=30?10:5,100,1,'mobile'];
    $metrics[]=[$day,'https://example.org/outro/','seo','bra',$i<=30?5:20,300,5,'desktop'];
    $sets[$phase.'day'][]=[$day,$day,'','',40,28,20];
    $sets[$phase.'organic'][]=[$day,$day,'','',12,9,8];
}
SearchConsoleStore::metrics($scope,$metrics);
SearchConsoleStore::inspection($scope,'https://example.org/servicos/',$w['current'][1].' 12:00:00',['indexStatusResult'=>['verdict'=>'PASS']]);
foreach ($sets as $phase=>$entries) AnalyticsStore::put('ok54',$phase,$entries);
AnalyticsStore::put('partial54','day',[['X',$w['current'][1],'','',100,100,90]]);
$data=ReportData::read(SeoReports::config());
sc54($data['current']['clicks']===450 && $data['previous']['clicks']===750 &&
    abs($data['current']['position']-4)<0.001 && abs($data['current']['ctr']-3.75)<0.001,'CTR e posição ponderada');
sc54($data['current']['tracked']===1 && $data['current']['indexed']===1,'rastreadas e inspeções');
sc54($data['current']['organic']===270 && $data['previous']['sessions']===840 && $data['previous']['views']===1200,'GA4 e apenas dados concluídos');
sc54($data['page']['down'][0]['delta']==-450 && $data['term']['up'][0]['delta']==150,'ganhos e perdas');
foreach ([7,15,30] as $days) {
    $r=ReportData::read(['days'=>$days]+SeoReports::config());
    sc54($r['current']['coverage']['days']===$days && $r['previous']['ga_coverage']['days']===$days,'cobertura');
}
$preview=SeoReports::preview();
sc54(substr_count($preview['html'],'última coleta concluída')===2,'última coleta por serviço');
$sent=[];
$mail=function ($return,$args) use (&$sent) {
    $to=$args['to'];
    $sent[$to][]=$args['message'];
    if ($to==='mail3@example.invalid') throw new RuntimeException('timeout após a entrega');
    return $to!=='mail2@example.invalid' || count($sent[$to])>1;
};
add_filter('pre_wp_mail',$mail,5,2);
$out=SeoReports::tick();
sc54($out===['sent'=>1,'failed'=>1,'uncertain'=>1],'destinatários '.wp_json_encode($out));
sc54($sent['mail1@example.invalid'][0]===$preview['html'],'prévia = envio');
SeoReports::tick();
sc54(array_sum(array_map('count',$sent))===3,'agendamento repetido');
WorkStore::query("UPDATE %i SET modified=%s WHERE status='failed'",ServiceStore::table('reports'),gmdate('Y-m-d H:i:s',time()-1800));
SeoReports::configure(['brand'=>'Marca posterior']+$conf);
SeoReports::tick();
sc54(array_sum(array_map('count',$sent))===4 && $sent['mail2@example.invalid'][1]===$preview['html'],'apenas destinatário com falha confirmada, conteúdo congelado');
remove_filter('pre_wp_mail',$mail,5);
SeoReports::configure(['enabled'=>0]+$conf);
sc54(SeoReports::tick()===[],'desligar');
echo "PASS relatórios 7/15/30, bissexto, fuso, cobertura 60 dias, CTR, posição, GA4, orgânico, ganhos/perdas, prévia e deduplicação\n";
$source=wp_insert_post(['post_title'=>'Ação 54','post_name'=>'acao-54','post_type'=>'page','post_status'=>'publish']);
update_option('blog_public','1');
PageSpeed::configure(['enabled'=>1,'types'=>['page'],'devices'=>['desktop','mobile'],'ids'=>[$source],'days'=>7,'daily'=>20]);
sc54(!PageSpeed::eligible($source,PageSpeed::config()),'recusar IP local');
$origin=home_url();
$changeHome=static fn($url)=>str_replace($origin,'https://site.example.org',$url);
add_filter('home_url',$changeHome);
$url=get_permalink($source);
sc54(PageSpeed::eligible($source,PageSpeed::config())===$url,'URL autorizada');
$mode='ok';
$requests=[];
$psi=function ($pre,$a,$endpoint) use (&$mode,&$requests,$url,$source) {
    if (!str_starts_with($endpoint,'https://pagespeedonline.googleapis.com/')) return $pre;
    parse_str(wp_parse_url($endpoint,PHP_URL_QUERY),$values);
    sc54($values['url']===$url && !isset($values['key']),'URL correta sem credenciais');
    $device=$values['strategy'];
    $requests[]=$device;
    if ($mode==='rate') return reply54([],429,['retry-after'=>'1500']);
    if ($mode==='quota') return reply54([],403);
    if ($mode==='swap') update_post_meta($source,Settings::META,['canonical'=>'https://site.example.org/mudou/']);
    $shot='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL1WQAAAABJRU5ErkJggg==';
    return reply54(['lighthouseResult'=>['requestedUrl'=>$url,'finalUrl'=>$mode==='foreign'?'https://another.example.org/':$url.'final/',
        'lighthouseVersion'=>'12.3','fetchTime'=>gmdate('c'),'configSettings'=>['formFactor'=>$mode==='mismatch'?'desktop':$device],
        'categories'=>['performance'=>['score'=>$mode==='null'?null:($device==='mobile'?0:1)]],
        'audits'=>['largest-contentful-paint'=>['numericValue'=>1711.25],'cumulative-layout-shift'=>['numericValue'=>0],
        'interactive'=>['numericValue'=>null],'final-screenshot'=>['details'=>['data'=>$shot]]]]]);
};
add_filter('pre_http_request',$psi,9,3);
foreach (['mobile','desktop'] as $device) {
    sc54(PageSpeed::queue($source,$device) && !PageSpeed::queue($source,$device),'coalescer');
    sc54(PageSpeed::run(PageSpeed::key($url,$device))==='ok','medição '.$device);
}
$latest=PageSpeed::latest($url);
$mobile=PageSpeed::key($url,'mobile');
sc54($latest['score']==='0' && PageSpeed::latest($url,'desktop')['score']==='100' && !empty(PageSpeed::shot($latest['sample_id'])),'0,100,captura');
$numbers=json_decode($latest['metrics'],true);
sc54($numbers['LCP']['value']===1711.25 && !isset($numbers['TTI']) && $numbers['CLS']['value']==0,'métricas');
foreach (['null','mismatch','foreign','quota'] as $mode) {
    PageSpeed::queue($source,'mobile',true);
    sc54(PageSpeed::run($mobile)==='failed','recusar '.$mode);
}
$mode='swap';
PageSpeed::queue($source,'mobile',true);
sc54(PageSpeed::run($mobile)==='discarded','canônica trocada');
delete_post_meta($source,Settings::META);
$mode='rate';
PageSpeed::queue($source,'mobile',true);
sc54(PageSpeed::run($mobile)==='retry' && WorkStore::get('psi-job',$mobile)['due']>=time()+1480,'cota e espera');
sc54(count(PageSpeed::history())===2 && PageSpeed::latest($url,'desktop')['score']==='100','histórico sem sobrescrita');
$count=count($requests);
PageSpeed::history(); PageSpeed::latest($url);
sc54(count($requests)===$count,'abrir painel sem novas requisições');
remove_filter('pre_http_request',$psi,9);
$table=$wpdb->prefix.'rank_math_analytics_objects';
WorkStore::query('CREATE TABLE %i (object_id int, pagespeed_refreshed datetime,mobile_pagescore int,desktop_pagescore int,mobile_interactive int,desktop_interactive int)',$table);
WorkStore::query('INSERT INTO %i VALUES (%d,%s,35,88,3,4)',$table,$source,'2023-01-01 15:00:00');
$imp=PageSpeed::importLegacy(true);
sc54($imp['measurements']===2 && count(PageSpeed::history())===4 && !isset(PageSpeed::importLegacy(true)['journal']),'legado');
ChangeJournal::rollback($imp['journal'],true);
sc54(count(PageSpeed::history())===2,'retorno PSI');
echo "PASS PageSpeed mobile/desktop, 0, 100, nulos, LCP e CLS, captura, URL final, estratégia, cota, alteração de canônica e histórico legado\n";

update_option(AnalyzerSignals::OPTION,['alias'=>'site.example.org']);
$theme=get_stylesheet();
$slug=basename(dirname(SEO_MAXXING_ENTRY));
$head='<html><head><link rel="canonical" href="'.$url.'"><title>SEO</title>';
$markup=$head.'<link rel="stylesheet" href="/wp-content/themes/'.$theme.'/style.css"></head><body>
    <h1>Conteúdo</h1><img src="/wp-content/uploads/thumb.png" width="120" height="120">
    <img src="https://third.example.net/untrusted.png"><script src="/wp-content/plugins/'.$slug.'/script.js"></script></body></html>';
$page=['url'=>$url,'status'=>200,'type'=>'text/html','ms'=>123,'hops'=>0,'body'=>$markup];
$policy=false; $scenario='ok'; $assetRequests=0;
$policyHook=function () use (&$policy) {return $policy;};
add_filter('seo_maxxing/directory_listing',$policyHook);
$http=function($pre,$args,$asset)use(&$scenario,&$assetRequests,$url,$markup) {
    ++$assetRequests;
    if (str_contains($asset,'third.example.net')) throw new RuntimeException('asset externo indevido');
    if ($scenario==='missing') return new WP_Error('offline','Fixture ausente');
    if (str_contains($asset,'www.site.example.org')) {
        if ($scenario==='bad') return reply54($markup);
        return reply54('',301,['location'=>$scenario==='loop'?$asset:$url]);
    }
    if ($url===$asset) return reply54($markup);
    $bad=$scenario==='bad';
    if (str_ends_with($asset,'.png')) {
        return reply54('',200,$scenario==='expires'?['date'=>'Wed, 21 Oct 2015 07:28:00 GMT','expires'=>'Wed, 21 Oct 2015 09:30:00 GMT']:
            ['cache-control'=>$bad?'private, no-store':'public, max-age=3600']);
    }
    if (str_ends_with($asset,'.css')) {
        return reply54(str_repeat($bad?".demo {\n   padding: 12px;\n  color: red;\n }\n":'.demo{padding:12px;color:red;}',5),200,['content-type'=>'text/css']);
    }
    if (str_ends_with($asset,'.js')) {
        return reply54(str_repeat($bad?"function t() {\n  test = true;\n  run();\n}\n":'function t(){test=true;run();}',5),200,['content-type'=>'text/javascript']);
    }
    throw new RuntimeException('Destino inesperado');
};
add_filter('pre_http_request',$http,9,3);
$signals=new AnalyzerSignals();
$keys=['mobile_snapshot','mobile_speed','non_www','image_header','minify_css','minify_js','active_theme','active_plugins','directory_listing'];
$valid=$signals->examine($page,true);
foreach ($keys as $key) {
    $want=match($key) {'mobile_speed'=>'fail','active_theme','active_plugins'=>'warning',default=>'ok'};
    sc54($valid[$key][1]===$want,'positivo '.$key.' '.wp_json_encode($valid[$key]));
}
$policy=true;
$scenario='bad';
$bad=$signals->examine($page,true);
foreach (['image_header','minify_css','minify_js'] as $key) sc54($bad[$key][1]==='warning',$key.' sem compactação');
sc54($bad['non_www'][1]==='fail' && $bad['directory_listing'][1]==='fail','divergência');
$scenario='missing';
$policy=null;
$without=$page;
$without['body']=$head.'</head><body></body></html>';
$without['url']=home_url('/outro/');
$missing=$signals->examine($without,true);
foreach ($keys as $key) sc54($missing[$key][1]===(in_array($key,['active_theme','active_plugins'])?'ok':'info'),'sem evidência '.$key);
$prior=$assetRequests;
foreach ($signals->examine($page,false) as $entry) sc54($entry[1]==='info','concorrente');
sc54($prior===$assetRequests,'sem consultas a terceiros');
$scenario='loop';
sc54(str_contains($signals->examine($page,true)['non_www'][2],'Ciclo'),'ciclo');
$scenario='expires';
sc54($signals->examine($page,true)['image_header'][1]==='ok','Expires');
sc54(AnalyzerSignals::compact('let a=1;','js')===null && AnalyzerSignals::compact(str_repeat('.c{color:red;padding:5px;}',8),'css')===true,'sinais lexicais');
$scenario='ok';
$policy=false;
$analysis=(new Csgs\Seo\SeoAnalyzer())->evaluate($url,true,$page);
sc54(count(array_intersect(array_keys($analysis['checks']),$keys))===9 && $analysis['engine']==='54.1','nove verificações no Analyzer');
$sum=$ok=0;
foreach ($analysis['checks'] as $entry) {
    if ($entry['status']==='info') continue;
    $sum+=$entry['weight'];
    if ($entry['status']==='ok') $ok+=$entry['weight'];
}
sc54(round(100*$ok/$sum)===$analysis['score']*1.0,'ponderação');
AnalyzerHistory::save($analysis);
remove_filter('pre_http_request',$http,9);
remove_filter('seo_maxxing/directory_listing',$policyHook);
echo "PASS Analyzer 9 verificações, estados e pesos, WWW/alias/ciclo, HTTP indisponível, recursos locais e conteúdo de terceiro isolado\n";

remove_filter('home_url',$changeHome);

$requests54=0; $trendMode='ok';
$provider=function ($response,$q)use(&$requests54,&$trendMode) {
    $requests54++;
    sc54(array_keys($q)===['terms','region','period','granularity','category'],'dados desnecessários enviados');
    $v=array_fill(0,count($q['terms']),42);
    return ['unit'=>'Interesse relativo','granularity'=>'week','scale'=>'relative-100','points'=>[
        ['date'=>'2026-01-01','values'=>$v],['date'=>'2026-01-08','values'=>array_fill(0,count($v),$trendMode==='bad'?101:null)]]];
};
add_filter('seo_maxxing/trends_query',$provider,10,2);
Trends::configure(['enabled'=>1,'automatic'=>1,'provider'=>'adapter']);
$input=['terms'=>['Café','café','Software'],'region'=>'BR','period'=>'today 12-m'];
$tr=Trends::compare($source,$input,false);
sc54(!$tr['cached'] && $tr['query']['terms']===['Café','Software'] && $tr['points'][1]['values'][1]===null,'normalização');
sc54(Trends::compare($source,$input,false)['cached'] && $requests54===1,'cache');
Trends::compare($source,['region'=>'PT']+$input,true);
sc54($requests54===2,'chave por região');
block54(fn()=>Trends::compare($source,['period'=>'all']+$input,true),'recusar intervalo não suportado');
$trendMode='bad';
block54(fn()=>Trends::compare($source,['region'=>'US']+$input,true),'valor > 100');
$draft=wp_insert_post(['post_type'=>'post','post_status'=>'draft','post_title'=>'Rascunho']);
block54(fn()=>Trends::compare($draft,$input,false),'não consultar rascunho automaticamente');
wp_set_current_user(0);
block54(fn()=>Trends::compare($source,$input,true),'anônimo');
wp_set_current_user(1);
remove_filter('seo_maxxing/trends_query',$provider,10);
block54(fn()=>Trends::compare($source,$input,true),'provedor revogado antes de servir cache');
define('SEO_MAXXING_SERPAPI_KEY',bin2hex(random_bytes(16)));
Trends::configure(['enabled'=>1,'provider'=>'serpapi']);
$apiMode=200;
$api=function ($pre,$args,$endpoint)use(&$apiMode) {
    sc54(str_starts_with($endpoint,'https://serpapi.com/search.json?'),'endpoint incorreto');
    parse_str(wp_parse_url($endpoint,PHP_URL_QUERY),$query);
    sc54($query['q']==='Café,Software' && $query['engine']==='google_trends' && $query['data_type']==='TIMESERIES','contrato do provedor');
    $timeline=[];
    foreach ([1748563200,1749168000] as $stamp) $timeline[]=['timestamp'=>(string)$stamp,'values'=>[
        ['query'=>'Café','extracted_value'=>100],['query'=>'Software','value'=>'<1','extracted_value'=>0]]];
    return reply54(['interest_over_time'=>['timeline_data'=>$timeline]],$apiMode);
};
add_filter('pre_http_request',$api,9,3);
$apiResult=Trends::compare($source,$input,true);
sc54($apiResult['points'][0]['values']===[100,0.5] && $apiResult['granularity']==='week','série do provedor');
foreach ([401,403,429] as $apiMode) block54(fn()=>Trends::compare($source,['region'=>'PT']+$input,true),'erro remoto '.$apiMode);
remove_filter('pre_http_request',$api,9);
echo "PASS Trends acentos, duplicidade, escala, autorização, rascunho, cache, cota, contrato SerpApi simulado e nulos\n";
