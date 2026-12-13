<?php
use Csgs\Seo\{RankMathSettingsImport,RankMathImport,LinkAudit,LinkExtractor,LinkEditor,Settings,Metadata,Schema,LegacySchema,
    PageSchema,SchemaBlocks,Sitemap,LocalSitemap,LocalLocations,PublicationPolicy,AutoLinks,ChangeJournal};
if (getenv('SX54_DISPOSABLE')!=='1' || DB_NAME!=='sx54' || !WP_HTTP_BLOCK_EXTERNAL) exit(2);
global $wpdb;
wp_set_current_user(1);
function ck54($o,$r) { if (!$o) throw new RuntimeException($r); }
function new54($name,$type='post',$append=[]) {
    return wp_insert_post($append+['post_type'=>$type,'post_status'=>'publish','post_title'=>$name,'post_content'=>'<p>Seleção com acentos</p>']);
}
$settings=new Settings();
$mt=new Metadata($settings);
$loc=new LocalLocations($settings);
$schema=new Schema(new LegacySchema($mt,$settings),new PageSchema($mt,$settings),$loc,$settings,$mt,new SchemaBlocks());
$si=new RankMathSettingsImport($settings,new PublicationPolicy(),new Sitemap($settings,new LocalSitemap($schema,$loc),$schema),$schema);
$rm=new RankMathImport($settings);
$uid=wp_rand(10000,99999);
$target=new54('Principal de ensaio '.$uid);
$term=wp_insert_term('Coleção '.$uid,'category')['term_id'];
wp_set_post_categories($target,[$term]);
update_post_meta($target,'rank_math_pillar_content','on');
update_post_meta($target,'rank_math_focus_keyword','Palavra com acento, secundária');
update_post_meta($target,'rank_math_auto_linking_disabled','off');
delete_option(LinkEditor::OPTION);
update_option('rank-math-options-titles',['pt_post_link_suggestions'=>'on','pt_post_ls_use_fk'=>'focus_keywords',
    'pt_page_link_suggestions'=>'on','pt_page_ls_use_fk'=>'titles']);
