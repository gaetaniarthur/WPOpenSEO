<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class ExchangeSources
{
    private const MAP=[
        'yoast'=>[
            '_yoast_wpseo_title'=>'title','_yoast_wpseo_metadesc'=>'description','_yoast_wpseo_focuskw'=>'focus_keyword',
            '_yoast_wpseo_canonical'=>'canonical','_yoast_wpseo_opengraph-title'=>'social_title',
            '_yoast_wpseo_opengraph-description'=>'social_description','_yoast_wpseo_opengraph-image'=>'social_image',
            '_yoast_wpseo_twitter-title'=>'twitter_title','_yoast_wpseo_twitter-description'=>'twitter_description',
            '_yoast_wpseo_twitter-image'=>'twitter_image','_yoast_wpseo_meta-robots-noindex'=>'noindex',
            '_yoast_wpseo_meta-robots-nofollow'=>'nofollow','_yoast_wpseo_is_cornerstone'=>'pillar',
            '_yoast_wpseo_primary_category'=>'primary_term','_yoast_wpseo_bctitle'=>'breadcrumb_title',
        ],
        'seopress'=>[
            '_seopress_titles_title'=>'title','_seopress_titles_desc'=>'description','_seopress_analysis_target_kw'=>'focus_keyword',
            '_seopress_robots_canonical'=>'canonical','_seopress_social_fb_title'=>'social_title',
            '_seopress_social_fb_desc'=>'social_description','_seopress_social_fb_img'=>'social_image',
            '_seopress_social_twitter_title'=>'twitter_title','_seopress_social_twitter_desc'=>'twitter_description',
            '_seopress_social_twitter_img'=>'twitter_image','_seopress_robots_index'=>'noindex',
            '_seopress_robots_follow'=>'nofollow','_seopress_robots_breadcrumbs'=>'breadcrumb_title',
            '_seopress_robots_archive'=>'noarchive','_seopress_robots_snippet'=>'nosnippet','_seopress_robots_imageindex'=>'noimageindex',
            '_seopress_redirections_enabled'=>'redirect_enabled','_seopress_redirections_value'=>'redirect_to','_seopress_redirections_type'=>'redirect_type',
        ],
        'aioseo'=>[
            '_aioseop_title'=>'title','_aioseop_description'=>'description','_aioseop_keywords'=>'focus_keyword',
            '_aioseop_custom_link'=>'canonical','_aioseop_noindex'=>'noindex','_aioseop_nofollow'=>'nofollow',
        ],
    ];

    public static function read(string $source,string $type,int $after): array
    {
        global $wpdb;
        $rows=[];
        $table=_get_meta_table($type);
        $column=$type.'_id';
        $mapping=self::MAP[$source];
        if ($type==='user' && $source==='yoast') {
            $mapping=['wpseo_title'=>'title','wpseo_metadesc'=>'description','wpseo_noindex_author'=>'noindex']+$mapping;
        }
        $sql="SELECT DISTINCT %i FROM %i WHERE %i>%d AND meta_key IN (".implode(',',array_fill(0,count($mapping),'%s')).') ORDER BY %i LIMIT 101';
        $ids=$wpdb->get_col($wpdb->prepare($sql,[$column,$table,$column,$after,...array_keys($mapping),$column]));
        foreach ($ids as $id) {
            $values=$wpdb->get_results($wpdb->prepare("SELECT meta_key,meta_value FROM %i WHERE %i=%d AND meta_key IN (".
                implode(',',array_fill(0,count($mapping),'%s')).') AND LENGTH(meta_value)<65536',[$table,$column,(int)$id,...array_keys($mapping)]));
            foreach ($values as $v) $rows[$id][$mapping[$v->meta_key]]=$v->meta_value;
        }
        if ($source==='yoast' && $type==='term') {
            foreach ((array)get_option('wpseo_taxonomy_meta',[]) as $terms) {
                foreach ((array)$terms as $id=>$values) {
                    if ((int)$id<=$after || !is_array($values)) continue;
                    foreach ($mapping as $key=>$name) {
                        $old=substr($key,7);
                        if (isset($values[$old]) && is_scalar($values[$old])) $rows[$id][$name]=(string)$values[$old];
                    }
                    if (!empty($values['wpseo_noindex'])) $rows[$id]['noindex']=$values['wpseo_noindex'];
                    if (!empty($values['wpseo_desc'])) $rows[$id]['description']=$values['wpseo_desc'];
                }
            }
        }
        if ($source==='aioseo' && $type!=='user') {
            $table=$wpdb->prefix.'aioseo_'.$type.'s';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===$table) {
                foreach ($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE %i>%d ORDER BY %i LIMIT 101',$table,$column,$after,$column),ARRAY_A) as $row) {
                    $id=(int)$row[$column];
                    foreach (['title'=>'title','description'=>'description','canonical_url'=>'canonical','og_title'=>'social_title',
                        'og_description'=>'social_description','og_image_custom_url'=>'social_image','twitter_title'=>'twitter_title',
                        'twitter_description'=>'twitter_description','twitter_image_custom_url'=>'twitter_image','pillar_content'=>'pillar',
                        'keyphrases'=>'keyphrases','keywords'=>'focus_keyword'] as $key=>$name) {
                        if (isset($row[$key]) && $row[$key]!=='') $rows[$id][$name]=$row[$key];
                    }
                    if (empty($row['robots_default'])) {
                        foreach (['noindex','nofollow','noarchive','nosnippet','noimageindex'] as $k)
                            if (!empty($row['robots_'.$k])) $rows[$id][$k]='1';
                    }
                    $words=json_decode($row['keyphrases']??'',true);
                    if (!empty($words['focus']['keyphrase'])) $rows[$id]['focus_keyword']=$words['focus']['keyphrase'];
                    unset($rows[$id]['keyphrases']);
                }
            }
        }
        ksort($rows,SORT_NUMERIC);
        return array_slice($rows,0,100,true);
    }

    public static function redirects(int $after): array
    {
        global $wpdb;
        $table=$wpdb->prefix.'redirection_items';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table) throw new RuntimeException('Tabela do Redirection ausente.');
        return $wpdb->get_results($wpdb->prepare('SELECT id,url,regex,match_type,action_type,action_code,action_data,status FROM %i WHERE id>%d ORDER BY id LIMIT 100',$table,$after),ARRAY_A);
    }

    public static function schemaPro(): array
    {
        $g=(array)get_option('wp-schema-pro-general-settings',[]);
        $profiles=(array)get_option('wp-schema-pro-social-profiles',[]);
        $global=(array)get_option('wp-schema-pro-global-schemas',[]);
        $person=($g['site-represent']??'')==='person';
        $logo=$g['site-logo-custom']??'';
        if (is_array($logo)) $logo=$logo['url']??$logo['id']??'';
        $entity=['type'=>$person?'Person':'Organization','name'=>sanitize_text_field($g[$person?'person-name':'site-name']??''),
            'logo'=>Settings::url(is_numeric($logo)?wp_get_attachment_url((int)$logo):$logo),
            'same_as'=>array_values(array_filter(array_map([Settings::class,'url'],array_filter($profiles,'is_string'))))];
        if (!$g && !$profiles && !$global) throw new RuntimeException('Configurações do WP Schema Pro ausentes.');
        return array_filter($entity);
    }

    public static function translate(string $value): string
    {
        return strtr($value,[
            '%%title%%'=>'%title%','%%post_title%%'=>'%title%','%%sitetitle%%'=>'%sitename%','%%sitename%%'=>'%sitename%',
            '%%sitedesc%%'=>'%sitedesc%','%%tagline%%'=>'%sitedesc%','%%sep%%'=>'%sep%','%%excerpt%%'=>'%excerpt%',
            '%%post_excerpt%%'=>'%excerpt%','%%category%%'=>'%category%','%%tag%%'=>'%tag%','%%focuskw%%'=>'%focuskw%',
            '%%date%%'=>'%date%','%%modified%%'=>'%modified%','%%name%%'=>'%name%','%%page%%'=>'%page%',
            '%%term_title%%'=>'%term%','%%term_description%%'=>'%term_description%','%%primary_category%%'=>'%category%',
            '#post_title'=>'%title%','#site_title'=>'%sitename%','#separator_sa'=>'%sep%','#post_excerpt'=>'%excerpt%',
            '#site_tagline'=>'%sitedesc%','#author_name'=>'%name%','#post_date'=>'%date%','#post_modified_date'=>'%modified%',
        ]);
    }
}
