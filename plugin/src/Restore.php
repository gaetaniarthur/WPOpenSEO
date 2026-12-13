<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Only privileged operators can prepare a plan. The worker rechecks actor, expiry and every before image. */
final class Restore
{
    public const EVENT='csgs_seo_restore_part';
    private array $columns=[];
    private int $nextTerm=0;
    private bool $same=false;

    public static function authorize(): void
    {
        if (!current_user_can('manage_options') || (is_multisite() && !is_super_admin())) {
            throw new RuntimeException('Acesso restrito à administração deste site.');
        }
    }

    private function table(string $name): array
    {
        global $wpdb;
        if (!isset($this->columns[$name])) {
            require_once __DIR__.'/LinkCheckArchive.php';
            match ($name) {
                'terms'=>RankTracker::table(),
                'gsc','inspection'=>SearchConsoleStore::install(),
                'ga4'=>AnalyticsStore::install(),
                'checks'=>(new ExternalLinkChecks())->prepare(),
                'archive'=>LinkCheckArchive::install(),
                'errors'=>(new Monitor404())->prepareStorage(true),
                'hits'=>RedirectHits::prepare(),
                'speed','reports'=>ServiceStore::install(),
                default=>throw new RuntimeException('Histórico incompatível.'),
            };
            $table=$wpdb->prefix.LocalState::ROWS[$name][0];
            $this->columns[$name]=array_column(WorkStore::rows('SHOW COLUMNS FROM %i',$table),'Field');
            if ($name==='terms') {
                $this->nextTerm=(int)WorkStore::rows('SELECT COALESCE(MAX(id),0)+1 AS n FROM %i',$table)[0]['n'];
            }
        }
        return $this->columns[$name];
    }

    private function row(array $ref,array $value,array $before): array
    {
        $name=$ref[1];
        $cols=$this->table($name);
        if (array_diff(array_keys($value),$cols) || LocalState::ref($name,$value)!==$ref) {
            throw new RuntimeException('Colunas ou identidade de registro incorretas.');
        }
        if ($name==='terms') {
            if (hash('sha256',mb_strtolower($value['term']))!==$value['digest']) {
                throw new RuntimeException('Assinatura de termo inválida.');
            }
            $value['id']=$before[0]['id']??(string)$this->nextTerm++;
        }
        if ($name==='archive' && !array_key_exists('last_error_message',$value)) {
            $value['last_error_message']=$before[0]['last_error_message']??null;
        }
        if (!$this->same && $name==='archive' && $before && $value!==$before[0]) {
            throw new RuntimeException('O ID de verificação legado já identifica outra observação neste site. Revise o histórico.');
        }
        $data=[];
        foreach ($cols as $field) {
            if ($name==='errors' && in_array($field,['query_string','referer_origin','user_agent'],true)) {
                $data[$field]=$before[0][$field]??'';
                continue;
            }
            if (!array_key_exists($field,$value) || (!is_string($value[$field]) && $value[$field]!==null)) {
                throw new RuntimeException('Registro incompleto ou com tipo incorreto.');
            }
            if (in_array($field,['hits','sessions','users','clicks','views','impressions','attempts'],true)
                && $value[$field]!==null && !ctype_digit($value[$field])) {
                throw new RuntimeException('Contagem inválida.');
            }
            $data[$field]=$value[$field];
        }
        return $data;
    }

