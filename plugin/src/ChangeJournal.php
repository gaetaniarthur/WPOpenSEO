<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** A batch, its before images, and its completion marker live in the same transaction. */
final class ChangeJournal
{
    private static ?self $current = null;
    private array $watched = [];
    private array $operations = [];
    private array $refs = [];
    private array $tables = [];

    private function __construct(private readonly string $id, private readonly string $kind)
    {
    }

    public static function active(): bool
    {
        return self::$current !== null;
    }

    public static function batch(string $kind, array $tables, callable $action, ?string $id=null): array
    {
        if (self::$current) {
            throw new RuntimeException('O lote anterior ainda está em execução.');
        }
        WorkStore::install();
        WorkStore::transactional($tables);
        $id ??= wp_generate_uuid4();
        if (!wp_is_uuid($id,4)) {
            throw new RuntimeException('Lote inválido.');
        }
        return WorkStore::lock('journal', static function () use ($kind,$tables,$id,$action): array {
            if (WorkStore::get('batch',$id)) {
                throw new RuntimeException('O lote já foi processado.');
            }
            $journal=new self($id,$kind);
            $journal->tables=$tables;
            WorkStore::query('START TRANSACTION');
            self::$current=$journal;
            $commit=false;
            try {
                $result=$action($journal);
                foreach ($journal->watched as [$ref,$before]) {
                    $journal->record($ref,$before,LocalState::read($ref,true));
                }
                if ($journal->operations) {
                    $journal->persist();
                    $result['journal']=$id;
                }
                WorkStore::query('COMMIT');
                $commit=true;
            } finally {
                self::$current=null;
                if (!$commit) {
                    WorkStore::query('ROLLBACK');
                }
                LocalState::purge($journal->refs);
                if (!$commit) {
                    do_action('csgs_seo/sitemap/after_batch');
                }
            }
            if ($journal->operations) {
                LocalState::refresh($journal->refs);
            }
            return $result;
        },3);
    }

    /** Observe the WP API write while retaining the database's original state. */
    public static function watch(array $ref, ?array $expected=null): void
    {
        $journal=self::$current;
        if (!$journal) {
            return;
        }
        $key=WorkStore::json($ref);
        if (isset($journal->watched[$key])) {
            return;
        }
        $before=LocalState::read($ref,true);
        $journal->refs[$key]=$ref;
        if ($expected!==null && $expected!==$before) {
            throw new RuntimeException('O objeto foi alterado desde a prévia. Gere outra prévia.');
        }
        $journal->watched[$key]=[$ref,$before];
    }

    /** Only for IDs allocated by wp_insert_post during this transaction. */
    public static function createdModel(int $id): void
    {
        $journal=self::$current;
        if (!$journal || $journal->kind!=='schema' || $id<=0) {
            throw new RuntimeException('Modelo criado fora do lote de importação.');
        }
        foreach ([['model',$id],['post',$id,Schema::META],['post',$id,LegacySchema::META]] as $ref) {
            $key=WorkStore::json($ref);
            if (isset($journal->watched[$key])) {
                throw new RuntimeException('Modelo duplicado no lote.');
            }
            $journal->refs[$key]=$ref;
            $journal->watched[$key]=[$ref,[]];
        }
    }

    public function record(array $ref, array $before, array $after): void
    {
        if ($before===$after) {
            return;
        }
        $key=WorkStore::json($ref);
        if (!in_array(LocalState::table($ref),$this->tables,true) || isset($this->operations[$key])) {
            throw new RuntimeException('Objeto fora do plano ou duplicado no lote.');
        }
        $this->refs[$key]=$ref;
        $this->operations[$key]=[$ref,$before,$after];
    }

    public function replace(array $ref, array $before, array $after): void
    {
        if (LocalState::read($ref,true)!==$before) {
            throw new RuntimeException('O destino mudou. A aplicação foi interrompida para preservar edições recentes.');
        }
        if ($before!==$after) {
            $this->record($ref,$before,$after);
            LocalState::write($ref,$before,$after);
        }
    }

