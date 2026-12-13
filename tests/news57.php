<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{NewsSitemap,Settings,Schema,PageSchema,LocalLocations,LegacySchema,Metadata,SchemaBlocks,Sitemap,LocalSitemap};
$settings=new Settings();$m=new Metadata($settings);$l=new LocalLocations($settings);
$schema=new Schema(new LegacySchema($m,$settings),new PageSchema($m,$settings),$l,$settings,$m,new SchemaBlocks());
$sitemap=new Sitemap($settings,new LocalSitemap($schema,$l),$schema);
$cat=wp_insert_term('Exclusão 57','category')['term_id'];
$ids=[];$now=time();$known=[];
foreach (['new','newer','old','secret','draft','noindex','foreign','excluded','term'] as $kind) {
 $date=gmdate('Y-m-d H:i:s',$now-($kind==='old'?49*3600:($kind==='new'?47*3600:180)));
 $id=wp_insert_post(['post_title'=>'Notícia 57 & '.$kind,'post_type'=>'post','post_status'=>$kind==='draft'?'draft':'publish','post_date_gmt'=>$date,'post_date'=>get_date_from_gmt($date),'post_password'=>$kind==='secret'?'privado':'']);
 $ids[$kind]=$id;
 if($kind==='term')wp_set_post_categories($id,[$cat]);
 if($kind==='noindex')update_post_meta($id,Settings::META,['index'=>'noindex']);
 if($kind==='foreign')update_post_meta($id,Settings::META,['canonical'=>'https://example.org/outra/']);
}
$options=$sitemap->sanitize(['enabled'=>'1','limit'=>1,'excluded_posts'=>[$ids['excluded']],'news_config'=>['enabled'=>1,'name'=>'Jornal & 57','language'=>'pt_BR','types'=>['post'],'excluded'=>['post'=>[$cat]]]]);
add_filter('seo_maxxing/news_include',fn($ok,$post)=>in_array($post->ID,$ids,true),10,2);
$items=NewsSitemap::entries($settings,$options,$now);
$check(count($items)===2 && $items[0]['loc']===get_permalink($ids['newer']),'duas elegíveis em ordem');
$check($items[0]['news']['language']==='pt' && $items[0]['news']['publication']==='Jornal & 57','nome e idioma');
$check(count(NewsSitemap::entries($settings,$options,$now+3600))===1,'expirar após 48h');
ob_start();NewsSitemap::render($items[0]['news']);$xml=ob_get_clean();
$check(str_contains($xml,'Jornal &amp; 57') && str_contains($xml,'<news:publication_date>'),'XML');
$check(NewsSitemap::language('zh_TW')==='zh-tw','idioma');
$check(!NewsSitemap::entries($settings,['news_config'=>['enabled'=>false]],$now),'módulo inativo');
foreach($ids as $id)wp_delete_post($id,true);
wp_delete_term($cat,'category');
echo 'PASS news '.$total57.PHP_EOL;
