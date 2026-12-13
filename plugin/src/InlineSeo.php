<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class InlineSeo
{
    public const LOCK='_csgs_seo_lock_modified';
    private array $pending=[];

    public function __construct(private readonly Settings $settings) {}

    public function register(): void
    {
        add_action('init',function () {
            foreach (Settings::types() as $type) {
                register_post_meta($type,self::LOCK,['single'=>true,'type'=>'boolean','show_in_rest'=>true,
                    'auth_callback'=>static fn($allowed,$key,$id)=>current_user_can('edit_post',$id)]);
                add_filter('rest_pre_insert_'.$type,function($prepared,$request) {
                    $id=(int)$request->get_param('id');
                    $meta=$request->get_param('meta');
                    if ($id && isset($meta[self::LOCK]) && current_user_can('edit_post',$id)) $this->pending[$id]=(bool)$meta[self::LOCK];
                    return $prepared;
                },10,2);
            }
        },30);
        add_filter('wp_insert_post_data',[$this,'dates'],90,4);
        add_action('save_post',[$this,'savePost'],40,2);
        add_action('edited_term',[$this,'saveTerm'],40,1);
        add_action('current_screen',[$this,'screen']);
        add_action('wp_ajax_inline-save',function() {
            $id=absint($_POST['post_ID']??0);
            if ($id && current_user_can('edit_post',$id) && ($type=get_post_type($id)) && in_array($type,Settings::types(),true)) {
                $this->screen(\WP_Screen::get('edit-'.$type));
            }
        },1);
        add_action('wp_ajax_inline-save-tax',function() {
            $tax=sanitize_key($_POST['taxonomy']??'');
            if (taxonomy_exists($tax) && current_user_can('edit_term',absint($_POST['tax_ID']??0))) {
                $this->screen(\WP_Screen::get('edit-'.$tax));
            }
        },1);
        add_action('quick_edit_custom_box',[$this,'fields'],10,3);
        add_action('add_meta_boxes',static function(){
            foreach (Settings::types() as $type) add_meta_box('sx-lock-updated','Data de modificação',static function ($post) {
                wp_nonce_field('sx_date_'.$post->ID,'sx_lock_nonce',false);
                printf('<label><input type="checkbox" name="sx_lock_modified" value="1" %s> Manter a data atual ao editar</label>',checked((bool)get_post_meta($post->ID,self::LOCK,true),true,false));
            },$type,'side','low');
        });
        add_action('restrict_manage_posts',[$this,'filters'],20,2);
        add_action('pre_get_posts',[$this,'filterQuery']);
        add_action('admin_bar_menu',[self::class,'bar'],95);
    }

    private function valid(string $key,string $action): bool
    {
        return isset($_POST[$key]) && is_string($_POST[$key]) && (bool)wp_verify_nonce($_POST[$key],$action);
    }

    private function lockChoice(int $id): ?bool
    {
        if (array_key_exists($id,$this->pending)) return $this->pending[$id];
        if ($this->valid('sx_lock_nonce','sx_date_'.$id)) return isset($_POST['sx_lock_modified']);
        if ($this->valid('sx_inline_nonce','sx_inline_post_'.$id)) return isset($_POST['sx_quick_lock']);
        return null;
    }

    public function dates(array $data,array $raw,array $original,bool $update): array
    {
        $id=(int)($raw['ID']??0);
        if (!$update || !$id || !in_array($data['post_type']??'',Settings::types(),true) || ($data['post_status']??'')!=='publish') return $data;
        $choice=current_user_can('edit_post',$id)?$this->lockChoice($id):null;
        $post=get_post($id);
        if ($post && $post->post_status==='publish' && ($choice??(bool)get_post_meta($id,self::LOCK,true))) {
            $data['post_modified']=$post->post_modified;
            $data['post_modified_gmt']=$post->post_modified_gmt;
        }
        return $data;
    }

    public function savePost(int $id,\WP_Post $post): void
    {
        if (!in_array($post->post_type,Settings::types(),true) || !current_user_can('edit_post',$id)
            || wp_is_post_revision($id) || wp_is_post_autosave($id)) return;
        $choice=$this->lockChoice($id);
        unset($this->pending[$id]);
        if ($choice===true) update_post_meta($id,self::LOCK,'1');
        elseif ($choice===false) delete_post_meta($id,self::LOCK);
        $this->save('post',$id);
    }

    public function saveTerm(int $id): void
    {
        if (current_user_can('edit_term',$id)) $this->save('term',$id);
    }

    private static function editable(array $values): array
    {
        return array_intersect_key($values,array_flip(['title','description','canonical','focus_keyword','index','follow']));
    }

    private function save(string $kind,int $id): void
    {
        if (!$this->valid('sx_inline_nonce','sx_inline_'.$kind.'_'.$id) || !is_array($_POST['sx_quick']??null)) return;
        $current=get_metadata($kind,$id,Settings::META,true);
        if ($current==='' && !metadata_exists($kind,$id,Settings::META)) $current=[];
        if (!is_array($current)) return;
        $version=wp_hash(serialize(self::editable($current)));
        if (!is_string($_POST['sx_revision']??null) || !hash_equals($version,$_POST['sx_revision'])) {
            wp_die('Campos SEO alterados em outra sessão. Os valores mais recentes foram mantidos. Recarregue a lista.','',['response'=>409]);
        }
        $input=self::editable(wp_unslash($_POST['sx_quick']));
        $sanitized=$this->settings->sanitizeFields($input);
        if (!empty($input['canonical']) && empty($sanitized['canonical'])) wp_die('URL canônica inválida.','',['response'=>400]);
        $next=array_diff_key($current,$input)+$sanitized;
        if ($next==$current) return;
        $ok=metadata_exists($kind,$id,Settings::META)
            ? update_metadata($kind,$id,Settings::META,wp_slash($next),$current)
            : add_metadata($kind,$id,Settings::META,wp_slash($next),true);
        if (!$ok || is_wp_error($ok)) wp_die('Falha ao atualizar o SEO. Recarregue a lista.','',['response'=>409]);
    }

    private function payload(string $kind,int $id): string
    {
        if (!current_user_can('edit_'.$kind,$id)) return '';
        $fields=self::editable((array)get_metadata($kind,$id,Settings::META,true));
        $v=['values'=>$fields,'nonce'=>wp_create_nonce('sx_inline_'.$kind.'_'.$id),'revision'=>wp_hash(serialize($fields)),
            'lock'=>$kind==='post' && get_post_meta($id,self::LOCK,true)];
        return '<span hidden data-sx-quick="'.esc_attr(wp_json_encode($v)).'"></span>';
    }

    public function screen($screen): void
    {
        if ($screen->base==='edit' && in_array($screen->post_type,Settings::types(),true)) {
            add_action('manage_'.$screen->post_type.'_posts_custom_column',function($col,$id) {
                if ($col==='csgs_seo') echo $this->payload('post',(int)$id);
            },40,2);
            $handle='inline-edit-post';
        } elseif ($screen->base==='edit-tags' && is_taxonomy_viewable($screen->taxonomy)) {
            add_filter('manage_edit-'.$screen->taxonomy.'_columns',static fn($cols)=>$cols+['sx_term_seo'=>'SEO']);
            add_filter('manage_'.$screen->taxonomy.'_custom_column',function($html,$column,$id) {
                if ($column!=='sx_term_seo') return $html;
                $fields=(array)get_term_meta($id,Settings::META,true);
                return $this->payload('term',(int)$id).esc_html(($fields['title']??'').' · '.($fields['index']??'Padrão'));
            },10,3);
            $handle='inline-edit-tax';
        } else return;
        add_action('admin_enqueue_scripts',static fn()=>wp_enqueue_script('sx-inline-seo',plugins_url('assets/inline-seo.js',SEO_MAXXING_ENTRY),[$handle],'0.19.0',true));
    }

    public function fields(string $column,string $type,string $taxonomy=''): void
    {
        if (!in_array($column,['csgs_seo','sx_term_seo'],true)) return;
        echo '<fieldset class="inline-edit-col-left sx-quick-edit"><div class="inline-edit-col"><span class="title">SEO Maxxing</span><input type="hidden" name="sx_inline_nonce"><input type="hidden" name="sx_revision">';
        foreach (['title'=>'Título SEO','description'=>'Descrição','canonical'=>'Canônica','focus_keyword'=>'Palavra-chave'] as $key=>$text) {
            printf('<label><span class="title">%s</span><span class="input-text-wrap"><input name="sx_quick[%s]" type="%s"></span></label>',$text,$key,$key==='canonical'?'url':'text');
        }
        foreach (['index'=>'Indexação','follow'=>'Seguir links'] as $key=>$label)
            printf('<label><span class="title">%s</span><select name="sx_quick[%s]"><option value="">Padrão</option><option value="%s">Sim</option><option value="no%s">Não</option></select></label>',$label,$key,$key,$key);
        if ($type!=='edit-tags') echo '<label><input type="checkbox" name="sx_quick_lock" value="1"> Manter data de modificação</label>';
        echo '</div></fieldset>';
    }

    public function filters(string $type,string $which): void
    {
        if ($which!=='top' || (!in_array($type,Settings::types(),true) && $type!=='attachment')) return;
        $choices=$type==='attachment'?['alt'=>'Com ALT','missing_alt'=>'Sem ALT']:['graph'=>'Schema da página','default'=>'Sem Schema da página','video'=>'Com vídeo'];
        echo '<select name="sx_filter" aria-label="Filtro de SEO"><option value="">Todos os dados de SEO</option>';
        foreach ($choices as $k=>$text) printf('<option value="%s" %s>%s</option>',$k,selected($_GET['sx_filter']??'',$k,false),$text);
        echo '</select>';
    }

    public function filterQuery(\WP_Query $q): void
    {
        if (!is_admin() || !$q->is_main_query() || !current_user_can('edit_posts') || empty($_GET['sx_filter'])) return;
        $media=$q->get('post_type')==='attachment';
        $entry=match ($_GET['sx_filter']) {
            'alt'=>$media?['key'=>'_wp_attachment_image_alt','value'=>'','compare'=>'!=']:[],
            'missing_alt'=>$media?['relation'=>'OR',['key'=>'_wp_attachment_image_alt','compare'=>'NOT EXISTS'],['key'=>'_wp_attachment_image_alt','value'=>'']]:[],
            'graph','default'=>!$media?['key'=>PageSchema::META,'compare'=>$_GET['sx_filter']==='graph'?'EXISTS':'NOT EXISTS']:[],
            'video'=>!$media?['key'=>VideoCatalog::META,'compare'=>'EXISTS']:[],
            default=>[],
        };
        if ($entry) {
            $old=$q->get('meta_query');
            $q->set('meta_query',$old?['relation'=>'AND',$old,$entry]:[$entry]);
        }
    }

    public static function bar(\WP_Admin_Bar $bar): void
    {
        if (!current_user_can('edit_posts')) return;
        $bar->add_node(['id'=>'seo-maxxing','title'=>'SEO Maxxing','href'=>admin_url('admin.php?page=csgs-seo-dashboard')]);
        if (is_singular() && current_user_can('edit_post',get_queried_object_id()))
            $bar->add_node(['parent'=>'seo-maxxing','id'=>'sx-edit','title'=>'Editar conteúdo','href'=>get_edit_post_link(get_queried_object_id(),'raw')]);
        foreach (['redirects'=>['redirects','Redirecionamentos'],'monitor'=>['monitor-404','Erros 404'],'sitemap'=>['sitemap','Sitemap'],'tools'=>['tools','Diagnóstico']] as $cap=>[$page,$label])
            if (current_user_can('seo_maxxing_'.$cap)) $bar->add_node(['parent'=>'seo-maxxing','id'=>'sx-'.$cap,'title'=>$label,'href'=>admin_url('admin.php?page=csgs-seo-'.$page)]);
    }
}