$one=$si->process(true);
ck54(LinkEditor::defaults('post')['focus'] && !LinkEditor::defaults('page')['focus'],'títulos e foco por tipo');
$applied=$rm->process(['post-id'=>$target,'apply'=>1]);
ck54(get_post_meta($target,AutoLinks::DISABLED,true)==='0' && !AutoLinks::disabled($target),'off');
ck54(empty($rm->process(['post-id'=>$target,'apply'=>1])['journal']),'sem duplicação');
ChangeJournal::rollback($applied['journal'],true);
ck54(!metadata_exists('post',$target,AutoLinks::DISABLED),'remoção');
$rm->process(['post-id'=>$target,'apply'=>1]);
$source=new54('Origem de ensaio '.$uid);
wp_set_post_categories($source,[$term]);
foreach (['private','draft','passwd','noindex','different','off','unknown'] as $label) {
    $bad=new54('Excluir '.$label,'post',['post_status'=>in_array($label,['private','draft'])?$label:'publish',
        'post_password'=>$label==='passwd'?'locked':'']);
    if ($label!=='different') wp_set_post_categories($bad,[$term]);
    update_post_meta($bad,'rank_math_pillar_content',$label==='off'?'off':($label==='unknown'?'other':'on'));
    $res=$rm->process(['post-id'=>$bad,'apply'=>1]);
    if ($label==='noindex') update_post_meta($bad,Settings::META,['index'=>'noindex','pillar'=>'1']);
    if ($label==='unknown') ck54(!empty($res['warnings']),'aviso');
    if ($label==='off') ck54(get_post_meta($bad,Settings::META,true)['pillar']==='0','pilar desligado');
}
$audit=new LinkAudit(new LinkExtractor());
$suggest=new LinkEditor($audit,$settings);
$items=$suggest->suggest($source)['items'];
ck54(count($items)===1 && $items[0]['text']==='Palavra com acento','apenas elegíveis '.wp_json_encode($items));
update_post_meta($source,LinkEditor::PREF,['anchor'=>'title']);
ck54($suggest->suggest($source)['items'][0]['text']===get_the_title($target),'preferência local');
update_post_meta($source,LinkEditor::PREF,['anchor'=>'off']);
ck54($suggest->suggest($source)['disabled'],'opt-out');
delete_post_meta($source,LinkEditor::PREF);
foreach (['editor','author','subscriber'] as $role) {
    $user=wp_insert_user(['user_login'=>'sx54_'.$role.$uid,'role'=>$role,'user_pass'=>wp_generate_password(26)]);
    wp_set_current_user($user);
    try { $suggest->suggest($source); $can=true; } catch (RuntimeException $e) { $can=false; }
    ck54($can===($role==='editor'),'permissões '.$role);
    wp_set_current_user(1);
    if ($role==='author') {
        wp_update_post(['ID'=>$source,'post_author'=>$user]);
        wp_set_current_user($user);
        ck54(count($suggest->suggest($source)['items'])===1,'autor próprio post');
        wp_set_current_user(1);
        wp_update_post(['ID'=>$source,'post_author'=>1]);
    }
}
$page=new54('Página sem termo '.$uid,'page');
$other=new54('Pilar página '.$uid,'page');
update_post_meta($other,Settings::META,['pillar'=>'1']);
ck54($suggest->suggest($page)['items'][0]['id']===$other,'página sem termos');
echo "PASS importação, opt-outs, títulos, foco, categorias, páginas, administrador, editor, autor e leitor\n";
$slug=get_permalink($target);
$markup='<p>'.str_repeat('<a href="'.$slug.'">A</a>',3).'<a href="https://example.invalid/x">externo</a></p>';
$linked=new54('Links de ensaio '.$uid,'post',['post_content'=>$markup]);
wp_set_post_categories($linked,[$term]);
ck54(!$suggest->suggest($linked)['items'],'destino já ligado');
$child54=wp_insert_term('Subcategoria '.$uid,'category',['parent'=>$term])['term_id'];
$sub54=new54('Pilar na subcategoria '.$uid);
wp_set_post_categories($sub54,[$child54]);
update_post_meta($sub54,Settings::META,['pillar'=>'1']);
ck54(array_column($suggest->suggest($linked)['items'],'id')===[$sub54],'incluir subcategoria sem repetir alvo já ligado');
$audit->start();
$audit->register();
$loop=0;
while (!$audit->extracted() && ++$loop<=100) $audit->run();
ck54($audit->extracted(),'índice pendente');
$http=0;
add_filter('pre_http_request',function ($v) use (&$http) { ++$http; return $v; },1);
foreach ([20,100] as $len) {
    $list=array_merge([$target,$linked],range(500000,500000+$len-3));
    $start=$wpdb->num_queries;
    $counts=$audit->counts($list);
    $num=$wpdb->num_queries-$start;
    ck54($num===2 && !$http,'consultas '.$num);
    ck54($counts[$linked]['outgoing']===3 && $counts[$linked]['external']===1 && $counts[$target]['incoming']===3,'totais '.wp_json_encode($counts));
}
$wpdb->update($audit->links(),['status'=>'broken'],['source_id'=>$linked]);
ck54($audit->counts([$target])[$target]['incoming']===3,'contagem independe de HTTP');
$audit->mark($linked);
ck54($audit->counts([$target])[$target]['pending'] && !$audit->counts([$linked]),'pendência');
$audit->run();
wp_update_post(['ID'=>$linked,'post_password'=>'protegido']);
for ($i=0;$i<100 && !$audit->extracted();++$i) $audit->run();
ck54($audit->counts([$target])[$target]['incoming']===0,'saída protegida');
wp_delete_post($linked,true);
for ($i=0;$i<100 && !$audit->extracted();++$i) $audit->run();
ck54(!$audit->counts([$linked]),'exclusão de origem');
update_option('sx_editor_fixture',compact('source','target','page','other'),false);
echo "PASS 20 e 100 IDs em duas consultas, nenhum HTTP, links repetidos, status HTTP, pendência, senha e exclusão\n";
