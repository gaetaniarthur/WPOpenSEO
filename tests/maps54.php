<?php
use Csgs\Seo\{LinkAudit,LinkExtractor,KeywordMaps,AutoLinks,MapJobs,WorkStore,MapDocument,LinkReplacement,Settings};
if (getenv('SX54_DISPOSABLE')!=='1' || DB_NAME!=='sx54' || !WP_HTTP_BLOCK_EXTERNAL) exit(2);
wp_set_current_user(1);
global $wpdb;
function mc54($v,$msg) {if (!$v) throw new RuntimeException($msg);}
function doc54($html,$type='post') {
    return wp_insert_post(wp_slash(['post_type'=>$type,'post_content'=>$html,'post_title'=>'Doc de ensaio '.wp_rand(1000,999999),'post_status'=>'publish']));
}
function spin54($jobs,$id,$limit=3) {
    for ($i=0;$i<300;++$i) {
        $row=$jobs->step($id,$limit);
        if (!in_array($row['status'],MapJobs::ACTIVE,true)) return $row;
    }
    throw new RuntimeException('Processamento sem avanço.');
}
$audit=new LinkAudit(new LinkExtractor());
$jobs=new MapJobs($audit);
$marker=wp_rand(100000,999999);
$target=doc54('<p>Destino</p>');
$name='Café '.$marker;
$rule=['keyword'=>$name,'name'=>'Regra '.$marker,'target_id'=>$target,'enabled'=>true,'variations'=>['Café longo '.$marker,'Alô '.$marker],
    'limit'=>3,'classes'=>['evitar'],'priority'=>50];
$map=KeywordMaps::save($rule);
$key=$map['id'];
mc54(count($map['variations'])===2 && $map['version']===1,'criação');
try { KeywordMaps::save($rule); $rejected=false; } catch (RuntimeException) { $rejected=true; }
mc54($rejected,'colisão');
$rule['priority']=51;
$map=KeywordMaps::save($rule,$key,1);
try {KeywordMaps::save($rule,$key,1); $rejected=false;} catch (RuntimeException) { $rejected=true; }
mc54($rejected && $map['version']===2,'versão');
$html='<h2>'.$name.'</h2><p class="evitar">'.$name.'</p><p>pré'.$name.' <em>CAFÉ LONGO '.$marker.'</em> e '.$name.'</p>';
$classic=doc54($html);
$block='<!-- wp:paragraph --><p>Visite '.$name.' hoje.</p><!-- /wp:paragraph -->';
$guten=doc54($block);
$doc=[['id'=>'a123456','elType'=>'widget','widgetType'=>'text-editor',
    'settings'=>['editor'=>'<p><strong>Alô '.$marker.'</strong></p>','_css_classes'=>'ok','__dynamic__'=>['description'=>'tag'],
        'description'=>'<p>'.$name.'</p>'],'elements'=>[]]];
$elementor=doc54('<p>Alô '.$marker.'</p>','page');
update_post_meta($elementor,'_elementor_edit_mode','builder');
update_post_meta($elementor,'_elementor_data',wp_slash(wp_json_encode($doc)));
$invalid=doc54('<p>'.$name.'</p>');
update_post_meta($invalid,'_elementor_edit_mode','builder');
update_post_meta($invalid,'_elementor_data','{');
$already=doc54('<p>'.$name.' <a href="'.get_permalink($target).'">Link</a></p>');
$disabled=doc54('<p>'.$name.'</p>');
update_post_meta($disabled,AutoLinks::DISABLED,'1');
$changed=doc54('<p>'.$name.'</p>');
$shared=doc54('<!-- wp:block {"ref":'.$classic.'} /-->');
$notSelected=doc54('<p>'.$name.'</p>');
$all=[$target,$classic,$guten,$elementor,$invalid,$already,$disabled,$changed,$shared,$notSelected];
$id=$jobs->start($key,$all);
$preview=spin54($jobs,$id);
$reasons=[];
foreach (WorkStore::listing('map-item',100,$id) as $row) $reasons[]=$row['body']['reason']??$row['status'];
mc54($preview['status']==='preview' && $preview['body']['available']===5,'prévia '.wp_json_encode($reasons));
mc54(get_post_field('post_content',$classic,'raw')===$html,'sem escrita na prévia');
wp_update_post(['ID'=>$changed,'post_content'=>'<p>Outra edição.</p>']);
MapJobs::command($id,'apply',[$changed,$guten,$classic,$elementor]);
$jobs->step($id,1);
MapJobs::command($id,'cancel');
mc54(MapJobs::owned($id)['status']==='cancelled','cancelamento');
MapJobs::command($id,'resume');
$run=spin54($jobs,$id);
$d=$run['body'];
mc54($run['status']==='completed' && $d['changed']===3 && $d['conflicts']===1 && $d['ignored']===6 && !$d['failures'],
    'totais '.wp_json_encode([$d['changed'],$d['conflicts'],$d['ignored'],$d['failures']]));
