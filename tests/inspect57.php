<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{SearchConsole,SearchConsoleClient,SearchConsoleStore as Store,Settings};
define('CSGS_GSC_CLIENT_ID',wp_generate_password(15,false));
define('CSGS_GSC_CLIENT_SECRET',wp_generate_password(22,false));
$seen=[];
add_filter('pre_http_request',function($pre,$args,$url)use(&$seen) {
 if ($url==='https://oauth2.googleapis.com/token') $data=['access_token'=>'mock','refresh_token'=>'mock','expires_in'=>3600];
 elseif(str_ends_with($url,':inspect')) {
   $seen[]=json_decode($args['body'],true)['inspectionUrl'];
   $data=['inspectionResult'=>['indexStatusResult'=>['verdict'=>'PASS','coverageState'=>'Teste']]];
 } else return $pre;
 return ['response'=>['code'=>200,'message'=>'mock'],'body'=>wp_json_encode($data),'headers'=>[],'cookies'=>[]];
},1,3);
$orig=get_option('blog_public');
update_option('blog_public',1);
$g=new SearchConsole(new SearchConsoleClient());
parse_str(wp_parse_url($g->client->authorization(),PHP_URL_QUERY),$auth);
$g->client->authorize($auth['state'],'local');
update_option(SearchConsoleClient::PROPERTIES,[home_url('/')]);
$g->select(home_url('/'),false,2,10);
$g->cancel();
$key='csgs_gsc_status_'.$g->scope();
delete_option($key);
$ids=$urls=[];
foreach (['old','fresh','new1','new2','secret','noindex','draft','canonical'] as $kind) {
 $id=wp_insert_post(['post_type'=>'post','post_status'=>$kind==='draft'?'draft':'publish','post_title'=>'URL57 '.$kind,'post_password'=>$kind==='secret'?'x':'']);
 $ids[$kind]=$id;$urls[$kind]=get_permalink($id);
 if($kind==='noindex')update_post_meta($id,Settings::META,['index'=>'noindex']);
 if($kind==='canonical')update_post_meta($id,Settings::META,['canonical'=>home_url('/outra/')]);
}
foreach(['old'=>40,'fresh'=>0] as $k=>$ago)Store::inspection($g->scope(),$urls[$k],gmdate('Y-m-d H:i:s',time()-86400*$ago),['indexStatusResult'=>['verdict'=>'PASS']]);
$check($g->work()==='processed','processar');
$jobs=$g->jobs();$check(count($jobs)===1 && $g->status()['discovery']['queued']===2,'limite diário');
$check(in_array($seen[0],[$urls['new1'],$urls['new2']],true) && $seen[0]!==$jobs[0]->target && in_array($jobs[0]->target,[$urls['new1'],$urls['new2']],true),'prioridade e exclusão');
wp_update_post(['ID'=>$ids[array_search($jobs[0]->target,$urls,true)],'post_status'=>'draft']);
$st=$g->status();$st['inspect']['wait']=0;update_option($key,$st);
$check($g->work()==='empty' && !$g->jobs() && count($seen)===1,'revalidar e não reagendar');
$st=$g->status();unset($st['discovery']);$st['quota']['used']=2000;update_option($key,$st);
$check($g->work()==='empty'&&!$g->jobs(),'cota');
$g->select(home_url('/'),false,100,10);
$st['quota']['used']=0;update_option($key,$st);
update_option('blog_public',0);
$check($g->work()==='empty'&&!$g->jobs(),'privacidade');
update_option('blog_public',1);
$g->work();$all=[...$seen,...array_column($g->jobs(),'target')];
$check(in_array($urls['old'],$all,true) && !array_intersect($all,[$urls['fresh'],$urls['secret'],$urls['canonical'],$urls['noindex'],$urls['draft']]),'renovação');
$g->cancel();delete_option($key);
$g->pause();$g->client->forget();
foreach($ids as $id)wp_delete_post($id,true);
update_option('blog_public',$orig);
echo 'PASS inspect '.$total57.PHP_EOL;
