<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Bounded traversal. Never run shortcodes, dynamic blocks or remote lookups while building XML. */
final class ImageSources
{
    public const POLICY='_seo_maxxing_sitemap_image';
    public const LEGACY='rank_math_exclude_sitemap';

    /** Map an excluded attachment to its full URL and the sub-sizes used in HTML. */
    private static array $hidden=[];

    public static function register(): void
    {
        add_filter('attachment_fields_to_edit',[self::class,'mediaField'],10,2);
        add_filter('attachment_fields_to_save',[self::class,'saveMediaField'],10,2);
    }

    private static function canEdit(int $id): bool
    {
        return $id>0 && get_post_type($id)==='attachment' && wp_attachment_is_image($id)
            && current_user_can('edit_post',$id) && current_user_can('seo_maxxing_sitemap');
    }

    public static function mediaField(array $fields,\WP_Post $media): array
    {
        $id=(int)$media->ID;
        if (!self::canEdit($id)) return $fields;
        $field='attachments['.$id.']';
        $value=get_post_meta($id,self::POLICY,true);
        $default=get_post_meta($id,self::LEGACY,true)?'Padrão (excluída pela regra anterior)':'Padrão (permitida)';
        $html='<select name="'.$field.'[sx_image_policy]" aria-label="Imagem no sitemap XML">';
        foreach ([''=>$default,'exclude'=>'Excluir do sitemap','allow'=>'Permitir no sitemap'] as $key=>$label) {
            $html.='<option value="'.$key.'" '.selected($value,$key,false).'>'.esc_html($label).'</option>';
        }
        $html.='</select><input type="hidden" name="'.$field.'[sx_image_nonce]" value="'.esc_attr(wp_create_nonce('sx-image-'.$id)).'">';
        $fields['sx_image_policy']=['label'=>'Sitemap XML','input'=>'html','html'=>$html,
            'helps'=>'Afeta a imagem neste site, sem alterar sua exibição na página.'];
        return $fields;
    }

    public static function saveMediaField(array $post,array $input): array
    {
        $id=absint($post['ID']??0);
        $value=$input['sx_image_policy']??null;
        $nonce=$input['sx_image_nonce']??null;
        if (in_array($value,['','exclude','allow'],true) && self::canEdit($id)
            && is_string($nonce) && wp_verify_nonce($nonce,'sx-image-'.$id)) {
            if ($value==='') delete_post_meta($id,self::POLICY);
            else update_post_meta($id,self::POLICY,$value);
        }
        return $post;
    }

    public static function reset(): void
    {
        unset(self::$hidden[get_current_blog_id()]);
    }

    private static function key(string $url): string
    {
        return preg_replace('~^https?:~i','',rawurldecode(preg_split('/[?#]/',$url,2)[0]));
    }

    /** One lookup per site and request, instead of a reverse lookup per inline image. */
    private static function denied(string $url): bool
    {
        $blog=get_current_blog_id();
        if (!isset(self::$hidden[$blog])) {
            self::$hidden[$blog]=[];
            $ids=get_posts(['post_type'=>'attachment','post_status'=>['inherit','publish','private'],
                'fields'=>'ids','numberposts'=>-1,'cache_results'=>false,'no_found_rows'=>true,'orderby'=>'none',
                'meta_query'=>['relation'=>'OR',['key'=>self::POLICY,'value'=>'exclude'],['key'=>self::LEGACY,'compare'=>'EXISTS']]]);
            foreach (array_chunk($ids,200) as $batch) {
                _prime_post_caches($batch,false,true);
                foreach ($batch as $id) {
                    $choice=get_post_meta($id,self::POLICY,true);
                    if ($choice==='allow' || ($choice!=='exclude' && !get_post_meta($id,self::LEGACY,true))) continue;
                    $src=wp_get_attachment_url($id);
                    if (!$src) continue;
                    $key=self::key($src);
                    self::$hidden[$blog][$key]=true;
                    $info=wp_get_attachment_metadata($id);
                    if (!is_array($info)) continue;
                    $other=array_column((array)($info['sizes']??[]),'file');
                    $other[]=$info['original_image']??'';
                    foreach ($other as $file) {
                        if (is_string($file) && $file!=='') self::$hidden[$blog][dirname($key).'/'.basename($file)]=true;
                    }
                }
            }
        }
        return isset(self::$hidden[$blog][self::key($url)]);
    }

    public static function fields(mixed $values): array
    {
        $values=is_string($values)?preg_split('/[\s,]+/',$values):$values;
        $out=[];
        foreach ((array)$values as $k) {
            if (is_string($k)&&preg_match('/^[\pL0-9][\pL0-9_.:-]{0,127}$/uD',$k) && !is_protected_meta($k,'post')) $out[$k]=$k;
            if (count($out)>=50) break;
        }
        return array_values($out);
    }

