<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Additional tags share the same disclosure rules as Metadata::prepare(). */
final class SocialMetadata
{
    public const LABELS = [
        'byline'=>'Nome de autoria nos cartões de artigos',
        'facebook_page'=>'Página do Facebook', 'facebook_author'=>'Autor padrão no Facebook',
        'x_site'=>'Perfil do site no X', 'x_creator'=>'Criador padrão no X',
        'app_id'=>'ID do aplicativo do Facebook', 'admins'=>'IDs dos administradores do Facebook',
        'logo'=>'Marca-d’água da biblioteca de mídia',
    ];
    public const POSITIONS = [''=>'Desativada','nw'=>'Superior esquerda','n'=>'Superior central','ne'=>'Superior direita',
        'w'=>'Centro à esquerda','center'=>'Centro','e'=>'Centro à direita','sw'=>'Inferior esquerda','s'=>'Inferior central','se'=>'Inferior direita'];
    public static function handle(mixed $text): string
    {
        $text=is_string($text)?trim($text):'';
        return preg_match('~^(?:https?://(?:www\.)?(?:twitter|x)\.com/|@)?([a-zA-Z0-9_]{1,15})/?$~iD',$text,$m)?'@'.$m[1]:'';
    }

    public static function clean(array $input): array
    {
        $out=[];
        foreach (self::LABELS as $key=>$label) {
            $v=is_scalar($input[$key]??null)?trim((string)$input[$key]):'';
            $out[$key]=match($key) {
                'byline'=>mb_substr(sanitize_text_field($v),0,150),
                'x_site','x_creator'=>self::handle($v),
                'admins'=>preg_match('/^\d{1,30}(?:\s*,\s*\d{1,30}){0,29}$/D',$v)?str_replace(' ','',$v):'',
                'app_id'=>preg_match('/^[1-9]\d{0,29}$/D',$v)?$v:'',
                default=>Settings::url($v),
            };
        }
        $out['overlays']=SocialOverlay::library($input['overlays']??[]);
        $out['default_overlay']=SocialOverlay::slug($input['default_overlay']??'');
        $position=$input['position']??'';
        $out['position']=is_string($position)&&isset(self::POSITIONS[$position])?$position:'';
        $out['size']=max(5,min(60,(int)($input['size']??20)));
        foreach (['post'=>true,'page'=>false,'terms'=>true,'author'=>true,'dates'=>true] as $key=>$default) {
            $out[$key]=in_array($input[$key]??$default,[1,true,'on','1','true'],true);
        }
        return $out;
    }

    public static function legacy(array $titles): array
    {
        $map=['facebook_page'=>'social_url_facebook','facebook_author'=>'facebook_author_urls',
            'x_site'=>'twitter_author_names','x_creator'=>'twitter_author_name','app_id'=>'facebook_app_id',
            'admins'=>'facebook_admin_id','post'=>'pt_post_slack_enhanced_sharing',
            'page'=>'pt_page_slack_enhanced_sharing','terms'=>'tax_category_slack_enhanced_sharing',
            'author'=>'author_slack_enhanced_sharing'];
        $import=[];
        if (!empty($titles['custom_image_overlays'])) $import['overlays']=$titles['custom_image_overlays'];
        if (!empty($titles['default_image_overlay'])) $import['default_overlay']=$titles['default_image_overlay'];
        foreach ($map as $key=>$old) {
            if (array_key_exists($old,$titles)) $import[$key]=$titles[$old];
        }
        return array_intersect_key(self::clean($import),$import);
    }