    private function safe(array $r,mixed $v,array $before): mixed
    {
        if ($r[0]==='row') {
            return $this->row($r,$v,$before);
        }
        if ($r[0]==='model') {
            if (!is_array($v) || array_keys($v)!==['post_title','post_status','post_name','menu_order']
                || !in_array($v['post_status'],['publish','private','pending','draft'],true)
                || !is_string($v['post_title']) || wp_strip_all_tags($v['post_title'])!==$v['post_title']
                || !is_string($v['post_name']) || strlen($v['post_name'])>200 || !preg_match('/^-?\d+$/D',$v['menu_order'])) {
                throw new RuntimeException('Modelo de Schema inválido.');
            }
            return $v;
        }
        if ($r[0]!=='option') {
            if ($r[2]===AutoLinks::DISABLED) {
                if (!in_array($v,['0','1',''],true)) {
                    throw new RuntimeException('Preferência individual inválida.');
                }
            } elseif (!is_array($v) || $r[2]==='_csgs_seo_calculated_score') {
                throw new RuntimeException('Metadado inválido ou derivado.');
            }
            if ($r[2]===Schema::META && $v) {
                $type=$v['type']??'';
                if (!isset(Schema::TYPES[$type]) && !in_array($type,['custom_graph','legacy_graph'],true)) {
                    throw new RuntimeException('Tipo de Schema inválido.');
                }
                if (in_array($type,['legacy_graph','custom_graph'],true)) {
                    LegacySchema::graph($v['graph']??[]);
                }
                if (isset($v['rules'])) {
                    LegacySchema::conditions($v['rules']);
                }
            }
            return $v;
        }
        $name=$r[1];
        $old=$before[0]??[];
        if ($name===SearchConsole::AUTO) {
            return '0';
        }
        if (in_array($name,[SearchConsole::SITE,Redirects::AUTO_SLUG,Redirects::FALLBACK],true)) {
            if (!is_string($v)) {
                throw new RuntimeException('Parâmetro inválido.');
            }
            return $v;
        }
        if (!is_array($v) && !($name==='csgs_rank_focus' && is_string($v))) {
            throw new RuntimeException('Formato de configuração inválido em '.$name.'.');
        }
        if ($name===Settings::OPTION) {
            $v['verification']=$old['verification']??[];
        }
        if ($name===Redirects::OPTION) {
            foreach ($v as $rule) {
                if (!is_array($rule) || !isset($rule['active'],$rule['code']) || !isset(Redirects::CODES[$rule['code']])) {
                    throw new RuntimeException('Regra de redirecionamento inválida.');
                }
            }
            $error=(new Redirects())->checkRules($v,array_keys($v));
            if ($error) {
                throw new RuntimeException($error->get_error_message());
            }
        }
        if (in_array($name,[IndexNow::OPTION,AnalyticsTag::OPTION,'csgs_seo_reports','csgs_seo_pagespeed','csgs_seo_trends'],true)) {
            $v['enabled']=false;
            foreach (['key','recipients','sender_email'] as $field) {
                if (isset($old[$field])) {
                    $v[$field]=$old[$field];
                }
            }
        }
        if ($name===KeywordMaps::OPTION) {
            foreach ($v as $id=>$raw) {
                if (!is_array($raw) || !wp_is_uuid($id,4) || ($raw['id']??null)!==$id ||
                    !is_int($raw['version']??null) || $raw['version']<1 || !is_string($raw['origin']??null)) {
                    throw new RuntimeException('Identidade ou versão de mapa inválida.');
                }
                $rule=KeywordMaps::normalize($raw,$raw);
                $rule['version']=$raw['version'];
                if ($rule['mode']==='save') {
                    $rule['enabled']=false;
                }
                $v[$id]=$rule;
            }
        }
        if ($name===Analytics::CONFIG) {
            $v['auto']=false;
        }
        if (str_starts_with($name,'csgs_ga4_state_') && isset($old['job'])) {
            throw new RuntimeException('Aguarde a coleta ativa do Analytics antes de restaurar.');
        }
        return $v;
    }

    private static function fill(mixed $now,mixed $next): mixed
    {
        if (!is_array($now) || !is_array($next) || array_is_list($now) && $now || array_is_list($next) && $next) {
            return $now;
        }
        foreach ($next as $field=>$value) {
            $now[$field]=array_key_exists($field,$now)?self::fill($now[$field],$value):$value;
        }
        return $now;
    }

    private static function chunkKey(string $id,int $n): string
    {
        return $id.'.'.sprintf('%08d',$n);
    }