    /** Historical CLI imports own only the difference written to their explicitly listed tables. */
    public static function capture(string $kind,array $names,callable $write): array
    {
        global $wpdb;
        $tables=array_map(static fn($name)=>$wpdb->prefix.LocalState::ROWS[$name][0],$names);
        return self::batch($kind,$tables,static function (self $journal) use ($names,$write):array {
            $before=[];
            foreach ($names as $name) {
                $before[$name]=self::window($name);
            }
            $result=$write();
            foreach ($names as $name) {
                $journal->changes($name,$before[$name]);
            }
            return $result;
        });
    }

    /** Monitor imports can evict old rows. Journal the entire window under the same range lock. */
    public static function window(string $name): array
    {
        global $wpdb;
        $table=$wpdb->prefix.LocalState::ROWS[$name][0];
        $rows=WorkStore::rows('SELECT * FROM %i FOR UPDATE',$table);
        $window=[];
        foreach ($rows as $row) {
            $r=LocalState::ref($name,$row);
            $window[WorkStore::json($r)]=[$r,[$row]];
        }
        return $window;
    }

    public function changes(string $name, array $before): void
    {
        $after=self::window($name);
        foreach ($before+$after as $key=>[$ref]) {
            $this->record($ref,$before[$key][1]??[],$after[$key][1]??[]);
        }
    }

    private function persist(): void
    {
        $hash=hash_init('sha256');
        $count=$bytes=$number=0;
        $part=[];
        $size=0;
        foreach ($this->operations as $op) {
            $line=WorkStore::json($op);
            hash_update($hash,$line."\n");
            $bytes+=strlen($line)+1;
            ++$count;
            $part[]=$op;
            $size+=strlen($line);
            if ($op[0][0]==='row' && $op[0][1]==='errors' && $op[2] && !$op[1]) {
                $key=$op[0][2]['path_hash'];
                WorkStore::put('first404',$key.':'.$this->id,[], 'watch',$this->id);
            }
            if (count($part)>=100 || $size>=512000) {
                WorkStore::put('operation',$this->id.':'.sprintf('%07d',$number++),$part,'locked',$this->id);
                $part=[];
                $size=0;
            }
        }
        if ($part) {
            WorkStore::put('operation',$this->id.':'.sprintf('%07d',$number++),$part,'locked',$this->id);
        }
        WorkStore::put('batch',$this->id,['kind'=>$this->kind,'count'=>$count,'bytes'=>$bytes,'parts'=>$number,
            'sha256'=>hash_final($hash),'version'=>1,'site'=>get_current_blog_id()],'applied');
    }

