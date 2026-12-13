<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** A bounded, signed NDJSON stream. No ZIP paths, SQL, PHP objects, access tokens or editorial bodies. */
final class TransferPackage
{
    public const GROUPS=['site'=>'Configuração','schema'=>'Modelos de Schema','metadata'=>'Metadados',
        'links'=>'Links e mapas','redirects'=>'Redirecionamentos','monitor404'=>'Monitor 404',
        'metrics'=>'Métricas e posições','services'=>'Serviços e relatórios','history'=>'Históricos'];
    private const DEPS=['metadata'=>['schema'],'services'=>['metrics'],'history'=>['redirects','links']];
    private const LIMIT=134217728;
    private const LINE=4194304;
    private const OMIT=['key','password','private_key','access_token','refresh_token','token','client_secret','api_key',
        'apikey','secret','credentials','nonce','authorization','cookie','grant','job','recipients','recipient',
        'email_recipients','verification','user_agent','referer_origin','query_string','post_content','_elementor_data',
        'raw_html','screenshot','sender_email','transport','webhook_secret','app_password','bearer','auth'];
    private array $skip=[];
    private array $inventory=[];
    private array $pending=[];
    private array $ignored=[];
    private TransferMap $map;

    public static function site(): string
    {
        return WorkStore::sign((string)get_current_blog_id().'|'.home_url());
    }

    public static function groups(array $groups): array
    {
        if (!$groups || array_diff($groups,array_keys(self::GROUPS))) {
            throw new RuntimeException('Selecione grupos válidos.');
        }
        do {
            $prev=$groups;
            foreach ($groups as $group) {
                $groups=array_unique(array_merge($groups,self::DEPS[$group]??[]));
            }
        } while ($prev!==$groups);
        return array_values(array_intersect(array_keys(self::GROUPS),$groups));
    }

    public static function group(array $ref): string
    {
        LocalState::checkRef($ref);
        return match ($ref[0]) {
            'option'=>self::optionGroup($ref[1]),
            'row'=>LocalState::ROWS[$ref[1]][2],
            'model'=>'schema',
            'post'=>match($ref[2]) {
                Schema::META,LegacySchema::META=>'schema',
                AutoLinks::DISABLED,'_csgs_seo_link_preferences'=>'links',
                default=>'metadata',
            },
            default=>'metadata',
        };
    }

    private static function optionGroup(string $name): string
    {
        foreach (LocalState::OPTIONS as $group=>$list) {
            if (in_array($name,$list,true)) {
                return $group;
            }
        }
        return 'metrics';
    }

    private function clean(mixed $v,bool $input=false): mixed
    {
        if (is_array($v)) {
            foreach ($v as $key=>$value) {
                if (in_array(strtolower((string)$key),self::OMIT,true)) {
                    if ($input) {
                        throw new RuntimeException('Um campo privado foi encontrado no arquivo.');
                    }
                    unset($v[$key]);
                    $this->skip[$key]=($this->skip[$key]??0)+1;
                } else {
                    $v[$key]=$this->clean($value,$input);
                }
            }
        } elseif (is_string($v)) {
            if (is_serialized($v) || str_contains($v,"\0") || preg_match('~<\?(?:php|=)|-{5}BEGIN [A-Z ]*PRIVATE KEY~i',$v)) {
                throw new RuntimeException('Carga incompatível ou insegura para transferência.');
            }
            $redacted=preg_replace('~([?&](?:token|key|api_key|auth|signature|access_token|password|_wpnonce|nonce|code)=)[^&\s#]*~i','$1',$v);
            if ($redacted!==$v) {
                if ($input) {
                    throw new RuntimeException('Parâmetro privado encontrado no arquivo.');
                }
                $this->skip['parameters']=($this->skip['parameters']??0)+1;
                $v=$redacted;
            }
        }
        return $v;
    }

    private static function tables(): array
    {
        global $wpdb;
        return array_column(WorkStore::rows('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME LIKE %s',$wpdb->esc_like($wpdb->prefix).'csgs%'),'TABLE_NAME');
    }

