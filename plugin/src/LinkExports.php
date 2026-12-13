<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Freeze once under a single InnoDB snapshot. Formatting later never consults a moving link index. */
final class LinkExports
{
    public const EVENT='csgs_seo_links_export_step';
    public const GC='csgs_seo_links_export_cleanup';
    public const COLUMNS=[
        'links'=>['source_id','ordinal','post_title','url','new_url','kind','target_id','anchor','rel','link_target','status','http_code','checked_at'],
        'posts'=>['source_id','post_title','post_type','post_modified_gmt','outgoing','external','incoming'],
    ];
    private const SIZE=1000;
    private const FORMATS=['csv','json','xls'];

    public function __construct(private readonly LinkAudit $audit)
    {
    }

    public function register(): void
    {
        add_action(self::EVENT,[$this,'worker']);
        add_action(self::GC,[self::class,'cleanup']);
        add_action('admin_init',[self::class,'ensureCleanup']);
        add_action('admin_post_sx_links_download',[self::class,'download']);
    }

    public function start(string $kind,string $format,array $columns=[],array $filters=[]): string
    {
        KeywordMaps::admin();
        if (!isset(self::COLUMNS[$kind]) || !in_array($format,self::FORMATS,true) || array_diff($columns,self::COLUMNS[$kind])) {
            throw new RuntimeException('Selecione tipo, formato e colunas compatíveis.');
        }
        if (!$this->audit->extracted()) {
            throw new RuntimeException('Aguarde a conclusão do índice editorial.');
        }
        $columns=array_values(array_unique($columns?:self::COLUMNS[$kind]));
        $status=$filters['status']??'';
        $scope=$filters['kind']??'';
        if (($status && !isset(LinkAudit::STATUSES[$status])) || !in_array($scope,['','internal','external'],true)) {
            throw new RuntimeException('Filtros desconhecidos.');
        }
        $filters=['status'=>$status,'kind'=>$scope,'source'=>absint($filters['source']??0),
            'target'=>absint($filters['target']??0),'orphans'=>!empty($filters['orphans'])];
        $id=wp_generate_uuid4();
        $data=compact('kind','format','columns','filters')+['total'=>0,'done'=>0,'parts'=>0,'next'=>0,'expires'=>time()+DAY_IN_SECONDS];
        WorkStore::put('link-export',$id,$data,'queued','',time());
        self::schedule($id);
        return $id;
    }

    public static function owned(string $id): array
    {
        KeywordMaps::admin();
        $row=WorkStore::get('link-export',$id);
        if (!$row || (int)$row['actor']!==get_current_user_id() || $row['body']['expires']<=time()) {
            throw new RuntimeException('Exportação expirada ou de outro usuário.');
        }
        return $row;
    }

    private static function schedule(string $id): void
    {
        if (!wp_next_scheduled(self::EVENT,[$id])) {
            wp_schedule_single_event(time()+2,self::EVENT,[$id]);
        }
    }

    public function worker(string $id): void
    {
        $row=WorkStore::get('link-export',$id);
        if (!$row || $row['body']['expires']<=time()) {
            return;
        }
        $old=get_current_user_id();
        try {
            wp_set_current_user((int)$row['actor']);
            $this->step($id);
        } catch (\Throwable) {
            $item=WorkStore::get('link-export',$id);
            if ($item && $item['revision']===$row['revision'] && in_array($item['status'],['queued','formatting'],true)) {
                WorkStore::save($item,$item['body'],'paused');
            }
        } finally {
            wp_set_current_user($old);
        }
    }

    private static function key(string $id,int $number): string
    {
        return $id.'.'.sprintf('%09d',$number);
    }

    private function page(array $data,?array $cursor): array
    {
        global $wpdb;
        $f=$data['filters'];
        if ($data['kind']==='links') {
            $rows=$this->audit->rows($f['status'],$f['source'],$f['target'],1,$f['kind'],$cursor,self::SIZE);
            if ($wpdb->last_error!=='') {
                throw new RuntimeException('Falha de leitura do índice.');
            }
            return array_slice($rows,0,self::SIZE);
        }
        $links=$this->audit->links();
        $having=$f['orphans']?'HAVING incoming=0':'';
        return WorkStore::rows("SELECT p.ID AS source_id,p.post_title,p.post_type,p.post_modified_gmt,
            (SELECT COUNT(*) FROM $links e WHERE e.source_id=p.ID AND kind='internal') AS outgoing,
            (SELECT COUNT(*) FROM $links e WHERE e.source_id=p.ID AND kind='external') AS external,
            (SELECT COUNT(*) FROM $links e WHERE e.target_id=p.ID) AS incoming
            FROM %i p JOIN %i d ON d.source_id=p.ID AND d.pending=0
            WHERE p.post_type IN ('post','page') AND p.post_status='publish' AND p.post_password=''
            AND p.ID<%d AND (%d=0 OR p.ID=%d) $having ORDER BY p.ID DESC LIMIT %d",
            $wpdb->posts,$this->audit->documents(),$cursor['source_id']??PHP_INT_MAX,$f['source'],$f['source'],self::SIZE);
    }

