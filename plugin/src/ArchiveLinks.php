<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Optional category and author URLs. Only claim paths that this site actually emits. */
final class ArchiveLinks
{
    private function __construct(
        private bool $categories,
        private string $authors,
        private array $aliases
    ) {}

    public static function options(array $input): array
    {
        $base=is_string($input['url_author_base']??null) ? sanitize_title(trim($input['url_author_base'],'/')) : '';
        if ($base!=='' && self::reserved($base)) $base='';
        $map=$input['author_paths']??[];
        if (is_string($map)) {
            $lines=preg_split('/\R/u',$map,-1,PREG_SPLIT_NO_EMPTY);
            $map=[];
            foreach ($lines?:[] as $line) {
                if (preg_match('/^\s*([1-9]\d*)\s*=\s*([^\/\s]+)\s*$/uD',$line,$m)) $map[(int)$m[1]]=$m[2];
            }
        }
        $aliases=[];
        foreach (is_array($map)?array_slice($map,0,500,true):[] as $id=>$value) {
            if (!ctype_digit((string)$id) || !$id || !is_string($value)) continue;
            $slug=sanitize_title($value);
            if (!$slug || self::reserved($slug) || in_array($slug,$aliases,true)) continue;
            $other=get_user_by('slug',$slug);
            if ((!$other || (int)$other->ID===(int)$id) && get_userdata((int)$id)) $aliases[(int)$id]=$slug;
        }
        return ['strip_category_base'=>in_array($input['strip_category_base']??'', [1,true,'on','1'],true),
            'url_author_base'=>$base,'author_paths'=>$aliases];
    }

    public static function register(array $options): void
    {
        $cats=!empty($options['strip_category_base']);
        $authors=$options['url_author_base']??'';
        $aliases=$options['author_paths']??[];
        if ((!$cats && !$authors && !$aliases) || !is_string($authors) || !is_array($aliases) || !get_option('permalink_structure')) return;
        $links=new self($cats,$authors,$aliases);
        if ($cats) add_filter('term_link',[$links,'category'],75,3);
        if ($authors || $aliases) add_filter('author_link',[$links,'author'],75,3);
        add_action('parse_request',[$links,'resolve'],95);
        add_action('template_redirect',[$links,'redirect'],6);
    }

    private static function reserved(string $slug): bool
    {
        global $wp_rewrite;
        $names=['wp-json','wp-admin','wp-content','wp-includes','wp-login.php','feed','embed','comments',
            'trackback','search','attachment','page','sitemap','robots.txt','sitemap_index.xml',rest_get_url_prefix()];
        if ($wp_rewrite) {
            $names[]=$wp_rewrite->pagination_base;
            $names[]=$wp_rewrite->search_base;
            $names[]=$wp_rewrite->feed_base;
        }
        return !preg_match('~^[a-z0-9%_-]{1,200}$~iD',$slug) || in_array($slug,$names,true) ||
            ctype_digit($slug) || (bool)preg_match('/%(?![a-f0-9]{2})|%2f|%5c|%00|%25/i',$slug);
    }

    private static function relative(string $url): string
    {
        $base=trailingslashit(home_url('/'));
        if (!str_starts_with($url,$base) || strpbrk($url,'?#')!==false) return '';
        return trim(substr($url,strlen($base)),'/');
    }

    private static function occupied(string $path): bool
    {
        if ($path==='' || strlen($path)>1024) return true;
        foreach (explode('/',$path) as $slug) if (self::reserved($slug)) return true;
        if (get_page_by_path($path,OBJECT,array_values(get_post_types(['public'=>true])))) return true;
        if (taxonomy_exists('product_cat') && get_term_by('slug',basename($path),'product_cat')) return true;
        return false;
    }

    private static function prefix(string $structure,string $token): string
    {
        $parts=explode($token,trim($structure,'/'));
        return count($parts)===2 && $parts[1]==='' ? trim($parts[0],'/') : '';
    }

    public function category(string $url,\WP_Term $term,string $taxonomy): string
    {
        global $wp_rewrite;
        if ($taxonomy!=='category') return $url;
        $category=self::prefix((string)$wp_rewrite->get_category_permastruct(),'%category%');
        $path=self::relative($url);
        if (!$category || !str_starts_with($path,$category.'/')) return $url;
        $short=substr($path,strlen($category)+1);
        $first=explode('/',$short)[0];
        $occupied=[$category,$wp_rewrite->author_base,$this->authors,trim((string)get_option('tag_base'),'/')?:'tag'];
        foreach (get_post_types(['public'=>true],'objects') as $type) {
            if (is_array($type->rewrite) && isset($type->rewrite['slug'])) $occupied[]=explode('/',$type->rewrite['slug'])[0];
        }
        if (in_array($first,$occupied,true) || self::occupied($short)) return $url;
        return home_url(user_trailingslashit('/'.$short,'category'));
    }

