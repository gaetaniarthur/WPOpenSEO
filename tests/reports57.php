<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{Analytics,AnalyticsHistory,AnalyticsStore,ReportData,ReportStyle,SeoReports,PageSpeed,Trends,SeoAnalyzer};
$css='h1 { color: #113355; font-size: 24px; } td { padding: 5px; } .footer { text-align: center; }';
$setup=['brand'=>'Teste57','css'=>$css,'width'=>620,'footer'=>'Rodapé teste','layout'=>'compact','action_url'=>'https://example.org/relatorio','action_text'=>'Abrir relatório','sections'=>['ga4']];
SeoReports::configure($setup);
$preview=SeoReports::preview();
foreach (['color:#113355','max-width:620px','font-size:24px','text-align:center','Abrir relatório'] as $part)$check(str_contains($preview['html'],$part),'apresentação '.$part);
foreach (['body{color:#345}', 'p{color:url(example)}','h1{background:#ffff00}</style>','h1{position:absolute}'] as $bad){
 try {ReportStyle::parse($bad);$check(false,'CSS indevido');}catch(RuntimeException $e){$check(!str_contains($e->getMessage(),'Falhou em'),'CSS rejeitado');}
}
$cfg=['property'=>'9357','stream'=>'83','timezone'=>'UTC','auto'=>false];
AnalyticsStore::install();
update_option(Analytics::CONFIG,$cfg);
update_option('csgs_ga4_state_9357_83',['daily'=>['dataset'=>'other','completed'=>time()]]);
AnalyticsStore::put(AnalyticsHistory::dataset($cfg),'day',[['20250201','2025-02-01','','',51,5,4],['20250125','2025-01-25','','',42,3,3]]);
$data=ReportData::read(SeoReports::config(),'2025-02-01');
$check($data['current']['views']===51 && $data['previous']['views']===42,'relatório histórico');
$origin=home_url();add_filter('home_url',static fn($v)=>str_replace($origin,'https://site.example.org',$v));
$url='https://site.example.org/';
add_filter('pre_http_request',function($pre,$args,$endpoint)use($url){
 if(!str_contains($endpoint,'pagespeedonline'))return $pre;
 $raw=['loadingExperience'=>['metrics'=>['CUMULATIVE_LAYOUT_SHIFT_SCORE'=>['percentile'=>9],'INTERACTION_TO_NEXT_PAINT'=>['percentile'=>180]]],
 'lighthouseResult'=>['requestedUrl'=>$url,'finalUrl'=>$url,'configSettings'=>['formFactor'=>'mobile'],'categories'=>['performance'=>['score'=>0.91]],'audits'=>['cumulative-layout-shift'=>['numericValue'=>0.04]]]];
 return ['response'=>['code'=>200,'message'=>'mock'],'headers'=>[],'cookies'=>[],'body'=>wp_json_encode($raw)];
},1,3);
$test=(new ReflectionMethod(PageSpeed::class,'measure'))->invoke(null,$url,'mobile');
$check($test['metrics']['CLS campo p75']['value']===0.09 && $test['metrics']['CLS']['value']===0.04 && $test['metrics']['INP campo p75']['value']==180,'campo e laboratório');
$actor=get_current_user_id();$calls=0;
add_filter('seo_maxxing/trends_query',function($res,$q)use(&$calls) {
 ++$calls;
 return ['granularity'=>'day','scale'=>'relative-100','points'=>[['date'=>'2026-01-01','values'=>[5]],['date'=>'2026-01-02','values'=>[9]]]];
},10,2);
Trends::configure(['provider'=>'adapter','enabled'=>1,'refresh'=>1]);
$id=wp_insert_post(['post_title'=>'Público','post_status'=>'publish']);
$hidden=wp_insert_post(['post_title'=>'Rascunho','post_status'=>'draft']);
update_option(Trends::SAVED,[['post_id'=>$id,'actor'=>$actor,'query'=>['terms'=>['teste57']]],['post_id'=>$hidden,'actor'=>$actor,'query'=>['terms'=>['oculto']]],['post_id'=>$id,'actor'=>99999,'query'=>['terms'=>['inválido']]]]);
wp_set_current_user(0);
Trends::tick();Trends::tick();
$check($calls===1 && get_current_user_id()===0,'cron, permissão e conteúdo público');
wp_set_current_user($actor);
$analyzer=new SeoAnalyzer();
$me=(new ReflectionMethod(SeoAnalyzer::class,'html'));
$me->invoke($analyzer,['url'=>$url,'body'=>'<html><head><title>Teste</title><script src="https://cdn.example.org/file.js?a=abc"></script></head><body><img src="/local.jpg"><iframe src="//outside.example.net/embed"></iframe></body></html>','headers'=>[]]);
$checks=(new ReflectionProperty(SeoAnalyzer::class,'checks'))->getValue($analyzer);
$check(str_contains(wp_json_encode($checks['external_assets']),'2 recursos externos') && !str_contains(wp_json_encode($checks['external_assets']),'abc'),'análise externa sem consulta ou parâmetros');
wp_delete_post($hidden,true);wp_delete_post($id,true);
echo 'PASS reports '.$total57.PHP_EOL;