    private function options(array $groups): \Generator
    {
        global $wpdb;
        $names=array_diff(array_merge(...array_values(LocalState::OPTIONS)),['csgs_seo_transfer_history']);
        foreach (WorkStore::rows("SELECT option_name FROM %i WHERE option_name REGEXP %s ORDER BY option_name",$wpdb->options,
            '^csgs_(ga4_state|gsc_status)_[a-zA-Z0-9_-]{1,96}$') as $row) {
            $names[]=$row['option_name'];
        }
        foreach ($names as $name) {
            if (!in_array(self::optionGroup($name),$groups,true)) {
                continue;
            }
            $r=['option',$name];
            $snap=LocalState::read($r);
            if (!$snap) {
                continue;
            }
            $value=$snap[0];
            if (!empty($value['job']['dataset'])) {
                $this->ignored['ga4'][$value['job']['dataset']]=true;
            }
            if (is_array($value) && array_key_exists('enabled',$value) && !$value['enabled']) {
                $this->inventory[$name]='disabled';
            }
            yield [$r,$value];
        }
        if (!in_array('history',$groups,true)) {
            return;
        }
        $history=[];
        foreach (WorkStore::rows("SELECT option_name FROM %i WHERE option_name LIKE %s",$wpdb->options,
            $wpdb->esc_like('csgs_seo_link_batch_').'%') as $row) {
            $op=get_option($row['option_name'],[]);
            if (is_array($op)) {
                $history['links'][hash('sha256',$row['option_name'])]=array_intersect_key($op,
                    array_flip(['date','status','created','changed','total','count','completed','undone']));
            }
        }
        $counts=WorkStore::rows("SELECT COUNT(*) AS n FROM %i WHERE meta_key='_csgs_seo_block_migration'",$wpdb->postmeta);
        if ((int)$counts[0]['n']) {
            $history['block_operations']=(int)$counts[0]['n'];
        }
        $r=['option','csgs_seo_transfer_history'];
        $history+=LocalState::read($r)[0]??[];
        if ($history) {
            yield [$r,$history];
        }
    }

