<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Optional WooCommerce links. Resolve only paths the same site actually generated. */
final class CatalogLinks
{
    private static array $rules=[];

    public static function register(array $rules): void
    {
        if (!$rules['woo'] || !function_exists('wc_get_permalink_structure') ||
            !($rules['product_base'] || $rules['category_base'] || $rules['parents']) || !get_option('permalink_structure')) return;
        self::$rules=$rules;
        add_filter('post_type_link',[self::class,'product'],70,2);
        add_filter('term_link',[self::class,'category'],70,3);
        add_action('parse_request',[self::class,'resolve'],90);
        add_action('template_redirect',[self::class,'canonical'],5);
    }

    private static function base(string $kind): string
    {
        $rules=wc_get_permalink_structure();
        $slug=$rules[$kind.'_rewrite_slug']??'';
        if ($kind==='product') $slug=explode('%product_cat%',$slug)[0];
        return trim($slug,'/');
    }

    private static function path(string $url): string
    {
        $home=trailingslashit(home_url());
        if (!str_starts_with($url,$home) || strpbrk($url,'?#')!==false) return '';
        return trim(substr($url,strlen($home)),'/');
    }

    private static function conflict(string $path,bool $product): bool
    {
        $reserved=['wp-admin','wp-login.php','wp-content','wp-includes','wp-sitemap.xml','sitemap_index.xml','feed','page',rest_get_url_prefix()];
        $first=explode('/',$path)[0];
        if (!$first || in_array($first,$reserved,true) || str_contains($path,'..') || preg_match('/%(?:2f|5c)/i',$path)) return true;
        if (get_page_by_path($path,OBJECT,['page','post','attachment'])) return true;
        if (!$product && self::$rules['product_base'] && get_page_by_path(basename($path),OBJECT,['product'])) return true;
        if ($product && self::$rules['category_base'] && get_term_by('slug',basename($path),'product_cat')) return true;
        return false;
    }

    public static function product(string $url,\WP_Post $post): string
    {
        if ($post->post_type!=='product' || empty(self::$rules['product_base']) || $post->post_status!=='publish') return $url;
        $path=self::path($url);
        $prefix=self::base('product').'/';
        if (!str_starts_with($path,$prefix) || $prefix==='/') return $url;
        $tail=substr($path,strlen($prefix));
        return !self::conflict($tail,true) ? home_url(user_trailingslashit('/'.$tail,'single')) : $url;
    }

    public static function category(string $url,\WP_Term $term,string $taxonomy): string
    {
        if ($taxonomy!=='product_cat' || (!self::$rules['category_base'] && !self::$rules['parents'])) return $url;
        $path=self::path($url);
        $base=self::base('category').'/';
        if ($base==='/' || !str_starts_with($path,$base)) return $url;
        $tail=(self::$rules['category_base']?'':$base).(self::$rules['parents']?$term->slug:substr($path,strlen($base)));
        return !self::conflict($tail,false) ? home_url(user_trailingslashit('/'.$tail,'category')) : $url;
    }

    public static function resolve(\WP $wp): void
    {
        if (is_admin() || empty($wp->request) || !in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)
            || array_intersect(array_keys($_GET),['s','p','page_id','post_type','preview','attachment_id','product','product_cat','feed','rest_route'])) return;
        $path=trim($wp->request,'/');
        if (strlen($path)>1024 || preg_match('~(?:^wp-(?:json|admin|content|includes)(?:/|$)|\.\.|%2f|%5c|[?#])~i',$path)) return;
        $page=0;
        if (preg_match('~/page/([1-9][0-9]{0,5})$~D',$path,$pages)) {
            $page=(int)$pages[1];
            $path=substr($path,0,-strlen($pages[0]));
        }
        $slug=basename($path);
        if (!$slug) return;
        $found=null;
        if (!$page && self::$rules['product_base']) {
            $post=get_page_by_path($slug,OBJECT,['product']);
            if ($post && $post->post_status==='publish' && self::path((string)get_permalink($post))===$path) {
                $found=['post_type'=>'product','p'=>$post->ID];
            }
        }
        if (!$found && (self::$rules['parents'] || self::$rules['category_base'])) {
            $term=get_term_by('slug',$slug,'product_cat');
            $url=$term?get_term_link($term):null;
            if (is_string($url) && self::path($url)===$path) {
                $found=['product_cat'=>$term->slug];
                if ($page) $found['paged']=$page;
            }
        }
        if ($found) {
            foreach (['error','pagename','page_id','p','name','page','paged','product','product_cat','attachment','attachment_id','post_type','category_name','taxonomy','term'] as $key) {
                unset($wp->query_vars[$key]);
            }
            $wp->query_vars=$found+$wp->query_vars;
        }
    }

    public static function canonical(): void
    {
        if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true) || is_preview() || is_feed() || is_embed() || is_paged() || is_404()) return;
        global $wp;
        $object=get_queried_object();
        if (is_singular('product') && $object instanceof \WP_Post && self::$rules['product_base']) {
            $target=get_permalink($object);
            $base=self::base('product');
        } elseif (is_tax('product_cat') && $object instanceof \WP_Term && (self::$rules['category_base'] || self::$rules['parents'])) {
            $target=get_term_link($object);
            $base=self::base('category');
        } else return;
        if (!is_string($target) || !$base || !($path=self::path($target))) return;
        $requested=trim($wp->request,'/');
        if ($path===$requested || !str_starts_with($requested,$base.'/') || basename($path)!==basename($requested)) return;
        $query=wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']??''),PHP_URL_QUERY);
        if ($query) $target.='?'.$query;
        if (wp_safe_redirect($target,301,'SEO Maxxing')) exit;
    }
}
