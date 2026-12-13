<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{VideoCatalog as V,VideoSources,VideoWorker};
$seen=[];$thumb='https://i.vimeocdn.com/video/preview57.jpg';
$gd=imagecreatetruecolor(80,50);
ob_start();imagejpeg($gd);$bytes=ob_get_clean();
add_filter('pre_http_request',function($pre,$args,$url)use(&$seen,$thumb,$bytes){
 $host=wp_parse_url($url,PHP_URL_HOST);
 if (!in_array($host,['vimeo.com','www.ted.com','api.dailymotion.com','public-api.wordpress.com','i.vimeocdn.com'],true))return $pre;
 $seen[]=$host;
 $data=['name'=>'Nome57','title'=>'Vídeo57','description'=>'<b>Texto</b>','thumbnail_url'=>$thumb,'upload_date'=>'2025-07-10','duration'=>124,'width'=>1280,'height'=>720];
 if ($host==='public-api.wordpress.com') {$data['poster']=$thumb;unset($data['thumbnail_url']);}
 return ['response'=>['code'=>200,'message'=>'fixture'],'cookies'=>[],'headers'=>[],'body'=>$url===$thumb?$bytes:wp_json_encode($data)];
},1,3);
update_option(V::OPTION,['enabled'=>true,'providers'=>true,'thumbnails'=>true,'map'=>true,'detect'=>true,'types'=>['post']]);
$items=[];
foreach (['https://vimeo.com/123457','https://www.dailymotion.com/video/abc57','https://www.ted.com/talks/speaker_57','https://videopress.com/v/ABCD57'] as $url) $items[]=V::identify($url);
$id=wp_insert_post(['post_title'=>'Vídeos','post_status'=>'publish']);
update_post_meta($id,V::META,['items'=>$items]);
VideoWorker::batch($id);
$stored=get_post_meta($id,V::INFO,true);$check(is_array($stored)&&count($stored)===4,'4 provedores');
foreach($items as $item) {
 $data=$stored[$item['key']];
 $check($data['name']==='Vídeo57'&&$data['description']==='Texto' && $data['duration']==='PT124S','campos '.$item['key']);
 $check(str_starts_with($data['thumbnailUrl'],wp_upload_dir()['baseurl']),'miniatura local');
}
$check(count($seen)===5 && count(array_unique(array_column($stored,'thumbnailUrl')))===1,'deduplicar');
VideoWorker::batch($id);
$check(count($seen)===5,'cache');
$test=VideoSources::thumbnail('https://example.org/fora.jpg','ignorar');
$check(!$test && count($seen)===5,'fora da lista');
$check(!VideoSources::fetch('vimeo:../errado'),'id inválido');
$record=V::records(get_post($id));
$check(count($record)===4 && str_contains(wp_json_encode($record,JSON_UNESCAPED_UNICODE),'Vídeo57'),'saída');
wp_delete_post($id,true);
echo 'PASS video '.$total57.PHP_EOL;