    public static function after404(string $hash,string $date): void
    {
        if (!WorkStore::ready()) {
            return;
        }
        // Only the first hit after each imported row matters for an exact rollback.
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE %i SET due=%d WHERE kind='first404' AND token LIKE %s AND due=0",
            WorkStore::table(),strtotime($date.' UTC'),$wpdb->esc_like($hash.':').'%'));
    }

    public static function operations(array $batch): \Generator
    {
        $hash=hash_init('sha256');
        $count=0;
        for ($i=0;$i<$batch['body']['parts'];$i++) {
            $part=WorkStore::get('operation',$batch['token'].':'.sprintf('%07d',$i));
            if (!$part) {
                throw new RuntimeException('A cópia do lote está incompleta.');
            }
            foreach ($part['body'] as $op) {
                hash_update($hash,WorkStore::json($op)."\n");
                $count++;
                yield $op;
            }
        }
        if ($count!==$batch['body']['count'] || !hash_equals($batch['body']['sha256'],hash_final($hash))) {
            throw new RuntimeException('O conteúdo do lote não confere com o registro original.');
        }
    }

    /** Three-way merge. Lists are atomic. Only changed leaves of dictionaries are owned by this batch. */
    private static function inverse(array $before,array $after,array $now): array
    {
        if ($before===$after) {
            return $now;
        }
        if ($now===$after) {
            return $before;
        }
        if (isset($now[0]) && is_array($now[0]) && !array_is_list($now[0])
            && isset($after[0]) && is_array($after[0]) && !array_is_list($after[0])
            && (!$before || (is_array($before[0]) && (!$before[0] || !array_is_list($before[0]))))) {
            $merged=$now[0];
            $prior=$before[0]??[];
            foreach (array_keys($prior+$after[0]) as $key) {
                $item=self::inverse(array_key_exists($key,$prior)?[$prior[$key]]:[],
                    array_key_exists($key,$after[0])?[$after[0][$key]]:[],
                    array_key_exists($key,$merged)?[$merged[$key]]:[]);
                if ($item) {
                    $merged[$key]=$item[0];
                } else {
                    unset($merged[$key]);
                }
            }
            return $merged || $before ? [$merged] : [];
        }
        throw new RuntimeException('Um campo deste lote foi editado depois. Desfaça primeiro a operação dependente ou revise o conflito.');
    }

    private static function revertHits(string $batch, array $before, array $after, array $now): array
    {
        if ($now===$after || !$after || !$now || (int)$now[0]['hits']<=(int)$after[0]['hits']) {
            return self::inverse($before,$after,$now);
        }
        $row=$now[0];
        $row['hits']=(string)((int)$row['hits']-(int)$after[0]['hits']+(int)($before[0]['hits']??0));
        if (!empty($row['path_hash'])) {
            if ($before) {
                $row['first_seen']=$before[0]['first_seen'];
            } else {
                $first=WorkStore::get('first404',$row['path_hash'].':'.$batch);
                if (empty($first['due'])) {
                    throw new RuntimeException('Há acessos posteriores sem data inicial confirmada. Revise o monitor.');
                }
                $row['first_seen']=gmdate('Y-m-d H:i:s',(int)$first['due']);
            }
        }
        return [$row];
    }

    public static function rollback(string $id, bool $apply=false, ?string $only=null): array
    {
        $batch=WorkStore::get('batch',$id);
        if (!$batch || $batch['status']!=='applied' || ($only!==null && $only!==$batch['body']['kind'])) {
            throw new RuntimeException('Lote indisponível para reversão.');
        }
        $changes=[];
        $tables=[];
        foreach (self::operations($batch) as [$r,$before,$after]) {
            $now=LocalState::read($r);
            // Journal entries predating the optional error column still own the original row.
            if ($r[0]==='row' && $r[1]==='archive' && array_key_exists('last_error_message',$now[0]??[])) {
                if ($before) $before[0]+=['last_error_message'=>null];
                if ($after) $after[0]+=['last_error_message'=>null];
            }
            $target=$r[0]==='row' && in_array($r[1],['errors','hits'],true)
                ? self::revertHits($id,$before,$after,$now) : self::inverse($before,$after,$now);
            $changes[]=[$r,$now,$target];
            $tables[]=LocalState::table($r);
        }
        $report=['batch'=>$id,'changes'=>count($changes),'_fingerprint'=>hash('sha256',WorkStore::json($changes))];
        if (!$apply) {
            return $report;
        }
        return self::batch('undo',array_unique($tables),static function (self $new) use ($changes,$batch,$report,$id): array {
            foreach (array_reverse($changes) as [$r,$now,$target]) {
                $new->replace($r,$now,$target);
            }
            WorkStore::save($batch,$batch['body'],'undone');
            WorkStore::removeChildren('first404',$id);
            return $report+['rolled_back'=>true];
        });
    }

    public static function forget(string $id): void
    {
        WorkStore::lock('journal', static function () use ($id):void {
            $batch=WorkStore::get('batch',$id);
            if (!$batch || $batch['status']!=='undone') {
                throw new RuntimeException('Somente lotes já revertidos podem ser excluídos.');
            }
            WorkStore::query('START TRANSACTION');
            try {
                WorkStore::removeChildren('operation',$id);
                WorkStore::removeChildren('first404',$id);
                WorkStore::remove('batch',$id);
                WorkStore::query('COMMIT');
            } catch (\Throwable $error) {
                WorkStore::query('ROLLBACK');
                throw $error;
            }
        });
    }
}