    private function objects(array $groups): \Generator
    {
        global $wpdb;
        if (in_array('schema',$groups,true)) {
            foreach (WorkStore::rows("SELECT ID FROM %i WHERE post_type=%s AND post_status IN ('publish','draft','private','pending') ORDER BY ID",
                $wpdb->posts,Schema::MODEL) as $p) {
                $r=['model',(int)$p['ID']];
                yield [$r,LocalState::read($r)[0]];
            }
        }
        foreach (LocalState::METAS as $type=>$keys) {
            $table=_get_meta_table($type);
            $field=$type.'_id';
            foreach ($keys as $key) {
                if ($key==='_csgs_seo_calculated_score' || !in_array(self::group([$type,1,$key]),$groups,true)) {
                    continue;
                }
                $last=0;
                do {
                    $rows=WorkStore::rows("SELECT DISTINCT $field AS object_id FROM %i WHERE meta_key=%s AND $field>%d
                        ORDER BY $field LIMIT 250",$table,$key,$last);
                    foreach ($rows as $row) {
                        $last=(int)$row['object_id'];
                        if (($type==='post' && (!$p=get_post($last) || in_array($p->post_status,['trash','auto-draft'],true) || $p->post_type==='revision'))
                            || ($type==='user' && !is_user_member_of_blog($last))) {
                            continue;
                        }
                        $r=[$type,$last,$key];
                        yield [$r,LocalState::read($r)[0]];
                    }
                } while (count($rows)===250);
            }
        }
    }

    private function data(array $present,array $groups): \Generator
    {
        global $wpdb;
        foreach (['csgs_gsc_jobs'=>'metrics','csgs_seo_indexnow'=>'services'] as $suffix=>$section) {
            if (!in_array($section,$groups,true)) {
                continue;
            }
            $table=$wpdb->prefix.$suffix;
            if (!in_array($table,$present,true)) {
                continue;
            }
            $this->pending[$suffix]=(int)WorkStore::rows('SELECT COUNT(*) AS n FROM %i',$table)[0]['n'];
            if ($suffix==='csgs_gsc_jobs') {
                foreach (WorkStore::rows('SELECT scope,target FROM %i',$table) as $job) {
                    $this->ignored['gsc'][hash('sha256','stage'.$job['scope'].$job['target'])]=true;
                }
            }
        }
        foreach (LocalState::ROWS as $name=>[$suffix,$keys,$group]) {
            if (!in_array($group,$groups,true)) {
                continue;
            }
            $table=$wpdb->prefix.$suffix;
            if (!in_array($table,$present,true)) {
                $this->inventory[$name]='absent';
                continue;
            }
            $offset=0;
            $this->inventory[$name]='empty';
            $order=implode(',',$keys);
            do {
                $rows=WorkStore::rows("SELECT * FROM %i ORDER BY $order LIMIT 300 OFFSET %d",$table,$offset);
                foreach ($rows as $row) {
                    if (isset($this->ignored[$name][$row['dataset']??$row['scope']??''])
                        || ($name==='reports' && !in_array($row['status'],['sent','failed','uncertain'],true))) {
                        continue;
                    }
                    $this->inventory[$name]='present';
                    $ref=LocalState::ref($name,$row);
                    if ($name==='terms') {
                        unset($row['id']);
                    }
                    yield [$ref,$row];
                }
                $offset+=count($rows);
            } while (count($rows)===300);
        }
    }

    private function records(array $present,array $groups): \Generator
    {
        yield from $this->options($groups);
        yield from $this->objects($groups);
        yield from $this->data($present,$groups);
    }

    public static function translate(TransferMap $map,array $ref,mixed $value): array
    {
        if ($ref[0]==='model' || isset(LocalState::METAS[$ref[0]])) {
            $ref[1]=$map->id($ref[0]==='model'?'post':$ref[0],$ref[1]);
        }
        // A measurement keeps the measured URL and origin, but the linked editor must use a local ID.
        if ($ref[0]==='row' && $ref[1]==='speed' && is_array($value) && isset($value['post_id'])) {
            $value['post_id']=$map->id('post',$value['post_id']);
        }
        // Historical data points belong to the original domain and period.
        if (!in_array(self::group($ref),['history','metrics','monitor404'],true) && $ref[0]!=='row') {
            $value=$map->translate($value,$ref[0]==='option'?$ref[1]:'');
        }
        return [$ref,$value];
    }

    private static function checkKey(string $key): void
    {
        if (!preg_match('/^[0-9a-f]{64}$/D',$key)) {
            throw new RuntimeException('Use a chave de transferência de 64 caracteres, guardada separadamente.');
        }
    }

    private static function write($f,string $line): void
    {
        if (strlen($line)>self::LINE || ftell($f)+strlen($line)>self::LIMIT || fwrite($f,$line)!==strlen($line)) {
            throw new RuntimeException('Limite de transferência excedido ou espaço insuficiente.');
        }
    }

    private static function summary(array $rows,string $data,string $group): array
    {
        return ['group'=>$group,'version'=>1,'requires'=>self::DEPS[$group]??[],'count'=>count($rows),
            'first'=>$rows[0][0],'last'=>$rows[count($rows)-1][0],'bytes'=>strlen($data),'sha256'=>hash('sha256',$data)];
    }

    /** Reader and writer operate on seekable streams, not public upload URLs. */
    public function export($f,string $key,array $requested): array
    {
        global $wpdb;
        self::checkKey($key);
        $groups=self::groups($requested);
        WorkStore::install();
        $present=self::tables();
        $tables=[$wpdb->options,$wpdb->posts,$wpdb->postmeta,$wpdb->termmeta,$wpdb->usermeta,$wpdb->terms,$wpdb->term_taxonomy];
        if (in_array('links',$groups,true) && MapCatalog::ready()) {
            array_push($tables,...MapCatalog::tables());
        }
        foreach (LocalState::ROWS as [$suffix,,$group]) {
            if (in_array($group,$groups,true) && in_array($wpdb->prefix.$suffix,$present,true)) {
                $tables[]=$wpdb->prefix.$suffix;
            }
        }
        WorkStore::transactional($tables);
        $this->skip=$this->inventory=$this->pending=$this->ignored=[];
        $origin=untrailingslashit(home_url());
        $this->map=new TransferMap($origin,true,[],true);
        $parts=[];
        $pieces=[];
        $counts=array_fill_keys($groups,0);
        $tmp=[];
        $next=function (string $group) use (&$tmp,&$pieces,&$parts):void {
            if (empty($pieces[$group])) {
                return;
            }
            $data=WorkStore::json($pieces[$group])."\n";
            $tmp[$group]??=fopen('php://temp/maxmemory:524288','w+b');
            self::write($tmp[$group],$data);
            $parts[$group][]=self::summary($pieces[$group],$data,$group);
            $pieces[$group]=[];
        };
        WorkStore::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        WorkStore::query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            $sizes=[];
            foreach ($this->records($present,$groups) as [$ref,$value]) {
                $group=self::group($ref);
                if (!isset($counts[$group])) {
                    continue;
                }
                $row=self::translate($this->map,$ref,$this->clean($value));
                $pieces[$group][]=$row;
                $counts[$group]++;
                $sizes[$group]=($sizes[$group]??0)+strlen(WorkStore::json($row));
                if (count($pieces[$group])>=100 || $sizes[$group]>=512000) {
                    $next($group);
                    $sizes[$group]=0;
                }
            }
            foreach ($groups as $group) {
                $next($group);
            }
            WorkStore::query('COMMIT');
        } catch (\Throwable $error) {
            WorkStore::query('ROLLBACK');
            throw $error;
        }
        $manifest=['format'=>'seo-maxxing','version'=>1,'site'=>self::site(),'origin'=>$origin,'created'=>gmdate('c'),
            'groups'=>$counts,'inventory'=>$this->inventory,'pending'=>$this->pending,'omitted'=>$this->skip,
            'regenerate'=>['sitemap','kml','link_index','calculated_score','scheduled_jobs'],
            'identities'=>$this->map->identities,'parts'=>array_merge(...array_values(array_replace(array_fill_keys($groups,[]),$parts)))];
        $head=WorkStore::json($manifest)."\n";
        $h=hash_init('sha256',HASH_HMAC,hex2bin($key));
        hash_update($h,$head);
        self::write($f,$head);
        foreach ($groups as $group) {
            if (!isset($tmp[$group])) {
                continue;
            }
            rewind($tmp[$group]);
            foreach ($parts[$group] as $part) {
                $data=fgets($tmp[$group]);
                if ($data===false || strlen($data)!==$part['bytes'] || hash('sha256',$data)!==$part['sha256']) {
                    throw new RuntimeException('A leitura final de uma parte falhou.');
                }
                hash_update($h,$data);
                self::write($f,$data);
            }
            fclose($tmp[$group]);
        }
        self::write($f,hash_final($h)."\n");
        rewind($f);
        return $manifest;
    }

