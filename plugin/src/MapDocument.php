<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** Plan and apply the same exact bytes. Never modify a shared reusable block or a dynamic Elementor setting. */
final class MapDocument
{
    private AutoLinks $links;
    private array $options;
    private int $count=0;
    private array $examples=[];

    public function __construct(private int $source,private array $map)
    {
        $this->links=new AutoLinks();
        $this->options=KeywordMaps::options($map);
    }

    public function plan(?array $before): array
    {
        if (!$before) {
            return ['reason'=>'incompatible'];
        }
        if (!current_user_can('edit_post',$this->source) || $this->links->excluded($this->source,$this->options)) {
            return ['reason'=>'excluded'];
        }
        $target=$this->map['target_id'];
        if ($target===$this->source || ($target && (!AutoLinks::publicPost($target) || get_permalink($target)!==$this->map['url']))) {
            return ['reason'=>'destination'];
        }
        $source=AutoLinks::publicPost($this->source);
        if (!$source) {
            return ['reason'=>'unavailable'];
        }
        $key=AutoLinks::destinationKey($this->map['url'])?:$this->map['url'];
        foreach ((new LinkExtractor())->links($source) as $link) {
            if (($target && $link['target_id']===$target) || (AutoLinks::destinationKey($link['url'])?:$link['url'])===$key) {
                return ['reason'=>'linked'];
            }
        }
        $after=$before;
        if ($before['mode']==='builder') {
            try {
                $elements=json_decode($before['elementor'],false,128,JSON_THROW_ON_ERROR);
                if (!is_array($elements) || !$elements) {
                    return ['reason'=>'incompatible'];
                }
                $this->walk($elements);
                if ($this->count) {
                    $after['elementor']=json_encode($elements,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION,128);
                    // The post_content mirror may be empty or plain text. Only update a matching mirror.
                    $mirror=$this->options;
                    $mirror['limit']=$this->count;
                    [$copy,$n]=$this->links->insert($before['content'],$this->source,$mirror,false);
                    if ($n===$this->count && wp_strip_all_tags($copy)===wp_strip_all_tags($before['content'])) {
                        $after['content']=$copy;
                    }
                }
            } catch (\JsonException|RuntimeException $e) {
                return ['reason'=>'incompatible'];
            }
        } elseif (has_blocks($before['content'])) {
            $blocks=parse_blocks($before['content']);
            $this->blocks($blocks);
            if ($this->count) {
                $after['content']=serialize_blocks($blocks);
            }
        } else {
            $after['content']=$this->html($before['content']);
        }
        if (!$this->count) {
            return ['reason'=>'unmatched'];
        }
        if (strlen(WorkStore::json([$before,$after]))>5*MB_IN_BYTES) {
            return ['reason'=>'oversized'];
        }
        return ['before'=>$before,'after'=>$after,'count'=>$this->count,'examples'=>$this->examples,
            'rules'=>self::signature($this->source,$this->map)];
    }

    public static function signature(int $id,array $map,bool $lock=false): string
    {
        global $wpdb;
        $taxonomies=get_object_taxonomies(get_post_type($id));
        if ($lock) {
            WorkStore::rows('SELECT term_taxonomy_id FROM %i WHERE object_id=%d FOR UPDATE',$wpdb->term_relationships,$id);
            $pref=WorkStore::rows('SELECT meta_key,meta_value FROM %i WHERE post_id=%d AND meta_key IN (%s,%s) ORDER BY meta_id FOR UPDATE',
                $wpdb->postmeta,$id,AutoLinks::DISABLED,'rank_math_auto_linking_disabled');
            $values=array_column($pref,'meta_value','meta_key');
            $disabled=in_array($values[AutoLinks::DISABLED]??$values['rank_math_auto_linking_disabled']??'',['1','on','true'],true);
        } else {
            $disabled=AutoLinks::disabled($id);
        }
        $ids=$taxonomies?wp_get_object_terms($id,$taxonomies,['fields'=>'tt_ids','cache_results'=>!$lock]):[];
        if (is_wp_error($ids)) {
            throw new RuntimeException('Falha na leitura de termos.');
        }
        sort($ids);
        $target=$map['url'];
        if ($map['target_id']) {
            if ($lock) {
                $raw=WorkStore::rows('SELECT * FROM %i WHERE ID=%d FOR UPDATE',$wpdb->posts,$map['target_id'])[0]??null;
                $post=$raw && $raw['post_status']==='publish' && $raw['post_password']==='' && in_array($raw['post_type'],Settings::types(),true)
                    ? new \WP_Post((object)$raw) : null;
            } else {
                $post=AutoLinks::publicPost($map['target_id']);
            }
            $target=$post?get_permalink($post):null;
        }
        return hash('sha256',WorkStore::json([$map,KeywordMaps::options($map),$disabled,$ids,$target]));
    }

