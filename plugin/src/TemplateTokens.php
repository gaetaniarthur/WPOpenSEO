<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class TemplateTokens
{
    private const EXTRA = '~^%(?:(?:category|tag|categories|tags|focuskw|id|url|excerpt_only)|customfield\([A-Za-z][A-Za-z0-9_.-]{0,99}\)|(?:date|modified)\([a-zA-Z0-9., :/_-]{1,40}\))%$~D';

    public static function supported(string $token): bool
    {
        return preg_match(self::EXTRA,$token)===1 && (!str_starts_with($token,'%customfield(') || self::visible(substr($token,13,-2)));
    }

    private static function visible(string $key): bool
    {
        return $key!=='' && !is_protected_meta($key,'post') && !preg_match('/pass|secret|token|credential|auth|api.?key|private|salt|nonce|session|cookie|billing|payment/i',$key);
    }

    public static function excerpt(WP_Post $post): string
    {
        if ($post->post_excerpt!=='') return $post->post_excerpt;
        if ($post->post_password!=='') return '';
        $html=strip_shortcodes($post->post_content);
        $html=preg_replace('~</(?:p|h[1-6]|div|li|section)>|<br\s*/?>~i',' ',$html)??'';
        $text=trim(wp_strip_all_tags($html,true));
        if ($text==='' && get_post_meta($post->ID,'_elementor_edit_mode',true)==='builder') {
            $raw=get_post_meta($post->ID,'_elementor_data',true);
            if (is_string($raw) && strlen($raw)<4*MB_IN_BYTES) {
                $visit=static function(array $list)use(&$visit,&$text):void{
                    foreach ($list as $node) {
                        if (strlen($text)>500) return;
                        $s=$node['settings']??[];
                        if (in_array($node['widgetType']??'',['text-editor','heading'],true)) {
                            $v=$s['editor']??$s['title']??'';
                            if (is_string($v)) $text.=' '.wp_strip_all_tags(strip_shortcodes($v),true);
                        }
                        if (is_array($node['elements']??null)) $visit($node['elements']);
                    }
                };
                $visit((array)json_decode($raw,true,50));
            }
        }
        return wp_html_excerpt(trim($text),160,'…');
    }

    public static function values(WP_Post $post, Settings $settings): array
    {
        $categories=get_the_terms($post,'category');
        $tags=get_the_terms($post,'post_tag');
        $cats=is_array($categories)?array_column($categories,'name'):[];
        $names=is_array($tags)?array_column($tags,'name'):[];
        $primary=$settings->primaryTerm($post);
        $focus=$settings->post($post->ID)['focus_keyword']??'';
        return [
            '%category%'=>$primary?->taxonomy==='category'?$primary->name:($cats[0]??''),
            '%tag%'=>$names[0]??'', '%categories%'=>implode(', ',$cats), '%tags%'=>implode(', ',$names),
            '%id%'=> (string)$post->ID,'%url%'=>get_permalink($post)?:'',
            '%focuskw%'=>trim(explode(',',(string)$focus)[0]),'%excerpt_only%'=>$post->post_excerpt,
        ];
    }

    public static function parameters(string $text,array $variables): array
    {
        if (empty($variables['%id%']) || !str_contains($text,'(')) return [];
        $post=get_post((int)$variables['%id%']);
        if (!$post) return [];
        preg_match_all('~%(date|modified|customfield)\(([^()%]{1,100})\)%~',$text,$matches,PREG_SET_ORDER);
        $result=[];
        foreach ($matches as [$token,$type,$value]) {
            $result[$token]='';
            if (!self::supported($token)) continue;
            if ($type==='customfield') {
                if ($post->post_password!=='' || !apply_filters('seo_maxxing/public_template_field',true,$value,$post)) continue;
                $field=get_post_meta($post->ID,$value,true);
                if (is_scalar($field)) $result[$token]=wp_strip_all_tags(mb_substr((string)$field,0,500));
            } else {
                $result[$token]=($type==='date'?get_the_date($value,$post):get_the_modified_date($value,$post))?:'';
            }
        }
        return $result;
    }
}
