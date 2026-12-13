<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{Metadata,Settings,Schema,PageSchema,SchemaBlocks,LocalLocations,LegacySchema,LegacyBlockConverter,TemplateTokens,RankMathImport};
require_once dirname(SEO_MAXXING_ENTRY).'/src/LegacyBlockConverter.php';
$settings=new Settings();$m=new Metadata($settings);$l=new LocalLocations($settings);
$c=new LegacyBlockConverter(new Schema(new LegacySchema($m,$settings),new PageSchema($m,$settings),$l,$settings,$m,new SchemaBlocks()));
$id=wp_insert_post(['post_title'=>'Página de marca','post_status'=>'publish','post_content'=>'<p>Texto simples para teste automático.</p>']);
$GLOBALS['post']=get_post($id);$p=get_post($id);
wp_set_post_tags($id,['Tag57']);
update_post_meta($id,'sx_test_color','Azul');update_post_meta($id,'_oculto','segredo');update_post_meta($id,'oauth_token','segredo');
update_post_meta($id,'rank_math_title','Teste %customfield(sx_test_color)%');
update_post_meta($id,'rank_math_focus_keyword','foco, teste');
update_post_meta($id,'rank_math_seo_score','78');
$import=(new RankMathImport($settings))->process(['post-id'=>$id,'apply'=>true]);
$check(!$import['warnings'],'variáveis aceitas');
foreach(['%category%'=>get_cat_name(get_option('default_category')),'%tag%'=>'Tag57','%customfield(sx_test_color)%'=>'Azul','%focuskw%'=>'foco','%id%'=>"$id",'%date(Y)%'=>get_the_date('Y',$p),'%modified(Y)%'=>get_the_modified_date('Y',$p),'%excerpt%'=>'Texto simples para teste automático.'] as $v=>$val)
 $check($m->resolve($p,1,1,['title'=>$v])['title']===$val,$v);
$check($m->resolve($p,1,1,['title'=>'V %customfield(_oculto)% %customfield(oauth_token)%'])['title']==='V','protegidos');
$check(str_contains(do_shortcode('[rank_math_seo_score]'),'78/100'),'nota histórica');
foreach(['rank-math/local-business','yoast-seo-local/address','yoast-seo-local/map','yoast-seo-local/opening-hours','yoast-seo-local/store-locator'] as $name){
 $raw='<!-- wp:'.$name.' {"locations":"123","className":"meu-bloco","show_email":false} /-->';
 $res=$c->plan($id,$raw);
 $block=parse_blocks($res['content'])[0];
 $check($res['count']===1 && $block['blockName']==='csgs-seo/local-business' && $block['attrs']['unit']==='legacy:123' && $block['attrs']['className']==='meu-bloco' && !$block['attrs']['email'],$name);
}
$check( $c->plan($id,'<!-- wp:rank-math/local-business {"type":"desconhecido"} /-->')['count']===0,'recusa sem perder marcação');
foreach(['wpseo_map','rank_math_local','rank_math_contact_info','wpseo_storelocator','wpseo_opening_hours'] as $tag)$check(shortcode_exists($tag),$tag);
wp_delete_post($id,true);
echo 'PASS blocks '.$total57.PHP_EOL;