$result=get_post_field('post_content',$classic,'raw');
mc54(substr_count($result,'<a href=')===1 && str_contains($result,'>CAFÉ LONGO '.$marker.'</a></em>'),'acentos, termos longos e exclusões');
mc54(str_contains(get_post_field('post_content',$guten,'raw'),'wp:paragraph') && str_contains(get_post_field('post_content',$guten,'raw'),'<a href='),'bloco');
$edited=json_decode(get_post_meta($elementor,'_elementor_data',true),true)[0];
mc54(str_contains($edited['settings']['editor'],'<a href=') && $edited['settings']['description']===$doc[0]['settings']['description']
    && $edited['id']==='a123456' && str_contains(get_post_field('post_content',$elementor,'raw'),'<a href='),'Elementor');
mc54(get_post_field('post_content',$changed,'raw')==='<p>Outra edição.</p>','edição mais nova');
$reopen=spin54($jobs,$jobs->start($key,[$classic,$elementor,$guten]));
mc54(!$reopen['body']['available'],'reaplicação');
wp_update_post(['ID'=>$classic,'post_content'=>'<p>Editei depois da aplicação.</p>']);
MapJobs::command($id,'undo');
$undo=spin54($jobs,$id);
mc54($undo['status']==='partial' && $undo['body']['restored']===2 && $undo['body']['undo_conflicts']===1,'reversão parcial');
mc54(get_post_field('post_content',$guten,'raw')===$block && get_post_meta($elementor,'_elementor_data',true)===wp_json_encode($doc),'bytes restaurados');
wp_update_post(wp_slash(['ID'=>$classic,'post_content'=>$result]));
MapJobs::command($id,'undo');
$undo=spin54($jobs,$id);
mc54($undo['status']==='undone' && $undo['body']['restored']===3 && get_post_field('post_content',$classic,'raw')===$html,'retomar desfazer');
echo "PASS CRUD, colisão, versão, 10 origens, HTML/Gutenberg/Elementor, edição concorrente, cancelamento, 3 reversões e reprocessamento\n";
KeywordMaps::bulk([$key=>2],'duplicate');
KeywordMaps::bulk([$key=>2],'archive');
mc54(KeywordMaps::all()[$key]['archived'] && count(WorkStore::listing('map-run',30,$key))===2,'arquivo preserva histórico');
$legacy=['id'=>$target,'url'=>get_permalink($target),'terms'=>[$name,'variação '.$marker]];
update_option(AutoLinks::OPTION,['enabled'=>true,'limit'=>3,'maps'=>[$legacy]]);
$table=$wpdb->prefix.'rank_math_link_genius_maps';
$variations=$wpdb->prefix.'rank_math_link_genius_map_variations';
WorkStore::query('CREATE TABLE IF NOT EXISTS %i (id bigint primary key,name varchar(128),description text,target_url text,case_sensitive tinyint,max_links_per_post int)',$table);
WorkStore::query('CREATE TABLE IF NOT EXISTS %i (id bigint primary key,keyword_map_id bigint,variation varchar(100),source varchar(10))',$variations);
$wpdb->insert($table,['id'=>$marker,'name'=>'Mapa '.$marker,'description'=>'Imported','target_url'=>get_permalink($target),'case_sensitive'=>1,'max_links_per_post'=>2]);
$wpdb->insert($variations,['id'=>$marker*10,'keyword_map_id'=>$marker,'variation'=>'Manual '.$marker,'source'=>'manual']);
$wpdb->insert($variations,['id'=>$marker*10+1,'keyword_map_id'=>$marker,'variation'=>'Ignorado '.$marker,'source'=>'ai']);
$pre=KeywordMaps::imports(false);
$imported=KeywordMaps::imports(true);
$all=KeywordMaps::all();
$by=array_column($all,null,'origin');
mc54($by['pro:'.$marker]['variations']===['Manual '.$marker] && !$by['pro:'.$marker]['enabled'],'importar variações manuais');
mc54(count(KeywordMaps::legacyMaps([$legacy]))===1,'leitor antigo até ativação');
$legacyMap=$by['legacy:'.hash('sha256',WorkStore::json($legacy))];
$legacyMap['enabled']=true;
$active=KeywordMaps::save($legacyMap,$legacyMap['id'],$legacyMap['version']);
mc54(!KeywordMaps::legacyMaps([$legacy]),'sem aplicação dupla');
$old=(new AutoLinks())->insert($html,$classic,AutoLinks::options(),false);
$new=(new AutoLinks())->insert($html,$classic,KeywordMaps::options($active),false);
mc54($old===$new,'mesma renderização');
KeywordMaps::bulk([$active['id']=>$active['version']],'disable');
mc54(count(KeywordMaps::legacyMaps([$legacy]))===1,'voltar ao anterior');
delete_option(AutoLinks::OPTION);
echo "PASS mapas Pro, legado, variações manuais, transição sem duplicação, arquivamento\n";
$rule54=KeywordMaps::save(['keyword'=>'Versão '.$marker,'target_id'=>$target,'enabled'=>true]);
$old54='<p>Versão '.$marker.'</p>';
$origin54=doc54($old54);
$prepare54=function() use ($jobs,$rule54,$origin54) {
    $job=$jobs->start($rule54['id'],[$origin54]);
    mc54(spin54($jobs,$job)['body']['available']===1,'preparar concorrência');
    MapJobs::command($job,'apply');
    return $job;
};
$late54=$prepare54();
$storage54=Csgs\Seo\MapCatalog::tables()[0];
WorkStore::query('UPDATE %i SET version=version+1 WHERE map_id=%s',$storage54,$rule54['id']);
mc54(spin54($jobs,$late54)['status']==='paused','regra alterada com catálogo em memória');
mc54(get_post_field('post_content',$origin54,'raw')===$old54,'sem gravação após alteração de regra');
$late54=$prepare54();
WorkStore::query('INSERT INTO %i (post_id,meta_key,meta_value) VALUES (%d,%s,%s)',$wpdb->postmeta,$origin54,AutoLinks::DISABLED,'1');
mc54(spin54($jobs,$late54)['body']['conflicts']===1,'exclusão individual alterada com cache aquecido');
wp_cache_delete($origin54,'post_meta');
delete_post_meta($origin54,AutoLinks::DISABLED);
$late54=$prepare54();
WorkStore::query('UPDATE %i SET post_status=%s WHERE ID=%d',$wpdb->posts,'draft',$target);
mc54(spin54($jobs,$late54)['body']['conflicts']===1,'destino removido com cache aquecido');
mc54(get_post_field('post_content',$origin54,'raw')===$old54,'sem gravação em conflitos');
echo "PASS versão, exclusão individual e remoção de destino entre prévia e aplicação com cache aquecido\n";
