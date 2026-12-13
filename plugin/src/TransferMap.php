<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Stable identities for references. The package never creates a WordPress account or editorial document. */
final class TransferMap
{
    public array $identities=[];
    public array $resolved=[];
    public array $missing=[];
    /** Destination identities referenced by the current record, for revalidation on resume. */
    public array $references=[];
    private int $reserve=0;
    private array $versions=[];
    private array $snapshots=[];
    private array $origins=[];
    private array $used=[];

    public function __construct(private readonly string $origin, private readonly bool $same,
        private readonly array $manual=[], private readonly bool $collect=false, private readonly bool $trace=false)
    {
    }

    public static function identity(string $type,int $id): ?array
    {
        if ($type==='post') {
            $p=get_post($id);
            if (!$p || in_array($p->post_status,['auto-draft','trash'],true)) {
                return null;
            }
            $path=$p->post_type==='attachment' ? get_post_meta($id,'_wp_attached_file',true) : get_page_uri($p);
            if (empty($path) && $p->post_type===Schema::MODEL) {
                $path=sanitize_title($p->post_title);
            }
            return ['type'=>$p->post_type,'path'=>(string)$path];
        }
        if ($type==='term') {
            $term=get_term($id);
            if (!$term instanceof \WP_Term) {
                return null;
            }
            $pieces=[];
            foreach (array_reverse(get_ancestors($id,$term->taxonomy,'taxonomy')) as $parent) {
                $pieces[]=get_term($parent,$term->taxonomy)->slug;
            }
            $pieces[]=$term->slug;
            return ['type'=>$term->taxonomy,'path'=>implode('/',$pieces)];
        }
        if ($type==='user' && is_user_member_of_blog($id) && ($user=get_userdata($id))) {
            return ['type'=>'user','path'=>$user->user_nicename];
        }
        return null;
    }

    public function resolve(array $identities): void
    {
        global $wpdb;
        $this->identities=$identities;
        foreach ($identities as $key=>$descriptor) {
            if (!preg_match('/^(post|term|user):([1-9]\d*)$/D',(string)$key,$matches)
                || !is_array($descriptor) || !is_string($descriptor['type']??null) || !is_string($descriptor['path']??null)) {
                throw new RuntimeException('Identidade de origem inválida.');
            }
            [, $kind,$old]=$matches;
            $type=$descriptor['type'];
            $path=$descriptor['path'];
            $dest=null;
            if (isset($this->manual[$key])) {
                $choice=filter_var($this->manual[$key],FILTER_VALIDATE_INT);
                if ($choice===0) {
                    $this->resolved[$key]=0;
                    continue;
                }
                if ($choice>0 && (self::identity($kind,$choice)['type']??null)===$type) {
                    $dest=$choice;
                }
            } elseif ($this->same && self::identity($kind,(int)$old)===$descriptor) {
                $dest=(int)$old;
            } elseif (!$this->same && $path!=='') {
                if ($kind==='post') {
                    if ($type==='attachment') {
                        $rows=WorkStore::rows("SELECT post_id AS id FROM %i WHERE meta_key='_wp_attached_file' AND meta_value=%s LIMIT 2",
                            $wpdb->postmeta,$path);
                    } else {
                        $rows=WorkStore::rows("SELECT ID AS id FROM %i WHERE post_type=%s AND (post_name=%s OR post_name='') AND post_status<>'trash'",
                            $wpdb->posts,$type,basename($path));
                    }
                    $rows=array_values(array_filter($rows,static fn($row)=>self::identity('post',(int)$row['id'])===$descriptor));
                    if (count($rows)===1) {
                        $dest=(int)$rows[0]['id'];
                    } elseif (!$rows && $type===Schema::MODEL) {
                        $dest=$this->reserveModel();
                    }
                } elseif ($kind==='term' && taxonomy_exists($type)) {
                    $parent=0;
                    foreach (explode('/',$path) as $slug) {
                        $terms=get_terms(['taxonomy'=>$type,'parent'=>$parent,'slug'=>$slug,'hide_empty'=>false,'fields'=>'ids']);
                        if (is_wp_error($terms) || count($terms)!==1) {
                            $parent=0;
                            break;
                        }
                        $parent=(int)$terms[0];
                    }
                    $dest=$parent;
                }
            } elseif ($this->same && $kind==='post' && $type===Schema::MODEL && !get_post((int)$old)) {
                $dest=(int)$old;
            }
            if (!$dest || isset($this->used[$kind.':'.$dest])) {
                $this->missing[$key]=$descriptor;
                continue;
            }
            $this->used[$kind.':'.$dest]=true;
            $this->resolved[$key]=$dest;
        }
    }

    private function reserveModel(): int
    {
        global $wpdb;
        if (!$this->reserve) {
            $this->reserve=(int)WorkStore::rows('SELECT COALESCE(MAX(ID),0)+1 AS n FROM %i',$wpdb->posts)[0]['n'];
        }
        return $this->reserve++;
    }

