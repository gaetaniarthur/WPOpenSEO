<?php
// Deliberately isolated from the actual plugin database. Only synthetic records in a new test installation.
use Csgs\Seo\{AnalyzerHistory,IndexNow,IndexNowAdmin,Settings,RankMathImport,RankMathSchemaImport,
    RankMathMonitorImport,Monitor404,WorkStore,ChangeJournal,LinkAudit,LinkExtractor,LinkEditor};
if (getenv('SX54_DISPOSABLE')!=='1'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL||get_option('sx54_browser_ids')) exit(2);
global $wpdb;
wp_set_current_user(1);
require_once dirname(SEO_MAXXING_ENTRY).'/src/IndexNowAdmin.php';
require_once dirname(SEO_MAXXING_ENTRY).'/src/RankMathMonitorImport.php';
function boundary54($ok,$name) {if (!$ok) throw new RuntimeException('Limite incorreto · '.$name);}
function rejectLimit54($action,$name) {try { $action(); } catch(RuntimeException|InvalidArgumentException $e) {return;} throw new RuntimeException('Acima do limite · '.$name);}
boundary54(!get_option(IndexNow::ARCHIVE) && !get_option(AnalyzerHistory::OPTION),'base de teste limpa');
$settings=new Settings();
$an=AnalyzerHistory::class;
for ($i=1;$i<=21;++$i) {
    $an::save(['source'=>'Rank Math','date'=>$i,'kind'=>'site','checks'=>[]]);
    $dates=array_column($an::all(),'date');
    boundary54($dates===range($i,max(1,$i-19)),'janela Analyzer');
}
$an::save(['source'=>'Rank Math','date'=>2,'kind'=>'competitor','checks'=>[]]);
boundary54(count($an::all())===21,'janelas distintas');
$importer=new RankMathImport($settings);
$ids=[];
$cursor=(int)$wpdb->get_var("SELECT MAX(ID) FROM $wpdb->posts");
for ($i=1;$i<=201;++$i) {
    $id=wp_insert_post(['post_title'=>'Pág. '.$i,'post_type'=>'page','post_status'=>'draft']);
    update_post_meta($id,'rank_math_title','Ensaio '.$i);
    $ids[]=$id;
    if ($i<199) continue;
    $group=['batch'=>'post','limit'=>200,'after'=>$cursor];
    $r=$importer->process($group);
    boundary54(array_keys((array)$r['objects'])===array_slice($ids,0,200),'chaves por página');
    if ($i===199) boundary54($r['next_after']===null,'limite inferior');
    if ($i>=200) {
        boundary54($r['next_after']===$ids[199],'cursor');
        $next=$importer->process(['after'=>$r['next_after']]+$group);
        boundary54(array_keys((array)$next['objects'])===array_slice($ids,200) && $next['next_after']===null,'fim do lote');
    }
}
$r=$importer->process($group+['apply'=>1]);
$last=$importer->process(['after'=>$r['next_after'],'apply'=>1]+$group);
foreach ($ids as $i=>$id) boundary54(get_post_meta($id,Settings::META,true)['title']==='Ensaio '.($i+1),'valor importado');
foreach ([$last,$r] as $plan) ChangeJournal::rollback($plan['journal'],true);
foreach ($ids as $id) boundary54(!metadata_exists('post',$id,Settings::META),'metadado restaurado');
$class=new ReflectionClass(RankMathSchemaImport::class);
$parse=$class->getMethod('parseIds');
$obj=$class->newInstanceWithoutConstructor();
foreach ([249,250] as $n) {
    $seq=range(1,$n);
    boundary54($parse->invoke($obj,implode(',',$seq))===$seq,'IDs Schema');
}
rejectLimit54(fn()=>$parse->invoke($obj,implode(',',range(1,251))),'IDs Schema');
echo "PASS janelas do Analyzer 19/20/21, metadados 199/200/201, paginação e reversão e seleção de IDs 249/250/251\n";

$m=new Monitor404();
$m->prepareStorage(true);
update_option('rank_math_modules',['404-monitor']);
update_option('rank-math-options-general',['404_monitor_limit'=>10000,'404_monitor_mode'=>'simple','404_monitor_ignore_query_parameters'=>'on']);
$src=$wpdb->prefix.'rank_math_404_logs';
WorkStore::query("CREATE TABLE %i (id bigint PRIMARY KEY,uri varchar(255),times_accessed int,accessed datetime) ENGINE=InnoDB",$src);
$mon=new RankMathMonitorImport($m);
for ($i=1;$i<=9999;$i+=250) {
    $v=[];
    for ($j=$i;$j<min($i+250,10000);++$j) $v[]="($j,'caminho-$j?ignorar=sim',1,'2026-01-02 10:00:00')";
    WorkStore::query("INSERT INTO %i VALUES ".implode(',',$v),$src);
}
foreach ([9999,10000] as $n) {
    $result=$mon->process([]);
    boundary54($result['source_rows']===$n && $result['hits']===$n && $result['paths']===$n && !$result['skipped'],'total 404');
    $wpdb->insert($src,['id'=>$n+1,'uri'=>'outro-'.$n,'times_accessed'=>1,'accessed'=>'2026-01-02 11:00:00']);
}
rejectLimit54(fn()=>$mon->process(['apply'=>1,'replace-policy'=>'1']),'monitor 404');
boundary54(!(int)$wpdb->get_var('SELECT COUNT(*) FROM '.$m->table()),'monitor 404 sem gravações');
echo "PASS 404 com 9.999, 10.000 e 10.001 caminhos, acima do limite recusado antes de gravar\n";

$archive=[];
foreach (range(1,101) as $i) {
    $archive[]=['url'=>"https://example.org/n-$i/?parametro=removido",'status'=>200,'manual_submission'=>false,'time'=>1720000000+$i];
    if ($i>=99) boundary54(IndexNow::import($archive,false)===$i && !get_option(IndexNow::ARCHIVE),'prévia IndexNow '.$i);
}
$count=IndexNow::import($archive,true);
boundary54($count===101 && IndexNow::import($archive,true)===0,'importação única');
$admin=new IndexNowAdmin(new IndexNow($settings));
$html=[];
foreach ([1,2] as $p) {
    $_GET=['sx_indexnow_page'=>$p];
    ob_start();
    $admin->page();
    $html[$p]=ob_get_clean();
    preg_match_all('~https://example.org/n-(\d+)/~',$html[$p],$out);
    boundary54(array_map('intval',$out[1])===($p===1?range(101,2):[1]),'sequência do histórico '.$p);
    boundary54(!str_contains($html[$p],'parametro=removido'),'parâmetro omitido');
}
boundary54(str_contains($html[1],'sx_indexnow_page=2') && str_contains($html[2],'sx_indexnow_page=1'),'navegação');
$commits=array_values(array_filter(WorkStore::listing('batch'),static fn($b)=>$b['body']['kind']==='legacy-indexnow'));
boundary54(count($commits)===1,'sem registro redundante');
ChangeJournal::rollback($commits[0]['token'],true,'legacy-indexnow');
boundary54(!get_option(IndexNow::ARCHIVE),'arquivo IndexNow revertido');
echo "PASS IndexNow 99/100/101, navegação, repetição, preservação integral e reversão do arquivo\n";
