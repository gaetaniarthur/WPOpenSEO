<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use RuntimeException;

final class LinkEditor
{
    public const OPTION='csgs_seo_link_editor';
    public const PREF='_csgs_seo_link_preferences';
    private ?array $totals=null;

    public function __construct(private readonly LinkAudit $audit,private readonly Settings $settings)
    {
    }

    public function register(): void
    {
        add_action('current_screen',[$this,'screen']);
        add_action('add_meta_boxes',static function (string $type,$post):void {
            if ($post instanceof WP_Post && in_array($type,Settings::types(),true) && current_user_can('edit_post',$post->ID)) {
                add_meta_box('sx-link-editor','Sugestões de links',static fn($post)=>self::panel($post),$type,'side','default');
            }
        },10,2);
        add_action('admin_enqueue_scripts',static function ($page):void {
            if (in_array($page,['post.php','post-new.php'],true)) {
                self::enqueue();
            }
        });
        add_action('elementor/editor/after_enqueue_scripts',[self::class,'enqueue'],30);
        add_action('wp_ajax_sx_editor_links',[$this,'ajax']);
        add_action('init',function ():void {
            foreach (['seo_maxxing_related_posts','rank_math_related_posts'] as $tag) {
                if (!shortcode_exists($tag) && ($tag!=='rank_math_related_posts' || !Settings::rankMathActive())) {
                    add_shortcode($tag,[$this,'related']);
                }
            }
        },30);
    }

    public function screen(\WP_Screen $screen): void
    {
        if ($screen->base!=='edit' || !in_array($screen->post_type,Settings::TYPES,true)) {
            return;
        }
        $type=$screen->post_type;
        add_filter("manage_{$type}_posts_columns",static fn(array $cols)=>$cols+['sx_links'=>'Links']);
        add_action("manage_{$type}_posts_custom_column",[$this,'column'],10,2);
        if (!$this->audit->ready() && current_user_can('seo_maxxing_links') && !Settings::rankMathActive()) {
            $this->audit->start();
        }
    }

    public function column(string $column,int $id): void
    {
        if ($column!=='sx_links') {
            return;
        }
        if (!AutoLinks::publicPost($id)) {
            echo '—';
            return;
        }
        global $wp_query;
        $this->totals??=$this->audit->counts(array_map(static fn($p)=>is_object($p)?$p->ID:(int)$p,$wp_query->posts?:[$id]));
        $counts=$this->totals[$id]??null;
        if (!$counts) {
            echo '<span title="Aguardando indexação">Pendente</span>';
            return;
        }
        foreach (['outgoing'=>['Internos enviados','internal','source'],'external'=>['Externos','external','source'],
            'incoming'=>['Recebidos','internal','target']] as $name=>[$label,$kind,$filter]) {
            $inner=esc_html($label).' <b>'.(int)$counts[$name].'</b>';
            if (current_user_can('seo_maxxing_links')) {
                $url=add_query_arg(['page'=>LinkAudit::PAGE,'view'=>'links','kind'=>$kind,$filter=>$id],admin_url('admin.php'));
                $inner='<a href="'.esc_url($url).'">'.$inner.'</a>';
            }
            echo $inner.'<br>';
        }
        if ($counts['pending']) {
            echo '<small>Atualizando…</small>';
        }
    }

    public static function enqueue(): void
    {
        wp_enqueue_script('sx-link-editor',plugins_url('assets/editor-links.js',SEO_MAXXING_ENTRY),[],
            (string)filemtime(dirname(SEO_MAXXING_ENTRY).'/assets/editor-links.js'),true);
    }

    public static function panel(WP_Post $post,bool $elementor=false): void
    {
        if (!current_user_can('edit_post',$post->ID)) {
            return;
        }
        $pref=get_post_meta($post->ID,self::PREF,true);
        printf('<details class="sx-suggest" data-ajax="%s" data-id="%d" data-nonce="%s" %s>',
            esc_url(admin_url('admin-ajax.php')),$post->ID,esc_attr(wp_create_nonce('sx-links-'.$post->ID)),$elementor?'':'open');
        echo '<summary>Sugestões de links internos</summary><p>Até cinco conteúdos pilar. Selecione o texto que receberá o link.</p>';
        echo '<p><label>Texto sugerido <select data-pref>';
        foreach ([''=>'Padrão do tipo','title'=>'Título','focus'=>'Palavra-chave','off'=>'Desativar nesta página'] as $key=>$label) {
            printf('<option value="%s"%s>%s</option>',esc_attr($key),selected($key,$pref['anchor']??'',false),esc_html($label));
        }
        echo '</select></label> <button type="button" class="button" data-reload>Atualizar</button></p>
            <p role="status" aria-live="polite"></p><ol data-items></ol></details>';
    }

    public static function defaults(string $type): array
    {
        $config=get_option(self::OPTION,[]);
        return ($config[$type]??[])+['enabled'=>true,'focus'=>false];
    }

