<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{Metadata,Settings,Schema,PageSchema,SchemaBlocks,LocalLocations,LegacySchema,RankMathSettingsImport,PublicationPolicy,Sitemap,LocalSitemap,Exchange,ExchangeCsv,ChangeJournal,TermGraph,Redirects};
require_once dirname(SEO_MAXXING_ENTRY).'/src/Exchange.php';
$settings=new Settings();$m=new Metadata($settings);$l=new LocalLocations($settings);
$schema=new Schema(new LegacySchema($m,$settings),new PageSchema($m,$settings),$l,$settings,$m,new SchemaBlocks());
$importer=new RankMathSettingsImport($settings,new PublicationPolicy(),new Sitemap($settings,new LocalSitemap($schema,$l),$schema),$schema);
$service=new Exchange($schema,$importer);
$slug='ensaio-'.strtolower(wp_generate_password(9,false));
$id=wp_insert_post(['post_type'=>'post','post_title'=>$slug,'post_name'=>$slug,'post_status'=>'publish']);
$slug=get_post_field('post_name',$id);
$handle=fopen('php://temp','w+b');
fputcsv($handle,['object_type','id','slug','seo_title','seo_description','focus_keyword','robots','schema_data','internal_link_count','advanced_robots','is_pillar_content'],',','"','');
fputcsv($handle,['post',$id,$slug,'Ano %date(Y)% %category%','Descrição, prova','teste','noindex,nofollow',
 wp_json_encode(['Product'=>['@type'=>'Product','name'=>'Modelo CSV57']]),'72','max-snippet:40','yes'],',','"','');
