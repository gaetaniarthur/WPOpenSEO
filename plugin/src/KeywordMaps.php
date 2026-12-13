<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Current rules live in MapCatalog. Private immutable revisions and runs live in WorkStore. */
final class KeywordMaps
{
    public const OPTION='csgs_seo_keyword_maps';
    public const HISTORY='csgs_seo_map_history';

    public static function admin(): void
    {
        if (!current_user_can('seo_maxxing_links')) {
            throw new RuntimeException('Esta operação requer administração dos mapas.');
        }
    }

    public static function all(): array
    {
        return MapCatalog::listing();
    }

    public static function dynamic(string $mode='dynamic'): array
    {
        $maps=array_filter(MapCatalog::listing(true),static fn($m)=>$m['mode']===$mode);
        uasort($maps,static fn($a,$b)=>[$b['priority'],strlen($b['keyword']),$b['id']]<=>[$a['priority'],strlen($a['keyword']),$a['id']]);
        return $maps;
    }

    public static function legacyMaps(array $old): array
    {
        foreach (MapCatalog::listing(true) as $map) {
            if (str_starts_with($map['origin'],'legacy:') && $map['enabled'] && !$map['archived']) {
                foreach ($old as $n=>$rule) {
                    if ('legacy:'.hash('sha256',WorkStore::json($rule))===$map['origin']) {
                        unset($old[$n]);
                    }
                }
            }
        }
        return array_values($old);
    }

    public static function options(array $map,?array $stored=null): array
    {
        $global=AutoLinks::options($stored);
        $options=['maps'=>[['id'=>$map['target_id'],'url'=>$map['url'],'terms'=>[$map['keyword'],...$map['variations']]]],
            'limit'=>$map['limit'],'case_sensitive'=>$map['case_sensitive'],'partial'=>$map['partial'],
            'headings'=>$map['headings'],'repeat'=>$map['repeat']];
        foreach (['excluded','types','term_ids','classes'] as $name) {
            $options[$name]=array_values(array_unique(array_merge($map[$name],$global[$name])));
        }
        return $options;
    }

    public static function terms(mixed $values): array
    {
        $values=is_string($values)?preg_split('/\R/u',$values):$values;
        if (!is_array($values) || count($values)>500) {
            throw new RuntimeException('Use até 500 variações por mapa.');
        }
        $terms=[];
        foreach ($values as $value) {
            if (!is_string($value) || mb_strlen($value)>255) {
                throw new RuntimeException('Cada expressão aceita até 255 caracteres.');
            }
            $text=trim(preg_replace('/\s+/u',' ',sanitize_text_field($value)));
            if ($text!=='') {
                $terms[]=$text;
            }
        }
        if (strlen(implode('',$terms))>19000) {
            throw new RuntimeException('Divida as variações longas em mais de um mapa.');
        }
        return $terms;
    }

    public static function normalize(array $raw,array $old=[]): array
    {
        $keyword=self::terms([$raw['keyword']??''])[0]??'';
        $name=sanitize_text_field($raw['name']??'')?:$keyword;
        $mode=$raw['mode']??'manual';
        if (!$keyword || mb_strlen($name)>255 || !in_array($mode,['manual','dynamic','save'],true)) {
            throw new RuntimeException('Preencha expressão, nome e modo do mapa.');
        }
        $id=absint($raw['target_id']??0);
        $url=trim($raw['url']??'');
        if ($url!=='' && !$id) {
            if (str_starts_with($url,'/') && !str_starts_with($url,'//')) {
                $url=home_url($url);
            }
            $parts=wp_parse_url($url);
            if (!$parts || !in_array($parts['scheme']??'',['http','https'],true) || empty($parts['host']) ||
                isset($parts['user']) || isset($parts['pass']) || strlen($url)>2083 || preg_match('~[\x00-\x20<>"\\\\]~',$url)) {
                throw new RuntimeException('Destino inválido.');
            }
            $url=esc_url_raw($url,['http','https']);
            if (AutoLinks::destinationKey($url)!=='') {
                $id=url_to_postid($url);
                if (!$id) {
                    throw new RuntimeException('Destino interno sem conteúdo público correspondente.');
                }
            }
        }
        if ($id) {
            if (!AutoLinks::publicPost($id)) {
                throw new RuntimeException('Destino não publicado ou protegido.');
            }
            $url=get_permalink($id);
        }
        if (!$url) {
            throw new RuntimeException('Informe o destino.');
        }
        $data=compact('name','keyword','url','mode')+['target_id'=>$id,'id'=>$old['id']??wp_generate_uuid4(),
            'description'=>sanitize_textarea_field($raw['description']??''),'version'=>($old['version']??0)+1,
            'origin'=>$old['origin']??'local','priority'=>max(-1000,min(1000,(int)($raw['priority']??0))),
            'limit'=>min(50,max(1,(int)($raw['limit']??1))),'categories'=>array_values(array_unique(array_filter(array_map(
                'sanitize_text_field',is_array($raw['categories']??null)?$raw['categories']:explode(',',$raw['categories']??'')))))];
        foreach (['enabled','archived','case_sensitive','headings','repeat','partial'] as $flag) {
            $data[$flag]=in_array($raw[$flag]??false,[true,1,'1','on'],true);
        }
        if ($data['archived']) {
            $data['enabled']=false;
        }
        foreach (['excluded','term_ids'] as $field) {
            $data[$field]=array_values(array_filter(wp_parse_id_list($raw[$field]??[])));
        }
        foreach (['classes','types'] as $field) {
            $v=$raw[$field]??[];
            $data[$field]=array_values(array_unique(array_filter(array_map('sanitize_html_class',
                is_array($v)?$v:preg_split('/[\s,]+/',$v)))));
        }
        $data['variations']=[];
        $identifiers=[];
        foreach ([$keyword,...self::terms($raw['variations']??[])] as $term) {
            $key=$data['case_sensitive']?$term:mb_strtolower($term);
            if (isset($identifiers[$key])) {
                throw new RuntimeException('Variação repetida neste mapa.');
            }
            if ($identifiers) {
                $data['variations'][]=$term;
            }
            $identifiers[$key]=true;
        }
        return $data;
    }