    /** Staged as the same resumable private operations used for full backups. */
    public static function editorial($file): array
    {
        self::authorize();
        WorkStore::install();
        $id=wp_generate_uuid4();
        $expires=time()+3600;
        $parts=0;
        $totals=['new'=>0,'identical'=>0,'different'=>0,'ignored'=>0,'changes'=>0];
        $tables=$plan=$samples=$destinations=[];
        $bytes=$fields=0;
        $flush=static function () use (&$parts,&$plan,&$bytes,$id,$expires):void {
            if ($plan) {
                WorkStore::put('restore-items',self::chunkKey($id,$parts++),$plan,'locked',$id,$expires);
                $plan=[];
                $bytes=0;
            }
        };
        try {
            foreach (EditorialCsv::edits($file) as [$ref,$before,$after,$diff]) {
                if (!$diff || $after===$before) {
                    ++$totals['identical'];
                    continue;
                }
                ++$totals[$before?'different':'new'];
                ++$totals['changes'];
                $name=$ref[0].':'.$ref[1];
                $destinations[$name]=EditorialCsv::check($ref[0],$ref[1]);
                $fields+=count($diff);
                if (count($samples)<50) {
                    $samples[$name]=$diff;
                }
                $op=[$ref,$before,$after];
                $bytes+=strlen(WorkStore::json($op));
                $plan[]=$op;
                $tables[LocalState::table($ref)]=true;
                if (count($plan)>=100 || $bytes>=512000) {
                    $flush();
                }
            }
            $flush();
            WorkStore::transactional(array_keys($tables));
            $data=['origin'=>'CSV editorial','source'=>TransferPackage::site(),'totals'=>['metadata'=>$totals],
                'fields'=>$fields,'csv'=>true,'destinations'=>$destinations,'omitted'=>[],'map'=>[],
                'changes'=>$totals['changes'],'parts'=>$parts,'next'=>0,'batches'=>[],'exact'=>true,'expires'=>$expires,
                'regenerate'=>['calculated_score','sitemap','link_index'],'site'=>TransferPackage::site()];
            WorkStore::put('restore',$id,$data,$parts?'preview':'done','',$expires);
            return ['id'=>$id,'samples'=>$samples]+$data;
        } catch (\Throwable $error) {
            WorkStore::removeChildren('restore-items',$id);
            throw $error;
        }
    }

    public function preview($file,string $key,array $groups,bool $exact=false,array $manual=[]): array
    {
        self::authorize();
        $package=new TransferPackage();
        $groups=TransferPackage::groups($groups);
        $head=$package->validate($file,$key,$groups);
        if (array_diff($groups,array_keys($head['groups']))) {
            throw new RuntimeException('Um grupo ou dependência selecionado não consta no arquivo.');
        }
        WorkStore::install();
        $this->same=hash_equals(TransferPackage::site(),$head['site']);
        $map=new TransferMap($head['origin'],$this->same,$manual);
        $map->resolve($head['identities']);
        if ($map->missing) {
            return ['missing'=>$map->missing,'origin'=>$head['origin']];
        }
        $destinations=[];
        foreach ($map->resolved as $source=>$target) {
            if ($target) {
                $kind=explode(':',$source)[0];
                $destinations[$kind.':'.$target]=TransferMap::identity($kind,$target);
            }
        }
        $id=wp_generate_uuid4();
        $totals=array_fill_keys($groups,['new'=>0,'identical'=>0,'different'=>0,'ignored'=>0,'changes'=>0]);
        $parts=0;
        $changed=0;
        $tables=[];
        $expires=time()+3600;
        $seenModels=[];
        $plan=[];
        $flush=static function () use (&$parts,&$plan,$id,$expires):void {
            if (!$plan) {
                return;
            }
            WorkStore::put('restore-items',self::chunkKey($id,$parts++),$plan,'locked',$id,$expires);
            $plan=[];
        };
        try {
            foreach ($head['parts'] as $info) {
                $rows=json_decode(fgets($file),true,100,JSON_THROW_ON_ERROR);
                $group=$info['group'];
                if (!isset($totals[$group])) {
                    continue;
                }
                foreach ($rows as [$source,$raw]) {
                    $map->references=[];
                    try {
                        [$r,$translated]=TransferPackage::translate($map,$source,$raw);
                    } catch (TransferExcluded) {
                        $totals[$group]['ignored']++;
                        continue;
                    }
                    if ($r[0]==='row') {
                        $this->table($r[1]);
                    }
                    if ($r[0]==='post' && in_array($r[2],[LegacySchema::META,Schema::META],true) && !isset($seenModels[$r[1]])) {
                        throw new RuntimeException('Metadado de modelo sem o modelo correspondente.');
                    }
                    if ($r[0]==='post' && $r[2]===LegacySchema::META) {
                        $translated=$map->snapshot($r[1],$translated);
                    }
                    $before=LocalState::read($r);
                    $val=$this->safe($r,$translated,$before);
                    $totals[$group][!$before?'new':($before===[$val]?'identical':'different')]++;
                    if (!$exact && $before) {
                        if ($r[0]==='option' && in_array($r[1],[KeywordMaps::OPTION,Redirects::OPTION],true)) {
                            // A rule with the same ID is indivisible. Keep local settings and check the resulting set.
                            $val=$before[0]+$val;
                            if ($r[1]===Redirects::OPTION) {
                                $val=$this->safe($r,$val,$before);
                            }
                        } else {
                            $val=$r[0]==='row' || $r[0]==='model' ? $before[0] : self::fill($before[0],$val);
                        }
                    }
                    if ($r[0]==='model') {
                        $seenModels[$r[1]]=[$raw['post_title'],$translated['post_title'],$val['post_title']];
                    }
                    if ($r[0]==='post' && $r[2]===Schema::META && $translated===$val
                        && $seenModels[$r[1]][1]===$seenModels[$r[1]][2]) {
                        $map->version($r[1],$raw,$val,$seenModels[$r[1]]);
                    }
                    if ($before!==[$val]) {
                        $plan[]=[$r,$before,[$val],array_keys($map->references)];
                        $tables[LocalState::table($r)]=true;
                        $totals[$group]['changes']++;
                        $changed++;
                    }
                }
                $flush();
            }
            WorkStore::transactional(array_keys($tables));
            $data=['origin'=>$head['origin'],'source'=>$head['site'],'totals'=>$totals,'omitted'=>$head['omitted'],
                'regenerate'=>$head['regenerate'],'map'=>$map->resolved,'destinations'=>$destinations,'changes'=>$changed,'parts'=>$parts,'next'=>0,
                'batches'=>[],'exact'=>$exact,'expires'=>$expires,'site'=>TransferPackage::site()];
            WorkStore::put('restore',$id,$data,$changed?'preview':'done','',$expires);
            return ['id'=>$id]+$data;
        } catch (\Throwable $error) {
            WorkStore::removeChildren('restore-items',$id);
            throw $error;
        }
    }

