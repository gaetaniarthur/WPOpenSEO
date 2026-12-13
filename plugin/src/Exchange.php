<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

require_once __DIR__.'/ExchangeSources.php';
require_once __DIR__.'/LocationImport.php';
require_once __DIR__.'/ExchangeCsv.php';

final class Exchange
{
    public const COUNTS='_csgs_seo_imported_link_counts';
    public const SOURCES=['csv'=>'CSV editorial do Rank Math Pro','rules'=>'CSV de redirecionamentos',
        'settings_file'=>'Configurações do Rank Math em JSON','yoast'=>'Yoast SEO','aioseo'=>'All in One SEO',
        'seopress'=>'SEOPress','schema_pro'=>'WP Schema Pro · identidade e perfis',
        'redirection'=>'Redirection · tabela ou JSON','locations'=>'Unidades do Rank Math'];
    private array $ops=[];
    private array $warnings=[];
    private array $items=[];
    private array $rules=[];
    private array $initial=[];
    private array $changed=[];
    private bool $updateText=false;
    public function __construct(private readonly Schema $schema,private readonly RankMathSettingsImport $settings) {}

    public function process(array $flags,string $file=''): array
    {
        try {
            return $this->run($flags,$file);
        } catch (\JsonException $e) {
            throw new RuntimeException('JSON inválido. Confira a estrutura, as aspas e a codificação do arquivo ou do Schema.',0,$e);
        }
    }

    private function run(array $flags,string $file): array
    {
        $this->ops=$this->warnings=$this->items=$this->rules=$this->initial=$this->changed=[];
        $source=$flags['provider']??'';
        $this->updateText=$source==='csv' && ($flags['update-text']??'')==='1';
        $after=max(0,(int)($flags['after']??0));
        $apply=isset($flags['apply']);
        $type=$flags['object']??'post';
        $next=null;
        if (!current_user_can('manage_options') || !isset(self::SOURCES[$source]) || !in_array($type,['post','term','user'],true))
            throw new RuntimeException('Confira a origem e a permissão de migração.');
        if (strlen($file)>2*MB_IN_BYTES) throw new RuntimeException('Arquivo maior que 2 MiB.');
        if ($source==='settings_file') {
            $groups=json_decode($file,true,20,JSON_THROW_ON_ERROR);
            if (!is_array($groups)) throw new RuntimeException('Configurações inválidas.');
            $result=$this->settings->fromFile($groups,$apply);
            $result['changes']=count((array)$result['groups']);
            if (!empty($groups['role-manager'])) $result['warnings'][]='Acesso por função requer revisão na tela Permissões.';
            if (!empty($groups['redirections'])) $result['warnings'][]='Importe as regras separadamente em Redirecionamentos do Rank Math.';
            $result['note']='A reversão deste lote usa Reverter lote de configurações. Credenciais e serviços externos ficam de fora.';
            return $result;
        }
        if ($source==='locations') {
            $pages=[];
            foreach (preg_split('/[\s,]+/',trim($flags['pages']??''),-1,PREG_SPLIT_NO_EMPTY) as $pair) {
                if (!preg_match('/^([1-9]\d*)=([1-9]\d*)$/D',$pair,$m)) throw new RuntimeException('Use pares unidade=página.');
                $pages[(int)$m[1]]=(int)$m[2];
            }
            $p=LocationImport::plan($after,$pages);
            $this->ops=$p['ops'];$this->warnings=$p['warnings'];$this->items=$p['items'];$next=$p['next_after'];
        } elseif ($source==='schema_pro') {
            $this->add(['option',Schema::OPTION],ExchangeSources::schemaPro(),'Identidade');
        } elseif ($source==='redirection') {
            $rows=$file!==''?(json_decode($file,true,24,JSON_THROW_ON_ERROR)['redirects']??null):ExchangeSources::redirects($after);
            if (!is_array($rows)||count($rows)>500) throw new RuntimeException('Use um JSON do Redirection com até 500 regras.');
            foreach ($rows as $n=>$row) {
                if (!is_array($row) || !is_string($row['url']??null) ||
                    !is_scalar($row['action_code']??301) || !is_string($row['status']??'enabled') ||
                    (isset($row['match_data']) && !is_array($row['match_data'])))
                    throw new RuntimeException('Regra inválida. Confira URL, ação e status.');
                if ($file==='' && count($rows)===100) $next=(int)$row['id'];
                if (($row['match_type']??'url')!=='url' || !in_array($row['action_type']??'url',['url','error'],true)
                    || !is_string($row['action_data']??'')) {
                    $this->warnings[]='Regra condicional ignorada em '.($n+1).'.';continue;
                }
                $this->rule(['source'=>$row['url']??'','destination'=>$row['action_data']??'','type'=>$row['action_code']??301,
                    'matching'=>!empty($row['regex'])?'regex':'exact','status'=>$row['status']??'enabled',
                    'ignore'=>!empty($row['match_data']['source']['flag_case'])?'1':'0']);
            }
        } elseif (in_array($source,['csv','rules'],true)) {
            foreach (ExchangeCsv::read($file) as $row) {
                if ($source==='rules') { $this->rule($row);continue; }
                if (empty($row['slug']) && ($row['slug']??'')!=='0') throw new RuntimeException('Confira a coluna slug.');
                $this->object($row['object_type']??'',absint($row['id']??0),ExchangeCsv::map($row),$row['slug']);
            }
        } else {
            $rows=ExchangeSources::read($source,$type,$after);
            if (count($rows)===100) $next=(int)array_key_last($rows);
            foreach ($rows as $id=>$row) $this->object($type,(int)$id,$row);
        }
        if ($this->changed) {
            $error=(new Redirects())->checkRules($this->rules,$this->changed);
            if ($error) throw new RuntimeException($error->get_error_message());
            $this->ops[]=[['option',Redirects::OPTION],$this->initial,[$this->rules]];
        }
        $report=['changes'=>count($this->ops),'items'=>$this->items,'warnings'=>$this->warnings,'next_after'=>$next,
            'applied'=>$apply,'_fingerprint'=>hash('sha256',serialize($this->ops))];
        if (!$apply || !$this->ops) return $report;
        $tables=array_map(static fn($op)=>LocalState::table($op[0]),$this->ops);
        return ChangeJournal::batch('exchange',array_unique($tables),function (ChangeJournal $journal) use ($report) {
            foreach ($this->ops as [$ref,$before,$after]) $journal->replace($ref,$before,$after);
            return $report;
        });
    }

