<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{PageSchema,Metadata,Settings,LocalLocations,LegacySchema,SchemaBlocks,Schema,RankMathSettingsImport,PublicationPolicy,Sitemap,LocalSitemap,Exchange,ExchangeCsv,RankMathImport,ChangeJournal};
require_once dirname(SEO_MAXXING_ENTRY).'/src/Exchange.php';
require_once dirname(SEO_MAXXING_ENTRY).'/src/RankMathImport.php';
$settings=new Settings();$m=new Metadata($settings);$l=new LocalLocations($settings);
$page=new PageSchema($m,$settings);
$schema=new Schema(new LegacySchema($m,$settings),$page,$l,$settings,$m,new SchemaBlocks());
$importer=new RankMathSettingsImport($settings,new PublicationPolicy(),new Sitemap($settings,new LocalSitemap($schema,$l),$schema),$schema);
$service=new Exchange($schema,$importer);
update_option(PublicationPolicy::OPTION,['breadcrumb_enabled'=>true]);
$term=wp_insert_term('Categoria normal 57','category',['slug'=>'slug-da-categoria-57'])['term_id'];
$id=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'Artigo longo','post_name'=>'trilha-57','post_category'=>[$term]]);
$legacy=new RankMathImport($settings);
update_term_meta($term,'rank_math_breadcrumb_title','Atalho da categoria');
update_user_meta(1,'rank_math_breadcrumb_title','Autoria local');
$legacy->process(['batch'=>'term','apply'=>true]);
$legacy->process(['batch'=>'user','apply'=>true]);
$check($settings->archive(get_term($term))['breadcrumb_title']==='Atalho da categoria','termo antigo');
$check($settings->archive(get_userdata(1))['breadcrumb_title']==='Autoria local','autor antigo');
global $wp_query,$wp_the_query;
$show=function($q,$url)use($page){
    global $wp_query,$wp_the_query;
    $wp_query=$wp_the_query=new WP_Query($q);
    $visual=$page->renderBreadcrumb([],null,'rank_math_breadcrumb');
    $nodes=$page->breadcrumbNodes($url);
    return [$visual,wp_json_encode($nodes,JSON_UNESCAPED_UNICODE)];
};
foreach(['yoast'=>'_yoast_wpseo_bctitle','seopress'=>'_seopress_robots_breadcrumbs','rank'=>'rank_math_breadcrumb_title'] as $source=>$key) {
    $title='Caminho '.$source;
    update_post_meta($id,$key,'<em>'.$title.'</em>');
    $job=$source==='rank'?$legacy->process(['post-id'=>$id,'apply'=>true]):$service->process(['provider'=>$source,'apply'=>true]);
    $check(($settings->post($id)['breadcrumb_title']??'')===$title,'título '.$source);
    [$html,$json]=$show(['p'=>$id],get_permalink($id));
    $check(str_contains($html,$title) && str_contains($html,'Atalho da categoria') && !str_contains($html,'<em>'),'HTML '.$source);
    $check(str_contains($json,$title) && str_contains($json,'Atalho da categoria'),'Schema '.$source);
    ChangeJournal::rollback($job['journal'],true);
    $check(!isset($settings->post($id)['breadcrumb_title']),'desfazer '.$source);
    delete_post_meta($id,$key);
}
[$html,$json]=$show(['p'=>$id],get_permalink($id));
$check(str_contains($html,'Artigo longo') && str_contains($json,'Artigo longo'),'padrão');
[$html,$json]=$show(['cat'=>$term],get_term_link($term));
$check(str_contains($html,'Atalho da categoria') && str_contains($json,'Atalho da categoria'),'arquivo');
[$html,$json]=$show(['author'=>1],get_author_posts_url(1));
$check(str_contains($html,'Autoria local'),'autor');
$head="id,object_type,slug,seo_title,seo_description,is_pillar_content,focus_keyword,seo_score,robots,advanced_robots,primary_term,seo_score\n";
$body="$id,post,trilha-57,CSV,,no,Café,56,index,max-image-preview=large,slug-da-categoria-57,";
$job=$service->process(['provider'=>'csv','apply'=>true],$head.$body.'56');
$f=$settings->post($id);
$check($f['max-image-preview']==='large' && (int)$f['primary_term']===$term && $f['legacy_score']===56,'layout Pro');
ChangeJournal::rollback($job['journal'],true);
foreach ([['csv',$head.$body.'75'],['csv',"id,object_type,slug,seo_title,seo_title\n$id,post,trilha-57,t,t"],
 ['csv',"id,object_type,slug,schema_data\n$id,post,trilha-57,{broken"],['settings_file','{'],['redirection','{"redirects":'],
 ['redirection','{"redirects":[{"url":["a"]}]}']] as [$provider,$bad]) {
    $failed=false;
    try { $service->process(['provider'=>$provider,'apply'=>true],$bad); }
    catch (RuntimeException|InvalidArgumentException $e) { $failed=true; }
    $check($failed && !$settings->post($id),'rejeição atômica '.$provider);
}
echo 'PASS trail '.$total57.PHP_EOL;