    private function begin(): void
    {
        global $wpdb;
        $tables=[$wpdb->posts,$this->audit->links(),$this->audit->documents()];
        if (ExternalLinkChecks::ready()) {
            $tables[]=ExternalLinkChecks::table();
        }
        WorkStore::install();
        WorkStore::transactional($tables);
        WorkStore::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        WorkStore::query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    }

    /** Keep the original editable CSV layout, even for a download spanning several index pages. */
    public function editableCsv(string $status,int $source,int $target,string $kind)
    {
        KeywordMaps::admin();
        if (($status!=='' && !isset(LinkAudit::STATUSES[$status])) || !in_array($kind,['','internal','external'],true)) {
            throw new RuntimeException('Confira os filtros selecionados.');
        }
        $stream=fopen('php://temp/maxmemory:1048576','w+b');
        $data=['kind'=>'links','filters'=>compact('status','source','target','kind')];
        $this->begin();
        try {
            if (!$this->audit->extracted()) {
                throw new RuntimeException('Aguarde a atualização do índice editorial.');
            }
            $pages=(function () use ($data): \Generator {
                $cursor=null;
                do {
                    $rows=$this->page($data,$cursor);
                    foreach ($rows as $row) {
                        $cursor=$row;
                        yield $row;
                    }
                } while (count($rows)===self::SIZE);
            })();
            LinkCsv::write($stream,$pages);
            WorkStore::query('COMMIT');
            rewind($stream);
            return $stream;
        } catch (\Throwable $e) {
            WorkStore::query('ROLLBACK');
            fclose($stream);
            throw $e;
        }
    }

    private function freeze(array $row): void
    {
        $data=$row['body'];
        $this->begin();
        try {
            if (!$this->audit->extracted()) {
                throw new RuntimeException('O índice está sendo reconstruído. Tente novamente.');
            }
            $cursor=null;
            $data['captured']=time();
            do {
                $rows=$this->page($data,$cursor);
                if (!$rows) {
                    break;
                }
                $last=end($rows);
                $cursor=['source_id'=>$last['source_id'],'ordinal'=>$last['ordinal']??0];
                $values=[];
                foreach ($rows as $record) {
                    $values[]=array_map(static fn($key)=>$record[$key]??'',$data['columns']);
                }
                foreach (array_chunk($values,500) as $chunk) {
                    WorkStore::put('export-chunk',self::key($row['token'],$data['parts']++),$chunk,'frozen',$row['token'],$data['expires']);
                    $data['total']+=count($chunk);
                }
            } while (count($rows)===self::SIZE);
            WorkStore::save($row,$data,'formatting',time());
            WorkStore::query('COMMIT');
        } catch (\Throwable $e) {
            WorkStore::query('ROLLBACK');
            throw $e;
        }
    }

    private static function encode(array $rows,array $data,bool $header=false): string
    {
        require_once __DIR__.'/LinkCsv.php';
        if ($data['format']==='json') {
            $out=[];
            foreach ($rows as $values) {
                $out[]=WorkStore::json(array_combine($data['columns'],$values));
            }
            return implode(",\n",$out);
        }
        if ($data['format']==='xls') {
            $tag=$header?'th':'td';
            $out='';
            foreach ($rows as $values) {
                $out.='<tr>';
                foreach ($values as $v) {
                    $out.='<'.$tag.'>'.esc_html((string)LinkCsv::spreadsheetText($v)).'</'.$tag.'>';
                }
                $out.="</tr>\n";
            }
            return $out;
        }
        $f=fopen('php://temp','w+b');
        foreach ($rows as $values) {
            if (fputcsv($f,array_map([LinkCsv::class,'spreadsheetText'],$values),',','"','',"\r\n")===false) {
                throw new RuntimeException('Falha ao preparar CSV.');
            }
        }
        rewind($f);
        $out=stream_get_contents($f);
        fclose($f);
        return $out;
    }

    private static function stream(string $id,array $data,$output=null): string
    {
        $hash=hash_init('sha256');
        $write=static function (string $bytes) use ($hash,$output):void {
            hash_update($hash,$bytes);
            if ($output && fwrite($output,$bytes)!==strlen($bytes)) {
                throw new RuntimeException('Espaço insuficiente para o download.');
            }
        };
        $write(match($data['format']) {
            'json'=>"[\n",
            'xls'=>'<!doctype html><html><head><meta charset="utf-8"></head><body><table>'.self::encode([$data['columns']],$data,true),
            'csv'=>"\xEF\xBB\xBF".self::encode([$data['columns']],$data,true),
        });
        $n=0;
        for ($i=0;$i<$data['parts'];++$i) {
            $part=WorkStore::get('export-chunk',self::key($id,$i));
            if (!$part || $part['status']!=='ready' || !hash_equals($part['body']['sha'],hash('sha256',$part['body']['data']))) {
                throw new RuntimeException('Parte da exportação indisponível ou corrompida.');
            }
            if ($data['format']==='json' && $i>0) {
                $write(",\n");
            }
            $write($part['body']['data']);
            $n+=$part['body']['count'];
        }
        if ($n!==$data['total'] || $n!==$data['done']) {
            throw new RuntimeException('O total exportado diverge do conjunto capturado.');
        }
        $write(match($data['format']) {'json'=>"\n]\n",'xls'=>'</table></body></html>',default=>''});
        return hash_final($hash);
    }