    private function add(array $ref,array $values,string $label): void
    {
        if (!$values) return;
        $before=LocalState::read($ref);
        if ($before && !is_array($before[0])) throw new RuntimeException('O destino requer revisão.');
        $current=$before[0]??[];
        if ($this->updateText && ($ref[2]??'')===Settings::META) {
            $allowed=array_flip(['title','description','social_title','social_description','social_image','twitter_title','twitter_description','twitter_image']);
            $patch=array_diff_key($values,$current)+array_intersect_key($values,$allowed);
            $changes=array_filter($patch,static fn($value,$field)=>($current[$field]??null)!==$value,ARRAY_FILTER_USE_BOTH);
            if (!$changes) return;
            $overwritten=array_intersect_key($changes,$current);
            if ($overwritten) $this->warnings[]=$label.' · substituir campos existentes · '.implode(', ',array_keys($overwritten));
            $this->items[$label]=implode(', ',array_keys($changes));
            $this->ops[]=[$ref,$before,[array_replace($current,$changes)]];
            return;
        }
        $missing=array_diff_key($values,$current);
        if (count($values)!==count($missing)) $this->warnings[]=$label.' · campos locais preservados.';
        if (!$missing) return;
        $this->items[$label]=implode(', ',array_keys($missing));
        $this->ops[]=[$ref,$before,[$current+$missing]];
    }

