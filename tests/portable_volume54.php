<?php
use Csgs\Seo\{LinkCheckArchive,LocalState,Redirects,Restore,Settings,TransferPackage,WorkStore};
if (getenv('SX54_DISPOSABLE')!=='1'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL||get_option('sx54_browser_ids')) exit(2);
global $wpdb;
wp_set_current_user(1);
function checkVolume($ok,$detail) { if (!$ok) throw new RuntimeException('Volume — '.$detail); }
require_once dirname(SEO_MAXXING_ENTRY).'/src/LinkCheckArchive.php';
LinkCheckArchive::install();
$t=$wpdb->prefix.LocalState::ROWS['archive'][0];
checkVolume(!(int)$wpdb->get_var("SELECT COUNT(*) FROM $t"),'instalação limpa');
function streamHash54($t) {
    $digest=hash_init('sha256');
    $last=$n=0;
    do {
        $rows=WorkStore::rows('SELECT * FROM %i WHERE legacy_id>%d ORDER BY legacy_id LIMIT 1000',$t,$last);
        foreach ($rows as $row) {
            hash_update($digest,WorkStore::json($row)."\n");
            ++$n;
            $last=(int)$row['legacy_id'];
        }
    } while ($rows);
    return [$n,hash_final($digest)];
}
$start=microtime(true);
for ($i=1;$i<=50001;$i+=500) {
    $values=[];
    for ($j=$i;$j<min($i+500,50002);++$j) {
        $values[]=$wpdb->prepare("(%d,%d,%s,404,'4xx',0,0,NULL)",$j,$j+5,md5('url-'.$j));
    }
    WorkStore::query("INSERT INTO $t (legacy_id,link_id,url_hash,http_code,category,blocked,safe,checked_at) VALUES ".implode(',',$values));
}
$digest=streamHash54($t);
checkVolume($digest[0]===50001,'origem');
$rules=[];
$engine=new Redirects();
for ($i=0;$i<1001;++$i) {
    $rule=$engine->validate(['match'=>'exact','source'=>'removido-'.$i,'code'=>410,'active'=>'1']);
    checkVolume(is_array($rule),'regra');
    $rules[wp_generate_uuid4()]=$rule;
}
update_option(Redirects::OPTION,$rules,false);
$items=[];
for ($i=0;$i<201;++$i) {
    $id=wp_insert_post(['post_type'=>'page','post_title'=>'Página '.$i,'post_status'=>'publish']);
    $items[$id]=['title'=>' {título} &amp; café / \\' . $i,'focus_keyword'=>'página, palavra',
        'pillar'=>$i===200?'0':'1','nested'=>[null,'',false,0,1,'&lt;ok&gt;']];
    update_post_meta($id,Settings::META,wp_slash($items[$id]));
}
$groups=['history','metadata'];
$file=fopen('php://temp/maxmemory:524288','w+b');
$key=bin2hex(random_bytes(32));
$package=new TransferPackage();
$manifest=$package->export($file,$key,$groups);
checkVolume($manifest['groups']['history']===50001 && $manifest['groups']['metadata']===201,'inventário '.json_encode($manifest['groups']));
$package->validate($file,$key);
WorkStore::query("DELETE FROM $t");
delete_option(Redirects::OPTION);
foreach($items as $id=>$expected) delete_post_meta($id,Settings::META);
$preview=(new Restore())->preview($file,$key,$groups,true);
checkVolume(($preview['changes']??0)===50203,'prévia');
$id=$preview['id'];
$done=Restore::apply($id);
checkVolume($done['next']===$preview['parts'],'partes confirmadas');
checkVolume($digest===streamHash54($t) && $rules===get_option(Redirects::OPTION),'diferença no conteúdo');
foreach($items as $pid=>$expected) checkVolume(get_post_meta($pid,Settings::META,true)===$expected,'valor restaurado '.$pid);
$repeat=(new Restore())->preview($file,$key,$groups,true);
checkVolume($repeat['changes']===0,'repetir');
checkVolume(Restore::reverse($id)===50203,'reverter');
checkVolume(!(int)$wpdb->get_var("SELECT COUNT(*) FROM $t") && !get_option(Redirects::OPTION),'retorno');
foreach($items as $pid=>$expected) checkVolume(!metadata_exists('post',$pid,Settings::META),'meta anterior ausente');
echo "PASS 50.001 registros, 1.001 regras, 201 páginas, SHA-256, 0 alterações na repetição, 50.203 operações desfeitas. ".
    $done['next']." partes · ".round(microtime(true)-$start,2)."s · ".round(memory_get_peak_usage(true)/MB_IN_BYTES)." MiB";