    public static function conflicts(array $map,array $all): array
    {
        $result=[];
        foreach ($all as $other) {
            if ($other['id']===$map['id'] || $other['archived'] || !$other['enabled']) {
                continue;
            }
            $a=[$map['keyword'],...$map['variations']];
            $b=[$other['keyword'],...$other['variations']];
            if (!$map['case_sensitive'] || !$other['case_sensitive']) {
                $a=array_map('mb_strtolower',$a);
                $b=array_map('mb_strtolower',$b);
            }
            if (array_intersect($a,$b)) {
                $result[]=$other['name'];
            }
        }
        return $result;
    }

    public static function save(array $raw,string $id='',int $expected=0,string $origin='local'): array
    {
        self::admin();
        global $wpdb;
        MapCatalog::install();
        $result=ChangeJournal::batch('keyword-map',[$wpdb->options],static function (ChangeJournal $journal) use ($raw,$id,$expected,$origin):array {
            $ref=['option',self::OPTION];
            $before=LocalState::read($ref,true);
            $catalog=$before[0]??[];
            $old=$catalog[$id]??[];
            if ($id!=='' && (!$old || $expected!==$old['version'])) {
                throw new RuntimeException('O mapa mudou. Reabra o cadastro.');
            }
            if ($id==='' && $origin!=='local' && in_array($origin,array_column($catalog,'origin'),true)) {
                throw new RuntimeException('Esta linha já foi importada.');
            }
            $map=self::normalize($raw,$old);
            $map['origin']=$old['origin']??$origin;
            $conflicts=self::conflicts($map,$catalog);
            if ($map['enabled'] && $conflicts && empty($raw['approve_overlap'])) {
                throw new RuntimeException('Há termos compartilhados com '.implode(', ',$conflicts).'. Confirme a sobreposição e defina a prioridade.');
            }
            $catalog[$map['id']]=$map;
            $journal->replace($ref,$before,[$catalog]);
            WorkStore::put('map-version',wp_generate_uuid4(),$map,'saved',$map['id']);
            return ['map'=>$map];
        });
        return $result['map'];
    }

    public static function bulk(array $selected,string $action): int
    {
        self::admin();
        if (!in_array($action,['enable','disable','archive','duplicate','restore'],true)) {
            throw new RuntimeException('Ação inválida.');
        }
        $n=0;
        foreach ($selected as $id=>$version) {
            $map=self::all()[$id]??null;
            if (!$map || $map['version']!==(int)$version) {
                throw new RuntimeException('Seleção desatualizada. Confira o histórico.');
            }
            $map['enabled']=$action==='enable';
            $map['archived']=$action==='archive';
            if ($action==='duplicate') {
                $map['name'].=' (cópia)';
                $map['mode']='manual';
                self::save($map);
            } else {
                self::save($map,$id,(int)$version);
            }
            ++$n;
        }
        return $n;
    }

    /** Stage imported rows disabled. The old reader remains in use until each map is explicitly enabled. */
    public static function imports(bool $apply=false): array
    {
        global $wpdb;
        self::admin();
        $candidates=[];
        $global=AutoLinks::options();
        foreach ($global['maps'] as $line) {
            $origin='legacy:'.hash('sha256',WorkStore::json($line));
            $candidates[$origin]=['name'=>$line['terms'][0],'keyword'=>$line['terms'][0],'target_id'=>$line['id'],
                'variations'=>array_slice($line['terms'],1),'enabled'=>false,'mode'=>'dynamic','limit'=>1]+$global;
        }
        $maps=$wpdb->prefix.'rank_math_link_genius_maps';
        $variations=$wpdb->prefix.'rank_math_link_genius_map_variations';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($maps)))===$maps) {
            $has=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($variations)))===$variations;
            foreach (WorkStore::rows('SELECT id,name,description,target_url,case_sensitive,max_links_per_post FROM %i ORDER BY id',$maps) as $row) {
                $words=$has?array_column(WorkStore::rows("SELECT variation FROM %i WHERE keyword_map_id=%d AND source='manual' ORDER BY id",
                    $variations,$row['id']),'variation'):[];
                $candidates['pro:'.$row['id']]=['name'=>$row['name'],'keyword'=>$row['name'],'description'=>$row['description']??'',
                    'url'=>$row['target_url'],'case_sensitive'=>$row['case_sensitive'],'limit'=>$row['max_links_per_post'],
                    'variations'=>array_values(array_diff($words,[$row['name']])),'repeat'=>true];
            }
        }
        $results=[];
        $seen=self::all();
        foreach ($candidates as $origin=>$raw) {
            try {
                $map=self::normalize($raw);
                $state='Disponível';
                if (in_array($origin,array_column($seen,'origin'),true)) {
                    $state='Já importado';
                } elseif ($apply) {
                    $map=self::save($raw,'',0,$origin);
                    $state='Importado e pausado';
                }
                $overlap=self::conflicts($map,$seen);
                $map['enabled']=true;
                $seen[$map['id']]=$map;
                $results[]=['name'=>$map['name'],'url'=>$map['url'],'state'=>$state,'overlap'=>$overlap];
            } catch (RuntimeException $error) {
                $results[]=['name'=>$raw['name'],'url'=>$raw['url']??'','state'=>$error->getMessage(),'overlap'=>[]];
            }
        }
        return $results;
    }
}
