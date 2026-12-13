<?php
// Disposable site only. Exercises the real WordPress API, Redis and transaction boundaries.
use Csgs\Seo\{ChangeJournal,LocalState,WorkStore,Settings,RankMathImport,RankMathSettingsImport,
    Monitor404,RankMathMonitorImport,Metadata,Schema,LegacySchema,PageSchema,SchemaBlocks,LocalLocations,
    Sitemap,LocalSitemap,PublicationPolicy};
if (getenv('SX54_DISPOSABLE')!=='1' || DB_NAME!=='sx54' || !WP_HTTP_BLOCK_EXTERNAL) exit(2);
global $wpdb;
wp_set_current_user(1);
function jcheck(bool $ok,string $reason) {
    if (!$ok) throw new RuntimeException($reason);
}
function jfail(callable $action,string $reason) {
    try { $action(); } catch (RuntimeException $e) { return; }
    throw new RuntimeException('Aceitou '.$reason);
}
function jpost($title) {
    return wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>$title]);
}
$one=jpost('Primeira prova');
$two=jpost('Segunda prova');
update_post_meta($one,'rank_math_title','Um título');
update_post_meta($two,'rank_math_title','Dois títulos');
$settings=new Settings();
$import=new RankMathImport($settings);
$args=['batch'=>'post','after'=>$one-1,'limit'=>2,'apply'=>true];
$fail=static fn($value,$id,$key)=>$id===$two && $key===Settings::META ? false : $value;
add_filter('add_post_metadata',$fail,10,3);
jfail(fn()=> $import->process($args),'falha no segundo post');
remove_filter('add_post_metadata',$fail,10);
jcheck(!metadata_exists('post',$one,Settings::META) && !metadata_exists('post',$two,Settings::META) &&
    !LocalState::read(['post',$one,Settings::META]),'Gravação parcial em lote');
$report=$import->process($args);
$b=$report['journal'];
jcheck(count($import->process($args+[])['objects'] ? (array)$import->process($args)['objects'] : [])===0,'Reimportação');
jcheck(ChangeJournal::rollback($b)['changes']===2,'Prévia de reversão');
$orig=get_post_meta($one,Settings::META,true);
update_post_meta($one,Settings::META,['title'=>'Edição posterior']);
jfail(fn()=>ChangeJournal::rollback($b,true),'edição sobreposta');
jcheck(get_post_meta($two,Settings::META,true)['title']==='Dois títulos','Reversão parcial');
update_post_meta($one,Settings::META,$orig+['description'=>'Conservar']);
$undo=ChangeJournal::rollback($b,true);
jcheck(get_post_meta($one,Settings::META,true)===['description'=>'Conservar'] && !metadata_exists('post',$two,Settings::META),'Edição paralela');
jfail(fn()=>ChangeJournal::rollback($b,true),'dupla reversão');
jcheck(WorkStore::get('batch',$undo['journal'])['status']==='applied','Registro de reversão');
echo "PASS metadados, falha parcial, reaplicação, conflito e preservação de edição posterior\n";
foreach (['term'=>wp_insert_term('Termo '.wp_generate_uuid4(),'category')['term_id'],'user'=>1] as $type=>$id) {
    update_metadata($type,$id,'rank_math_title','Simulação');
    delete_metadata($type,$id,Settings::META);
    $report=$import->process(['batch'=>$type,'after'=>$id-1,'limit'=>1,'apply'=>true]);
    jcheck(get_metadata($type,$id,Settings::META,true)['title']==='Simulação','Metadado '.$type);
    ChangeJournal::rollback($report['journal'],true);
    jcheck(!metadata_exists($type,$id,Settings::META),'Reversão '.$type);
}
echo "PASS termos e usuários\n";
$general=['404_monitor_limit'=>2,'404_monitor_mode'=>'simple','404_monitor_ignore_query_parameters'=>'on',
          'breadcrumbs'=>'on','breadcrumbs_home'=>'on','breadcrumbs_home_label'=>'Início'];
update_option('rank-math-options-general',$general);
update_option('rank_math_modules',['404-monitor']);
delete_option(PublicationPolicy::OPTION);
$mt=new Metadata($settings);
$loc=new LocalLocations($settings);
$schema=new Schema(new LegacySchema($mt,$settings),new PageSchema($mt,$settings),$loc,$settings,$mt,new SchemaBlocks());
$si=new RankMathSettingsImport($settings,new PublicationPolicy(),new Sitemap($settings,new LocalSitemap($schema,$loc),$schema),$schema);
$settingsBatch=$si->process(true)['journal'];
jcheck((bool)get_option(PublicationPolicy::OPTION)['breadcrumb_enabled'],'Importação');
ChangeJournal::rollback($settingsBatch,true);
jcheck(get_option(PublicationPolicy::OPTION,null)===null,'Reversão de opções');
echo "PASS opções\n";
require_once dirname((new ReflectionClass(Monitor404::class))->getFileName()).'/RankMathMonitorImport.php';
$monitor=new Monitor404();
$monitor->prepareStorage(true);
$errors=$monitor->table();
$origin=$wpdb->prefix.'rank_math_404_logs';
$wpdb->query("CREATE TABLE IF NOT EXISTS $origin (id bigint PRIMARY KEY,uri varchar(255),times_accessed int,accessed datetime) ENGINE=InnoDB");
$wpdb->query("DELETE FROM $origin");
$wpdb->query("DELETE FROM $errors");
delete_option('csgs_seo_rank_math_404_import');
$oldPolicy=$monitor->sanitize(['enabled'=>'1','limit'=>100,'retention'=>0]);
update_option(Monitor404::OPTION,$oldPolicy);
foreach (['antigo'=>5,'recente'=>5] as $path=>$hits) {
    $date= $path==='antigo' ? '2020-01-01 12:00:00' : '2024-05-01 12:00:00';
    $wpdb->insert($errors,['path_hash'=>hash('sha256',$path),'path'=>$path,'hits'=>$hits,'first_seen'=>$date,'last_seen'=>$date]);
}
foreach (['recente','novo'] as $i=>$path) {
    $wpdb->insert($origin,['id'=>$i+1,'uri'=>$path.'?ignorar=x','times_accessed'=>3,'accessed'=>'2025-01-01 00:00:00']);
}
$imp=new RankMathMonitorImport($monitor);
jcheck($imp->process([])['blocked'],'Faltou confirmação da política');
$report=$imp->process(['apply'=>true,'replace-policy'=>'1']);
jcheck($imp->process([])['hits']===0,'Duplicação 404');
jcheck((int)$wpdb->get_var("SELECT COUNT(*) FROM $errors")===2,'Poda');
$record=new ReflectionMethod($monitor,'record');
foreach (['recente','novo'] as $path) {
    $record->invoke($monitor,$path,0,null,2);
    $record->invoke($monitor,$path,0,null,2);
}
ChangeJournal::rollback($report['journal'],true);
$hits=$wpdb->get_results("SELECT path,hits FROM $errors ORDER BY path",OBJECT_K);
jcheck((int)$hits['antigo']->hits===5 && (int)$hits['recente']->hits===7 && (int)$hits['novo']->hits===2,'Deltas e retenção');
jcheck($monitor->options()['limit']===100 && $imp->process(['replace-policy'=>'1'])['hits']===6,'Política e marca');
echo "PASS monitor 404, retenção, 5+3+2→7, 0+3+2→2, reimportação\n";
