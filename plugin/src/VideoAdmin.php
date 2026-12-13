<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use Csgs\Seo\VideoCatalog as Catalog;

final class VideoAdmin
{
    public function register(): void
    {
        add_action('admin_menu',function () {
            add_submenu_page('csgs-seo','SEO de vídeos','SEO de vídeos','seo_maxxing_video',Catalog::PAGE,[$this,'page']);
        },12);
        add_action('admin_post_csgs_video',[$this,'handle']);
        add_action('add_meta_boxes',function () {
            $o = Catalog::options();
            if ($o['enabled']) {
                foreach (array_intersect($o['types'],Settings::types()) as $type) {
                    add_meta_box('csgs-video','SEO Maxxing · Vídeos',[$this,'box'],$type,'normal','default');
                }
            }
        });
        add_action('save_post',[$this,'save'],30,2);
    }

    public function handle(): void
    {
        if (!current_user_can('seo_maxxing_video')) {
            wp_die('Acesso negado.','',['response'=>403]);
        }
        check_admin_referer('csgs_video');
        $op = $_POST['op'] ?? '';
        if ($op==='save') {
            $types = array_values(array_intersect(Settings::types(),array_filter((array) ($_POST['types'] ?? []),'is_string')));
            $input = is_string($_POST['fields'] ?? null)?wp_unslash($_POST['fields']):'';
            $fields = array_values(array_unique(array_filter(preg_split('/[,\s]+/',$input),static fn($f)=>preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,79}$/D',$f))));
            $o = ['types'=>$types,'fields'=>array_slice($fields,0,20)];
            foreach (['enabled','map','detect','youtube','hide','providers','thumbnails'] as $key) {
                $o[$key] = isset($_POST[$key]);
            }
            if ($o['enabled'] && !$types) {
                wp_die('Escolha ao menos um tipo de conteúdo.','',['response'=>400]);
            }
            update_option(Catalog::OPTION,$o,false);
            wp_unschedule_hook(VideoWorker::EVENT);
            delete_option(VideoWorker::STATE);
        } elseif ($op==='stop') {
            wp_clear_scheduled_hook(VideoWorker::EVENT);
            delete_option(VideoWorker::STATE);
        } elseif (Catalog::options()['enabled']) {
            if ($op==='start') {
                VideoWorker::start();
            } elseif ($op==='step') {
                VideoWorker::batch();
            }
        }
        wp_safe_redirect(admin_url('admin.php?page='.Catalog::PAGE.'&saved=1'));
        exit;
    }

    public function save(int $id,WP_Post $post): void
    {
        $nonce = $_POST['csgs_video_nonce'] ?? '';
        $o = Catalog::options();
        if (!$o['enabled'] || !in_array($post->post_type,$o['types'],true) || wp_is_post_revision($id) || wp_is_post_autosave($id)
            || !is_string($nonce) || !wp_verify_nonce($nonce,'csgs_video_'.$id) || !current_user_can('edit_post',$id)) {
            return;
        }
        $items = [];
        foreach (array_slice((array) ($_POST['csgs_videos'] ?? []),0,50) as $raw) {
            if (!is_array($raw) || !empty($raw['remove'])) {
                continue;
            }
            $v = array_map('sanitize_text_field',wp_unslash(array_filter($raw,'is_string')));
            $url = Settings::url($v['url'] ?? '');
            $p = Catalog::identify($url,true);
            if (!$p || isset($items[$p['key']])) {
                continue;
            }
            $row = [];
            foreach (['name','description','tags','uploader'] as $k) {
                if (($v[$k] ?? '')!=='') {
                    $row[$k] = mb_substr($v[$k],0,2048);
                }
            }
            if ($img = Settings::url($v['thumbnailUrl'] ?? '')) {
                $row['thumbnailUrl'] = $img;
            }
            if ($seconds = Catalog::seconds($v['duration'] ?? '')) {
                $row['duration'] = 'PT'.$seconds.'S';
            }
            if (SearchConsoleStore::day($v['uploadDate'] ?? '')) {
                $row['uploadDate'] = $v['uploadDate'];
            }
            if (in_array($v['family'] ?? '',['yes','no'],true)) {
                $row['isFamilyFriendly'] = $v['family']==='yes';
            }
            if (is_numeric($v['rating'] ?? '') && $v['rating']>=0 && $v['rating']<=5) {
                $row['rating'] = (float) $v['rating'];
            }
            $row[isset($p['contentUrl'])?'contentUrl':'embedUrl'] = $url;
            $row['hidden'] = !empty($v['hidden']);
            $items[$p['key']] = $row;
        }
        $exclude = isset($_POST['csgs_video_exclude']);
        if (!$items && !$exclude) {
            delete_post_meta($id,Catalog::META);
        } else {
            update_post_meta($id,Catalog::META,wp_slash(['exclude'=>$exclude,'items'=>array_values($items)]));
        }
    }

    public function box(WP_Post $post): void
    {
        $meta = (array) get_post_meta($post->ID,Catalog::META,true);
        wp_nonce_field('csgs_video_'.$post->ID,'csgs_video_nonce',false);
        printf('<p><label><input type="checkbox" name="csgs_video_exclude" %s> Excluir esta página do sitemap de vídeos</label></p>',
            checked(!empty($meta['exclude']),true,false));
        echo '<p>Os campos preenchidos aqui têm prioridade sobre os modelos e a detecção automática. Para ajustar um vídeo detectado, use a mesma URL.</p>';
        $found = Catalog::detect($post);
        if ($found) {
            echo '<p><strong>Vídeos detectados neste conteúdo</strong></p><ul>';
            foreach ($found as $item) {
                printf('<li><code>%s</code></li>',esc_html($item['embedUrl'] ?? $item['contentUrl']));
            }
            echo '</ul>';
        }
        $manual = $meta['items'] ?? [];
        $slots = array_fill(0,max(0,min(50-count($manual),max(1,min(5,count($found))))),[]);
        foreach ([...$manual,...$slots] as $i=>$item) {
            $item['url'] = $item['embedUrl'] ?? $item['contentUrl'] ?? '';
            $prefix = 'csgs_videos['.$i.']';
            echo '<details><summary>'.esc_html($item['name'] ?? ($item['url'] ?: 'Adicionar vídeo '.($i+1))).'</summary>';
            foreach (['url'=>'URL do vídeo ou player','name'=>'Título','description'=>'Descrição','thumbnailUrl'=>'URL da miniatura',
                'duration'=>'Duração em segundos ou ISO 8601','uploadDate'=>'Data de publicação','tags'=>'Tags separadas por vírgula',
                'rating'=>'Avaliação de 0 a 5','uploader'=>'Publicado por'] as $key=>$label) {
                $type = match ($key) {'url','thumbnailUrl'=>'url','uploadDate'=>'date','rating'=>'number',default=>'text'};
                printf('<p><label>%s<input class="widefat" type="%s" %s name="%s[%s]" value="%s"></label></p>',
                    $label,$type,$key==='rating'?'min="0" max="5" step="0.1"':'',$prefix,$key,esc_attr((string) ($item[$key] ?? '')));
            }
            $friendly = isset($item['isFamilyFriendly']) ? ($item['isFamilyFriendly']?'yes':'no') : '';
            printf('<p><label>Adequado para a família <select name="%s[family]"><option value="">Não informado</option>
                <option value="yes" %s>Sim</option><option value="no" %s>Não</option></select></label></p>',
                $prefix,selected($friendly,'yes',false),selected($friendly,'no',false));
            printf('<p><label><input type="checkbox" name="%s[hidden]" %s> Ocultar somente no sitemap</label></p>',
                $prefix,checked(!empty($item['hidden']),true,false));
            if ($item['url']) {
                printf('<p><label><input type="checkbox" name="%s[remove]"> Remover ajuste manual ao salvar</label></p>',$prefix);
            }
            echo '</details>';
        }
    }

    private function form(): void
    {
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="csgs_video">',esc_url(admin_url('admin-post.php')));
        wp_nonce_field('csgs_video','_wpnonce',false);
    }

    public function page(): void
    {
        $o = Catalog::options();
        echo '<div class="wrap csgs-console"><h1>SEO de vídeos</h1>';
        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-info"><p>Operação concluída.</p></div>';
        }
        echo '<p>Configure os vídeos do site e use a caixa SEO Maxxing · Vídeos no editor para ajustar os dados de cada página.</p>';
        if (empty(get_option(Schema::OPTION,[])['enabled'])) {
            printf('<p>Para publicar VideoObject, ative também os <a href="%s">dados estruturados da entidade</a>.</p>',
                esc_url(admin_url('admin.php?page=csgs-seo-local')));
        }
        $this->form();
        echo '<h2>Publicação</h2>';
        foreach (['enabled'=>'Ativar SEO de vídeos','detect'=>'Detectar vídeos no conteúdo, Elementor e campos selecionados',
            'map'=>'Incluir o sitemap de vídeos no índice XML','hide'=>'Mostrar o sitemap de vídeos somente a administradores e agentes identificados como robôs',
            'providers'=>'Consultar metadados públicos de Vimeo, Dailymotion, TED e VideoPress',
            'thumbnails'=>'Salvar miniaturas públicas dos provedores na biblioteca de mídia, quando disponíveis e autorizadas',
            'youtube'=>'Consultar metadados públicos pela API do YouTube durante a varredura e após salvar'] as $k=>$label) {
            printf('<p><label><input name="%s" type="checkbox" %s> %s</label></p>',$k,checked($o[$k],true,false),$label);
        }
        echo '<p>API do YouTube · '.(defined('SEO_MAXXING_YOUTUBE_API_KEY') && SEO_MAXXING_YOUTUBE_API_KEY?'Chave configurada':'Sem chave. Defina SEO_MAXXING_YOUTUBE_API_KEY na configuração privada.').'</p>';
        echo '<p class="description">O filtro de agentes usa a identificação enviada pelo navegador. Para excluir um vídeo do XML, marque a exclusão no editor.</p>';
        echo '<h2>Tipos de conteúdo</h2>';
        foreach (Settings::types() as $type) {
            printf('<label><input type="checkbox" name="types[]" value="%s" %s> %s</label> ',esc_attr($type),
                checked(in_array($type,$o['types'],true),true,false),esc_html(get_post_type_object($type)->labels->name ?? $type));
        }
        printf('<p><label>Campos personalizados públicos, separados por vírgula<br><input class="regular-text" name="fields" value="%s"></label></p>',
            esc_attr(implode(', ',$o['fields'])));
        echo '<button class="button button-primary" name="op" value="save">Salvar configurações</button></form>';
        echo '<h2>Varredura de conteúdos</h2><p>YouTube, Vimeo, Dailymotion, TED, VideoPress e arquivos de vídeo. O XML exige título, descrição, miniatura e URL do arquivo ou player.</p>';
        if ($o['enabled']) {
            $state = get_option(VideoWorker::STATE,[]);
            if ($o['map']) {
                printf('<p>O <a href="%s">sitemap de vídeos</a> aparece quando há páginas elegíveis e o sitemap XML está ativo.</p>',esc_url(home_url('/video-sitemap.xml')));
            }
            if ($state) {
                echo '<div class="csgs-indicators">';
                foreach (['posts'=>'Conteúdos lidos','found'=>'Vídeos detectados ou manuais','updated'=>'Consultas com dados','errors'=>'Falhas da API'] as $key=>$title) {
                    printf('<div>%s<strong>%d</strong></div>',$title,$state[$key]);
                }
                echo '</div><p>'.($state['running']?'Varredura em andamento. Atualize a página para consultar o progresso.':'Varredura concluída.').'</p>';
            }
            $this->form();
            echo !empty($state['running'])?'<button class="button" name="op" value="step">Processar próximo lote</button> <button class="button" name="op" value="stop">Cancelar</button>':
                '<button class="button" name="op" value="start">Agendar varredura</button>';
            echo '</form>';
            foreach ($state['recent'] ?? [] as $id=>$n) {
                if (get_post_status($id)==='publish' && current_user_can('edit_post',$id)) {
                    printf('<p><a href="%s">%s</a> · %d</p>',esc_url(get_edit_post_link($id)),esc_html(get_the_title($id)),$n);
                }
            }
        } else {
            echo '<p>Ative o recurso para agendar uma varredura.</p>';
        }
        echo '</div>';
    }
}