    private static function url(mixed $v): string
    {
        if (is_numeric($v)) {
            $id=absint($v);
            if (!$id || !wp_attachment_is_image($id) || get_post_status($id)!=='publish') return '';
            $parent=wp_get_post_parent_id($id);
            if ($parent && get_post_field('post_password',$parent)!=='') return '';
            $v=wp_get_attachment_image_url($id,'full');
        }
        if (!is_string($v)) return '';
        if (str_starts_with($v,'//')) $v=(is_ssl()?'https:':'http:').$v;
        elseif (str_starts_with($v,'/')) $v=LinkExtractor::absoluteUrl($v,home_url('/'));
        return Settings::url($v);
    }

    private static function gallery(\WP_Post $post): \Generator
    {
        if (!has_shortcode($post->post_content,'gallery')) return;
        $rx=get_shortcode_regex(['gallery']);
        if (!preg_match_all('/'.$rx.'/s',$post->post_content,$matches,PREG_SET_ORDER)) return;
        foreach ($matches as $short) {
            if ($short[1]==='[' || $short[6]===']') continue;
            $a=shortcode_parse_atts($short[3]);
            $ids=wp_parse_id_list($a['ids']??$a['include']??'');
            if (!$ids) {
                $parent=absint($a['id']??$post->ID);
                if (!$parent || get_post_status($parent)!=='publish' || get_post_field('post_password',$parent)!=='') continue;
                $ids=get_posts(['post_parent'=>$parent,'post_type'=>'attachment','post_mime_type'=>'image',
                    'post_status'=>'inherit','fields'=>'ids','numberposts'=>1000,'orderby'=>'menu_order ID','order'=>'ASC',
                    'exclude'=>wp_parse_id_list($a['exclude']??'')]);
            }
            foreach ($ids as $id) yield $id;
        }
    }

    private static function widgets(array $list,int &$budget): \Generator
    {
        foreach ($list as $w) {
            if (--$budget<0) return;
            if (!is_array($w)) continue;
            $s=$w['settings']??[];
            if (is_array($s)) {
                foreach (['image','background_image','poster','image_overlay'] as $key) {
                    if (isset($s[$key])) yield $s[$key];
                }
                foreach (['gallery','wp_gallery','carousel','slides','image_carousel'] as $key) {
                    foreach ((array)($s[$key]??[]) as $item) yield $item;
                }
            }
            if (!empty($w['elements']) && is_array($w['elements'])) yield from self::widgets($w['elements'],$budget);
        }
    }

    private static function candidates(\WP_Post $post,array $fields): \Generator
    {
        $html=new \WP_HTML_Tag_Processor($post->post_content);
        while ($html->next_tag('IMG')) {
            if (null!==$html->get_attribute('data-sitemapexclude')) continue;
            $class=$html->get_attribute('class');
            if ($html->get_attribute('src') && is_string($class) && !str_contains($class,'size-full')
                && preg_match('/(?:^|\s)wp-image-([1-9]\d*)(?:\s|$)/D',$class,$match)
                && wp_attachment_is_image((int)$match[1])) {
                yield (int)$match[1];
                continue;
            }
            foreach (['data-src','data-lazy-src','data-original','src'] as $k) {
                $src=$html->get_attribute($k);
                if (is_string($src) && ($url=self::url($src))) {
                    yield $url;
                    break;
                }
            }
        }
        if (str_contains($post->post_content,'<!-- wp:gallery')) {
            preg_match_all('/<!-- wp:gallery\s+(\{.+?\})\s*\/?-->/s',$post->post_content,$blocks);
            foreach ($blocks[1] as $json) {
                foreach ((array)(json_decode($json,true,8)['ids']??[]) as $id) yield $id;
            }
        }
        yield from self::gallery($post);
        foreach (self::fields($fields) as $field) {
            foreach (get_post_meta($post->ID,$field,false) as $raw) {
                if (is_array($raw) && array_is_list($raw)) yield from $raw;
                else yield $raw;
            }
        }
        if (get_post_meta($post->ID,'_elementor_edit_mode',true)==='builder') {
            $raw=get_post_meta($post->ID,'_elementor_data',true);
            if (is_string($raw) && strlen($raw)<=4*MB_IN_BYTES && is_array($nodes=json_decode($raw,true,48))) {
                $budget=2000;
                yield from self::widgets($nodes,$budget);
            }
        }
        yield from (array)apply_filters('seo_maxxing/sitemap_image_sources',[],$post);
    }

    public static function collect(\WP_Post $post,bool $featured,array $fields): array
    {
        $out=[];
        if ($featured && ($url=get_the_post_thumbnail_url($post,'full')) && !self::denied($url)) $out[$url]=$url;
        $seen=0;
        foreach (self::candidates($post,$fields) as $item) {
            if (++$seen>4000 || count($out)>=1000) break;
            if (is_array($item)) {
                $media=$item['id']??$item['ID']??0;
                $item=$media?:($item['url']??$item['image']['url']??$item['background_image']['url']??'');
            }
            if (($url=self::url($item)) && !self::denied($url)) $out[$url]=$url;
        }
        return array_values($out);
    }
}