    private function object(string $type,int $id,array $data,?string $slug=null): void
    {
        $target=match($type) {
            'post'=>$id && current_user_can('edit_post',$id)?get_post($id):null,
            'term'=>$id && current_user_can('edit_term',$id)?get_term($id):null,
            'user'=>$id && current_user_can('edit_user',$id)?get_userdata($id):null,
            default=>null,
        };
        if (!$target || is_wp_error($target) || ($type==='post' && !in_array($target->post_type,Settings::types(),true))
            || ($type==='term' && !is_taxonomy_viewable($target->taxonomy))) {
            if ($slug!==null) throw new RuntimeException("Objeto #$id ausente ou sem permissão.");
            $this->warnings[]="Objeto #$id não elegível.";return;
        }
        $actual=match($type){'post'=>$target->post_name,'term'=>$target->slug,'user'=>$target->user_nicename};
        if ($slug!==null && rawurldecode($actual)!==rawurldecode($slug)) throw new RuntimeException("ID e slug divergentes no objeto #$id.");
        foreach (['title','description','social_title','social_description','twitter_title','twitter_description'] as $key) {
            if (!isset($data[$key])) continue;
            $data[$key]=ExchangeSources::translate((string)$data[$key]);
            if (preg_match('/%%[\w-]+%%|#(?:post|site|author|category|archive|taxonomy)_[a-z_]+/i',$data[$key])) {
                $this->warnings[]="Variável não reconhecida em $key de #$id.";unset($data[$key]);
            }
        }
        foreach (['noindex'=>'index','nofollow'=>'follow','nosnippet'=>'nosnippet','noimageindex'=>'noimageindex','noarchive'=>'noarchive'] as $k=>$field) {
            if (in_array($data[$k]??'',['1','yes','on','true',$k],true)) $data[$field]=$field===$k?'1':$k;
        }
        if (isset($data['pillar'])) $data['pillar']=in_array($data['pillar'],['1','yes','on','true'],true)?'1':'0';
        if (isset($data['primary_term'])) {
            $primary=(string)$data['primary_term'];
            unset($data['primary_term']);
            if ($type==='post') {
                // Rank Math exports the category slug. Older files can carry a numeric ID.
                $category=$slug!==null ? get_term_by('slug',$primary,'category') : null;
                $categoryId=$category ? (int)$category->term_id : (ctype_digit($primary)?(int)$primary:0);
                if ($categoryId && has_term($categoryId,'category',$id)) {
                    $data['primary_term']=(string)$categoryId;
                } else {
                    $this->warnings[]="Categoria principal ausente ou não vinculada ao post #$id.";
                }
            }
        }
        $fields=(new Settings())->sanitizeFields($data);
        if ($type==='post' && isset($data['seo_score']) && ctype_digit((string)$data['seo_score']) && (int)$data['seo_score']<=100)
            $fields['legacy_score']=(int)$data['seo_score'];
        $this->add([$type,$id,Settings::META],$fields,"$type #$id");
        if ($type==='post') {
            $counts=array_filter(array_intersect_key($data,array_flip(ExchangeCsv::COUNTS)),static fn($v)=>ctype_digit((string)$v));
            if ($counts) $this->add(['post',$id,self::COUNTS],array_map('intval',$counts),"Referência de links #$id");
        }
        if (!empty($data['schema_data']) && $type!=='user') {
            $nodes=ExchangeCsv::nodes($data['schema_data']);
            if ($type==='term') {
                if (!metadata_exists('term',$id,TermGraph::KEY)) $this->add(['term',$id,TermGraph::KEY],$nodes,"Schema #$id");
                else $this->warnings[]="Schema de termo #$id preservado.";
            } else {
                $model=$this->schema->modelData(['type'=>'custom_graph','enabled'=>'1','scope'=>'selected','include'=>(string)$id,
                    'preset'=>['custom_graph'=>['json'=>wp_json_encode($nodes)]]]);
                $this->add(['post',$id,PageSchema::META],['local_models'=>[-1=>$model]],"Schema #$id");
            }
        }
        if ($type!=='user' && (!empty($data['redirect_to']) || in_array((int)($data['redirect_type']??0),[410,451],true))
            && (!isset($data['redirect_enabled'])||in_array($data['redirect_enabled'],['yes','1','on'],true))) {
            $url=$type==='post'?get_permalink($id):get_term_link($target);
            if (is_string($url) && ($path=(new Redirects())->permalinkPath($url)))
                $this->rule(['source'=>'/'.$path,'destination'=>$data['redirect_to']??'','type'=>($data['redirect_type']??'')?:301]);
            else $this->warnings[]="Caminho não disponível para redirecionamento #$id.";
        }
    }

    private function rule(array $row): void
    {
        if (!$this->changed) {
            $this->initial=LocalState::read(['option',Redirects::OPTION]);
            $this->rules=$this->initial[0]??[];
        }
        $raw=(string)($row['source']??'');
        $match=strtolower($row['matching']??$row['match']??'exact');
        $match=['starts'=>'start','ends'=>'end','starts_with'=>'start','ends_with'=>'end','exact_match'=>'exact'][$match]??$match;
        $rule=(new Redirects())->validate(['source'=>$raw,'match'=>$match,'destination'=>$row['destination']??'',
            'code'=>$row['type']??$row['code']??301,'ignore_case'=>in_array($row['ignore']??'',['1','yes','true','on'],true)?'1':'0',
            'active'=>in_array($row['status']??'active',['active','enabled','1','on'],true)?'1':'0',
            'category'=>$row['category']??'','preserve_query'=>'1']);
        if (is_wp_error($rule)) throw new RuntimeException($rule->get_error_message());
        foreach ($this->rules as $prior) {
            foreach ((new Redirects())->sources($prior) as $source) {
                if ($source['source']===$rule['source'] && $source['match']===$rule['match']) {
                    $this->warnings[]='Origem já presente, regra local preservada. '.$raw;
                    return;
                }
            }
        }
        $h=hash('sha256',serialize($rule));
        $key=substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-8'.substr($h,17,3).'-'.substr($h,20,12);
        $this->changed[]=$key;
        $this->items['Regra '.$raw]=$rule['code'].' · '.$rule['destination'];
        $this->rules[$key]=$rule;
    }
}
