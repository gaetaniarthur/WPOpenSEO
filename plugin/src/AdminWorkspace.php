<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Navigation is derived from the current user's registered WordPress menu. */
final class AdminWorkspace
{
    private const HOME = 'csgs-seo-dashboard';
    private const GROUPS = [
        'Conteúdo' => [
            'csgs-seo' => ['edit-page', 'Revise os metadados de posts e páginas.'],
            'schema' => ['editor-code', 'Defina modelos de dados estruturados e suas condições.'],
            'csgs-seo-blocks' => ['block-default', 'Configure FAQ, passo a passo e índice.'],
        ],
        'Configurações' => [
            'csgs-seo-commerce' => ['cart', 'Controle catálogos, variações e ofertas das lojas.'],
            'csgs-seo-setup' => ['admin-generic', 'Use o assistente ou ative e desative recursos.'],
            'csgs-seo-permissions' => ['groups', 'Distribua o acesso aos recursos por função.'],
            'csgs-seo-tools' => ['admin-tools', 'Confira a instalação, as tarefas e as versões locais.'],
            'csgs-seo-options' => ['admin-settings', 'Controle a publicação e as prévias sociais.'],
            'csgs-seo-titles' => ['editor-textcolor', 'Defina títulos e descrições por tipo de conteúdo.'],
            'csgs-seo-publication' => ['format-image', 'Ajuste imagens, links, navegação e robots.txt.'],
            'csgs-seo-sitemap' => ['networking', 'Escolha o que entra no mapa XML.'],
            'csgs-seo-video' => ['video-alt3', 'Detecte vídeos, configure o VideoObject e publique o sitemap de vídeos.'],
            'csgs-seo-indexnow' => ['upload', 'Envie URLs, acompanhe a fila e consulte o histórico.'],
            'csgs-seo-html-sitemap' => ['list-view', 'Organize o mapa para visitantes.'],
        ],
        'SEO local' => [
            'csgs-seo-local' => ['location-alt', 'Identifique a pessoa ou empresa do site.'],
            'csgs-seo-locations' => ['store', 'Associe endereços e horários às páginas.'],
        ],
        'Links e tráfego' => [
            'csgs-seo-analyzer' => ['analytics', 'Analise uma página, compare concorrentes e revise o histórico técnico.'],
            'csgs-seo-services' => ['chart-area','Configure relatórios, PageSpeed, auditoria e tendências.'],
            'csgs-seo-search-console' => ['chart-line', 'Analise consultas e páginas do Google e inspecione URLs.'],
            'csgs-seo-adsense' => ['money-alt', 'Compare receita e visualizações do AdSense por conta e moeda.'],
            'csgs-seo-ga4' => ['chart-bar', 'Acompanhe visualizações, sessões e usuários por página e origem.'],
            'csgs-seo-rank-tracker' => ['chart-line', 'Monitore palavras-chave, páginas, ganhos e perdas de posição no Google.'],
            'csgs-seo-links' => ['search', 'Examine destinos e conteúdos órfãos.'],
            'csgs-seo-maps' => ['networking','Crie mapas, revise inserções e acompanhe arquivos.'],
            'csgs-seo-replace-links' => ['update', 'Substitua URLs ou âncoras e reveja o histórico.'],
            'csgs-seo-autolinks' => ['admin-links', 'Vincule palavras-chave a destinos.'],
            'csgs-seo-redirects' => ['randomize', 'Crie regras, simule caminhos e exporte.'],
            'csgs-seo-monitor-404' => ['warning', 'Investigue endereços que retornaram erro.'],
        ],
        'Migração' => [
            'csgs-seo-recovery' => ['backup', 'Exporte e restaure grupos de dados ou desfaça lotes.'],
            'csgs-seo-migration' => ['database-import', 'Revise e importe dados do Rank Math.'],
            'csgs-seo-block-migration' => ['migrate', 'Converta blocos e confira a prévia.'],
        ],
    ];

    private array $pages = [];
    private string $current = '';