    public function suggest(int $id,bool $editor=true): array
    {
        global $wpdb;
        $source=get_post($id);
        if (!$source || !in_array($source->post_type,Settings::types(),true) ||
            ($editor && !current_user_can('edit_post',$id)) || (!$editor && !AutoLinks::publicPost($id))) {
            throw new RuntimeException('Documento indisponível.');
        }
        $config=self::defaults($source->post_type);
        $anchor=get_post_meta($id,self::PREF,true)['anchor']??'';
        if ($editor && (!$config['enabled'] || $anchor==='off')) {
            return ['disabled'=>true,'items'=>[]];
        }
        $focus=$editor && ($anchor==='focus' || (!$anchor && $config['focus']));
        $tax=['relation'=>'OR'];
        foreach (get_object_taxonomies($source->post_type) as $name) {
            if (!is_taxonomy_viewable($name) || str_starts_with($name,'pa_') || in_array($name,['post_format','product_shipping_class'],true)) {
                continue;
            }
            $ids=wp_get_object_terms($id,$name,['fields'=>'ids']);
            if (is_wp_error($ids)) {
                throw new RuntimeException('Não foi possível consultar as categorias.');
            }
            if ($ids) {
                // Editorial suggestions follow WordPress category hierarchies. Sitemap dates use direct membership.
                $tax[]=['taxonomy'=>$name,'field'=>'term_id','terms'=>$ids];
            }
        }
        $site=$this->settings->get();
        $titles=$this->settings->titles();
        $pages=$this->settings->readingPages();
        $seen=[];
        foreach ((new LinkExtractor())->links($source) as $link) {
            if ($link['target_id']) {
                $seen[(int)$link['target_id']]=true;
            }
        }
        $items=[];
        $page=0;
        do {
            $query=new \WP_Query(['post_type'=>$source->post_type,'post_status'=>'publish','has_password'=>false,
                'post__not_in'=>[$id],'meta_key'=>Settings::META,'meta_value'=>'"pillar";','meta_compare'=>'LIKE',
                'tax_query'=>count($tax)>1?$tax:[],'posts_per_page'=>40,'paged'=>++$page,'no_found_rows'=>true,
                'orderby'=>['date'=>'DESC','ID'=>'DESC'],'ignore_sticky_posts'=>true,'cache_results'=>false]);
            if ($wpdb->last_error) {
                throw new RuntimeException('Não foi possível consultar as sugestões.');
            }
            update_meta_cache('post',wp_list_pluck($query->posts,'ID'));
            foreach ($query->posts as $p) {
                if ($p->ID===$id || $p->post_status!=='publish' || $p->post_password!=='' || isset($seen[$p->ID])
                    || ($editor && !current_user_can('read_post',$p->ID))) {
                    continue;
                }
                $fields=$this->settings->postFields($p,$site,$titles,$pages);
                if (!in_array($fields['pillar']??'',['1',true,1],true) || !($url=Sitemap::indexablePostUrl($p,$fields))
                    || isset($seen[$url])) {
                    continue;
                }
                $title=wp_strip_all_tags(get_the_title($p));
                $keyword=trim(explode(',',(string)($fields['focus_keyword']??''))[0]);
                $items[]=['id'=>$p->ID,'url'=>$url,'title'=>$title,'text'=>$focus && $keyword!==''?$keyword:$title];
                $seen[$url]=true;
                if (count($items)===5) {
                    break 2;
                }
            }
        } while (count($query->posts)===40);
        return ['items'=>$items,'disabled'=>false];
    }

    public function ajax(): void
    {
        $id=absint($_POST['post_id']??0);
        check_ajax_referer('sx-links-'.$id,'nonce');
        if (!$id || !current_user_can('edit_post',$id) || !in_array(get_post_type($id),Settings::types(),true)) {
            wp_send_json_error('Sem acesso a esse documento.',403);
        }
        try {
            if (isset($_POST['preference'])) {
                $value=wp_unslash($_POST['preference']);
                if (!in_array($value,['','focus','title','off'],true)) {
                    throw new RuntimeException('Preferência inválida.');
                }
                $prefs=get_post_meta($id,self::PREF,true)?:[];
                if ($value==='') {
                    unset($prefs['anchor']);
                } else {
                    $prefs['anchor']=$value;
                }
                if ($prefs) {
                    update_post_meta($id,self::PREF,$prefs);
                } else {
                    delete_post_meta($id,self::PREF);
                }
                if ((get_post_meta($id,self::PREF,true)['anchor']??'')!==$value) {
                    throw new RuntimeException('Falha ao gravar a preferência.');
                }
            }
            wp_send_json_success($this->suggest($id));
        } catch (RuntimeException $e) {
            wp_send_json_error($e->getMessage(),422);
        }
    }

    public function related(mixed $attributes=[]): string
    {
        $id=get_the_ID();
        if (!$id || !AutoLinks::publicPost($id)) {
            return '';
        }
        try {
            $items=[];
            foreach (DiscoveryBlocks::recommend(get_post($id),$this->settings) as $p) {
                $items[]=['url'=>get_permalink($p),'title'=>$p->post_title];
            }
            if (!$items) $items=$this->suggest($id,false)['items'];
        } catch (RuntimeException) {
            return '';
        }
        $links='';
        foreach (array_slice($items,0,min(12,max(1,(int)($attributes['limit']??$attributes['number']??5)))) as $item) {
            $links.='<li><a href="'.esc_url($item['url']).'">'.esc_html($item['title']).'</a></li>';
        }
        return $links?'<ul class="seo-maxxing-related">'.$links.'</ul>':'';
    }
}
