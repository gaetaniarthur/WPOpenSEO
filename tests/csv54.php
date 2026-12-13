<?php
use Csgs\Seo\{EditorialCsv,Restore,Settings,WorkStore,LocalState};
if (getenv('SX54_DISPOSABLE')!=='1'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) exit(2);
wp_set_current_user(1);
function verifyCSV54($pass,$reason) {if (!$pass) throw new RuntimeException('CSV — '.$reason);}
function file54(array $rows) {
    $f=fopen('php://temp','w+b');
    foreach ($rows as $row) fputcsv($f,$row,',','"','',"\r\n");
    rewind($f);
    return $f;
}
function rejectedCSV54($action,$reason) {
    try { $action(); } catch (RuntimeException $e) {return;}
    throw new RuntimeException('CSV aceito indevidamente — '.$reason);
}
$term=wp_insert_term('Seção do teste','category')['term_id'];
$post=wp_insert_post(['post_type'=>'post','post_status'=>'publish','post_title'=>'Código de São Paulo']);
wp_set_post_categories($post,[$term]);
$before=['title'=>'=2+2','legacy_score'=>85,'focus_keyword'=>'cidade, café','description'=>'remover',
    'pillar'=>'1','reference'=>['x'=>'','nested'=>['10',0,null]]];
update_post_meta($post,Settings::META,$before);
update_term_meta($term,Settings::META,['title'=>'Categoria']);
update_user_meta(1,Settings::META,['title'=>'Autor']);
$f=fopen('php://temp','w+b');
$wanted=['title','description','focus_keyword','pillar','index','social_title','schema_default','primary_term'];
$n=EditorialCsv::export($f,['post','term','user'],$wanted);
verifyCSV54($n>=3,'lista');
verifyCSV54(fread($f,3)==="\xEF\xBB\xBF",'BOM');
$head=fgetcsv($f,0,',','"','');
$rows=[$head];
$pos=[];
while ($row=fgetcsv($f,0,',','"','')) {
    $key=$row[0].':'.$row[1];
    $pos[$key]=count($rows);
    $rows[]=$row;
}
verifyCSV54(Restore::editorial($f)['changes']===0,'sem edição');
$i=$pos['post:'.$post];
verifyCSV54($rows[$i][4]==="'=2+2",'neutralizar fórmula');
$rows[$i]=[...array_slice($rows[$i],0,4),'Título %date% & café','[remover]','','0','noindex','Social','Service',(string)$term];
$rows[$pos['term:'.$term]][4]='Categoria editada';
$rows[$pos['user:1']][4]='Autor editado';
foreach ([[1,'99'],[3,'qualquer'],[7,'2'],[8,'no'],[10,'Wrong'],[11,'999999']] as [$column,$invalid]) {
    $broken=$rows;$broken[$i][$column]=$invalid;
    rejectedCSV54(fn()=>Restore::editorial(file54($broken)),'valor inválido '.$column);
}
rejectedCSV54(fn()=>Restore::editorial(file54([...$rows,$rows[$i]])),'linha duplicada');
wp_set_current_user(0);
rejectedCSV54(fn()=>Restore::editorial(file54($rows)),'ACL');
wp_set_current_user(1);
$preview=Restore::editorial(file54($rows));
verifyCSV54($preview['changes']===3 && $preview['fields']===9 && get_post_meta($post,Settings::META,true)===$before,'prévia por coluna');
$start=Restore::apply($preview['id'],true);
Restore::worker($preview['id']);
verifyCSV54(Restore::owned($preview['id'])['status']==='done','worker');
$updated=get_post_meta($post,Settings::META,true);
verifyCSV54($updated['title']==='Título %date% & café' && $updated['pillar']==='0' && $updated['primary_term']===(string)$term
    && !isset($updated['description']) && $updated['index']==='noindex' && $updated['legacy_score']===85 &&
    $updated['focus_keyword']===$before['focus_keyword'] && $updated['reference']===$before['reference'],'preservar outros campos');
verifyCSV54(get_user_meta(1,Settings::META,true)['title']==='Autor editado' && get_term_meta($term,Settings::META,true)['title']==='Categoria editada','arquivos');
rejectedCSV54(fn()=>Restore::editorial(file54($rows)),'versão vencida');
$updated['later']='manual';
update_post_meta($post,Settings::META,$updated);
verifyCSV54(Restore::reverse($preview['id'])===3,'desfazer');
$final=get_post_meta($post,Settings::META,true);
verifyCSV54(count($final)===count($before)+1 && $final==($before+['later'=>'manual']),'três vias');
$one=fopen('php://temp','w+b');
verifyCSV54(EditorialCsv::export($one,['post'],['title'],(string)$post)===1,'seleção');
echo 'PASS CSV posts, termos, usuários, 9 campos alterados, zero, fórmula, exclusão, prévia, ACL, versão, cron e reversão sem perder edição posterior';