    public static function owned(string $id): array
    {
        self::authorize();
        $plan=WorkStore::get('restore',$id);
        if (!$plan || (int)$plan['actor']!==get_current_user_id() || $plan['body']['site']!==TransferPackage::site()) {
            throw new RuntimeException('Plano não encontrado para o operador atual.');
        }
        if ($plan['status']==='preview' && $plan['body']['expires']<time()) {
            throw new RuntimeException('Prévia vencida. Envie o arquivo novamente.');
        }
        return $plan;
    }

    public static function apply(string $id,bool $background=false): array
    {
        $row=self::owned($id);
        if ($row['status']==='done') {
            return $row['body'];
        }
        if (!in_array($row['status'],['preview','running','paused'],true)) {
            throw new RuntimeException('Plano encerrado.');
        }
        if (isset($row['body']['totals']['links'])) {
            MapCatalog::install();
        }
        if ($row['status']!=='running') {
            $d=$row['body'];
            // Before the first write, check every group, not only the first chunk.
            if ($d['next']===0) {
                foreach ($d['destinations']??[] as $key=>$identity) {
                    [$kind,$target]=explode(':',$key,2);
                    if (TransferMap::identity($kind,(int)$target)!==$identity) {
                        throw new RuntimeException('Uma referência mudou ou deixou de existir. Refaça o mapeamento.');
                    }
                }
                for ($i=0;$i<$d['parts'];++$i) {
                    $chunk=WorkStore::get('restore-items',self::chunkKey($id,$i));
                    if (!$chunk) {
                        throw new RuntimeException('Prévia incompleta.');
                    }
                    foreach ($chunk['body'] as [$ref,$before]) {
                        if (LocalState::read($ref)!==$before) {
                            throw new RuntimeException('O destino mudou desde a prévia. Gere uma nova prévia.');
                        }
                    }
                }
            }
            WorkStore::save($row,$d,'running',time());
        }
        if ($background) {
            self::schedule($id);
            return self::owned($id)['body'];
        }
        do {
            $row=self::step($id);
        } while ($row['status']==='running');
        return $row['body'];
    }

    private static function schedule(string $id): void
    {
        if (!wp_next_scheduled(self::EVENT,[$id]) && !wp_schedule_single_event(time()+1,self::EVENT,[$id])) {
            throw new RuntimeException('Falha ao agendar. Retome o plano pelo painel.');
        }
    }

