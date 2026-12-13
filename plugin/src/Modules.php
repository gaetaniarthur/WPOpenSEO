<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class Modules
{
    public const OPTION='seo_maxxing_modules';
    private const PAGE='csgs-seo-setup';
    public const LABELS=[
        'schema'=>'Dados estruturados e Elementor','blocks'=>'Editor de blocos de SEO','publication'=>'Política de imagens, anexos e robots',
        'sitemap'=>'Sitemaps XML e HTML','news'=>'Mapa de notícias','video'=>'SEO de vídeo','redirects'=>'Redirecionamentos',
        'monitor'=>'Monitor 404','links'=>'Links internos e mapas de palavras-chave','indexnow'=>'IndexNow','search'=>'Search Console',
        'analytics'=>'Analytics e tag','rank'=>'Rank Tracker','analyzer'=>'Auditoria de SEO','reports'=>'Relatórios, PageSpeed e tendências',
        'commerce'=>'WooCommerce e Easy Digital Downloads','adsense'=>'AdSense',
    ];
    private const REQUIRES=['news'=>['sitemap'],'video'=>['schema'],'rank'=>['search'],'commerce'=>['schema']];
    private const SIMPLE=['schema','blocks','publication','sitemap','redirects','monitor','links'];
    private static ?array $state=null;
    private static int $blog=0;

    public static function config(): array
    {
        if (self::$state===null || self::$blog!==get_current_blog_id()) {
            self::$blog=get_current_blog_id();
            $config=(array)get_option(self::OPTION,[]);
            self::$state=['profile'=>($config['profile']??'')==='simple'?'simple':'advanced',
                'active'=>isset($config['active'])?array_values(array_intersect(array_keys(self::LABELS),(array)$config['active'])):array_keys(self::LABELS),
                'completed'=>!empty($config['completed'])];
        }
        return self::$state;
    }

    public static function enabled(string $module): bool
    {
        $active=self::config()['active'];
        return in_array($module,$active,true) && !array_diff(self::REQUIRES[$module]??[],$active);
    }

    public static function reset(): void { self::$state=null; }

    public static function register(): void
    {
        foreach (['update_option_','add_option_','delete_option_'] as $hook) add_action($hook.self::OPTION,[self::class,'reset'],10,0);
        add_action('admin_enqueue_scripts',static function() {
            if (($_GET['page']??'')===self::PAGE) {
                wp_enqueue_script('sx-setup',plugins_url('assets/setup.js',SEO_MAXXING_ENTRY),[],'0.19.0',true);
            }
        });
        add_action('admin_menu',static function(){
            add_submenu_page('csgs-seo','Configuração e módulos','Configuração e módulos','manage_options',self::PAGE,[self::class,'page']);
        });
        add_action('admin_post_sx_modules',[self::class,'submit']);
        add_action('init',[self::class,'reconcile'],45);
        add_filter('map_meta_cap',static function($caps,$cap) {
            if (!str_starts_with($cap,'seo_maxxing_')) return $caps;
            $key=substr($cap,12);
            if ($key==='local') $key='schema';
            return isset(self::LABELS[$key]) && !self::enabled($key) ? ['do_not_allow'] : $caps;
        },20,2);
        add_filter('allowed_block_types_all',static function($allowed) {
            if (self::enabled('blocks') || $allowed===false) return $allowed;
            $names=$allowed===true?array_keys(\WP_Block_Type_Registry::get_instance()->get_all_registered()):$allowed;
            return array_values(array_filter($names,static fn($n)=>!str_starts_with($n,'csgs-seo/')));
        });
    }

    public static function reconcile(): void
    {
        $cfg=self::config();
        $key=md5(implode(',',$cfg['active']));
        $previous=get_option('sx_module_schedule','');
        if (($previous==='' && !$cfg['completed']) || $previous===$key) return;
        $events=['schema'=>[Schema::EXPIRE_JOB],'search'=>[SearchConsole::EVENT],'analytics'=>[Analytics::EVENT],'reports'=>[ServiceStore::EVENT],
            'indexnow'=>[IndexNow::EVENT],'monitor'=>[Monitor404::EVENT],'video'=>[VideoWorker::EVENT],
            'adsense'=>[AdSense::EVENT],'links'=>[LinkAudit::EVENT,MapJobs::EVENT,LinkExports::EVENT,LinkExports::GC,ExternalLinkBatch::EVENT,LinkReplacement::EVENT]];
        // Recurring jobs register on startup. Retain the arguments of one-off operations.
        $pending=(array)get_option('sx_paused_tasks',[]);
        $cron=_get_cron_array();
        $retry=false;
        foreach ($events as $name=>$hooks) {
            foreach ($hooks as $hook) {
                if (self::enabled($name)) {
                    foreach (($pending[$hook]??[]) as $index=>[$stamp,$args]) {
                        if (wp_next_scheduled($hook,$args) || wp_schedule_single_event(max(time()+10,$stamp),$hook,$args)) {
                            unset($pending[$hook][$index]);
                        } else $retry=true;
                    }
                    if (empty($pending[$hook])) unset($pending[$hook]);
                    continue;
                }
                $found=false;
                foreach ($cron as $stamp=>$jobs) {
                    foreach (($jobs[$hook]??[]) as $id=>$job) {
                        $found=true;
                        if (empty($job['schedule'])) $pending[$hook][$id]=[(int)$stamp,$job['args']];
                    }
                }
                if ($found) {
                    update_option('sx_paused_tasks',$pending,false);
                    if (wp_unschedule_hook($hook)===false) $retry=true;
                }
            }
        }
        if ($pending) update_option('sx_paused_tasks',$pending,false);
        else delete_option('sx_paused_tasks');
        if (!$retry) update_option('sx_module_schedule',$key,false);
    }

    public static function configure(array $input,bool $setup): array
    {
        if (!current_user_can('manage_options')) throw new \RuntimeException('Sem permissão para configurar módulos.');
        $old=self::config();
        $profile=($input['profile']??'')==='simple'?'simple':'advanced';
        $active=array_values(array_intersect(array_keys(self::LABELS),array_filter((array)($input['active']??[]),'is_string')));
        foreach ($active as $key) foreach (self::REQUIRES[$key]??[] as $parent) {
            if (!in_array($parent,$active,true)) throw new \RuntimeException(self::LABELS[$key].' exige '.self::LABELS[$parent].'.');
        }
        $data=['profile'=>$profile,'active'=>$active,'completed'=>true];
        $options=[self::OPTION=>$data];
        if ($setup) {
            $name=sanitize_text_field((string)($input['name']??''));
            if ($name==='') throw new \RuntimeException('Informe o nome público do site.');
            $type=$input['type']??'Organization';
            if (!in_array($type,['Organization','Person','LocalBusiness'],true)) throw new \RuntimeException('Confira a identidade.');
            $settings=(new Settings())->get();
            $settings['social_site_name']=$name;
            $logo=Settings::url($input['logo']??'');
            if (!empty($input['logo']) && !$logo) throw new \RuntimeException('Confira a URL do logotipo.');
            $entity=(array)get_option(Schema::OPTION,[]);
            $entity['name']=$name;$entity['type']=$type;
            $entity['enabled']=in_array('schema',$active,true);
            if ($logo) $entity['logo']=$logo;
            $options[Settings::OPTION]=$settings;
            $entity['site_name']=$name;
            $options[Schema::OPTION]=apply_filters('seo_maxxing/setup_entity',$entity);
            $options[Sitemap::OPTION]=['enabled'=>in_array('sitemap',$active,true)]+(array)get_option(Sitemap::OPTION,[]);
        }
        global $wpdb;
        $result=ChangeJournal::batch('settings',[$wpdb->options],static function(ChangeJournal $journal)use($options){
            foreach ($options as $name=>$data) {
                $ref=['option',$name];$before=LocalState::read($ref,true);
                $journal->replace($ref,$before,[$data]);
            }
            return ['saved'=>true];
        });
        self::reset();
        self::reconcile();
        do_action('seo_maxxing/modules_updated',$old,self::config());
        return $result;
    }

    public static function submit(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sem permissão.','',['response'=>403]);
        check_admin_referer('sx_modules');
        $raw=wp_unslash($_POST);
        if (!hash_equals(wp_hash(get_current_user_id().'|'.serialize(self::config())),(string)($raw['revision']??''))) wp_die('As opções mudaram. Reabra a página.','',['response'=>409,'back_link'=>true]);
        try { $result=self::configure($raw,isset($raw['setup'])); }
        catch (\Throwable $e) { wp_die(esc_html($e instanceof \RuntimeException?$e->getMessage():'Dados de configuração inválidos.'),'',['response'=>400,'back_link'=>true]); }
        wp_safe_redirect(add_query_arg(['page'=>self::PAGE,'saved'=>1,'lot'=>$result['journal']??''],admin_url('admin.php')),303);
        exit;
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sem permissão.','',['response'=>403]);
        $cfg=self::config();
        $mode=sanitize_key($_GET['profile']??'');
        $setup=in_array($mode,['simple','advanced'],true);
        $profile=$setup?$mode:$cfg['profile'];
        $active=$setup?($profile==='simple'?self::SIMPLE:array_keys(self::LABELS)):$cfg['active'];
        $entity=(array)get_option(Schema::OPTION,[]);
        echo '<div class="wrap"><h1>Configuração e módulos</h1>';
        if (!empty($_GET['saved'])) {
            echo '<div class="notice notice-success"><p>Configuração salva.';
            if (wp_is_uuid($_GET['lot']??'',4)) echo ' Para reverter, use o lote de configurações <code>'.esc_html($_GET['lot']).'</code> em Migração.';
            echo '</p></div>';
        }
        if (Settings::rankMathActive()) echo '<div class="notice notice-warning"><p>Rank Math ativo. A publicação do SEO Maxxing permanece em espera.</p></div>';
        echo '<p>Escolha um perfil para iniciar o assistente. Você pode ajustar a seleção antes de salvar. Módulos externos precisam de configuração própria. Reativar um serviço já configurado pode retomar sua fila.</p>';
        foreach (['simple'=>'Assistente simples','advanced'=>'Assistente avançado',''=>'Módulos atuais'] as $key=>$label) {
            printf('<a class="button %s" href="%s">%s</a> ',$mode===$key?'button-primary':'',esc_url(add_query_arg(['page'=>self::PAGE,'profile'=>$key],admin_url('admin.php'))),$label);
        }
        printf('<form id="sx-setup" method="post" action="%s"><input type="hidden" name="action" value="sx_modules"><input type="hidden" name="revision" value="%s"><input type="hidden" name="profile" value="%s">',
            esc_url(admin_url('admin-post.php')),esc_attr(wp_hash(get_current_user_id().'|'.serialize($cfg))),esc_attr($profile));
        wp_nonce_field('sx_modules');
        if ($setup) {
            echo '<input type="hidden" name="setup" value="1"><h2>1. Identidade pública</h2>';
            printf('<p><label>Nome <input class="regular-text" name="name" required value="%s"></label> <label>Tipo <select name="type">',esc_attr($entity['name']??get_bloginfo('name')));
            foreach (['Organization'=>'Organização','Person'=>'Pessoa','LocalBusiness'=>'Negócio local'] as $k=>$label)
                printf('<option value="%s" %s>%s</option>',$k,selected($entity['type']??'Organization',$k,false),$label);
            printf('</select></label></p><p><label>Logotipo <input type="url" class="regular-text" name="logo" value="%s"></label></p>',esc_attr($entity['logo']??''));
        }
        echo '<h2>'.($setup?'2. ':'').'Módulos</h2><table class="widefat striped"><thead><tr><th>Disponível</th><th>Dependências</th></tr></thead><tbody>';
        foreach (self::LABELS as $key=>$label) {
            $needs=array_map(static fn($v)=>self::LABELS[$v],self::REQUIRES[$key]??[]);
            printf('<tr><td><label><input type="checkbox" name="active[]" value="%s" data-requires="%s" %s> %s</label></td><td>%s</td></tr>',
                $key,esc_attr(implode(' ',self::REQUIRES[$key]??[])),checked(in_array($key,$active,true),true,false),esc_html($label),esc_html(implode(', ',$needs)?:'—'));
        }
        echo '</tbody></table>';
        if ($setup) echo '<h2>3. Revisão</h2><p>Ao concluir, a identidade e a disponibilidade de Schema e sitemap serão atualizadas. A visibilidade do WordPress, os outros plugins e as credenciais não serão alterados.</p>';
        echo '<p>Desativar blocos oculta a inserção de novos blocos e preserva a renderização do conteúdo publicado. Tarefas agendadas desses módulos ficam pausadas enquanto estiverem desativados. A configuração de cada serviço é preservada.</p>';
        submit_button($setup?'Concluir configuração':'Salvar módulos');
        echo '</form></div>';
    }
}