rewind($handle);$raw=stream_get_contents($handle);
$f=['provider'=>'csv'];$yes=['apply'=>true];
$preview=$service->process($f,$raw);
$check($preview['changes']===3 && !$settings->post($id),'simulação das 3 referências');
$check($preview===$service->process($f,$raw),'prévia reproduzível');
$report=$service->process($f+$yes,$raw);
$fields=$settings->post($id);
$check($fields['title']==='Ano %date(Y)% %category%' && $fields['max-snippet']==='40' && $fields['index']==='noindex' && $fields['pillar']==='1','CSV e sanitização');
$check(get_post_meta($id,Exchange::COUNTS,true)['internal_link_count']===72,'referência histórica');
$check(str_contains(wp_json_encode(get_post_meta($id,PageSchema::META,true)),'Modelo CSV57'),'grafo');
$check(!$service->process($f,$raw)['changes'],'não sobrescreve');
$out=fopen('php://temp','w+b');ExchangeCsv::write($out,'post',$id-1,$schema);rewind($out);
$rows=ExchangeCsv::read(stream_get_contents($out));
$check($rows[0]['seo_title']===$fields['title'] && $rows[0]['slug']===$slug && str_contains($rows[0]['schema_data'],'Modelo CSV57'),'ida e volta CSV');
$check(ChangeJournal::rollback($report['journal'],true,'exchange')['changes']===3 && !$settings->post($id) && !get_post_meta($id,PageSchema::META,true),'reversão completa');
foreach ([str_replace($slug,'incorreto',$raw),$raw."\n".substr($raw,strpos($raw,"\n")+1)] as $bad) {
 try { $service->process($f+$yes,$bad);$check(false,'entrada insegura'); }catch(RuntimeException $e){$check(!str_contains($e->getMessage(),'Falhou em'),'recusa');}
}
foreach(['yoast'=>['_yoast_wpseo_title','%%title%% - %%sitename%%'],'aioseo'=>['_aioseop_title','#post_title - #site_title'],'seopress'=>['_seopress_titles_title','%%post_title%% - %%sitetitle%%']] as $provider=>[$key,$value]){
 update_post_meta($id,$key,$value);
 $report=$service->process(['provider'=>$provider,'after'=>$id-1]+$yes);
 $check($settings->post($id)['title']==='%title% - %sitename%',$provider);
 ChangeJournal::rollback($report['journal'],true);
 delete_post_meta($id,$key);
}
global $wpdb;
$aioTable=$wpdb->prefix.'aioseo_posts';
$check(!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($aioTable))),'laboratório livre');
$wpdb->query($wpdb->prepare('CREATE TABLE %i (post_id bigint, title text, description text, robots_noindex int, keyphrases text)',$wpdb->prefix.'aioseo_posts'));
$wpdb->insert($wpdb->prefix.'aioseo_posts',['post_id'=>$id,'title'=>'#post_title','description'=>'Arquivo','robots_noindex'=>1,'keyphrases'=>wp_json_encode(['focus'=>['keyphrase'=>'foco57']])]);
try {
 $report=$service->process(['provider'=>'aioseo','after'=>$id-1]+$yes);
 $check($settings->post($id)['focus_keyword']==='foco57' && $settings->post($id)['index']==='noindex','AIOSEO moderno');
 ChangeJournal::rollback($report['journal'],true);
} finally { $wpdb->query($wpdb->prepare('DROP TABLE %i',$aioTable)); }
$input=['provider'=>'rules'];
$body="source,matching,destination,type,category,status,ignore\n/$slug-antigo,exact,/novo,301,Teste,active,1";
$preview=$service->process($input,$body);$check($preview===$service->process($input,$body),'regras determinísticas');
$report=$service->process($input+$yes,$body);
$check($report['changes']===1 && !$service->process($input,$body)['changes'],'regra idempotente');
ChangeJournal::rollback($report['journal'],true);
$rj=wp_json_encode(['redirects'=>[['url'=>'/'.$slug.'-a','action_code'=>301,'action_type'=>'url','action_data'=>'/b','status'=>'enabled','match_type'=>'url']]]);
$report=$service->process(['provider'=>'redirection']+$yes,$rj);
$check(!empty($report['journal']),'Redirection');
ChangeJournal::rollback($report['journal'],true);
$previous=get_option(Schema::OPTION);
delete_option(Schema::OPTION);
update_option('wp-schema-pro-general-settings',['site-represent'=>'person','person-name'=>'Pessoa57']);
$report=$service->process(['provider'=>'schema_pro']+$yes);
$check(get_option(Schema::OPTION)['name']==='Pessoa57','WP Schema Pro');
ChangeJournal::rollback($report['journal'],true);
delete_option('wp-schema-pro-general-settings');
$cfg=wp_json_encode(['titles'=>['pt_post_title'=>'%title% %sep% %sitename%','knowledgegraph_name'=>'Perfil57','client_secret'=>'ignorar']]);
$report=$service->process(['provider'=>'settings_file']+$yes,$cfg);
$check(!empty($report['groups']) && !str_contains(wp_json_encode($report),'ignorar'),'arquivo de configuração');
ChangeJournal::rollback($report['journal'],true,'settings');
if($previous!==false)update_option(Schema::OPTION,$previous);
$settings->savePost($id,['title'=>'Não mudar','description'=>'Texto antigo','index'=>'noindex','social_overlay'=>'play']);
$patch="object_type,id,slug,seo_title,seo_description,robots\npost,$id,$slug,,Texto recente,index\n";
$only=['provider'=>'csv','update-text'=>'1'];
$check($service->process($f,$patch)['changes']===0,'preservação por padrão');
$preview=$service->process($only,$patch);
$check($preview['changes']===1 && !empty($preview['warnings']) && $settings->post($id)['description']==='Texto antigo','prévia de substituição explícita');
$applied=$service->process($only+$yes,$patch);
$fields=$settings->post($id);
$check($fields['title']==='Não mudar' && $fields['index']==='noindex' && $fields['social_overlay']==='play' && $fields['description']==='Texto recente','atualização limitada e seletiva');
$check($service->process($only,$patch)['changes']===0,'substituição idempotente');
ChangeJournal::rollback($applied['journal'],true,'exchange');
$check($settings->post($id)['description']==='Texto antigo','reversão de substituição');
wp_delete_post($id,true);
echo 'PASS exchange '.$total57.PHP_EOL;