    private function html(string $html,bool $inline=false): string
    {
        $left=($this->options['repeat']?$this->options['limit']:1)-$this->count;
        if ($left<=0 || trim($html)==='' || str_contains($html,'[elementor-tag') || str_contains($html,'{{')) {
            return $html;
        }
        $options=$this->options;
        $options['limit']=$left;
        $wrap=$inline && !preg_match('~<(p|li|h[1-6]|ul|div|ol|section)\b~i',$html);
        $body=$wrap?'<p>'.$html.'</p>':$html;
        [$updated,$made]=$this->links->insert($body,$this->source,$options,false);
        if (!$made) {
            return $html;
        }
        $updated=$wrap?substr($updated,3,-4):$updated;
        if (count($this->examples)<3) {
            $pos=mb_strpos($updated,'<a href="'.esc_url($this->map['url']).'"');
            $this->examples[]=[mb_substr($html,max(0,(int)$pos-55),170),mb_substr($updated,max(0,(int)$pos-55),250)];
        }
        $this->count+=$made;
        return $updated;
    }

    private function blocks(array &$blocks): void
    {
        foreach ($blocks as &$block) {
            $name=$block['blockName'];
            if (in_array($name,['core/block','core/code','core/preformatted','core/shortcode','core/html','core/template-part'],true)) {
                continue;
            }
            $classes=preg_split('/\s+/',$block['attrs']['className']??'');
            if (array_intersect($classes,[...$this->options['classes'],'csgs-seo-no-autolink'])) {
                continue;
            }
            if (!empty($block['innerBlocks'])) {
                $this->blocks($block['innerBlocks']);
                continue;
            }
            if (!in_array($name,[null,'core/freeform','core/paragraph','core/heading','core/list-item','core/list'],true)
                || !empty($block['attrs']['metadata']['bindings'])) {
                continue;
            }
            foreach ($block['innerContent'] as $i=>$html) {
                if (is_string($html)) {
                    $block['innerContent'][$i]=$this->html($html);
                }
            }
        }
    }

    private function walk(array &$elements): void
    {
        foreach ($elements as $el) {
            if (!is_object($el) || !isset($el->id)) {
                throw new RuntimeException('Estrutura Elementor incompleta.');
            }
            $settings=$el->settings??null;
            if (is_object($settings)) {
                $classes=preg_split('/\s+/',(string)($settings->_css_classes??''));
                if (array_intersect($classes,[...$this->options['classes'],'csgs-seo-no-autolink'])) {
                    continue;
                }
                $type=$el->widgetType??'';
                if ($type==='text-editor' || $type==='accordion' || $type==='tabs' || $type==='toggle'
                    || $type==='icon-box' || $type==='image-box' || ($type==='heading' && $this->options['headings'] && empty($settings->link->url))) {
                    $this->fields($settings,$type);
                }
            }
            if (is_array($el->elements??null)) {
                $this->walk($el->elements);
            }
        }
    }

    private function fields(object $settings,string $type): void
    {
        foreach ($settings as $key=>$value) {
            if (str_starts_with($key,'_') || isset($settings->__dynamic__->$key) || isset($settings->__globals__->$key)) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $row) {
                    if (is_object($row)) {
                        $this->fields($row,$type);
                    }
                }
            } elseif (is_string($value) && LinkExtractor::isHtmlSetting($key)
                && (in_array($key,['editor','description','tab_content'],true) || ($type==='heading' && $key==='title'))) {
                $settings->$key=$this->html($value,true);
            }
        }
    }
}