    public function id(string $kind,mixed $value): mixed
    {
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string)$value) || (int)$value<=0) {
            return $value;
        }
        $key=$kind.':'.(int)$value;
        if ($this->trace) {
            $this->identities[$key]=true;
            return $value;
        }
        if ($this->collect) {
            $this->identities[$key]??=self::identity($kind,(int)$value)??['type'=>'absent','path'=>''];
            return $value;
        }
        if (!array_key_exists($key,$this->resolved)) {
            throw new RuntimeException('Referência ausente ou ambígua no pacote.');
        }
        $id=$this->resolved[$key];
        if (!$id) {
            throw new TransferExcluded();
        }
        $this->references[$kind.':'.$id]=true;
        return is_string($value) ? (string)$id : $id;
    }

    /** Translate only a complete internal URL, with its path boundary. Never touch prose or third-party URLs. */
    public function url(string $url): string
    {
        if ($this->collect || $this->same || $url==='' || !str_starts_with($url,$this->origin)) {
            return $url;
        }
        $tail=substr($url,strlen($this->origin));
        if ($tail!=='' && !in_array($tail[0],['/','#','?'],true)) {
            return $url;
        }
        return untrailingslashit(home_url()).$tail;
    }

    /** Rebind only verified originals. A mismatched old checksum must continue to flag manual edits. */
    public function version(int $id,array $original,array $model,array $titles): void
    {
        $this->versions[$id]=[hash('sha256',serialize($original)),hash('sha256',serialize($model))];
        $this->snapshots[$id]=[hash('sha256',serialize([$titles[0],$original])),hash('sha256',serialize([$titles[1],$model]))];
    }

    public function snapshot(int $id,array $record): array
    {
        $pair=$this->snapshots[$id]??null;
        if ($pair && ($record['snapshot']??null)===$pair[0]) {
            $record['snapshot']=$pair[1];
        }
        return $record;
    }

    public function translate(mixed $v,string $field='',string $parent=''): mixed
    {
        if (is_array($v)) {
            $result=[];
            foreach ($v as $key=>$child) {
                $name=(string)$key;
                if ($field==='maps' && is_array($child) && isset($child['terms'],$child['id'])) {
                    $child['id']=$this->id('post',$child['id']);
                    $result[$key]=$this->translate($child,$name,$field);
                } elseif (in_array($field,['include_terms','exclude_terms'],true) && is_array($child)) {
                    $result[$key]=array_map(fn($item)=>$this->id('term',$item),$child);
                } elseif ($field===PageSpeed::OPTION && $name==='ids' && is_array($child)) {
                    $result[$key]=array_map(fn($item)=>$this->id('post',$item),$child);
                } elseif ($field==='editor_import' && $name==='id') {
                    $result[$key]=$this->id('post',$child);
                } elseif ($name==='source_owner' && ($v['source_kind']??'')==='shortcode') {
                    $result[$key]=$this->id('post',$child);
                } elseif ($name==='value' && isset($v['condition'],$v['category'],$v['type'])) {
                    $kind=!empty($v['postTaxonomy']) || ($v['category']==='archive' && taxonomy_exists($v['type']))
                        ? 'term' : ($v['type']==='author'?'user':'post');
                    $result[$key]=$this->id($kind,$child);
                } elseif (in_array($name,['include','exclude','models','removed_models','excluded_posts','post_ids','target_ids',
                    'source_ids','excluded','excluded_ids','term_ids','excluded_terms','excluded_authors','exclude_users','ignored_targets'],true)
                    && is_array($child) && array_is_list($child) && !array_filter($child,'is_array')) {
                    $type=match($name) {
                        'term_ids','excluded_terms'=>'term','excluded_authors','exclude_users'=>'user', default=>'post',
                    };
                    $result[$key]=array_map(fn($item)=>$this->id($type,$item),$child);
                } else {
                    $result[$key]=$this->translate($child,$name,$field);
                }
            }
            if ($this->collect || $this->trace) {
                return $result;
            }
            if ($field==='editor_import' && isset($result['id'],$this->versions[$result['id']])) {
                [$old,$new]=$this->versions[$result['id']];
                if (($result['version']??null)===$old) {
                    $result['version']=$new;
                }
            }
            if ($field===Redirects::OPTION) {
                foreach ($v as $id=>$rule) {
                    if (isset($rule['legacy']['signature'])) {
                        $signature=$rule['legacy']['signature'];
                        $next=$result[$id];
                        unset($rule['legacy'],$next['legacy']);
                        if ($signature===hash('sha256',serialize($rule))) {
                            $result[$id]['legacy']['signature']=hash('sha256',serialize($next));
                        }
                    }
                }
            }
            if ($field===AutoLinks::OPTION) {
                foreach ($v['maps']??[] as $id=>$old) {
                    $this->origins['legacy:'.hash('sha256',WorkStore::json($old))]='legacy:'.hash('sha256',WorkStore::json($result['maps'][$id]));
                }
            }
            if ($field===KeywordMaps::OPTION) {
                foreach ($result as $id=>$rule) {
                    if (isset($this->origins[$rule['origin']??''])) {
                        $result[$id]['origin']=$this->origins[$rule['origin']];
                    }
                }
            }
            if ($field===Trends::SAVED) {
                $saved=[];
                foreach ($result as $item) {
                    if (!isset($item['post_id'],$item['query']) || !is_array($item['query'])) {
                        throw new RuntimeException('Consulta de tendências inválida.');
                    }
                    $saved[hash('sha256',WorkStore::json([$item['post_id'],$item['query']]))]=$item;
                }
                return $saved;
            }
            return $result;
        }
        $kind=match($field) {
            'page_id','post_id','primary_model','attachment_id','image_id','logo_id','target_id','source_post_id',
            'csgs_seo_redirect_fallback_post'=>'post',
            'primary_term','term_id'=>'term','user_id','author_id'=>'user',default=>'',
        };
        if ($kind!=='') {
            return $this->id($kind,$v);
        }
        return is_string($v) ? $this->url($v) : $v;
    }
}

final class TransferExcluded extends RuntimeException
{
}