    public function __construct(private Settings $settings, private Sitemap $sitemap, private Monitor404 $monitor)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_submenu_page('csgs-seo', 'Painel do SEO Maxxing', 'Painel', 'edit_posts', self::HOME, [$this, 'dashboard'], 0);
        }, 99);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    public function enqueue(string $hook): void
    {
        global $submenu;
        $screen = get_current_screen();
        if ($screen?->post_type === Schema::MODEL && in_array($screen->base, ['edit', 'post'], true)) {
            $this->current = 'schema';
        } elseif (preg_match('/^[a-z0-9_-]+_page_(csgs-seo(?:-[a-z0-9-]+)?)$/D', $hook, $match)) {
            $this->current = $match[1];
        } else {
            return;
        }
        if (!current_user_can('edit_posts')) {
            return;
        }
        $allowed = [];
        foreach ($submenu['csgs-seo'] ?? [] as $entry) {
            if (current_user_can($entry[1])) {
                $allowed[$entry[2]] = wp_strip_all_tags($entry[0]);
            }
        }
        foreach (self::GROUPS as $group => $items) {
            foreach ($items as $key => [$icon, $description]) {
                $schema = $key === 'schema';
                $slug = $schema ? 'edit.php?post_type=' . Schema::MODEL : $key;
                if (isset($allowed[$slug])) {
                    $this->pages[$key] = [
                        'name' => $schema ? 'Modelos de Schema' : $allowed[$slug],
                        'url' => admin_url($schema ? $slug : 'admin.php?page=' . $slug),
                        'group' => $group, 'icon' => $icon, 'description' => $description,
                    ];
                }
            }
        }
        if (!isset($this->pages[$this->current]) && !in_array($this->current, [self::HOME, 'csgs-seo-editorial'], true)) {
            return;
        }
        $file = dirname(__DIR__) . '/seo-maxxing.php';
        $asset = 'assets/admin-workspace';
        wp_enqueue_style('csgs-workspace', plugins_url($asset . '.css', $file), ['dashicons'], (string) filemtime(dirname($file) . '/' . $asset . '.css'));
        wp_enqueue_script('csgs-workspace', plugins_url($asset . '.js', $file), ['common'], (string) filemtime(dirname($file) . '/' . $asset . '.js'), true);
        add_filter('admin_body_class', fn (string $classes): string => $classes . ' csgs-workspace ' . ($this->current === 'schema' ? 'csgs-models' : 'csgs-tools') . ' ');
        add_action('all_admin_notices', [$this, 'header'], 99);
    }

    public function header(): void
    {
        $home = admin_url('admin.php?page=' . self::HOME);
        $group = $this->pages[$this->current]['group'] ?? 'Conteúdo';
        $suspended = Settings::rankMathActive();
        $active = !$suspended && $this->settings->get()['enabled'];
        $status = $suspended ? 'Publicação suspensa · Rank Math ativo'
            : ($active ? 'Metadados ativos' : 'Metadados desativados');
        echo '<header class="csgs-bar"><div class="csgs-brand">';
        printf('<a href="%s"><span aria-hidden="true" class="dashicons dashicons-chart-area"></span> SEO Maxxing</a>', esc_url($home));
        printf('<span class="csgs-state%s">%s</span>', $active ? ' is-on' : '', esc_html($status));
        echo '<button hidden type="button" aria-haspopup="dialog" data-csgs-find><span class="dashicons dashicons-search" aria-hidden="true"></span> Buscar <kbd>Alt + K</kbd></button></div>';
        if ($this->current !== self::HOME) {
            echo '<nav aria-label="Navegação do SEO Maxxing">';
            printf('<a href="%s">Painel</a>', esc_url($home));
            foreach ($this->pages as $key => $page) {
                if ($page['group'] === $group) {
                    printf('<a href="%s"%s>%s</a>', esc_url($page['url']), $key === $this->current ? ' aria-current="page"' : '', esc_html($page['name']));
                }
            }
            echo '</nav>';
        }
        echo '<dialog aria-label="Buscar no SEO Maxxing"><div><input type="search" placeholder="Buscar tela, seção ou campo" aria-label="Buscar tela, seção ou campo" autocomplete="off"><button type="button" aria-label="Fechar busca" class="dashicons dashicons-no-alt"></button></div>';
        echo '<p role="status"></p><section>';
        foreach ($this->pages as $page) {
            printf('<a href="%s" data-keywords="%s">%s<small>%s</small></a>', esc_url($page['url']),
                esc_attr($page['description']), esc_html($page['name']), esc_html($page['group']));
        }
        echo '</section></dialog></header>';
    }

    public function dashboard(): void
    {
        $states = [];
        if (current_user_can('manage_options')) {
            $states = ['csgs-seo-monitor-404' => $this->monitor->options()['enabled'],
                VideoCatalog::PAGE => VideoCatalog::options()['enabled'],
                'csgs-seo-indexnow' => !empty(get_option(IndexNow::OPTION, [])['enabled']),
                'csgs-seo-sitemap' => $this->sitemap->options()['enabled'], 'csgs-seo-autolinks' => AutoLinks::options()['enabled'],
                'schema' => !empty(get_option(Schema::OPTION, [])['enabled'])];
        }
        echo '<div class="wrap"><h1>Painel de SEO</h1><hr class="wp-header-end">';
        if (Modules::enabled('reports')) ServicesAdmin::dashboard();
        if (Modules::enabled('adsense')) AdSense::dashboard();
        foreach (self::GROUPS as $group => $items) {
            $pages = array_intersect_key($this->pages, $items);
            if (!$pages) {
                continue;
            }
            printf('<section class="csgs-directory"><h2>%s</h2><div>', esc_html($group));
            foreach ($pages as $key => $page) {
                printf('<a href="%s"><span class="dashicons dashicons-%s" aria-hidden="true"></span><strong>%s</strong><span>%s</span>',
                    esc_url($page['url']), esc_attr($page['icon']), esc_html($page['name']), esc_html($page['description']));
                if (isset($states[$key])) {
                    echo $states[$key] ? '<small>Configuração ativada</small>' : '<small>Configuração desativada</small>';
                }
                echo '</a>';
            }
            echo '</div></section>';
        }
        echo '</div>';
    }
}
