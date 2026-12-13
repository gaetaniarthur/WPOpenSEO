<?php
use Csgs\Seo\{LinkAudit,LinkExtractor,LinkExports,WorkStore};
if (getenv('SX54_DISPOSABLE')!=='1' || DB_NAME!=='sx54' || !WP_HTTP_BLOCK_EXTERNAL || wp_get_environment_type()!=='local') exit(2);
global $wpdb;
wp_set_current_user(1);
function quick54($ok,$why) {if (!$ok) throw new RuntimeException($why);}
$seed='';
foreach(range(1,1083) as $i) $seed.='<a href="https://outside.invalid/'.$i.'/">P'.$i.'</a>';
$pid=wp_insert_post(['post_title'=>'Índice mutável','post_status'=>'publish','post_content'=>$seed]);
$audit=new LinkAudit(new LinkExtractor());
$exports=new LinkExports($audit);
quick54($audit->start(),'instalar índice');
$pending=true;
try {$exports->editableCsv('',$pid,0,'external'); $pending=false;} catch (RuntimeException $e) {}
quick54($pending,'não permitir exportação parcial');
for ($i=0;$i<15 && !$audit->extracted();$i++) $audit->run();
$t=$audit->links();
$count=0;
$other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
$change=function($sql) use (&$count,$pid,$other,$t) {
    if (str_contains($sql,'SELECT e.*,p.post_title') && ++$count===2) {
        // Simulate reindexing by inserting P0 between two SELECTs in a different connection.
        quick54($other->query("UPDATE $t SET ordinal=ordinal+1 WHERE source_id=$pid ORDER BY ordinal DESC")===1083,'shift');
        quick54($other->query("INSERT INTO $t SELECT source_id,0,url,url_hash,kind,target_id,'P0',rel,link_target,status,http_code
            FROM $t WHERE source_id=$pid AND ordinal=1")===1,'insert');
    }
    return $sql;
};
add_filter('query',$change);
$f=$exports->editableCsv('',$pid,0,'external');
remove_filter('query',$change);
quick54($count===2,'duas páginas no mesmo instantâneo');
$body=[];
fgets($f);
while (($row=fgetcsv($f,0,',','"',''))!==false) $body[]=$row[4];
fclose($f);
quick54($body===array_map(static fn($i)=>'P'.$i,range(1,1083)),'sem duplicatas ou ausências');
$f=$exports->editableCsv('',$pid,0,'external');
fgets($f);
quick54(fgetcsv($f,0,',','"','')[4]==='P0','nova leitura vê a alteração');
fclose($f);
$other->close();
echo 'PASS CSV direto, 1.083 âncoras congeladas, segunda conexão insere P0, próximo arquivo atualizado sem perdas';
