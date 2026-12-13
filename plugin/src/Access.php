<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class Access
{
    public const CAPS=[
        'settings'=>'Configuração geral e verificação do site','titles'=>'Títulos e metadados globais',
        'publication'=>'Imagens, links e anexos','sitemap'=>'Sitemaps XML, HTML e notícias',
        'redirects'=>'Regras, categorias e exportação de redirecionamentos','monitor'=>'Monitor 404',
        'blocks'=>'Padrões de blocos','local'=>'Identidade e unidades','schema'=>'Biblioteca e edição de Schema',
        'links'=>'Auditoria, edição e mapas de links','indexnow'=>'IndexNow','search'=>'Search Console e autorização',
        'analytics'=>'Analytics e configuração da tag','rank'=>'Monitoramento de palavras-chave',
        'analyzer'=>'Análise técnica','reports'=>'Relatórios, desempenho e tendências','video'=>'Vídeos',
        'adsense'=>'Receita e autorização do AdSense','tools'=>'Diagnóstico e manutenção local',
    ];
    private const PAGE='csgs-seo-permissions';

    public static function install(): void
    {
        // Activation by WP-CLI can run without a current user.
        $admin=get_role('administrator');
        if (!$admin) return;
        foreach (array_keys(self::CAPS) as $key) {
            if (empty($admin->capabilities['seo_maxxing_'.$key])) $admin->add_cap('seo_maxxing_'.$key);
        }
    }

    public static function register(): void
    {
        add_filter('user_has_cap',static function ($caps,$required) {
            if (!empty($caps['manage_options'])) {
                foreach (self::CAPS as $key=>$label) $caps['seo_maxxing_'.$key]=true;
            }
            return $caps;
        },10,2);
        add_action('admin_init',static function () {
            if (current_user_can('manage_options')) self::install();
        },1);
        foreach (['options'=>'settings','titles'=>'titles','publication'=>'publication','sitemap'=>'sitemap',
            'html-sitemap'=>'sitemap','local'=>'local','blocks'=>'blocks'] as $page=>$key) {
            add_filter('option_page_capability_csgs-seo-'.$page,static fn()=>'seo_maxxing_'.$key);
        }
        add_action('admin_menu',static function () {
            add_submenu_page('csgs-seo','Permissões de SEO','Permissões','manage_options',self::PAGE,[self::class,'page']);
        });
        add_action('admin_post_sx_save_roles',[self::class,'save']);
    }

    public static function reports(): void
    {
        if (!current_user_can('seo_maxxing_reports')) throw new \RuntimeException('Acesso aos relatórios não autorizado.');
    }

    public static function assign(string $slug,array $caps): void
    {
        if (!current_user_can('manage_options') || !current_user_can('promote_users') || (is_multisite() && !is_super_admin()))
            throw new \RuntimeException('Sem permissão para alterar funções.');
        if (!function_exists('get_editable_roles')) require_once ABSPATH.'wp-admin/includes/user.php';
        $role=get_role($slug);
        if (!$role || !isset(get_editable_roles()[$slug]) || !empty($role->capabilities['manage_options']) ||
            empty($role->capabilities['edit_posts']) || array_diff($caps,array_keys(self::CAPS))) throw new \RuntimeException('Função ou permissão inválida.');
        foreach (self::CAPS as $key=>$label) {
            $cap='seo_maxxing_'.$key;
            if (in_array($key,$caps,true)) $role->add_cap($cap);
            elseif (isset($role->capabilities[$cap])) $role->remove_cap($cap);
        }
    }

    public static function save(): void
    {
        check_admin_referer('sx_roles');
        $role=sanitize_key((string)($_POST['role']??''));
        try { self::assign($role,array_map('sanitize_key',(array)($_POST['caps']??[]))); }
        catch (\Throwable) { wp_die('Não foi possível atribuir essas permissões.','',['response'=>403]); }
        wp_safe_redirect(add_query_arg(['page'=>self::PAGE,'saved'=>1],admin_url('admin.php')),303);
        exit;
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options') || !current_user_can('promote_users')) wp_die('Acesso restrito.','',['response'=>403]);
        echo '<div class="wrap"><h1>Permissões de SEO</h1><p>Administradores mantêm acesso integral. Editores continuam sujeitos às permissões do WordPress sobre cada conteúdo. Acesso a integrações permite consultar dados e administrar a conexão.</p>';
        if (isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Permissões atualizadas.</p></div>';
        foreach (get_editable_roles() as $slug=>$data) {
            if (!empty($data['capabilities']['manage_options']) || empty($data['capabilities']['edit_posts'])) continue;
            printf('<details class="card"><summary><strong>%s</strong></summary><form method="post" action="%s"><input type="hidden" name="action" value="sx_save_roles"><input type="hidden" name="role" value="%s">',
                esc_html(translate_user_role($data['name'])),esc_url(admin_url('admin-post.php')),esc_attr($slug));
            wp_nonce_field('sx_roles');
            foreach (self::CAPS as $key=>$label) printf('<p><label><input type="checkbox" name="caps[]" value="%s" %s> %s</label></p>',
                $key,checked(!empty($data['capabilities']['seo_maxxing_'.$key]),true,false),esc_html($label));
            submit_button('Salvar permissões');
            echo '</form></details>';
        }
        echo '</div>';
    }
}