    public function step(string $id,int $max=10): array
    {
        return WorkStore::lock('file:'.$id,function () use ($id,$max):array {
            $row=self::owned($id);
            if ($row['status']==='paused') {
                WorkStore::save($row,$row['body'],isset($row['body']['captured'])?'formatting':'queued');
                $row=self::owned($id);
            }
            if ($row['status']==='queued') {
                $this->freeze($row);
            } elseif ($row['status']==='formatting') {
                $data=$row['body'];
                $stop=min($data['parts'],$data['next']+max(1,min(20,$max)));
                while ($data['next']<$stop) {
                    $part=WorkStore::get('export-chunk',self::key($id,$data['next']));
                    if (!$part || $part['status']!=='frozen') {
                        throw new RuntimeException('Parte inconsistente.');
                    }
                    $bytes=self::encode($part['body'],$data);
                    $count=count($part['body']);
                    $data['done']+=$count;
                    ++$data['next'];
                    WorkStore::query('START TRANSACTION');
                    try {
                        WorkStore::save($part,['data'=>$bytes,'sha'=>hash('sha256',$bytes),'count'=>$count],'ready',$data['expires']);
                        WorkStore::save($row,$data,'formatting',time());
                        WorkStore::query('COMMIT');
                    } catch (\Throwable $error) {
                        WorkStore::query('ROLLBACK');
                        throw $error;
                    }
                    $row=self::owned($id);
                }
                if ($data['next']===$data['parts']) {
                    $data['sha']=self::stream($id,$data);
                    WorkStore::save($row,$data,'ready',$data['expires']);
                }
            }
            $row=self::owned($id);
            if ($row['status']==='ready') {
                wp_clear_scheduled_hook(self::EVENT,[$id]);
            } elseif (in_array($row['status'],['queued','formatting'],true)) {
                self::schedule($id);
            }
            return $row;
        });
    }

    public static function file(string $id): array
    {
        $row=self::owned($id);
        if ($row['status']!=='ready') {
            throw new RuntimeException('Aguarde o fim da exportação.');
        }
        $f=fopen('php://temp/maxmemory:2097152','w+b');
        if (!hash_equals($row['body']['sha'],self::stream($id,$row['body'],$f))) {
            throw new RuntimeException('Conteúdo inconsistente.');
        }
        rewind($f);
        return [$f,$row['body']['format']];
    }

    public static function download(): void
    {
        $id=sanitize_text_field(wp_unslash($_POST['id']??''));
        check_admin_referer('sx_download_'.$id);
        try {
            [$f,$format]=self::file($id);
        } catch (\Throwable) {
            wp_die('Arquivo indisponível.', '', ['response'=>403]);
        }
        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="seo-maxxing-'.gmdate('Ymd-His').'.'.$format.'"');
        fpassthru($f);
        exit;
    }

    public static function cancel(string $id): void
    {
        self::owned($id);
        self::remove($id);
    }

    private static function remove(string $id): void
    {
        WorkStore::lock('file:'.$id,static function () use ($id):void {
            WorkStore::removeChildren('export-chunk',$id);
            WorkStore::remove('link-export',$id);
            wp_clear_scheduled_hook(self::EVENT,[$id]);
        });
    }

    public static function ensureCleanup(): void
    {
        if (WorkStore::ready() && !wp_next_scheduled(self::GC)) {
            wp_schedule_event(time()+3600,'hourly',self::GC);
        }
    }

    public static function cleanup(): void
    {
        if (!WorkStore::ready()) {
            return;
        }
        foreach (WorkStore::rows("SELECT token FROM %i WHERE kind='link-export' AND created<=%d LIMIT 100",
            WorkStore::table(),time()-DAY_IN_SECONDS) as $row) {
            self::remove($row['token']);
        }
        $table=WorkStore::table();
        $now=time();
        WorkStore::query("DELETE FROM %i WHERE kind IN ('trends','psi-shot','report-window') AND due>0 AND due<%d LIMIT 1000",$table,$now);
        foreach (WorkStore::rows("SELECT token FROM %i WHERE kind='restore' AND status='preview' AND due<%d LIMIT 100",
            $table,$now) as $row) {
            // Claim only a still-expired preview. A concurrent confirmation must retain every pending part.
            if (WorkStore::query("DELETE FROM %i WHERE kind='restore' AND token=%s AND status='preview' AND due<%d",
                $table,$row['token'],$now)===1) {
                WorkStore::removeChildren('restore-items',$row['token']);
            }
        }
        WorkStore::query("DELETE FROM %i WHERE kind='restore-items' AND due<%d AND parent_id NOT IN
            (SELECT token FROM (SELECT token FROM %i WHERE kind='restore') AS plans) LIMIT 500",$table,$now-3600,$table);
    }
}
