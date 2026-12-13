<?php
use Csgs\Seo\{SearchConsole,SearchConsoleClient,Analytics,AnalyticsClient,SeoReports,ReportData,TransferPackage};
if (getenv('SX54_DISPOSABLE')!=='1' || DB_NAME!=='sx54' || !WP_HTTP_BLOCK_EXTERNAL) exit(2);
wp_set_current_user(1);
function ck54($ok,$label) {if (!$ok) throw new RuntimeException($label);}
$organic=$daily=$days=[];
function wire54($data) {
    return ['response'=>['code'=>200,'message'=>'simulated'],'body'=>wp_json_encode($data),'cookies'=>[],'headers'=>[]];
}
$local=function($pre,$args,$url) use (&$days,&$organic,&$daily) {
    if ($url==='https://oauth2.googleapis.com/token') {
        return wire54(['access_token'=>'fake-access-54','refresh_token'=>'fake-refresh-54','expires_in'=>7200]);
    }
    if (str_ends_with($url,'/searchAnalytics/query')) {
        $r=json_decode($args['body'],true);
        ck54($r['startDate']===$r['endDate'] && $r['dataState']==='final' && $r['startRow']===0,'período GSC');
        $days[]=$r['startDate'];
        return wire54(['rows'=>[['keys'=>[home_url('/'),'histórico','bra','MOBILE'],'clicks'=>1,'impressions'=>12,'position'=>3.75]]]);
    }
    if ($url==='https://analyticsdata.googleapis.com/v1beta/properties/77:runReport') {
        $r=json_decode($args['body'],true);
        $fields=$r['dimensions']??[];
        $dimension=$fields[0]['name']??'';
        $range=$r['dateRanges'][0];
        $from=$range['startDate'];$to=$range['endDate'];
        $isOrganic=str_contains(wp_json_encode($r['dimensionFilter']),'sessionMedium');
        if ($isOrganic) {
            $filters=array_column($r['dimensionFilter']['andGroup']['expressions'],'filter');
            ck54($filters[0]['fieldName']==='sessionMedium' && $filters[0]['stringFilter']['value']==='organic'
                && $filters[1]['fieldName']==='streamId' && $filters[1]['stringFilter']['value']==='11','filtro orgânico');
            $organic[]=[$from,$to];
        }
        $rows=[];
        if ($dimension==='date') {
            if (!$isOrganic) $daily[]=[$from,$to];
            for ($day=$from;$day<=$to;$day=gmdate('Y-m-d',strtotime($day)+86400)) {
                $rows[]=['dimensionValues'=>[['value'=>str_replace('-','',$day)]],
                    'metricValues'=>[['value'=>'100'],['value'=>$isOrganic?'25':'60'],['value'=>'7']]];
            }
        } else {
            $rows[]=['dimensionValues'=>$dimension?[['value'=>'exemplo']]:[],
                'metricValues'=>[['value'=>'3000'],['value'=>'1800'],['value'=>'93']]];
        }
        return wire54(['rowCount'=>count($rows),'rows'=>$rows,'dimensionHeaders'=>$fields,'metricHeaders'=>$r['metrics'],
            'metadata'=>['subjectToThresholding'=>true]]);
    }
    return $pre;
};
add_filter('pre_http_request',$local,1,3);
foreach (['CSGS_GA4_CLIENT_ID','CSGS_GA4_CLIENT_SECRET','CSGS_GSC_CLIENT_ID','CSGS_GSC_CLIENT_SECRET'] as $name) {
    if (defined($name)) throw new RuntimeException('Use uma instalação descartável sem contas.');
    define($name,wp_generate_password(24,false));
}
$gsc=new SearchConsole(new SearchConsoleClient());
$ga=new Analytics(new AnalyticsClient());
foreach ([$gsc->client,$ga->client] as $client) {
    parse_str(wp_parse_url($client->authorization(),PHP_URL_QUERY),$auth);
    $client->authorize($auth['state'],'local-test');
    ck54($client->connected(),'conexão simulada');
}
update_option('timezone_string','America/Los_Angeles');
SeoReports::configure(['enabled'=>1,'recipients'=>'lab@example.invalid','days'=>30,'sections'=>['search','ga4']]);
update_option(SearchConsoleClient::PROPERTIES,[home_url('/')]);
$gsc->select(home_url('/'),true);
update_option(AnalyticsClient::PROPERTIES,['77'=>['label'=>'laboratório']]);
update_option(AnalyticsClient::STREAMS,['items'=>['11'=>['property'=>'77','stream'=>'11','timezone'=>wp_timezone_string()]]]);
$ga->select('77','11',true);
update_option('csgs_ga4_state_77_11',['manual'=>['dataset'=>'conservar']]);
for ($i=0;$i<10;$i++) {
    $next=$ga->work();
    ck54($next===($i===9?'completed':'progress'),'fase GA4 '.$i.' '.$next);
    if ($i<9) ck54(!isset(ReportData::read(SeoReports::config())['current']['views']),'conjunto parcial exposto');
}
$window=ReportData::windows(30);
ck54($ga->state()['manual']['dataset']==='conservar' && $daily===[$window['current'],$window['previous']] && $organic===$daily,'duas janelas GA4');
ck54($ga->work()==='empty','agenda repetida GA4');
for ($i=0;$i<60;$i++) {
    ck54($gsc->work()==='processed','consulta GSC '.$i);
    $state=$gsc->status();
    $state['metrics']['wait']=0; // advance the simulated transport, without any real Google traffic
    update_option('csgs_gsc_status_'.$gsc->scope(),$state,false);
}
ck54(!$gsc->jobs() && count(array_unique($days))===60 && min($days)===SearchConsole::date(61) && max($days)===SearchConsole::date(2),'60 datas');
$r=ReportData::read(SeoReports::config());
ck54($r['current']['coverage']['days']===29 && $r['previous']['coverage']['days']===30,'atraso visível');
ck54($r['current']['sessions']===1800 && $r['current']['organic']===750 && $r['previous']['views']===3000,'dados GA4');
$html=SeoReports::preview()['html'];
ck54(str_contains($html,'cobertura incompleta') && str_contains($html,'limiar de privacidade'),'avisos de cobertura');
$stream=fopen('php://temp','w+b');
(new TransferPackage())->export($stream,bin2hex(random_bytes(32)),['services']);
$bytes=stream_get_contents($stream);
ck54(!str_contains($bytes,'fake-access-54') && !str_contains($bytes,'fake-refresh-54') && !str_contains($bytes,'lab@example.invalid'),'sigilo');
echo 'PASS 60 dias GSC, 10 fases GA4, 2 consultas orgânicas, manual preservado, atraso e amostragem visíveis, transporte simulado';
