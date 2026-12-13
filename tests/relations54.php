<?php
use Csgs\Seo\{Settings,Metadata,Schema,SchemaBlocks,LegacySchema,PageSchema,LocalLocations,RankMathSchemaImport,
    Redirects,RankMathRedirectImport,Monitor404,RankMathMonitorImport,ChangeJournal,WorkStore,LocalState};
if (getenv('SX54_DISPOSABLE')!=='1'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) exit(2);
wp_set_current_user(1);
global $wpdb;
require_once dirname(SEO_MAXXING_ENTRY).'/src/RankMathMonitorImport.php';
function ar54($yes,$reason){ if (!$yes) throw new RuntimeException('Relations — '.$reason); }
function fail54(callable $fn){ try {$fn();} catch(RuntimeException) {return;} throw new Exception('Expected failure'); }
$settings=new Settings();
$mt=new Metadata($settings);
$loc=new LocalLocations($settings);
$schema=new Schema(new LegacySchema($mt,$settings),new PageSchema($mt,$settings),$loc,$settings,$mt,new SchemaBlocks());
$importer=new RankMathSchemaImport($schema);
$page=wp_insert_post(['post_title'=>'Modelo editável','post_type'=>'page','post_status'=>'publish','post_content'=>'[rank_math_rich_snippet id="demo-54"]']);
$meta=add_post_meta($page,'rank_math_schema_Service',['@type'=>'Service','@id'=>'%url%#teste','name'=>'Código original',
    'serviceType'=>'Serviço de teste','offers'=>['@type'=>'Offer','price'=>0,'priceCurrency'=>'BRL']]);
add_post_meta($page,'rank_math_shortcode_schema_demo-54',$meta);
$f=['ids'=>(string)$page];
$pre=$importer->process($f);
ar54(!$pre['blocked'] && !empty($pre['items']),'prévia do modelo');
$bad=static fn($ok,$object,$key)=>$key===Schema::META?false:$ok;
add_filter('add_post_metadata',$bad,10,3);
fail54(fn()=>$importer->process($f+['apply'=>true]));
remove_filter('add_post_metadata',$bad,10);
ar54(!(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type=%s",Schema::MODEL)),'sem modelo parcial');
$done=$importer->process($f+['apply'=>true]);
$id=$done['items'][0]['destination_id'];
ar54($id>0 && get_post_status($id)==='publish' && ChangeJournal::rollback($done['journal'])['changes']===3,'cópia do modelo e metadados');
$redo=$importer->process(['rollback'=>$done['batch'],'apply'=>true]);
ar54(get_post_status($id)==='draft' && isset($redo['journal']),'reversão nativa');
ChangeJournal::rollback($redo['journal'],true);
ar54(get_post_status($id)==='publish' && get_post_meta($id,LegacySchema::META,true)['state']==='active','desfazer reversão nativa');
ChangeJournal::rollback($done['journal'],true);
ar54(!get_post($id) && !get_post_meta($id,Schema::META,true) && get_post($page),'retorno ao estado inicial');
echo "PASS Schema, falha em modelo, reversão nativa, reversão da reversão e retorno exato\n";

$redirect=new RankMathRedirectImport(new Redirects());
function rulesCSV54($n) {
    $f=fopen('php://temp','w+b');
    fwrite($f,"id,source,matching,destination,type,status\n");
    for($i=1;$i<=$n;++$i) fwrite($f,($i+100).",desativada-".$i.",exact,,410,active\n");
    rewind($f);
    return $f;
}
foreach ([999,1000] as $n) {
    $preview=$redirect->process([],rulesCSV54($n))['preview'];
    ar54(count($preview['new'])===$n && !(array)$preview['issues'],'limite CSV '.$n);
}
fail54(fn()=>$redirect->process([],rulesCSV54(1001)));
$added=$redirect->process(['apply'=>true],rulesCSV54(8));
ar54(($added['result']['applied']??0)===8 && isset($added['journal']),'lote de regras');
$undo=$redirect->process(['rollback'=>$added['result']['batch'],'apply'=>true]);
ar54(!get_option(Redirects::OPTION) && isset($undo['journal']),'rollback do importador');
ChangeJournal::rollback($undo['journal'],true);
ar54(count(get_option(Redirects::OPTION))===8,'restauração de regras');
ChangeJournal::rollback($added['journal'],true);
ar54(get_option(Redirects::OPTION,null)===null,'restauração da ausência anterior');
echo "PASS limites 999, 1.000, 1.001 regras, restauração do lote 410 e retorno exato\n";

$m=new Monitor404();
$m->prepareStorage(true);
update_option('rank_math_modules',['404-monitor']);
update_option('rank-math-options-general',['404_monitor_limit'=>100,'404_monitor_mode'=>'simple','404_monitor_ignore_query_parameters'=>'on']);
$source=$wpdb->prefix.'rank_math_404_logs';
WorkStore::query("CREATE TABLE $source (id bigint PRIMARY KEY,uri varchar(255),times_accessed int,accessed datetime) ENGINE=InnoDB");
for($i=0;$i<34;$i++) $wpdb->insert($source,['id'=>$i+1,'uri'=>'rota-'.$i.'?omitido=sim','times_accessed'=>$i<14?2:1,'accessed'=>'2026-11-11 08:00:00']);
$monitor=new RankMathMonitorImport($m);
$done=$monitor->process(['apply'=>true,'replace-policy'=>'1']);
$table=$m->table();
ar54((int)$wpdb->get_var("SELECT COUNT(*) FROM $table")===34 && (int)$wpdb->get_var("SELECT SUM(hits) FROM $table")===48,'34/48');
ar54(!$monitor->process(['replace-policy'=>'1'])['hits'],'reimportação sem duplicação');
ChangeJournal::rollback($done['journal'],true);
ar54(!(int)$wpdb->get_var("SELECT COUNT(*) FROM $table") && $monitor->process(['replace-policy'=>'1'])['hits']===48,'retorno do monitor');
echo "PASS monitor 404 com 34 caminhos e 48 ocorrências, nova passagem e desfazer";