    public static function tags(array $data,array $site, mixed $object): array
    {
        if (empty($data['og_type'])) return [];
        $opts=self::clean((array)($site['sharing']??[]));
        $tags=['twitter:site'=>$opts['x_site']];
        if ($opts['app_id']!=='') $tags['fb:app_id']=$opts['app_id'];
        elseif ($opts['admins']!=='') $tags['fb:admins']=$opts['admins'];
        $article=$data['og_type']==='article';
        if ($article) $tags['article:publisher']=$opts['facebook_page'];
        $labels=[];
        $post=$object instanceof \WP_Post && is_singular()?$object:null;
        if ($post && !$post->post_password) {
            $uid=(int)$post->post_author;
            $author=$uid?get_userdata($uid):false;
            $creator=$uid?self::handle(get_user_meta($uid,'rank_math_twitter_author',true)):'';
            $tags['twitter:creator']=$creator ?: ($uid?self::handle(get_user_meta($uid,'twitter',true)):'')
                ?: $opts['x_creator'] ?: $opts['x_site'];
            if ($article && !is_front_page()) {
                $tags['article:author']=($uid?Settings::url(get_user_meta($uid,'rank_math_facebook_author',true)):'')
                    ?: ($uid?Settings::url(get_user_meta($uid,'facebook',true)):'') ?: $opts['facebook_author'];
                $terms=get_the_tags($post);
                if ($terms && !is_wp_error($terms)) $tags['article:tag']=wp_list_pluck($terms,'name');
                $sections=get_the_category($post->ID);
                if ($sections) {
                    $primary=(new Settings())->primaryTerm($post);
                    $tags['article:section']=$primary?->taxonomy==='category'?$primary->name:$sections[0]->name;
                }
                $type=$data['article_schema']??'';
                $schemas=$data['object_schema']??[];
                if ($opts['dates'] && $schemas) {
                    foreach (SchemaPresets::ARTICLES as $kind) {
                        $node=$schemas[$kind]??[];
                        $pub=$node['datePublished']??'';
                        $mod=$node['dateModified']??'';
                        if (!is_string($pub) || !is_string($mod) || !strtotime($pub) || !strtotime($mod)) continue;
                        $tags['article:published_time']=$pub;
                        if ($pub!==$mod) $tags['article:modified_time']=$mod;
                        break;
                    }
                } elseif ($opts['dates'] && (in_array($type,SchemaPresets::ARTICLES,true)||($post->post_type==='post' && $type===''))) {
                    $published=get_post_datetime($post);
                    $modified=get_post_datetime($post,'modified');
                    if ($published) $tags['article:published_time']=$published->format(DATE_W3C);
                    if ($published && $modified && $modified>$published) $tags['article:modified_time']=$modified->format(DATE_W3C);
                }
            }
            if ($product=$data['object_schema']['Product']??[]) {
                $offers=$product['offers']??[];
                if (is_array($offers) && isset($offers['price'],$offers['priceCurrency'])) {
                    if (is_numeric($offers['price'])) $tags['product:price:amount']=(string)$offers['price'];
                    $tags['product:price:currency']=$offers['priceCurrency'];
                    if (isset($offers['availability']) && is_string($offers['availability'])) {
                        $tags['product:availability']=strtolower(basename($offers['availability']))==='instock'?'instock':'';
                    }
                }
                if (!empty($product['brand']['name'])) $tags['product:brand']=$product['brand']['name'];
            }
            $page=$post->post_type==='page';
            if ($opts[$page?'page':'post'] && !is_front_page()) {
                if (!$page && $author) {
                    $labels['Escrito por']=apply_filters('seo_maxxing/social_author',$opts['byline']?:get_the_author_meta('display_name',$uid),$post);
                }
                $words=preg_match_all('/\p{L}+/u',(string)apply_filters('seo_maxxing/reading_content',wp_strip_all_tags($post->post_content),$post));
                $minutes=intdiv((int)$words,max(1,(int)apply_filters('seo_maxxing/words_per_minute',200,$post)));
                $labels['Tempo para leitura']=$minutes ? ($minutes===1?'1 minuto':"$minutes minutos") : 'Menos de um minuto';
            }
        } elseif ($object instanceof \WP_Term && $opts['terms']) {
            $labels[get_post_type_object(get_post_type()?:'post')->labels->name??'Itens']=(string)$object->count;
        } elseif (is_author() && $object instanceof \WP_User && $opts['author']) {
            $labels['Escrito por']=$object->display_name;
            $labels['Publicações']=(string)count_user_posts($object->ID,'post',true);
        }
        $i=0;
        foreach ((array)apply_filters('seo_maxxing/social_labels',$labels,$post) as $key=>$value) {
            if (!is_scalar($value)||trim((string)$value)===''||$i>=2) continue;
            ++$i;
            $tags['twitter:label'.$i]=(string)$key;
            $tags['twitter:data'.$i]=(string)$value;
        }
        return (array)apply_filters('seo_maxxing/social_tags',$tags,$post,$data);
    }
}