    public function author(string $url,int $id,string $name): string
    {
        global $wp_rewrite;
        $base=self::prefix((string)$wp_rewrite->get_author_permastruct(),'%author%');
        if (!$base || self::relative($url)!==$base.'/'.$name) return $url;
        $slug=$this->aliases[$id]??$name;
        if (!is_string($slug) || self::reserved($slug)) return $url;
        if ($slug!==$name && ($other=get_user_by('slug',$slug)) && (int)$other->ID!==$id) return $url;
        $prefix=$this->authors!=='' ? $this->authors : $base;
        if (in_array($prefix,[self::prefix((string)$wp_rewrite->get_category_permastruct(),'%category%'),
            trim((string)get_option('tag_base'),'/')?:'tag'],true)) return $url;
        $path=$prefix.'/'.$slug;
        if (self::occupied($path)) return $url;
        return home_url(user_trailingslashit('/'.$path,'author'));
    }

    private function endpoint(string $path): array
    {
        global $wp_rewrite;
        $page=preg_quote($wp_rewrite->pagination_base,'~');
        if (preg_match('~/'.$page.'/([1-9][0-9]{0,5})$~D',$path,$m)) return [substr($path,0,-strlen($m[0])),['paged'=>(int)$m[1]],$m[0]];
        if (preg_match('~/(?:feed/)?(rss2|rss|rdf|atom|feed)$~D',$path,$m)) return [substr($path,0,-strlen($m[0])),['feed'=>$m[1]],$m[0]];
        return [$path,[],''];
    }

    public function resolve(\WP $wp): void
    {
        global $wp_rewrite;
        if (is_admin() || !in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) return;
        $raw=trim($wp->request,'/');
        if (!$raw || strlen($raw)>1024 || preg_match('~\.\.|%2f|%5c|[?#]~i',$raw)) return;
        [$path,$query]=$this->endpoint($raw);
        $slug=basename($path);
        if (self::reserved($slug)) return;
        $found=[];
        $base=$this->authors?:self::prefix((string)$wp_rewrite->get_author_permastruct(),'%author%');
        if (($this->authors || $this->aliases) && $path===$base.'/'.$slug) {
            $id=array_search($slug,$this->aliases,true);
            $user=$id?get_userdata((int)$id):get_user_by('slug',$slug);
            if ($user && self::relative(get_author_posts_url($user->ID))===$path) $found=['author'=>$user->ID];
        }
        if (!$found && $this->categories) {
            $term=get_term_by('slug',$slug,'category');
            $target=$term?get_term_link($term):null;
            if (is_string($target) && self::relative($target)===$path) $found=['cat'=>(int)$term->term_id];
        }
        if (!$found) return;
        foreach (['error','pagename','page_id','p','name','page','paged','author_name','author','cat','category_name','attachment','attachment_id','post_type'] as $k) unset($wp->query_vars[$k]);
        $wp->query_vars=$found+$query+$wp->query_vars;
    }

    public function redirect(): void
    {
        global $wp,$wp_rewrite;
        if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true) || is_preview() || is_embed() || is_404()) return;
        [$path,,$tail]=$this->endpoint(trim($wp->request,'/'));
        $obj=get_queried_object();
        if (is_category() && $this->categories && $obj instanceof \WP_Term) {
            $url=get_term_link($obj);
            $base=self::prefix((string)$wp_rewrite->get_category_permastruct(),'%category%');
            if (!is_string($url) || $path!==$base.'/'.self::relative($url)) return;
        } elseif (is_author() && ($this->authors || $this->aliases) && $obj instanceof \WP_User) {
            $base=self::prefix((string)$wp_rewrite->get_author_permastruct(),'%author%');
            if ($path!==$base.'/'.$obj->user_nicename) return;
            $url=get_author_posts_url($obj->ID);
        } else return;
        if (!self::relative($url) || $path===self::relative($url)) return;
        if ($tail!=='') $url=user_trailingslashit(untrailingslashit($url).$tail);
        $query=wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']??''),PHP_URL_QUERY);
        if (is_string($query) && $query!=='') $url.='?'.$query;
        if (wp_safe_redirect($url,301,'SEO Maxxing')) exit;
    }
}
