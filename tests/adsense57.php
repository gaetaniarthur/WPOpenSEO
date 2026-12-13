<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{AdSense,AdSenseClient,ReportData,SeoReports,Modules,LocalState};
$api=new AdSenseClient();$service=new AdSense($api);
$check(!$api->connected() && !AdSense::summary(['2026-01-01','2026-12-31']) && !wp_next_scheduled(AdSense::EVENT),'sem credenciais sem receita');
$denied=false;
try{$service->collect();}catch(RuntimeException){$denied=true;}
$check($denied,'indisponível sem autorização');
define('SEO_MAXXING_ADSENSE_CLIENT_ID','client.fixture');
define('SEO_MAXXING_ADSENSE_CLIENT_SECRET',wp_generate_password(23,false));
$account='accounts/pub-10001';
$mode='ok';$requests=0;$exchanges=0;
$dates=ReportData::windows(30);
$range=$dates['current'];
add_filter('pre_http_request',function($pre,$args,$url)use(&$mode,&$requests,&$exchanges,$account,$dates) {
    $status=200;
    if($url==='https://oauth2.googleapis.com/token') {
        $exchanges++;
        $data=['access_token'=>'fictional-access','refresh_token'=>'fictional-refresh','expires_in'=>3600,'scope'=>'https://www.googleapis.com/auth/adsense.readonly'];
    } elseif(str_starts_with($url,'https://adsense.googleapis.com/v2/accounts?')) {
        $next=str_contains($url,'pageToken=second');
        $data=['accounts'=>[['name'=>$next?'accounts/pub-20002':$account,'displayName'=>$next?'Segunda':'Primeira']]];
        if(!$next)$data['nextPageToken']='second';
    } elseif(str_starts_with($url,'https://adsense.googleapis.com/v2/'.$account.'/reports:generate?')){
        $requests++;
        if ($args['method']!=='GET' || !str_contains($url,'dimensions=DATE') || !str_contains($url,'metrics=ESTIMATED_EARNINGS&metrics=PAGE_VIEWS') ||
            !str_contains($url,'startDate.year=') || !str_contains($url,'endDate.day=') || !str_contains($url,'currencyCode=BRL')) throw new Exception('contrato da API');
        $data=['headers'=>[['name'=>'DATE'],['name'=>'ESTIMATED_EARNINGS','currencyCode'=>'BRL'],['name'=>'PAGE_VIEWS']],'totalMatchedRows'=>'3','rows'=>[]];
        foreach([[$dates['current'][0],'0.1','14'],[$dates['current'][1],'1.25','18'],[$dates['previous'][1],'5.70','31']] as [$d,$money,$views]){
            $data['rows'][]=['cells'=>[['value'=>$d],['value'=>$money],['value'=>$views]]];
        }
        if($mode==='currency')$data['headers'][1]['currencyCode']='USD';
        if($mode==='duplicate')$data['rows'][0]=$data['rows'][1];
        if($mode==='negative')$data['rows'][0]['cells'][2]['value']='-1';
        if($mode==='truncated')$data['totalMatchedRows']='4';
        if($mode==='empty'){$data['totalMatchedRows']='0';$data['rows']=[];}
        if($mode==='limit')$status=429;
        if($mode==='renew'){$status=401;$mode='ok';}
    } else return $pre;
    return ['response'=>['code'=>$status,'message'=>'fixture'],'headers'=>[],'cookies'=>[],'body'=>wp_json_encode($data)];
},10,3);
parse_str(wp_parse_url($api->authorization(),PHP_URL_QUERY),$oauth);
$check($oauth['scope']==='https://www.googleapis.com/auth/adsense.readonly','somente leitura');
$api->authorize($oauth['state'],'fixture');
$check($api->connected() && !str_contains(get_option(AdSenseClient::TOKEN),'fictional-'),'concessão protegida');
try{$api->authorize($oauth['state'],'fixture');$denied=false;}catch(RuntimeException){$denied=true;}
$check($denied && $exchanges===1,'reuso do estado OAuth');
$check(count($api->accounts())===2,'paginação de contas');
$selection=['account'=>$account,'currency'=>'brl','auto'=>1];
try{$service->select(['account'=>'accounts/pub-30003']+$selection);$denied=false;}catch(RuntimeException){$denied=true;}
$check($denied && !get_option(AdSense::OPTION),'conta fora da autorização');
$service->select($selection);
$check((bool)wp_next_scheduled(AdSense::EVENT),'agendamento explícito');
$service->tick();$service->tick();
$summary=AdSense::summary($range);
$check($requests===1 && $summary['currency']==='BRL' && $summary['earnings']===1.35 && $summary['ad_days']===2 && $summary['ad_views']===32,'dia, valor, moeda e idempotência');
$check(AdSense::summary($dates['previous'])['earnings']===5.7,'período anterior');
$mode='renew';
$check($service->collect()===3 && $exchanges===2 && AdSense::summary($range)['earnings']===1.35,'renovação automática 401');
foreach(['currency','duplicate','negative','truncated','empty','limit'] as $mode){
    try{$service->collect();$denied=false;}catch(RuntimeException){$denied=true;}
    $check($denied && AdSense::summary($range)===$summary,'histórico intacto '.$mode);
}
$service->select(['account'=>'accounts/pub-20002']+$selection);
$check(!AdSense::summary($range),'isolamento por conta');
$service->select(['currency'=>'USD']+$selection);
$check(!AdSense::summary($range),'isolamento por moeda');
$service->select($selection);
$report=['days'=>30,'sections'=>['analysis'],'recipients'=>['test@example.test']]+SeoReports::config();
update_option(SeoReports::OPTION,$report,false);
$check(!str_contains(SeoReports::preview()['html'],'AdSense'),'envio sem receita por padrão');
$share=$selection+['share'=>1,'group'=>wp_hash(serialize($report['recipients']))];
$service->select($share);
$check(str_contains(SeoReports::preview()['html'],'receita estimada da conta (BRL)'),'consentimento explícito para relatório');
$check(!str_contains(SeoReports::preview(['recipients'=>['other@example.test']])['html'],'AdSense'),'suspender após troca de destinatário');
wp_set_current_user(0);
$check(!AdSense::canShare($report),'sigilo da prévia para outro usuário');
wp_set_current_user(1);
ob_start();$service->page();$html=ob_get_clean();
$check(str_contains($html,'Visualizações') && str_contains($html,'BRL') && !str_contains($html,'fictional-'),'gráfico diário e credenciais');
$check(!in_array(AdSenseClient::TOKEN,array_merge(...array_values(LocalState::OPTIONS)),true),'sem credencial no backup');
$service->disconnect(true);
$check(!$api->connected() && !get_option(AdSense::RECORDS) && !wp_next_scheduled(AdSense::EVENT),'apagar histórico e desconectar');
echo 'PASS adsense '.$total57.PHP_EOL;
