<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class ExchangeCsv
{
    public const COUNTS=['internal_link_count','external_link_count','incoming_link_count'];
    private const FIELDS=['seo_title'=>'title','seo_description'=>'description','focus_keyword'=>'focus_keyword',
        'canonical_url'=>'canonical','primary_term'=>'primary_term','social_facebook_thumbnail'=>'social_image',
        'social_facebook_title'=>'social_title','social_facebook_description'=>'social_description',
        'social_twitter_thumbnail'=>'twitter_image','social_twitter_title'=>'twitter_title','social_twitter_description'=>'twitter_description',
        'is_pillar_content'=>'pillar','seo_score'=>'seo_score','schema_data'=>'schema_data','redirect_to'=>'redirect_to','redirect_type'=>'redirect_type'];

    public static function read(string $file): array
    {
        $file=preg_replace('/^\xEF\xBB\xBF/','',$file);
        if (!$file || !mb_check_encoding($file,'UTF-8') || str_contains($file,"\0")) throw new RuntimeException('Envie CSV em UTF-8.');
        $stream=fopen('php://temp','w+b');
        fwrite($stream,$file);rewind($stream);
        $header=fgets($stream);rewind($stream);
        $sep=substr_count($header,';')>substr_count($header,',')?';':',';
        $keys=array_map(static fn($name)=>strtolower(trim((string)$name)),fgetcsv($stream,null,$sep,'"',''));
        // Pro 3.0.126 repeats seo_score with readonly columns and escapes backslashes twice.
        $rankLayout=array_slice($keys,0,10)===['id','object_type','slug','seo_title','seo_description',
            'is_pillar_content','focus_keyword','seo_score','robots','advanced_robots'];
        $scores=array_keys($keys,'seo_score',true);
        $repeat=$rankLayout && count($scores)===2;
        if (count($keys)!==count(array_unique($keys))+(int)$repeat || count($keys)>80 || in_array('',$keys,true))
            throw new RuntimeException('Cabeçalho inválido ou repetido.');
        $rows=[];$seen=[];
        while (($values=fgetcsv($stream,null,$sep,'"',''))!==false) {
            if ($values===[null]) continue;
            if (count($values)!==count($keys) || count($rows)>=500) throw new RuntimeException('Confira o número de colunas e o limite de 500 linhas.');
            if ($repeat && $values[$scores[0]]!==$values[$scores[1]])
                throw new RuntimeException('Valores divergentes de seo_score no CSV.');
            if ($rankLayout) {
                $values=array_map(static fn($v)=>str_replace('\\\\','\\',(string)$v),$values);
            }
            $row=array_combine($keys,array_map(static fn($v)=>preg_replace("/^'(?=\s*[=+@-])/u",'',trim((string)$v)),$values));
            if (isset($row['object_type'])) {
                $id=$row['id']??'';
                $sig=$row['object_type'].'-'.$id;
                if (!ctype_digit($id) || (int)$id<1 || isset($seen[$sig])) throw new RuntimeException('ID inválido ou repetido no CSV.');
                $seen[$sig]=true;
            }
            $rows[]=$row;
        }
        fclose($stream);
        if (!$rows) throw new RuntimeException('CSV vazio.');
        return $rows;
    }

    public static function map(array $row): array
    {
        $data=[];
        foreach (self::FIELDS+array_combine(self::COUNTS,self::COUNTS) as $key=>$field) {
            if (!in_array($row[$key]??'',['','N/A','n/a','[remove]','[delete]','-'],true)) $data[$field]=$row[$key];
        }
        foreach (preg_split('/[,\s|]+/',strtolower($row['robots']??'')) as $directive) {
            if (in_array($directive,['index','noindex'],true)) $data['index']=$directive;
            elseif (in_array($directive,['follow','nofollow'],true)) $data['follow']=$directive;
            elseif (in_array($directive,Settings::ROBOTS,true)) $data[$directive]='1';
        }
        preg_match_all('/(max-snippet|max-image-preview|max-video-preview)\s*[:=]\s*([a-z0-9-]+)/i',$row['advanced_robots']??'',$limits,PREG_SET_ORDER);
        foreach ($limits as [, $key,$value]) $data[strtolower($key)]=$value;
        return $data;
    }

    public static function nodes(string $input): array
    {
        if (strlen($input)>LegacySchema::MAX_BYTES) throw new RuntimeException('Schema acima do limite.');
        $raw=json_decode($input,true,24,JSON_THROW_ON_ERROR);
        if (!is_array($raw)) throw new RuntimeException('Schema inválido.');
        if (isset($raw['@graph']) || isset($raw['@type'])) return LegacySchema::graph($raw);
        return LegacySchema::graph(array_values($raw));
    }

    public static function write($out,string $type,int $after,Schema $schema): int
    {
        $line=static function(array $row)use($out){
            $row=array_map(static fn($v)=>is_string($v)&&preg_match('/^\s*[=+\-@]/u',$v)?"'".$v:$v,$row);
            fputcsv($out,$row,',','"','');
        };
        if (!current_user_can('manage_options')) throw new RuntimeException('Sem acesso.');
        $redirects=new Redirects();
        if ($type==='rules') {
            $line(['id','source','matching','destination','type','category','status','ignore']);
            $n=0;
            foreach ($redirects->rules() as $rule) {
                if (!empty($rule['trashed'])) continue;
                foreach ($redirects->sources($rule) as $src)
                    $line([++$n,$src['source'],$src['match'],$rule['destination'],$rule['code'],$rule['category']??'',$rule['active']?'active':'inactive',!empty($src['ignore_case'])?'1':'0']);
            }
            return $n;
        }
        global $wpdb;
        $ids=match($type){
            'post'=>$wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE ID>%d AND post_type IN (".implode(',',array_fill(0,count(Settings::types()),'%s')).") AND post_status NOT IN ('trash','auto-draft') ORDER BY ID LIMIT 500",[$wpdb->posts,$after,...Settings::types()])),
            'term'=>$wpdb->get_col($wpdb->prepare('SELECT term_id FROM %i WHERE term_id>%d ORDER BY term_id LIMIT 500',$wpdb->terms,$after)),
            'user'=>$wpdb->get_col($wpdb->prepare('SELECT ID FROM %i WHERE ID>%d ORDER BY ID LIMIT 500',$wpdb->users,$after)),
            default=>throw new RuntimeException('Tipo desconhecido.')
        };
        $counts=$type==='post'?(new LinkAudit(new LinkExtractor()))->counts($ids):[];
        $line(['id','object_type','slug',...array_keys(self::FIELDS),'robots','advanced_robots',...self::COUNTS]);
        $n=0;
        foreach ($ids as $id) {
            if (!current_user_can('edit_'.$type,$id)) continue;
            $obj=match($type){'post'=>get_post($id),'term'=>get_term($id),'user'=>get_userdata($id)};
            if (!$obj || is_wp_error($obj) || ($type==='term' && !is_taxonomy_viewable($obj->taxonomy))) continue;
            $slug=match($type){'post'=>$obj->post_name,'term'=>$obj->slug,'user'=>$obj->user_nicename};
            if ($slug==='') continue;
            $m=get_metadata($type,$id,Settings::META,true);
            if (!is_array($m)) $m=[];
            $outRow=[$id,$type,rawurldecode($slug)];
            $nodes=[];
            $url=false;
            if ($type==='post') {
                $url=get_permalink($id);
                foreach ($schema->matching($obj,true) as $model) {
                    foreach (($model['graph']??$model['preset']['graph']??[]) as $node) $nodes[]=$node;
                }
                if (!empty($m['primary_term'])) {
                $term=get_term((int)$m['primary_term'],'category');
                $m['primary_term']=$term && !is_wp_error($term) && has_term($term->term_id,'category',$id) ? $term->slug : '';
            }
            $m['seo_score']=$m['legacy_score']??'';
                if (isset($m['pillar'])) $m['pillar']=$m['pillar']==='1'?'yes':'no';
            } elseif ($type==='term') {
                $nodes=TermGraph::read((int)$id);$url=get_term_link($obj);
            }
            if ($nodes) {
                $graph=[];
                foreach ($nodes as $index=>$node) $graph[(is_string($node['@type'])?$node['@type']:'Node').'-'.($index+1)]=$node;
                $m['schema_data']=wp_json_encode($graph,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            }
            if (is_string($url) && ($path=$redirects->permalinkPath($url))) {
                foreach ($redirects->rules() as $rule) {
                    if ($rule['active'] && empty($rule['trashed']) && $rule['match']==='exact' && $rule['source']===$path) {
                        $m['redirect_to']=$rule['destination'];$m['redirect_type']=$rule['code'];break;
                    }
                }
            }
            foreach (self::FIELDS as $key) $outRow[]=$m[$key]??'';
            $directives=array_filter([$m['index']??'',$m['follow']??'']);
            foreach (Settings::ROBOTS as $k) if (!empty($m[$k])) $directives[]=$k;
            $outRow[]=implode(',',$directives);
            $limits=[];
            foreach (Settings::ROBOTS_LIMITS as $k) if (isset($m[$k])) $limits[]=$k.'='.$m[$k];
            $outRow[]=implode(', ',$limits);
            $snapshot=$type==='post'?get_post_meta($id,Exchange::COUNTS,true):[];
            foreach (['outgoing','external','incoming'] as $index=>$k) $outRow[]=$counts[$id][$k]??$snapshot[self::COUNTS[$index]]??'';
            $line($outRow);++$n;
        }
        return $n;
    }
}