    /** Recheck the objects used by this part, including media, authors and new model IDs. */
    private static function checkTargets(array $ops,array $data): void
    {
        global $wpdb;
        $objects=[];
        foreach ($ops as $op) {
            foreach ($op[3]??[] as $key) {
                [$type,$id]=explode(':',$key,2);
                $objects[$type][(int)$id]=$key;
            }
        }
        foreach ($objects as $type=>$ids) {
            [$table,$column]=match ($type) {
                'user'=>[$wpdb->users,'ID'],'post'=>[$wpdb->posts,'ID'],'term'=>[$wpdb->terms,'term_id'],
            };
            foreach (array_chunk(array_keys($ids),200) as $part) {
                $placeholders=implode(',',array_fill(0,count($part),'%d'));
                $rows=WorkStore::rows("SELECT $column FROM %i WHERE $column IN ($placeholders) FOR UPDATE",$table,...$part);
                $exists=array_flip(array_column($rows,$column));
                foreach ($part as $id) {
                    $key=$ids[$id];
                    if (!array_key_exists($key,$data['destinations'])
                        || isset($exists[$id])!==isset($data['destinations'][$key])
                        || TransferMap::identity($type,$id)!==$data['destinations'][$key]) {
                        throw new RuntimeException('Uma referência deste lote mudou. Desfaça as partes anteriores e gere outra prévia.');
                    }
                }
            }
        }
    }

    public static function step(string $id): array
    {
        $row=self::owned($id);
        if ($row['status']!=='running') {
            return $row;
        }
        $d=$row['body'];
        $chunk=WorkStore::get('restore-items',self::chunkKey($id,$d['next']));
        if (!$chunk || !$chunk['body']) {
            throw new RuntimeException('Parte ausente.');
        }
        $tables=array_unique(array_map(static fn($op)=>LocalState::table($op[0]),$chunk['body']));
        $journal=wp_generate_uuid4();
        ChangeJournal::batch('restore',$tables,static function (ChangeJournal $j) use ($chunk,$row,$d,$journal): array {
            self::checkTargets($chunk['body'],$d);
            foreach ($chunk['body'] as [$ref,$before,$after]) {
                if (!empty($d['csv']) && EditorialCsv::check($ref[0],$ref[1])!==$d['destinations'][$ref[0].':'.$ref[1]]) {
                    throw new RuntimeException('O objeto da planilha mudou. Confira a associação.');
                }
                $j->replace($ref,$before,$after);
                if ($ref[0]==='model') {
                    $model=$after[0];
                    $d['destinations']['post:'.$ref[1]]=['type'=>Schema::MODEL,
                        'path'=>$model['post_name']?:sanitize_title($model['post_title'])];
                }
                $d['written']=($d['written']??0)+1;
                $d['removed']=($d['removed']??0)+(int)!$after;
            }
            $d['batches'][]=$journal;
            ++$d['next'];
            WorkStore::save($row,$d,$d['next']===$d['parts']?'done':'running',time());
            WorkStore::remove('restore-items',$chunk['token']);
            return ['part'=>$d['next']];
        },$journal);
        $current=self::owned($id);
        if ($current['status']==='done' && array_intersect(array_keys($d['totals']),['links','metadata','schema'])) {
            (new LinkAudit(new LinkExtractor()))->start();
        }
        return $current;
    }

    public static function worker(string $id): void
    {
        $item=WorkStore::get('restore',$id);
        if (!$item || $item['status']!=='running') {
            return;
        }
        $prior=get_current_user_id();
        try {
            wp_set_current_user((int)$item['actor']);
            if (self::step($id)['status']==='running') {
                self::schedule($id);
            }
        } catch (\Throwable $error) {
            $latest=WorkStore::get('restore',$id);
            if ($latest && $latest['status']==='running' && $latest['revision']===$item['revision']) {
                WorkStore::save($latest,$latest['body'],'paused');
            }
        } finally {
            wp_set_current_user($prior);
        }
    }

    public static function reverse(string $id): int
    {
        $row=self::owned($id);
        if (!in_array($row['status'],['done','paused','running','undoing'],true)) {
            throw new RuntimeException('Restauração não disponível para desfazer.');
        }
        if ($row['status']!=='undoing') {
            WorkStore::save($row,$row['body'],'undoing');
        }
        $count=0;
        foreach (array_reverse($row['body']['batches']) as $batch) {
            $copy=WorkStore::get('batch',$batch);
            if (!$copy) {
                throw new RuntimeException('A cópia de uma parte está indisponível. Confira as reversões anteriores.');
            }
            if ($copy['status']==='undone') {
                continue;
            }
            $count+=ChangeJournal::rollback($batch,true,'restore')['changes'];
        }
        $row=self::owned($id);
        WorkStore::save($row,$row['body'],'undone');
        WorkStore::removeChildren('restore-items',$id);
        return $count;
    }
}