    public function validate($f,string $key,?array $groups=null): array
    {
        self::checkKey($key);
        $size=fstat($f)['size'];
        if ($size<66 || $size>self::LIMIT) {
            throw new RuntimeException('Tamanho de pacote inválido.');
        }
        rewind($f);
        $hash=hash_init('sha256',HASH_HMAC,hex2bin($key));
        if (hash_update_stream($hash,$f,$size-65)!==$size-65 || !hash_equals(hash_final($hash)."\n",fread($f,65))) {
            throw new RuntimeException('Chave incorreta ou arquivo alterado.');
        }
        rewind($f);
        $head=json_decode((string)fgets($f,self::LINE+1),true,100,JSON_THROW_ON_ERROR);
        if (($head['format']??'')!=='seo-maxxing' || ($head['version']??0)!==1 || !is_array($head['identities']??null)
            || !is_string($head['site']??null) || !is_array($head['groups']??null) || !is_array($head['parts']??null)
            || !preg_match('/^[0-9a-f]{64}$/D',$head['site']) || !array_is_list($head['parts'])
            || !is_array($head['omitted']??null) || array_filter($head['omitted'],static fn($v)=>!is_int($v) || $v<0)
            || !is_array($head['regenerate']??null) || !array_is_list($head['regenerate'])
            || array_diff($head['regenerate'],['sitemap','kml','link_index','calculated_score','scheduled_jobs'])
            || !preg_match('~^https?://[^?#@\s]+$~D',$head['origin']??'') ||
            self::groups(array_keys($head['groups']))!==array_keys($head['groups'])) {
            throw new RuntimeException('Formato, versão ou dependências inválidas.');
        }
        $counts=array_fill_keys(array_keys($head['groups']),0);
        // Trace only the references needed by the requested groups. Never query source IDs in the target site.
        $trace=new TransferMap($head['origin'],true,[],false,true);
        $seen=[];
        $start=ftell($f);
        $previous=-1;
        foreach ($head['parts'] as $part) {
            $line=(string)fgets($f,self::LINE+1);
            $rows=json_decode($line,true,100,JSON_THROW_ON_ERROR);
            $group=$part['group']??'';
            $index=array_search($group,array_keys($counts),true);
            if ($index===false || $index<$previous || !$rows || !array_is_list($rows) || count($rows)>100
                || self::summary($rows,$line,$group)!==$part) {
                throw new RuntimeException('Parte, contagem, ordem ou assinatura inválida.');
            }
            $previous=$index;
            foreach ($rows as $row) {
                if (!is_array($row) || !array_is_list($row) || count($row)!==2 || self::group($row[0])!==$group) {
                    throw new RuntimeException('Dado fora do grupo autorizado.');
                }
                $id=hash('sha256',WorkStore::json($row[0]),true);
                if (isset($seen[$id])) {
                    throw new RuntimeException('Registro duplicado no arquivo.');
                }
                $seen[$id]=true;
                $this->clean($row[1],true);
                if ($groups===null || in_array($group,$groups,true)) {
                    self::translate($trace,$row[0],$row[1]);
                }
                $counts[$group]++;
            }
        }
        if ($counts!==$head['groups'] || ftell($f)!==$size-65) {
            throw new RuntimeException('Totais divergentes ou dados adicionais no pacote.');
        }
        if (array_diff_key($trace->identities,$head['identities'])) {
            throw new RuntimeException('O manifesto não contém todas as identidades exigidas.');
        }
        $head['identities']=array_intersect_key($head['identities'],$trace->identities);
        fseek($f,$start);
        return $head;
    }
}
