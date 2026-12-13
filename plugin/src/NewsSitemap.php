<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class NewsSitemap
{
    public const NS='http://www.google.com/schemas/sitemap-news/0.9';

    public static function language(string $requested): string
    {
        $value=strtolower(str_replace('_','-',trim($requested)));
        if (in_array($value,['zh-cn','zh-tw'],true)) return $value;
        $base=explode('-',$value)[0];
        return preg_match('/^[a-z]{2,3}$/D',$base)?$base:'';
    }

    public static function options(array $input): array
    {
        $exclude=[];
        $types=array_values(array_intersect(Settings::types(),array_filter((array)($input['types']??[]),'is_string')));
        foreach ($types as $type) {
            $ids=$input['excluded'][$type]??'';
            if (is_string($ids)||is_array($ids)) $exclude[$type]=array_values(array_filter(wp_parse_id_list($ids)));
        }
        $name=mb_substr(sanitize_text_field((string)($input['name']??'')),0,180);
        return ['enabled'=>!empty($input['enabled']) && (bool)$types,'name'=>$name?:get_bloginfo('name'),
            'language'=>self::language((string)($input['language']??''))?:self::language(get_locale())?:'pt',
            'types'=>$types,'excluded'=>$exclude];
    }

    public static function entries(Settings $settings,array $options,?int $now=null): array
    {
        $news=self::options((array)($options['news_config']??[]));
        if (!$news['enabled']) return [];
        $now??=time();
        $start=gmdate('Y-m-d H:i:s',$now-2*DAY_IN_SECONDS);
        $end=gmdate('Y-m-d H:i:s',$now);
        $site=$settings->get();$titles=$settings->titles();$pages=$settings->readingPages();
        $ignored=array_map('intval',(array)($options['excluded_posts']??[]));
        $entries=[];
        global $wpdb;
        $cursor=0;
        $types=$news['types'];
        do {
            $sql="SELECT ID FROM %i WHERE post_type IN (".implode(',',array_fill(0,count($types),'%s')).")
                AND post_status='publish' AND post_password='' AND post_date_gmt>%s AND post_date_gmt<=%s
                AND ID>%d ORDER BY ID LIMIT 200";
            $ids=$wpdb->get_col($wpdb->prepare($sql,[$wpdb->posts,...$types,$start,$end,$cursor]));
            if (!$ids) break;
            _prime_post_caches(array_map('intval',$ids),true,true);
            foreach ($ids as $id) {
                $cursor=(int)$id;
                $post=get_post($cursor);
                if (!$post || $post->post_status!=='publish' || $post->post_password!=='' || in_array($cursor,$ignored,true)
                    || !in_array($post->post_type,$types,true) || !is_post_publicly_viewable($post)) continue;
                $excluded=$news['excluded'][$post->post_type]??[];
                if ($excluded) {
                    foreach (get_object_taxonomies($post->post_type) as $tax)
                        if (has_term($excluded,$tax,$post)) continue 2;
                }
                $fields=$settings->postFields($post,$site,$titles,$pages);
                $url=Sitemap::indexablePostUrl($post,$fields);
                if (!$url || !apply_filters('seo_maxxing/news_include',true,$post)) continue;
                $title=trim(html_entity_decode(wp_strip_all_tags((string)apply_filters('seo_maxxing/news_title',$post->post_title,$post)),ENT_QUOTES|ENT_HTML5,'UTF-8'));
                $date=get_post_time(DATE_W3C,true,$post);
                if (!$date || $title==='' || strtotime($date)<=$now-2*DAY_IN_SECONDS) continue;
                $language=self::language((string)apply_filters('seo_maxxing/news_language',$news['language'],$post))?:$news['language'];
                $entries[]=['loc'=>$url,'lastmod'=>get_post_modified_time(DATE_W3C,true,$post)?:$date,
                    'news'=>['publication'=>$news['name'],'language'=>$language,'date'=>$date,'title'=>$title]];
            }
        } while (count($ids)===200);
        usort($entries,static fn($a,$b)=>[$b['news']['date'],$b['loc']]<=>[$a['news']['date'],$a['loc']]);
        return $entries;
    }

    public static function render(array $entry): void
    {
        printf('<news:news><news:publication><news:name>%s</news:name><news:language>%s</news:language></news:publication><news:publication_date>%s</news:publication_date><news:title>%s</news:title></news:news>',
            esc_xml($entry['publication']),esc_xml($entry['language']),esc_xml($entry['date']),esc_xml($entry['title']));
    }

    public static function settings(string $key,array $options): void
    {
        $config=self::options((array)$options['news_config']);
        $name=esc_attr($key.'[news_config]');
        echo '<h2>Google Notícias</h2>';
        printf('<p><label><input type="checkbox" name="%s[enabled]" value="1" %s> Ativar mapa de notícias das últimas 48 horas</label> · <a href="%s">news-sitemap.xml</a></p>',$name,checked($config['enabled'],true,false),esc_url(home_url('/news-sitemap.xml')));
        printf('<p><label>Nome da publicação <input name="%s[name]" class="regular-text" value="%s"></label> <label>Idioma <input class="small-text" name="%s[language]" value="%s"></label></p>',
            $name,esc_attr($config['name']),$name,esc_attr($config['language']));
        foreach (Settings::types() as $type) {
            printf('<p><label><input type="checkbox" name="%s[types][]" value="%s" %s> %s</label> · <label>Excluir IDs de termos <input name="%s[excluded][%s]" value="%s"></label></p>',
                $name,esc_attr($type),checked(in_array($type,$config['types'],true),true,false),esc_html(get_post_type_object($type)->labels->name),$name,
                esc_attr($type),esc_attr(implode(', ',$config['excluded'][$type]??[])));
        }
        echo '<p>Use o mesmo nome da publicação e seu idioma. As exclusões de posts, a canônica e a diretiva noindex são respeitadas.</p>';
    }
}
