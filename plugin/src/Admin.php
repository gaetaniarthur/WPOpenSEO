<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use WP_Query;
use WP_Term;
use WP_User;

final class Admin
{
    use ElementorTools;

    private const CONTENT = 'csgs-seo';
    private const OPTIONS = 'csgs-seo-options';
    private const TITLES = 'csgs-seo-titles';
    public const REDIRECTS = 'csgs-seo-redirects';
    private const NONCE = 'csgs_seo_nonce';

    public function __construct(
        private readonly Settings $settings,
        private readonly Metadata $metadata,
        private readonly Redirects $redirects,
        private readonly Sitemap $sitemap,
        private readonly Schema $schema,
        private readonly Monitor404 $monitor404,
        private readonly HtmlSitemap $htmlSitemap,
        private readonly PublicationPolicy $publication,
        private readonly PageSchema $pageSchema,
        private readonly SchemaAdmin $schemaAdmin,
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menus'],5);
        add_action('admin_init', [$this, 'registerOptions']);
        add_action('admin_init', [$this, 'registerArchives']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueHelp']);
        add_action('add_meta_boxes', [$this, 'addBoxes']);
        add_action('save_post', [$this, 'saveBox'], 10, 2);
        add_action('admin_post_csgs_seo_save_content', [$this, 'saveContent']);
        add_action('admin_post_csgs_seo_save_redirect', [$this, 'saveRedirect']);
        add_action('admin_post_csgs_seo_export_redirects', [$this, 'exportRedirects']);
        add_action('admin_post_csgs_seo_redirect_options', [$this, 'saveRedirectOptions']);
        add_action('elementor/editor/after_enqueue_scripts', [$this, 'enqueueElementor']);
        add_action('elementor/editor/footer', [$this, 'elementorPanel']);
        add_action('wp_ajax_csgs_seo_editor_redirect', [$this, 'saveEditorRedirect']);
        add_action('wp_ajax_csgs_seo_editor_library', [$this, 'editorLibrary']);
        add_action('wp_ajax_csgs_seo_editor_preview', [$this, 'previewEditorModel']);
        add_action('wp_ajax_csgs_seo_save_elementor', [$this, 'saveElementor']);
    }

    public function menus(): void
    {
        add_menu_page('SEO Maxxing', 'SEO Maxxing', 'edit_posts', self::CONTENT, [$this, 'content'], 'dashicons-search');
        add_submenu_page(self::CONTENT, 'SEO por conteúdo', 'SEO por conteúdo', 'edit_posts', self::CONTENT, [$this, 'content']);
        add_submenu_page(self::CONTENT, 'Padrões de SEO', 'Padrões do site', 'seo_maxxing_settings', self::OPTIONS, [$this, 'options']);
        add_submenu_page(self::CONTENT, 'Títulos e meta', 'Títulos e meta', 'seo_maxxing_titles', self::TITLES, [$this, 'titlesPage']);
        add_submenu_page(self::CONTENT, 'Imagens, links e anexos', 'Imagens, links e anexos', 'seo_maxxing_publication', PublicationPolicy::PAGE, [$this, 'publicationPage']);
        $redirects = add_submenu_page(self::CONTENT, 'Redirecionamentos', 'Redirecionamentos', 'seo_maxxing_redirects', self::REDIRECTS, [$this, 'redirectsPage']);
        if ($redirects !== false) {
            add_action('load-' . $redirects, static function (): void {
                if (($_POST['simulate_redirect'] ?? '') === '1') {
                    check_admin_referer('csgs_seo_simulate_redirect', self::NONCE);
                }
            });
        }
        add_submenu_page(self::CONTENT, 'Configurações do sitemap', 'Configurações do sitemap', 'seo_maxxing_sitemap', Sitemap::PAGE, [$this, 'sitemapPage']);
        add_submenu_page(self::CONTENT, 'Sitemap HTML', 'Sitemap HTML', 'seo_maxxing_sitemap', HtmlSitemap::PAGE, [$this, 'htmlSitemapPage']);
    }

    public function registerOptions(): void
    {
        register_setting(self::OPTIONS, Settings::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this->settings, 'sanitizeOptions'],
        ]);
        register_setting(self::TITLES, Settings::TITLES, [
            'type' => 'array',
            'sanitize_callback' => [$this->settings, 'sanitizeTitles'],
        ]);
        register_setting(PublicationPolicy::PAGE, PublicationPolicy::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this->publication, 'sanitize'],
        ]);
        register_setting(Sitemap::PAGE, Sitemap::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this->sitemap, 'sanitize'],
        ]);
        register_setting(HtmlSitemap::PAGE, HtmlSitemap::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [$this->htmlSitemap, 'sanitize'],
        ]);
    }

    public function registerArchives(): void
    {
        foreach (get_taxonomies(['public' => true], 'objects') as $taxonomy) {
            if (!is_taxonomy_viewable($taxonomy)) {
                continue;
            }
            add_action($taxonomy->name . '_edit_form_fields', function (WP_Term $term): void {
                echo '<tr class="form-field"><th scope="row">SEO Maxxing</th><td>';
                $this->archiveEditor($term);
                echo '</td></tr>';
            });
            add_action('edited_' . $taxonomy->name, function (int $id): void {
                $term = get_term($id);
                if ($term instanceof WP_Term) {
                    $this->saveArchive($term, $id, 'edit_term');
                }
            });
        }
        foreach (['show_user_profile', 'edit_user_profile'] as $hook) {
            add_action($hook, function (WP_User $user): void {
                echo '<h2>SEO Maxxing</h2>';
                $this->archiveEditor($user);
            });
        }
        foreach (['personal_options_update', 'edit_user_profile_update'] as $hook) {
            add_action($hook, function (int $id): void {
                $user = get_userdata($id);
                if ($user instanceof WP_User) {
                    $this->saveArchive($user, $id, 'edit_user');
                }
            });
        }
    }

    private function archiveEditor(WP_Term|WP_User $object): void
    {
        $key = $object instanceof WP_Term ? 'term_' . $object->term_id : 'user_' . $object->ID;
        wp_nonce_field('csgs_seo_archive_' . $key, 'csgs_seo_archive_nonce', false);
        $this->fields($this->settings->archive($object), 'csgs_seo_archive', 'archive');
        if ($object instanceof WP_User) {
            echo '<table class="form-table">';
            $this->input('schema-author-image', 'csgs_seo_archive[schema_author_image]', 'Foto pública do autor',
                $this->settings->archive($object)['schema_author_image'] ?? '',
                'Imagem publicada nos dados estruturados do autor. O campo Site do perfil fornece uma referência pública adicional.', 'image');
            echo '</table>';
        }
    }

    private function saveArchive(WP_Term|WP_User $object, int $id, string $capability): void
    {
        $key = ($object instanceof WP_Term ? 'term_' : 'user_') . $id;
        $nonce = $_POST['csgs_seo_archive_nonce'] ?? null;
        $fields = $_POST['csgs_seo_archive'] ?? null;
        if (current_user_can($capability, $id) && is_string($nonce) && is_array($fields)
            && wp_verify_nonce(wp_unslash($nonce), 'csgs_seo_archive_' . $key)) {
            $this->settings->saveArchive($object, wp_unslash($fields));
        }
    }

    public function enqueueHelp(string $hook): void
    {
        $screen = get_current_screen();
        $pluginPage = in_array($hook, [
            'toplevel_page_' . self::CONTENT,
            get_plugin_page_hookname(self::OPTIONS, self::CONTENT),
            get_plugin_page_hookname(self::TITLES, self::CONTENT),
            get_plugin_page_hookname(PublicationPolicy::PAGE, self::CONTENT),
            get_plugin_page_hookname(self::REDIRECTS, self::CONTENT),
            get_plugin_page_hookname(Sitemap::PAGE, self::CONTENT),
            get_plugin_page_hookname(HtmlSitemap::PAGE, self::CONTENT),
        ], true);
        $contentEditor = $screen && $screen->base === 'post' && in_array($screen->post_type, Settings::types(), true);
        $archiveEditor = in_array($screen?->base, ['term', 'profile', 'user-edit'], true);
        if ($contentEditor || ($hook === 'toplevel_page_' . self::CONTENT && !empty($_GET['post_id']))) {
            SeoScore::enqueue();
        }
        if ($pluginPage || $contentEditor || $archiveEditor) {
            wp_enqueue_style('csgs-seo-admin-help', plugins_url('assets/admin-help.css', dirname(__DIR__) . '/seo-maxxing.php'), [], '0.17.0');
        }
        if ($contentEditor || in_array($hook, ['toplevel_page_' . self::CONTENT, get_plugin_page_hookname(self::OPTIONS, self::CONTENT)], true)
            || $archiveEditor) {
            AdminMedia::enqueue();
        }
        if ($hook === get_plugin_page_hookname(HtmlSitemap::PAGE, self::CONTENT)) {
            wp_enqueue_script('csgs-seo-html-sitemap-admin', plugins_url('assets/html-sitemap-admin.js', dirname(__DIR__) . '/seo-maxxing.php'),
                [], '0.9.0', true);
        }
        if ($hook === get_plugin_page_hookname(self::REDIRECTS, self::CONTENT)) {
            wp_enqueue_script('csgs-seo-admin-rows', plugins_url('assets/admin-rows.js', dirname(__DIR__) . '/seo-maxxing.php'),
                [], '0.17.0', true);
        }
    }

    public function publicationPage(): void
    {
        $this->requireSettingsAccess('publication');
        $options = $this->publication->options();
        $name = PublicationPolicy::OPTION;
        echo '<div class="wrap"><h1>Imagens, links e anexos</h1><form action="options.php" method="post">';
        settings_fields(PublicationPolicy::PAGE);
        echo '<h2>Imagens</h2><table class="form-table">';
        foreach (PublicationPolicy::FORMATS as $field) {
            $switch = 'add_img_' . $field;
            $format = 'img_' . $field . '_format';
            $this->checkboxRow($switch, "{$name}[$switch]", PublicationPolicy::SWITCHES[$switch], !empty($options[$switch]),
                'Preenche o campo na saída pública. Os dados gravados no conteúdo ficam preservados.');
            $this->input($format, "{$name}[$format]", "Formato de $field", $options[$format] ?? '%title%',
                'Use %title%, %sitename% ou %filename%. Use %count(nome)% para numerar os preenchimentos que compartilham o mesmo nome de contador.');
            $case = "img_{$field}_change_case";
            $this->selectRow($case, "{$name}[$case]", "Capitalização de $field", $options[$case] ?? '',
                PublicationPolicy::CASES, 'Ajusta maiúsculas e minúsculas na saída pública.', true);
            $replace = "img_{$field}_replacements";
            printf('<tr><th><label for="%s">%s</label></th><td><textarea id="%s" name="%s" rows="2" class="large-text" aria-describedby="%s-help">%s</textarea>',
                esc_attr($replace), esc_html("Substituições em $field"), esc_attr($replace),
                esc_attr("{$name}[$replace]"), esc_attr($replace), esc_textarea($options[$replace] ?? ''));
            $this->description($replace, 'Use um par texto original|texto novo por linha. As substituições respeitam maiúsculas e minúsculas.');
            echo '</td></tr>';
        }
        foreach (PublicationPolicy::MEDIA as $field=>$label) {
            $this->checkboxRow('media-'.$field,$name.'['.$field.']',$label,!empty($options[$field]),
                $field==='fill_empty_alt'?'Por padrão o ALT vazio intencional é preservado. Imagens marcadas como decorativas continuam excluídas.':'Altera somente o HTML publicado.');
        }
        echo '</table><h2>Links e anexos</h2><table class="form-table">';
        foreach (array_slice(PublicationPolicy::SWITCHES, 4, null, true) as $key => $label) {
            $this->checkboxRow($key, "{$name}[$key]", $label, !empty($options[$key]),
                $key === 'attachment_redirect_urls' ? 'Usa o conteúdo pai público como destino da página de anexo.'
                    : 'Aplica a política de links na saída pública do conteúdo.');
        }
        foreach (PublicationPolicy::TEXTS as $key => $label) {
            if ($key === 'attachment_redirect_default') {
                $this->input($key, "{$name}[$key]", $label, $options[$key] ?? '', 'URL HTTP ou HTTPS para páginas de anexos sem pai público.');
                continue;
            }
            printf('<tr><th><label for="%s">%s</label></th><td><textarea id="%s" name="%s" rows="3" class="large-text" aria-describedby="%s-help">%s</textarea>',
                esc_attr($key), esc_html($label), esc_attr($key), esc_attr("{$name}[$key]"), esc_attr($key), esc_textarea($options[$key] ?? ''));
            $this->description($key, $key === 'affiliate_link_prefixes' ? 'Um caminho por linha, começando com /. Esses links recebem sponsored.'
                : 'Informe um domínio por linha. A lista de exclusão tem precedência.');
            echo '</td></tr>';
        }
        echo '</table><h2>Endereços dos arquivos</h2><table class="form-table">';
        $this->checkboxRow('strip-category-base',$name.'[strip_category_base]','Remover a base das categorias',!empty($options['strip_category_base']),
            'Com links permanentes ativos, o endereço anterior redireciona para o novo. Categorias com conflito conservam a base.');
        $this->input('url-author-base',$name.'[url_author_base]','Base dos autores',$options['url_author_base']??'',
            'Informe um segmento, por exemplo equipe. Em branco, o WordPress usa a base original.');
        $aliases=[];
        foreach ((array)($options['author_paths']??[]) as $author=>$slug) $aliases[]=$author.'='.$slug;
        printf('<tr><th><label for="sx-archive-authors">Endereços por autor</label></th><td><textarea id="sx-archive-authors" class="large-text" rows="3" name="%s" aria-describedby="sx-archive-authors-help">%s</textarea>',
            esc_attr($name.'[author_paths]'),esc_textarea(implode("\n",$aliases)));
        $this->description('sx-archive-authors','Até 500 pares de ID e slug, um por linha, como 15=redacao. Slugs duplicados, reservados ou pertencentes a outro usuário são ignorados.');
        echo '</td></tr></table><h2>Caminho de navegação</h2><table class="form-table">';
        foreach (PublicationPolicy::BREADCRUMBS as $key => $label) {
            $this->checkboxRow($key, "{$name}[$key]", $label, !empty($options[$key]), $key === 'breadcrumb_enabled'
                ? 'Publica BreadcrumbList em páginas, posts, blog e arquivos, exceto na página inicial. Para exibir a trilha, use [csgs_seo_breadcrumb] ou [rank_math_breadcrumb] no modelo. A opção individual continua funcionando quando esta estiver desligada.'
                : 'Controla quais itens aparecem na trilha de navegação.');
        }
        $this->input('breadcrumb-home-link', $name . '[breadcrumb_home_link]', 'Link da página inicial',
            $options['breadcrumb_home_link'] ?? '', 'Em branco, usa a URL do site. Edite o rótulo da página inicial em Schema.', 'url');
        $this->input('breadcrumb-prefix', $name . '[breadcrumb_prefix]', 'Prefixo da trilha',
            $options['breadcrumb_prefix'] ?? '', 'Texto antes do primeiro item, apenas na trilha visível.');
        $this->input('breadcrumb-separator', $name . '[breadcrumb_separator]', 'Caractere separador',
            $options['breadcrumb_separator'] ?? '-', 'Símbolo mostrado entre os itens da trilha.');
        echo '</table><h2>Editar robots.txt</h2>';
        if (is_file(ABSPATH . 'robots.txt')) {
            echo '<p>Existe um arquivo robots.txt físico na raiz do WordPress. O servidor pode servi-lo diretamente.</p>';
        }
        printf('<p><label for="csgs-robots-text">Conteúdo do robots.txt virtual</label></p><textarea id="csgs-robots-text" name="%s" rows="9" class="large-text code" aria-describedby="csgs-robots-text-help">%s</textarea>',
            esc_attr("{$name}[robots_txt_content]"), esc_textarea($options['robots_txt_content'] ?? ''));
        $this->description('csgs-robots-text', 'Deixe vazio para usar o arquivo virtual do WordPress. A linha do sitemap é acrescentada quando o sitemap do SEO Maxxing está ativo.');
        printf('<p><a href="%s">Abrir robots.txt</a></p>', esc_url(home_url('/robots.txt')));
        submit_button('Salvar alterações');
        echo '</form>';
        $this->robotsSimulator($options);
        echo '</div>';
    }

    private function robotsSimulator(array $options): void
    {
        $path = is_string($_GET['robots_path'] ?? null) ? substr(wp_unslash($_GET['robots_path']), 0, 2048) : '/';
        $agent = is_string($_GET['robots_agent'] ?? null) ? substr(sanitize_text_field(wp_unslash($_GET['robots_agent'])), 0, 128) : 'Googlebot';
        printf('<h2>Testar robots.txt</h2><form method="get"><input type="hidden" name="page" value="%s">',
            esc_attr(PublicationPolicy::PAGE));
        printf('<p><label for="csgs-robots-path">Caminho</label> <input id="csgs-robots-path" name="robots_path" value="%s" aria-describedby="csgs-robots-path-help" required></p>',
            esc_attr($path));
        $this->description('csgs-robots-path', 'Informe o caminho relativo ao domínio e comece com /. Inclua os parâmetros se quiser testá-los.');
        printf('<p><label for="csgs-robots-agent">User-agent</label> <input id="csgs-robots-agent" name="robots_agent" value="%s" aria-describedby="csgs-robots-agent-help" required></p>',
            esc_attr($agent));
        $this->description('csgs-robots-agent', 'Informe o identificador do robô que você quer testar, como Googlebot.');
        submit_button('Testar caminho', 'secondary', '', false);
        echo '</form>';
        if (!isset($_GET['robots_path'])) {
            return;
        }
        if (!str_starts_with($path, '/') || $agent === '' || preg_match('/[\x00-\x20\x7f]/', $path)) {
            echo '<p>Informe um caminho local válido e um agente.</p>';
            return;
        }
        $file = ABSPATH . 'robots.txt';
        $physical = is_readable($file) && is_file($file) ? file_get_contents($file, false, null, 0, 65537) : false;
        if (is_string($physical) && strlen($physical) > 65536) {
            echo '<p>O arquivo físico ultrapassa o limite da simulação local.</p>';
            return;
        }
        $virtual = $options['robots_txt_content'] ?? '';
        if ($virtual === '' || !get_option('blog_public') || Settings::rankMathActive() || !$this->settings->get()['enabled']) {
            $base = wp_parse_url(site_url(), PHP_URL_PATH);
            $admin = rtrim((string) $base, '/') . '/wp-admin/';
            $virtual = "User-agent: *\nDisallow: $admin\nAllow: " . $admin . "admin-ajax.php\n";
        }
        $result = RobotsRules::test(is_string($physical) ? $physical : $virtual, $path, $agent);
        printf('<p><strong>%s</strong> · %s%s</p>', $result['allowed'] ? 'Permitido' : 'Bloqueado',
            is_string($physical) ? 'arquivo físico' : 'arquivo virtual',
            $result['rule'] === '' ? '' : ' · ' . esc_html($result['rule']));
    }

    public function options(): void
    {
        if (!current_user_can('seo_maxxing_settings')) {
            wp_die('Você não tem permissão para alterar os padrões.', '', ['response' => 403]);
        }
        $site = $this->settings->get();
        $key = Settings::OPTION;
        echo '<div class="wrap"><h1>Padrões do site</h1>';
        $this->emissionStatus();
        settings_errors();
        echo '<form action="' . esc_url(admin_url('options.php')) . '" method="post">';
        settings_fields(self::OPTIONS);
        echo '<h2>Publicação</h2><label><input type="checkbox" name="' . esc_attr($key . '[enabled]') . '" value="1" aria-describedby="publish-enabled-help" ';
        checked($site['enabled']);
        echo '> Publicar metadados pelo SEO Maxxing</label>';
        $this->helpIcon('publish-enabled', 'Publicar metadados pelo SEO Maxxing',
            'Controla a publicação das metas pelo SEO Maxxing. Você pode preparar e salvar ajustes com a publicação desligada. Enquanto o Rank Math estiver ativo, a emissão do SEO Maxxing fica suspensa.');

        foreach (Settings::types() as $type) {
            $labels = get_post_type_object($type)->labels;
            echo '<h2>' . esc_html($labels->name) . '</h2>';
            $this->fields($site['types'][$type] ?? [], $key . '[types][' . $type . ']', $type, $labels->singular_name);
        }
        echo '<p class="description">Variáveis disponíveis: %title%, %excerpt%, %sitename%, %sitedesc%, %sep%, %separator%, %page% e %pagenumber%.</p>';
        echo '<h2>Compartilhamento social</h2><table class="form-table">';
        $this->input('social-site-name', $key . '[social_site_name]', 'Nome do site', $site['social_site_name'],
            'Nome exibido nas prévias de compartilhamento. Se estiver vazio, o plugin usa o título do site configurado no WordPress.');
        $this->input('default-image', $key . '[default_image]', 'Miniatura do OpenGraph', $site['default_image'],
            'Imagem de reserva para conteúdos sem imagem social, destacada ou detectável. Prefira uma imagem de 1200 × 630 pixels.', 'image');
        $this->selectRow('default-card', $key . '[default_card]', 'Tipo de cartão do Twitter', $site['default_card'],
            ['summary' => 'Resumo', 'summary_large_image' => 'Resumo com imagem grande'],
            'Formato usado no X quando o conteúdo não define um cartão próprio. O padrão automático usa o cartão grande quando há imagem.');
        $this->checkboxRow('schema-social-image', $key . '[schema_social_image]', 'Usar imagem social no Schema', $site['schema_social_image'],
            'Permite que uma imagem social da biblioteca seja usada em páginas sem imagem definida no Schema, destacada ou detectável no conteúdo.');
        $this->checkboxRow('elementor-social-images', $key . '[elementor_social_images]', 'Detectar imagens do Elementor', $site['elementor_social_images'],
            'Procura imagens em widgets convencionais de imagem do Elementor quando o conteúdo não tem imagem destacada nem uma imagem própria. A detecção vale para as prévias sociais e o Schema.');
        $sharing=SocialMetadata::clean((array)$site['sharing']);
        foreach (SocialMetadata::LABELS as $field=>$label) {
            $this->input('share-'.$field,$key.'[sharing]['.$field.']',$label,$sharing[$field],
                match($field) {
                    'byline'=>'Opcional. Deixe em branco para usar o nome público do autor.',
                    'logo'=>'Use uma imagem local com transparência. Só as prévias sociais recebem a sobreposição.',
                    'x_site','x_creator'=>'Use @perfil ou o endereço do perfil no X.',
                    'app_id','admins'=>'Apenas números. Separe vários administradores por vírgulas. O aplicativo tem prioridade.',
                    default=>'URL pública do perfil. Deixe em branco para omitir.',
                },$field==='logo'?'image':'text');
        }
        $rows=[];
        foreach ($sharing['overlays'] as $overlay) $rows[]=implode(' | ',[$overlay['name'],$overlay['image'],$overlay['position']]);
        printf('<tr><th><label for="sx-overlays">Marcas adicionais</label></th><td><textarea id="sx-overlays" class="large-text" name="%s" rows="4">%s</textarea>'.
            '<p class="description">Uma marca por linha, com nome, URL da biblioteca local e posição separados por |. Exemplo de formato <code>Minha marca | URL | se</code>. Posições disponíveis <code>nw n ne w center e sw s se</code>. Salve para usar as novas marcas.</p></td></tr>',
            esc_attr($key.'[sharing][overlays]'),esc_textarea(implode("\n",$rows)));
        $this->selectRow('share-default-overlay',$key.'[sharing][default_overlay]','Sobreposição padrão',$sharing['default_overlay'],
            SocialOverlay::choices($sharing),'Defina um selo ou use a marca do site. Os selos de reprodução e GIF requerem GD.');
        $this->selectRow('share-position',$key.'[sharing][position]','Posição da marca',$sharing['position'],
            SocialMetadata::POSITIONS,'Ative apenas para imagens da biblioteca local.');
        $this->input('share-scale',$key.'[sharing][size]','Largura da marca (%)',(string)$sharing['size'],'Entre 5 e 60 por cento.');
        foreach (['dates'=>'Datas de publicação e edição do artigo','post'=>'Cartões detalhados dos posts','page'=>'Tempo de leitura das páginas','terms'=>'Contagem de itens das categorias e tags','author'=>'Cartões do autor'] as $option=>$label) {
            $name=$key.'[sharing]['.$option.']';
            echo '<tr class="hidden"><td colspan="2"><input type="hidden" name="'.esc_attr($name).'" value="0"></td></tr>';
            $this->checkboxRow('share-'.$option,$name,$label,$sharing[$option],'Controla as informações adicionais das prévias de compartilhamento.');
        }
        echo '</table><h2>Verificação de propriedade</h2><p>Informe apenas o código fornecido pelo serviço.</p><table class="form-table">';
        foreach ([
            'google' => 'Google Search Console',
            'bing' => 'Bing Webmaster Tools',
            'yandex' => 'ID de verificação do Yandex',
            'baidu' => 'Baidu Webmaster Tools',
            'pinterest' => 'ID de verificação do Pinterest',
            'norton' => 'ID de verificação do Norton Safe Web',
        ] as $provider => $label) {
            $help = sprintf('No serviço, escolha a verificação por tag HTML e copie o valor de content da tag %s. O SEO Maxxing publica a meta tag na página inicial para comprovar a propriedade do site.', Settings::VERIFICATION[$provider]);
            $this->input('verify-' . $provider, $key . '[verification][' . $provider . ']', $label, $site['verification'][$provider] ?? '', $help);
        }
        echo '</table>';
        submit_button('Salvar padrões');
        echo '</form></div>';
    }

    public function titlesPage(): void
    {
        $this->requireSettingsAccess('titles');
        $titles = $this->settings->titles();
        $readingPages = $this->settings->readingPages();
        $key = Settings::TITLES;

        echo '<div class="wrap"><h1>Títulos e meta</h1>';
        $this->emissionStatus();
        settings_errors();
        echo '<form action="' . esc_url(admin_url('options.php')) . '" method="post">';
        settings_fields(self::TITLES);
        echo '<h2>Meta global</h2><table class="form-table">';
        $this->selectRow('title-separator', $key . '[separator]', 'Caractere separador', $titles['separator'],
            array_combine(Settings::SEPARATORS, Settings::SEPARATORS), 'Escolha o símbolo que substitui %sep% e %separator% nos modelos.', true);
        $this->checkboxRow('title-noindex-empty', $key . '[noindex_empty]', 'Não indexar (noindex) arquivos vazios de categorias e tags',
            $titles['noindex_empty'], 'Pede aos buscadores que mantenham fora dos resultados categorias e tags sem conteúdo. Quando o arquivo recebe conteúdo, a regra normal volta a valer.');
        $this->checkboxRow('title-noindex-paged', $key . '[noindex_paged]', 'Não indexar (noindex) subpáginas',
            $titles['noindex_paged'], 'Aplica noindex a partir da segunda página das listagens, como arquivos, página de posts e resultados de pesquisa.');
        $this->checkboxRow('title-noindex-canonical', $key . '[omit_noindex_canonical]', 'Omitir canonical em páginas com noindex',
            !empty($titles['omit_noindex_canonical']), 'Remove a tag canonical quando a diretiva noindex estiver vigente.');
        $this->robotsFields($titles['robots'] ?? [], $key . '[robots]', 'title-global', 'Meta robots', false);
        $this->advancedRobots($titles['robots'] ?? [], $key . '[robots]', 'title-global');
        foreach (Settings::types() as $type) {
            $label = get_post_type_object($type)->labels->name;
            $taxonomies = wp_list_pluck(get_object_taxonomies($type, 'objects'), 'label');
            if ($taxonomies) {
                $this->selectRow('title-primary-' . $type, $key . '[primary_taxonomy][' . $type . ']', 'Taxonomia principal (' . $label . ')',
                    $titles['primary_taxonomy'][$type] ?? '', ['' => 'Nenhuma'] + $taxonomies,
                    'Escolha de onde vêm os termos usados pela variável %primary_taxonomy_terms% nos modelos de Schema.', true);
            }
        }
        echo '</table><p>Variáveis comuns: <code>%sitename%</code>, <code>%sitedesc%</code>, <code>%sep%</code>, <code>%separator%</code>, <code>%page%</code> e <code>%pagenumber%</code>.</p>';

        foreach ([
            'front' => ['Página inicial', 'Título da página inicial', 'Meta descrição da página inicial', 'Meta robots da página inicial'],
            'blog' => ['Página do blog', 'Título', 'Descrição', 'Meta robots'],
            'category' => ['Categorias', 'Títulos de arquivos Categorias', 'Descrições dos arquivos Categorias', 'Meta robots de arquivos Categorias'],
            'post_tag' => ['Tags', 'Títulos de arquivos Tags', 'Descrições dos arquivos Tags', 'Meta robots de arquivos Tags'],
            'author' => ['Arquivos do autor', 'Título do arquivo do autor', 'Descrição do arquivo do autor', 'Meta robots do autor'],
            'date' => ['Arquivos de datas', 'Título do arquivo de datas', 'Descrição do arquivo de datas', 'Meta robots de data'],
            'search' => ['Resultados de pesquisa', 'Título dos resultados de pesquisa', 'Descrição dos resultados de pesquisa', 'Não indexar (noindex) resultados de pesquisa'],
            '404' => ['Página 404', 'Título de erro 404', 'Descrição da página 404', 'Meta robots'],
        ] as $context => [$heading, $titleLabel, $descriptionLabel, $robotsLabel]) {
            // PHP turns the numeric array key '404' into an integer.
            $context = (string) $context;
            $name = $key . '[contexts][' . $context . ']';
            $id = 'title-' . $context;
            $values = $titles['contexts'][$context] ?? [];
            $help = match ($context) {
                'front', 'blog' => 'Se houver uma página configurada em Leitura, use %title% e %excerpt%. Os valores salvos individualmente nessa página têm prioridade. Campos vazios usam os padrões de páginas.',
                'category', 'post_tag' => 'Use %term% para o nome do termo e %term_description% para sua descrição.',
                'author' => 'Use %name% para o nome público do autor.',
                'date' => 'Use %date% para exibir a data ou o período do arquivo.',
                'search' => 'Use %search_query% para inserir a consulta feita pelo visitante.',
                default => 'Aplica-se aos endereços para os quais o WordPress retorna HTTP 404.',
            };
            printf('<h2>%s</h2><table class="form-table">', esc_html($heading));
            if ($context === 'author' || $context === 'date') {
                $this->selectRow($id . '-archive', $key . '[disable_' . $context . ']', $heading,
                    $titles['disable_' . $context] ? '1' : '0', ['0' => 'Ativado', '1' => 'Desativado'],
                    'Ao desativar, as URLs desse arquivo passam a redirecionar para a página inicial com HTTP 301.', true);
            }
            if ($context === 'author') {
                $this->checkboxRow($id . '-schema-id', $key . '[schema_author_local_ids]', 'Identificador do autor por página',
                    $titles['schema_author_local_ids'], 'Usa um identificador local em cada grafo. Desligue para usar o endereço do arquivo público do autor quando estiver ativo.');
                $this->checkboxRow($id . '-schema-avatar', $key . '[schema_author_wp_avatar]', 'Usar avatar do WordPress no Schema',
                    $titles['schema_author_wp_avatar'], 'Usa o avatar público do WordPress quando o perfil não tem foto própria para Schema. Pode publicar um endereço Gravatar e respeita a opção de exibir avatares em Configurações → Discussão.');
            }
            $this->input($id . '-title', $name . '[title]', $titleLabel, $values['title'] ?? '',
                'Define o título na aba do navegador e o título sugerido ao buscador. ' . $help, tooltip: $context === 'blog');
            $this->input($id . '-description', $name . '[description]', $descriptionLabel, $values['description'] ?? '',
                'Define o resumo que o buscador pode mostrar abaixo do título. ' . $help,
                tooltip: in_array($context, ['blog', 'search', '404'], true));
            if ($context !== '404') {
                $choices = $context === 'search' ? ['noindex' => 'Sim', 'index' => 'Não'] : ['index' => 'Indexar', 'noindex' => 'Não indexar'];
                $this->selectRow($id . '-index', $name . '[index]', $robotsLabel, $values['index'] ?? '',
                    ['' => 'Padrão'] + $choices, 'Orienta a inclusão deste contexto no índice. Padrão mantém a regra herdada. A visibilidade geral do WordPress continua valendo.', $context !== 'blog');
            }
            $this->selectRow($id . '-follow', $name . '[follow]', 'Não seguir', $values['follow'] ?? '',
                ['' => 'Padrão', 'follow' => 'Seguir', 'nofollow' => 'Não seguir'],
                'Indica se os buscadores podem seguir os links. Padrão mantém a regra herdada.');
            echo '</table>';
            echo '<table class="form-table">';
            $this->advancedRobots($values, $name, $id);
            echo '</table>';
            $this->socialFields($values, $name, $id, false);
            if ($context !== '404') {
                $this->listingFields($titles, $context);
            }
            $this->contextPreview($context, $readingPages, $titles['disable_' . $context] ?? false);
        }
        foreach (array_diff(Settings::contexts(), Settings::CONTEXTS) as $context) {
            if (str_starts_with($context, 'archive-')) {
                $postType = get_post_type_object(substr($context, 8));
                if (!$postType || !$postType->has_archive) {
                    continue;
                }
                $heading = $postType->labels->archives;
            } else {
                $heading = get_taxonomy($context)->labels->name;
            }
            printf('<h2>%s</h2>', esc_html($heading));
            $this->fields($titles['contexts'][$context] ?? [], $key . '[contexts][' . $context . ']', 'title-' . $context, $heading);
            $this->listingFields($titles, $context);
        }
        submit_button('Salvar alterações');
        echo '</form></div>';
    }

    private function contextPreview(string $context, array $readingPages, bool $disabled): void
    {
        if ($disabled) {
            echo '<p class="description">Este arquivo redireciona para a página inicial. Os valores salvos serão usados quando for reativado.</p>';
            return;
        }
        $post = isset($readingPages[$context]) ? get_post($readingPages[$context]) : null;
        if ($context === 'blog' && !$post instanceof WP_Post) {
            echo '<p class="description">Defina uma página de posts em Configurações → Leitura para publicar estas configurações. Se a página inicial já lista os posts, use a seção Página inicial.</p>';
        }
        if ($post instanceof WP_Post && ($post->post_status !== 'publish' || $post->post_password !== '')) {
            echo '<p class="description">A prévia pública fica indisponível para esta página enquanto ela não estiver publicada e acessível sem senha.</p>';
            return;
        }
        $sample = match ($context) {
            'category', 'post_tag' => ['%term%' => 'Exemplo', '%term_description%' => 'Descrição do termo de exemplo.'],
            'author' => ['%name%' => 'Autor de exemplo'],
            'date' => ['%date%' => '2026'],
            'search' => ['%search_query%' => 'consulta de exemplo'],
            default => [],
        };
        $data = $post instanceof WP_Post ? $this->metadata->resolve($post) : $this->metadata->resolveContext($context, $sample);
        $robots = array_filter([$data['index'] ?: ($context === 'search' ? 'noindex' : ''), $data['follow']]);
        if (!get_option('blog_public')) {
            $robots = ['noindex', 'nofollow'];
        }
        printf('<details><summary>%s</summary><dl>', $sample ? 'Prévia dos valores salvos com um exemplo' : 'Prévia dos valores salvos');
        foreach (['Título' => $data['title'] ?: 'Padrão do WordPress', 'Descrição' => $data['description'] ?: 'Sem meta descrição',
            'Robots' => $robots ? implode(', ', $robots) : 'Padrão do WordPress'] as $label => $value) {
            printf('<dt><strong>%s</strong></dt><dd>%s</dd>', esc_html($label), esc_html($value));
        }
        echo '</dl></details>';
    }

    private function listingFields(array $titles, string $context): void
    {
        $options = $titles['listings'][$context] ?? [];
        echo '<table class="form-table">';
        foreach ([
            'canonical' => ['URL canônica da listagem', 'Publica a URL canônica de cada página da listagem. Na primeira página do blog, um override individual tem prioridade.'],
            'adjacent' => ['Links de paginação anterior e próxima', 'Publica rel prev e rel next quando a listagem é indexável e há uma página adjacente.'],
            'collection' => ['Schema da listagem', 'Publica o tipo de página adequado ao contexto, como CollectionPage ou SearchResultsPage.'],
        ] as $key => [$label, $help]) {
            $this->checkboxRow('listing-' . $context . '-' . $key, Settings::TITLES . "[listings][$context][$key]", $label,
                !empty($options[$key]), $help);
        }
        $this->input('listing-' . $context . '-query', Settings::TITLES . "[listings][$context][query_args]", 'Parâmetros da listagem',
            implode(', ', $options['query_args'] ?? []), 'Adicione parâmetros que mudam o conteúdo, separados por vírgulas. A URL canônica, a paginação e o Schema preservam esses parâmetros.');
        echo '</table>';
    }

    public function addBoxes(): void
    {
        foreach (Settings::types() as $type) {
            add_meta_box('csgs-seo-fields', 'SEO Maxxing', [$this, 'box'], $type, 'normal', 'default', [
                '__block_editor_compatible_meta_box' => true,
            ]);
        }
    }

    public function box(WP_Post $post): void
    {
        wp_nonce_field('csgs_seo_box_' . $post->ID, self::NONCE, false);
        $fields = $this->settings->post($post->ID);
        $this->fields($fields, 'csgs_seo', 'box');
        echo '<table class="form-table">';
        $this->schemaDefault($fields, 'csgs_seo', 'box', 'Herdar do tipo de conteúdo');
        $this->postExtras($post, $fields, 'box');
        echo '</table>';
        echo '<p>Deixe um campo vazio para usar os padrões do site. Salve a página ou o post para aplicar as mudanças.</p>';
        SeoScore::panel($post);
    }

    public function saveBox(int $id, WP_Post $post): void
    {
        if (!in_array($post->post_type, Settings::types(), true) || wp_is_post_autosave($id) || wp_is_post_revision($id)
            || !current_user_can('edit_post', $id)) {
            return;
        }
        $nonce = $_POST[self::NONCE] ?? null;
        if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'csgs_seo_box_' . $id)
            || !is_array($_POST['csgs_seo'] ?? null)) {
            return;
        }
        $this->settings->savePost($id, wp_unslash($_POST['csgs_seo']));
    }

    public function content(): void
    {
        if (!current_user_can('edit_posts')) {
            wp_die('Você não tem permissão para editar conteúdo.', '', ['response' => 403]);
        }
        $raw = $_GET['post_id'] ?? null;
        $id = is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;
        if ($id > 0) {
            $this->contentEditor($this->editable($id));
            return;
        }

        $rawPage = $_GET['paged'] ?? null;
        $page = is_string($rawPage) && ctype_digit($rawPage) ? max(1, min(10000, (int) $rawPage)) : 1;
        $rawSearch = $_GET['s'] ?? null;
        $search = is_string($rawSearch) ? sanitize_text_field(wp_unslash($rawSearch)) : '';
        $args = [
            'post_type' => Settings::types(),
            'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
            'posts_per_page' => 20,
            'paged' => $page,
            'orderby' => 'modified',
            's' => $search,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ];
        if (!current_user_can('edit_others_posts') || !current_user_can('edit_others_pages')) {
            $args['author'] = get_current_user_id();
        }
        $query = new WP_Query($args);
        echo '<div class="wrap"><h1>SEO por conteúdo</h1>';
        $this->emissionStatus();
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="' . esc_attr(self::CONTENT) . '">';
        echo '<label for="csgs-seo-search">Título</label> <input type="search" id="csgs-seo-search" name="s" value="' . esc_attr($search) . '"> ';
        submit_button('Buscar', 'secondary', '', false);
        echo '</form><table class="widefat striped"><thead><tr><th>Conteúdo</th><th>Tipo</th><th>Status</th></tr></thead><tbody>';
        $visible = 0;
        foreach ($query->posts as $post) {
            if (!current_user_can('edit_post', $post->ID)) {
                continue;
            }
            $visible++;
            printf('<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td></tr>',
                esc_url($this->contentUrl($post->ID)),
                esc_html(get_the_title($post) ?: '(Sem título)'),
                esc_html(get_post_type_object($post->post_type)->labels->singular_name),
                esc_html(get_post_status_object($post->post_status)->label),
            );
        }
        if ($visible === 0) {
            echo '<tr><td colspan="3">Nenhum conteúdo encontrado.</td></tr>';
        }
        echo '</tbody></table>';
        if ($page > 1) {
            printf('<p><a href="%s">Página anterior</a></p>', esc_url(add_query_arg(['s' => $search, 'paged' => $page - 1], $this->contentUrl())));
        }
        if ($page < $query->max_num_pages) {
            printf('<p><a href="%s">Próxima página</a></p>', esc_url(add_query_arg(['s' => $search, 'paged' => $page + 1], $this->contentUrl())));
        }
        echo '</div>';
    }

    public function saveContent(): void
    {
        [$post, $fields] = $this->contentForm();
        $this->settings->savePost($post->ID, $fields);
        wp_safe_redirect(add_query_arg('saved', '1', $this->contentUrl($post->ID)), 303);
        exit;
    }

    public function enqueueElementor(): void
    {
        if ($this->elementorPost() === null) {
            return;
        }
        $plugin = dirname(__DIR__) . '/seo-maxxing.php';
        wp_enqueue_style('csgs-seo-admin-help', plugins_url('assets/admin-help.css', $plugin), [], '0.17.0');
        wp_enqueue_style('csgs-seo-elementor', plugins_url('assets/elementor.css', $plugin), ['csgs-seo-admin-help', 'wp-components'], (string) filemtime(dirname($plugin) . '/assets/elementor.css'));
        wp_enqueue_script('csgs-seo-elementor', plugins_url('assets/elementor.js', $plugin), [], (string) filemtime(dirname($plugin) . '/assets/elementor.js'), true);
        wp_enqueue_script('csgs-seo-editor-graph', plugins_url('assets/schema-graph.js', $plugin), [], (string) filemtime(dirname($plugin) . '/assets/schema-graph.js'), true);
        wp_enqueue_script('csgs-seo-editor-presets', plugins_url('assets/elementor-presets.js', $plugin), ['wp-element', 'wp-components'], (string) filemtime(dirname($plugin) . '/assets/elementor-presets.js'), true);
        wp_enqueue_script('csgs-seo-editor-imported', plugins_url('assets/elementor-imported.js', $plugin), [], (string) filemtime(dirname($plugin) . '/assets/elementor-imported.js'), true);
        wp_enqueue_script('csgs-seo-editor-ui', plugins_url('assets/elementor-ui.js', $plugin), ['csgs-seo-elementor', 'csgs-seo-editor-graph', 'csgs-seo-editor-presets', 'csgs-seo-editor-imported'], (string) filemtime(dirname($plugin) . '/assets/elementor-ui.js'), true);
        $this->schemaAdmin->enqueueServicePicker();
        SeoScore::enqueue();
        AdminMedia::enqueue();
    }

    public function elementorPanel(): void
    {
        $post = $this->elementorPost();
        if ($post === null) {
            return;
        }
        $fields = $this->settings->post($post->ID);
        $preview = $this->elementorPreview($post);
        $defaults = $this->elementorPreview($post, []);
        $inherited = $this->settings->postFields($post, $this->settings->get(), $this->settings->titles(), $this->settings->readingPages(), []);
        if (class_exists(\Elementor\Core\Settings\Manager::class)) {
            $preferences = \Elementor\Core\Settings\Manager::get_settings_managers('editorPreferences');
            $defaults['theme'] = $preferences ? $preferences->get_model()->get_settings('ui_theme') : 'light';
        }
        $defaults['robots'] = array_intersect_key($inherited, array_flip(['index','follow','noarchive','nosnippet','noimageindex','max-snippet','max-video-preview','max-image-preview']));
        $variables = $this->metadata->postVariables($post, $this->settings->titles());
        echo '<button type="button" id="csgs-seo-elementor-open" aria-haspopup="dialog" aria-controls="csgs-seo-elementor" hidden>Editar SEO</button>';
        echo '<dialog class="csgs-seo-editor-dialog" id="csgs-seo-elementor" aria-labelledby="csgs-seo-elementor-title">';
        printf('<section id="csgs-seo-editor-panel" aria-label="SEO Maxxing" data-tab-label="%s" data-defaults="%s" data-variables="%s">',
            Settings::rankMathActive() ? 'SEO Maxxing' : 'SEO', esc_attr((string) wp_json_encode($defaults)), esc_attr((string) wp_json_encode($variables)));
        echo '<header class="csgs-seo-editor-heading"><div><h2 id="csgs-seo-elementor-title">SEO Maxxing</h2>';
        printf('<p>%s</p></div>', esc_html(get_the_title($post)));
        echo '<button type="button" data-close class="csgs-seo-fallback-close">Fechar</button></header>';
        $this->emissionStatus();
        echo '<div class="csgs-seo-editor-tabs" aria-label="Seções de SEO">';
        foreach (['general' => 'Geral', 'advanced' => 'Avançado', 'schema' => 'Schema', 'social' => 'Social'] as $tab => $label) {
            printf('<button type="button" data-seo-tab="%s" aria-pressed="%s" aria-controls="csgs-seo-editor-%s">%s</button>',
                esc_attr($tab), $tab === 'general' ? 'true' : 'false', esc_attr($tab), esc_html($label));
        }
        echo '</div>';
        printf('<form id="csgs-seo-elementor-form" method="post" action="%s"><input type="hidden" name="action" value="csgs_seo_save_elementor"><input type="hidden" name="post_id" value="%d">',
            esc_url(admin_url('admin-ajax.php')), $post->ID);
        printf('<input type="hidden" name="csgs_seo_snapshot" value="%s">', esc_attr($this->contentSnapshot($fields)));
        printf('<input type="hidden" name="csgs_seo_original_slug" value="%s">', esc_attr(rawurldecode($post->post_name)));
        wp_nonce_field('csgs_seo_content_' . $post->ID, self::NONCE, false);
        echo '<section id="csgs-seo-editor-general" data-seo-section="general">';
        $this->snippetPreview($preview);
        echo '<button type="button" data-open-snippet="general" aria-haspopup="dialog" class="csgs-seo-editor-primary">Editar fragmento de código (snippet)</button>';
        echo '<table class="form-table">';
        $this->focusKeyword($fields, 'csgs_seo', 'elementor-seo');
        $this->postExtras($post, $fields, 'elementor-seo');
        echo '</table>';
        LinkEditor::panel($post,true);
        echo '<span hidden class="sx-elementor-trends"'.Trends::attributes($post).'></span>';
        SeoScore::panel($post);
        echo '</section>';
        echo '<section id="csgs-seo-editor-advanced" data-seo-section="advanced" hidden><table class="form-table">';
        $this->canonical($fields, 'csgs_seo', 'elementor-seo');
        $this->robotsFields($fields, 'csgs_seo', 'elementor-seo', 'Meta robots', false);
        $this->advancedRobots($fields, 'csgs_seo', 'elementor-seo');
        echo '</table>';
        $this->redirectControl($post);
        echo '</section><section id="csgs-seo-editor-schema" data-seo-section="schema" hidden>';
        $this->elementorSchema($post, $fields);
        echo '</section><section id="csgs-seo-editor-social" data-seo-section="social" hidden>';
        echo '<strong>Pré-visualização de mídias sociais</strong><p>Aqui você pode visualizar e editar a miniatura, o título e a descrição que serão exibidos quando seu site for compartilhado nas mídias sociais. Clique no botão abaixo para visualizar e editar a pré-visualização.</p>';
        echo '<button type="button" data-open-snippet="social" aria-haspopup="dialog" class="csgs-seo-editor-primary">Editar fragmento de código (snippet)</button>';
        echo '</section><dialog class="csgs-seo-editor-dialog csgs-seo-snippet-dialog" id="csgs-seo-elementor-snippet" aria-labelledby="csgs-seo-snippet-title">';
        echo '<header class="csgs-seo-editor-heading"><h2 id="csgs-seo-snippet-title">Pré-visualização do editor de fragmento de código (snippet)</h2><button type="button" data-close-snippet>Fechar</button></header>';
        echo '<div class="csgs-seo-snippet-body"><div class="csgs-seo-preview-modes" aria-label="Seções do snippet">';
        echo '<button type="button" data-snippet-tab="general" aria-pressed="true">Geral</button><button type="button" data-snippet-tab="social" aria-pressed="false">Social</button></div>';
        echo '<section data-snippet-section="general"><div class="csgs-seo-preview-modes" aria-label="Dispositivo de prévia">';
        echo '<button type="button" data-preview-mode="desktop" aria-label="Pré-visualizar no desktop" aria-pressed="true">Desktop</button>';
        echo '<button type="button" data-preview-mode="mobile" aria-label="Pré-visualizar em dispositivos móveis" aria-pressed="false">Celular</button></div>';
        $this->snippetPreview($preview);
        echo '<table class="form-table">';
        $this->input('elementor-seo-title', 'csgs_seo[title]', 'Título', $fields['title'] ?? '',
            'Título sugerido para a busca e usado na aba do navegador. Em branco, usa o padrão configurado.');
        $this->snippetCounter('elementor-seo-title', 'title', 60);
        if ($this->canEditElementorSlug($post)) {
            $this->input('elementor-seo-permalink', 'csgs_seo_slug', 'Link permanente', rawurldecode($post->post_name),
                'Editar o slug muda o endereço público do conteúdo ao salvar.');
        } else {
            printf('<tr><th scope="row"><label for="elementor-seo-permalink">Link permanente</label></th><td><input readonly id="elementor-seo-permalink" value="%s" aria-describedby="elementor-seo-permalink-help"><p id="elementor-seo-permalink-help" class="description">Endereço público definido pelas configurações do WordPress.</p></td></tr>', esc_attr($preview['permalink']));
        }
        $this->snippetCounter('elementor-seo-permalink', 'permalink', 75);
        $this->input('elementor-seo-description', 'csgs_seo[description]', 'Descrição', $fields['description'] ?? '',
            'Resumo sugerido para a busca. Em branco, usa a descrição padrão ou o resumo disponível.');
        $this->snippetCounter('elementor-seo-description', 'description', 160);
        echo '</table></section><section data-snippet-section="social" hidden>';
        $this->socialPreview($preview);
        $this->socialFields($fields, 'csgs_seo', 'elementor-seo', false);
        echo '</section></div></dialog></form><footer class="csgs-seo-editor-footer"><button type="submit" class="csgs-seo-editor-primary" form="csgs-seo-elementor-form">Salvar SEO</button><p role="status" aria-live="polite"></p></footer></section></dialog>';
    }

    private function snippetPreview(array $preview): void
    {
        echo '<section class="csgs-seo-elementor-preview" aria-label="Prévia do resultado de pesquisa">';
        printf('<p data-preview="permalink">%s</p><strong data-preview="title">%s</strong><p data-preview="description">%s</p></section>',
            esc_html($preview['permalink']), esc_html($preview['title']), esc_html($preview['description']));
    }

    private function socialPreview(array $preview): void
    {
        foreach (['social' => 'Facebook', 'twitter' => 'X'] as $prefix => $network) {
            $card = $prefix === 'twitter' ? $preview['card'] : 'summary_large_image';
            $key = $prefix . '_image';
            $url = $preview[$key];
            printf('<section class="csgs-seo-elementor-preview" data-social-network="%s" data-card="%s" aria-label="%s">',
                esc_attr($prefix), esc_attr($card), esc_attr('Prévia para ' . $network));
            printf('<img data-preview-image="%s" %s alt="" referrerpolicy="no-referrer">',
                esc_attr($key), $url ? 'src="' . esc_url($url) . '"' : 'hidden');
            printf('<strong data-preview="%1$s_title">%2$s</strong><p data-preview="%1$s_description">%3$s</p></section>',
                esc_attr($prefix), esc_html($preview[$prefix . '_title']), esc_html($preview[$prefix . '_description']));
        }
    }

    private function snippetCounter(string $for, string $previewKey, int $limit): void
    {
        printf('<tr><td><output for="%s" data-counter="%s" data-limit="%d" aria-label="Caracteres"></output></td></tr>',
            esc_attr($for), esc_attr($previewKey), $limit);
    }

    private function elementorSchema(WP_Post $post, array $fields): void
    {
        if (in_array($post->post_type, ['post', 'page'], true)) {
            $this->editorModels($post, $this->pageSchema->settings($post->ID));
        }
        echo '<details class="seo-page-settings"><summary>Configurações da página e modelos</summary><table class="form-table">';
        $this->schemaDefault($fields, 'csgs_seo', 'elementor-seo', 'Herdar do tipo de conteúdo');
        echo '</table>';
        if (in_array($post->post_type, ['post', 'page'], true)) {
            $data = $this->pageSchema->settings($post->ID);
            printf('<input type="hidden" name="csgs_seo_page_schema_snapshot" value="%s">', esc_attr($this->contentSnapshot($data)));
            echo '<h3>Dados estruturados da página</h3>';
            $this->schemaAdmin->pageFields($post, $data);
        }
        echo '<h3>Modelos aplicados</h3>';
        $models = $this->schema->matching($post);
        if ($models === []) {
            echo '<p>Nenhum modelo ativo corresponde às condições deste conteúdo.</p>';
        } else {
            echo '<ul class="csgs-seo-models">';
            foreach ($models as $id => $model) {
                $label = Schema::TYPES[$model['type']] ?? 'Modelo importado';
                $url = current_user_can('edit_post', $id) ? get_edit_post_link($id, 'raw') : null;
                printf('<li>%s', esc_html($label));
                if ($url) {
                    printf(' <a href="%s" target="_blank" rel="noopener">%s</a>', esc_url($url), esc_html(get_the_title($id) ?: 'Editar modelo'));
                }
                echo '</li>';
            }
            echo '</ul>';
        }
        if (current_user_can('seo_maxxing_schema')) {
            printf('<p><a href="%s" target="_blank" rel="noopener">Gerenciar modelos</a></p>',
                esc_url(admin_url('edit.php?post_type=' . Schema::MODEL)));
        }
        echo '</details>';
    }

    public function saveElementor(): void
    {
        [$post, $fields] = $this->contentForm();
        $id = $post->ID;
        $previous = $this->settings->post($id);
        $submitted = $_POST['csgs_seo_snapshot'] ?? null;
        if (!is_string($submitted) || !hash_equals($this->contentSnapshot($previous), $submitted)) {
            wp_send_json_error(['message' => 'O SEO foi atualizado em outra tela. Recarregue o Elementor antes de salvar.'], 409);
        }
        $schema = $_POST['csgs_seo_page_schema'] ?? null;
        if ($schema !== null) {
            if (!is_array($schema) || !in_array($post->post_type, ['post', 'page'], true)) {
                wp_send_json_error(['message' => 'Campos de Schema inválidos.'], 400);
            }
            $schemaSnapshot = $_POST['csgs_seo_page_schema_snapshot'] ?? null;
            if (!is_string($schemaSnapshot) || !hash_equals($this->contentSnapshot($this->pageSchema->settings($id)), $schemaSnapshot)) {
                wp_send_json_error(['message' => 'O Schema foi atualizado em outra tela. Recarregue o Elementor antes de salvar.'], 409);
            }
        }
        $changes = null;
        if (isset($schema['editor_models'])) {
            try {
                $changes = $this->editorChanges($schema['editor_models'], $id);
            } catch (\InvalidArgumentException | \JsonException $error) {
                wp_send_json_error(['message' => $error->getMessage()], 400);
            }
        }
        $post = $this->saveElementorSlug($post, $_POST['csgs_seo_slug'] ?? null, $_POST['csgs_seo_original_slug'] ?? null);
        $this->settings->savePost($id, $fields);
        $saved = $this->settings->post($id);
        $expected = $this->settings->sanitizeFields($fields);
        if (is_int($previous['legacy_score'] ?? null)) {
            $expected['legacy_score'] = $previous['legacy_score'];
        }
        if ($saved !== $expected) {
            wp_send_json_error(['message' => 'Não foi possível confirmar a gravação.'], 500);
        }
        $response = ['fields' => $saved, 'snapshot' => $this->contentSnapshot($saved), 'preview' => $this->elementorPreview($post)];
        if (is_array($schema)) {
            if (!$this->pageSchema->save($id, wp_unslash($schema), $changes)) {
                wp_send_json_error(['message' => 'Não foi possível confirmar a gravação do Schema.'], 500);
            }
            $data = $this->pageSchema->settings($id);
            $response['schema_fields'] = $this->schemaAdmin->pageFormValues($data);
            if ($changes !== null) {
                $response['schema_fields']['editor_models'] = wp_unslash($schema['editor_models']);
            }
            $response['schema_snapshot'] = $this->contentSnapshot($data);
        }
        wp_send_json_success($response);
    }

    private function contentForm(): array
    {
        $raw = $_POST['post_id'] ?? null;
        $id = is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;
        $post = $this->editable($id);
        check_admin_referer('csgs_seo_content_' . $id, self::NONCE);
        if (!is_array($_POST['csgs_seo'] ?? null)) {
            wp_die('Campos inválidos.', '', ['response' => 400]);
        }
        return [$post, wp_unslash($_POST['csgs_seo'])];
    }

    private function elementorPost(): ?WP_Post
    {
        $id = (int) (\Elementor\Plugin::$instance->editor->get_post_id() ?? 0);
        $post = $id > 0 ? get_post($id) : null;
        return $post instanceof WP_Post && in_array($post->post_type, Settings::types(), true)
            && current_user_can('edit_post', $id) ? $post : null;
    }

    private function canEditElementorSlug(WP_Post $post): bool
    {
        $structure = (string) get_option('permalink_structure');
        return $post->post_name !== '' && $structure !== '' && ($this->settings->readingPages()['front'] ?? 0) !== $post->ID
            && ($post->post_type === 'page' || str_contains($structure, '%postname%'));
    }

    private function saveElementorSlug(WP_Post $post, mixed $value, mixed $original): WP_Post
    {
        if ($value === null || (is_string($value) && $value === $original)) {
            return $post;
        }
        if (!is_string($value) || !$this->canEditElementorSlug($post) || strlen($value) > 600) {
            wp_send_json_error(['message' => 'O link permanente não pode ser alterado neste conteúdo.'], 400);
        }
        if (!is_string($original) || wp_unslash($original) !== rawurldecode($post->post_name)) {
            wp_send_json_error(['message' => 'O link permanente foi alterado em outra tela. Recarregue o Elementor.'], 409);
        }
        $draft = trim(wp_unslash($value));
        if (strpbrk($draft, '/\\:?#') !== false) {
            wp_send_json_error(['message' => 'Informe apenas o slug, sem a URL completa.'], 400);
        }
        $slug = sanitize_title($draft);
        if ($slug === '') {
            wp_send_json_error(['message' => 'Informe um slug válido para o link permanente.'], 400);
        }
        if (wp_unique_post_slug($slug, $post->ID, $post->post_status, $post->post_type, $post->post_parent) !== $slug) {
            wp_send_json_error(['message' => 'Esse link permanente já está em uso. Escolha outro slug.'], 409);
        }
        $saved = wp_update_post(wp_slash(['ID' => $post->ID, 'post_name' => $slug]), true);
        $updated = !is_wp_error($saved) ? get_post($saved) : null;
        if (!$updated instanceof WP_Post) {
            wp_send_json_error(['message' => 'Não foi possível salvar o link permanente.'], 500);
        }
        return $updated;
    }

    private function contentSnapshot(array $fields): string
    {
        return hash('sha256', serialize($fields));
    }

    private function elementorPreview(WP_Post $post, ?array $overrides = null): array
    {
        $resolved = $this->metadata->resolve($post, overrides: $overrides);
        return [
            'title' => $resolved['title'] ?: 'Título padrão do WordPress',
            'permalink' => get_permalink($post) ?: '',
            'slug' => rawurldecode($post->post_name),
            'description' => $resolved['description'] ?: 'Sem meta descrição',
            'social_title' => $resolved['social_title'],
            'social_description' => $resolved['social_description'] ?: 'Sem descrição social',
            'social_image' => $resolved['social_image'],
            'twitter_title' => $resolved['twitter_title'] ?: $resolved['social_title'],
            'twitter_description' => $resolved['twitter_description'] ?: ($resolved['social_description'] ?: 'Sem descrição social'),
            'twitter_image' => $resolved['twitter_image'] ?: $resolved['social_image'],
            'twitter_has_own_image' => $resolved['twitter_image'] !== '',
            'card' => $resolved['card'],
            'preferred_card' => $resolved['preferred_card'],
        ];
    }

    private function editable(int $id): WP_Post
    {
        $post = $id > 0 ? get_post($id) : null;
        if (!$post instanceof WP_Post || !in_array($post->post_type, Settings::types(), true)
            || !current_user_can('edit_post', $id)) {
            wp_die('Você não tem permissão para editar este conteúdo.', '', ['response' => 403]);
        }
        return $post;
    }

    private function contentEditor(WP_Post $post): void
    {
        $id = $post->ID;
        echo '<div class="wrap"><p><a href="' . esc_url($this->contentUrl()) . '">Voltar aos conteúdos</a></p>';
        echo '<h1>SEO de ' . esc_html(get_the_title($post)) . '</h1>';
        $this->emissionStatus();
        if (($_GET['saved'] ?? '') === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>Configurações salvas.</p></div>';
        }
        $resolved = $this->metadata->resolve($post);
        echo '<h2>Prévia dos valores salvos</h2><dl>';
        foreach (['title' => 'Título', 'description' => 'Descrição', 'canonical' => 'URL canônico', 'social_title' => 'Título social', 'social_image' => 'Imagem social'] as $key => $label) {
            printf('<dt><strong>%s</strong></dt><dd>%s</dd>', esc_html($label), esc_html($resolved[$key] ?: 'Padrão do WordPress'));
        }
        echo '</dl><p>Campos vazios herdam os padrões do site. Na página inicial ou de posts, o padrão definido em Títulos e meta tem prioridade sobre o padrão de páginas.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="csgs_seo_save_content">';
        printf('<input type="hidden" name="post_id" value="%d">', $id);
        wp_nonce_field('csgs_seo_content_' . $id, self::NONCE);
        $fields = $this->settings->post($id);
        $this->fields($fields, 'csgs_seo', 'content');
        echo '<table class="form-table">';
        $this->schemaDefault($fields, 'csgs_seo', 'content', 'Herdar do tipo de conteúdo');
        $this->postExtras($post, $fields, 'content');
        echo '</table>';
        SeoScore::panel($post);
        submit_button('Salvar SEO');
        echo '</form></div>';
    }

    private function contentUrl(int $id = 0): string
    {
        $query = ['page' => self::CONTENT];
        if ($id > 0) {
            $query['post_id'] = $id;
        }
        return add_query_arg($query, admin_url('admin.php'));
    }

    private function emissionStatus(): void
    {
        if (Settings::rankMathActive()) {
            echo '<div class="notice notice-warning"><p>Rank Math ativo. O SEO Maxxing permite edição, mas mantém a emissão pública suspensa.</p></div>';
        } elseif (!$this->settings->get()['enabled']) {
            echo '<div class="notice notice-info"><p>A publicação de metadados pelo SEO Maxxing está desativada.</p></div>';
        }
    }

    public function redirectsPage(): void
    {
        $this->requireSettingsAccess('redirects');
        $rules = $this->redirects->rules();
        $rawId = $_GET['rule'] ?? '';
        $id = is_string($rawId) && wp_is_uuid($rawId) && isset($rules[$rawId]) ? $rawId : '';
        $rule = $rules[$id] ?? ['source' => '', 'destination' => '', 'match' => 'exact', 'code' => 301, 'active' => true, 'ignore_case' => false];
        $entry = $_GET['from404'] ?? null;
        if ($id === '' && is_string($entry) && ($source = $this->monitor404->pathFor($entry)) !== null) {
            $rule['source'] = '/' . $source;
        }
        $endpoint = add_query_arg('page', self::REDIRECTS, admin_url('admin.php'));

        echo '<div class="wrap"><h1>Redirecionamentos</h1>';
        $this->emissionStatus();
        if (($_GET['options_saved'] ?? '') === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>Configuração de redirecionamentos salva.</p></div>';
        }
        if (($_GET['saved'] ?? '') === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>Redirecionamento salvo.</p></div>';
        }
        echo '<h2>' . ($id === '' ? 'Adicionar redirecionamento' : 'Editar redirecionamento') . '</h2>';
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="csgs_seo_save_redirect"><input type="hidden" name="rule_id" value="%s">',
            esc_url(admin_url('admin-post.php')), esc_attr($id));
        wp_nonce_field('csgs_seo_redirect_' . $id, self::NONCE);
        echo '<table class="form-table">';
        $this->input('redirect-source', 'redirect[source]', 'URLs de origem', $rule['source'],
            'Informe a origem principal, por exemplo /pagina-antiga/. Expressões regulares são aplicadas ao caminho normalizado, sem a barra inicial.');
        $this->selectRow('redirect-match', 'redirect[match]', 'Tipo de correspondência', $rule['match'], Redirects::MATCHES,
            'Exato procura o caminho completo. As outras opções permitem localizar um trecho, o início, o fim ou um padrão de expressão regular.');
        $this->checkboxRow('redirect-case', 'redirect[ignore_case]', 'Ignorar caso', $rule['ignore_case'],
            'Trata letras maiúsculas e minúsculas como equivalentes ao comparar os caminhos.');
        $this->redirectSources($rule['extra_sources'] ?? []);
        $this->input('redirect-destination', 'redirect[destination]', 'URL de destino', $rule['destination'],
            'Informe o caminho do novo endereço ou sua URL completa. Os códigos de manutenção 410 e 451 respondem diretamente, sem destino.');
        $this->selectRow('redirect-code', 'redirect[code]', 'Tipo de redirecionamento', (string) $rule['code'], Redirects::CODES,
            'Use 301 para mudanças permanentes e 302 ou 307 para mudanças temporárias. Use 410 ou 451 para retornar um código de manutenção.');
        $this->selectRow('redirect-status', 'redirect[active]', 'Status', $rule['active'] ? '1' : '0', [1 => 'Ativo', 0 => 'Inativo'],
            'Somente as regras ativas são aplicadas às visitas.');
        $this->checkboxRow('redirect-trash', 'redirect[trashed]', 'Mover para a lixeira', !empty($rule['trashed']),
            'Suspende a regra. Desmarque e salve para restaurá-la.');
        $this->checkboxRow('redirect-query', 'redirect[preserve_query]', 'Preservar parâmetros da URL', !empty($rule['preserve_query']),
            'Em regras próprias, prevalece o valor cadastrado no destino. Regras do Rank Math acrescentam a consulta original, inclusive parâmetros repetidos.');
        $this->input('redirect-category', 'redirect[category]', 'Categoria', $rule['category'] ?? '', 'Identifica o grupo de regras na lista.');
        $categories = RedirectCategories::catalog($rules);
        RedirectCategories::editor($categories, $rule);
        $this->input('redirect-priority', 'redirect[priority]', 'Prioridade', (string) ($rule['priority'] ?? 0),
            'Para correspondências do mesmo grupo, as prioridades maiores são avaliadas primeiro.', 'number');
        foreach (['starts' => 'Ativar em', 'ends' => 'Desativar em'] as $key => $label) {
            $this->input('redirect-' . $key, "redirect[$key]", $label, empty($rule[$key]) ? '' : wp_date('Y-m-d\TH:i', $rule[$key]),
                'Data e hora no fuso configurado no WordPress. Deixe vazio para retirar este limite.', 'datetime-local');
        }
        echo '</table>';
        submit_button($id === '' ? 'Adicionar redirecionamento' : 'Salvar alterações');
        if ($id !== '') {
            printf('<p><a href="%s">Adicionar outro redirecionamento</a></p>', esc_url($endpoint));
        }
        echo '</form><h2>Configuração de redirects</h2>';
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="csgs_seo_redirect_options">',
            esc_url(admin_url('admin-post.php')));
        wp_nonce_field('csgs_seo_redirect_options', self::NONCE);
        printf('<p><label><input type="checkbox" name="auto_slug" value="1"%s> Criar 301 quando mudar o slug de um conteúdo publicado</label></p>',
            checked(get_option(Redirects::AUTO_SLUG), '1', false));
        echo '<p class="description">A regra automática responde quando o endereço antigo retorna 404.</p>';
        $fallback = (int) get_option(Redirects::FALLBACK, 0);
        printf('<p><label for="redirect-fallback">ID do conteúdo de fallback</label> <input id="redirect-fallback" name="fallback_post" type="number" min="1" class="small-text" value="%s"></p>',
            esc_attr($fallback > 0 ? (string) $fallback : ''));
        echo '<p class="description">Quando nenhuma regra corresponder e o WordPress retornar 404, envie um 302 para esse conteúdo publicado. Em branco, mantém o 404.</p>';
        submit_button('Salvar configuração', 'secondary', 'submit', false);
        echo '</form>';
        $this->redirectDiagnosis($endpoint);
        echo '<h2>Regras cadastradas</h2>';
        $download = wp_nonce_url(add_query_arg('action', 'csgs_seo_export_redirects', admin_url('admin-post.php')), 'csgs_seo_export_redirects');
        printf('<p><a class="button" href="%s">Exportar redirecionamentos</a></p>', esc_url($download));
        (new RedirectCsv($this->redirects))->panel();
        RedirectServerExport::panel();
        RedirectCategories::panel($categories, $rules);
        $search = is_string($_GET['category'] ?? null) ? sanitize_text_field(wp_unslash($_GET['category'])) : '';
        if ($categories) {
            echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::REDIRECTS) . '">';
            echo '<label for="redirect-list-category">Categoria</label> ';
            $this->select('redirect-list-category', 'category', $search, ['' => 'Todas'] + array_combine($categories, $categories), false);
            submit_button('Filtrar', 'secondary', '', false);
            echo '</form>';
            RedirectCategories::bulk($categories, $rules);
        }
        echo '<table class="widefat striped"><thead><tr><th>URLs de origem</th><th>URL de destino</th><th>Tipo de redirecionamento</th><th>Status</th><th>Acessos locais</th></tr></thead><tbody>';
        $hits = RedirectHits::totals();
        $visible = 0;
        foreach ($rules as $ruleId => $saved) {
            if (!RedirectCategories::matches($saved, $search)) {
                continue;
            }
            ++$visible;
            $legacy = $saved['legacy'] ?? [];
            $status = !empty($saved['trashed']) ? 'Lixeira' : ($saved['active'] ? 'Ativo' : 'Inativo');
            if (!empty($saved['automatic'])) {
                $status .= ' · Criado ao mudar o slug';
            }
            if (isset($legacy['id'])) {
                $status .= sprintf(' · Rank Math #%d', $legacy['id']);
                if (isset($legacy['hits'])) {
                    $status .= sprintf(' · %d acessos históricos', $legacy['hits']);
                }
            }
            $counter = $hits[$ruleId] ?? null;
            $lastSeen = $counter ? get_date_from_gmt($counter->last_seen, get_option('date_format') . ' ' . get_option('time_format')) : '';
            $labels = RedirectCategories::labels($saved);
            printf('<tr><td><a href="%s">%s</a><br>%s%s</td><td>%s</td><td>%d</td><td>%s</td><td>%s%s</td></tr>',
                esc_url(add_query_arg('rule', $ruleId, $endpoint)),
                esc_html($saved['match'] === 'regex' ? $saved['source'] : '/' . $saved['source']),
                esc_html(Redirects::MATCHES[$saved['match']] . (empty($saved['extra_sources']) ? '' : ' + ' . count($saved['extra_sources']))
                    . ($labels ? ' · ' . implode(', ', $labels) : '')),
                $categories ? sprintf(' <label><input form="redirect-bulk-groups" type="checkbox" name="rules[]" value="%s"> Selecionar</label>', esc_attr($ruleId)) : '',
                esc_html($saved['destination'] ?: '–'),
                $saved['code'],
                esc_html($status), esc_html(number_format_i18n((int) ($counter->hits ?? 0))),
                $lastSeen === '' ? '' : '<br>' . esc_html($lastSeen));
        }
        if ($visible === 0) {
            echo '<tr><td colspan="5">Nenhum redirecionamento encontrado.</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public function saveRedirectOptions(): void
    {
        $this->requireSettingsAccess('redirects');
        check_admin_referer('csgs_seo_redirect_options', self::NONCE);
        if (array_key_exists('fallback_post', $_POST)) {
            $input = $_POST['fallback_post'];
            $id = $input === '' ? 0 : filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || ($id > 0 && $this->redirects->fallbackDestination($id) === '')) {
                wp_die('Escolha o ID de um conteúdo publicado e acessível no site.', '', ['response' => 400, 'back_link' => true]);
            }
            update_option(Redirects::FALLBACK, $id, false);
        }
        update_option(Redirects::AUTO_SLUG, ($_POST['auto_slug'] ?? '') === '1' ? '1' : '0', false);
        wp_safe_redirect(add_query_arg(['page' => self::REDIRECTS, 'options_saved' => '1'], admin_url('admin.php')), 303);
        exit;
    }

    private function redirectDiagnosis(string $endpoint): void
    {
        $input = '';
        $notFound = false;
        if (($_POST['simulate_redirect'] ?? '') === '1') {
            $input = is_string($_POST['redirect_request'] ?? null) ? substr(wp_unslash($_POST['redirect_request']), 0, 8193) : '';
            $notFound = ($_POST['simulate_404'] ?? '') === '1';
        }
        echo '<h2>Simular redirecionamento</h2>';
        printf('<form method="post" action="%s"><input type="hidden" name="simulate_redirect" value="1">', esc_url($endpoint));
        wp_nonce_field('csgs_seo_simulate_redirect', self::NONCE);
        printf('<p><label for="redirect-request">Caminho ou URL do site</label> <input id="redirect-request" name="redirect_request" class="regular-text" maxlength="8192" required value="%s"></p>',
            esc_attr($input));
        printf('<p><label><input type="checkbox" name="simulate_404" value="1"%s> Considerar que o WordPress respondeu 404</label></p>',
            checked($notFound, true, false));
        echo '<p class="description">A simulação avalia as regras do SEO Maxxing com o cenário escolhido. Ela não visita a URL e não conta acessos.</p>';
        submit_button('Simular', 'secondary', 'submit', false);
        echo '</form>';
        if (($_POST['simulate_redirect'] ?? '') !== '1') {
            return;
        }
        $result = $this->redirects->simulate($input, $notFound);
        $message = match ($result['kind']) {
            'rule' => 'Regra correspondente',
            'fallback' => 'Fallback de 404',
            'fallback_blocked' => 'Fallback indisponível. O destino está inacessível ou redirecionado.',
            'loop' => 'Regra ignorada para evitar um ciclo.',
            'protected' => 'Caminho protegido pelo plugin.',
            'invalid' => 'Informe um caminho ou uma URL válida deste site.',
            default => 'Nenhuma regra aplicável.',
        };
        printf('<p role="status"><strong>%s</strong>', esc_html($message));
        if (in_array($result['kind'], ['rule', 'fallback'], true)) {
            printf(' · HTTP %d', (int) $result['code']);
            if ($result['destination'] !== '') {
                printf(' · <code>%s</code>', esc_html($result['destination']));
            }
            if ($result['kind'] === 'rule') {
                printf(' · <a href="%s">Abrir regra</a>', esc_url(add_query_arg('rule', $result['id'], $endpoint)));
            }
        }
        echo '</p>';
    }

    public function saveRedirect(): void
    {
        $this->requireSettingsAccess('redirects');
        $rawId = $_POST['rule_id'] ?? '';
        $values = $_POST['redirect'] ?? null;
        if (!is_string($rawId) || ($rawId !== '' && !wp_is_uuid($rawId)) || !is_array($values)) {
            wp_die('Redirecionamento inválido.', '', ['response' => 400, 'back_link' => true]);
        }
        check_admin_referer('csgs_seo_redirect_' . $rawId, self::NONCE);
        $id = $this->redirects->update($rawId, wp_unslash($values));
        if (is_wp_error($id)) {
            wp_die(esc_html($id->get_error_message()), '', ['response' => 400, 'back_link' => true]);
        }
        wp_safe_redirect(add_query_arg(['page' => self::REDIRECTS, 'rule' => $id, 'saved' => '1'], admin_url('admin.php')), 303);
        exit;
    }

    private function redirectSources(array $sources): void
    {
        echo '<tr><th scope="row">Outras URLs de origem</th><td>';
        $this->description('redirect-extra', 'Cada origem aponta para o mesmo destino. Escolha como o caminho será comparado e se a comparação ignora maiúsculas e minúsculas.');
        echo '<div data-csgs-rows="99" data-csgs-rows-next="' . esc_attr(count($sources) + 1) . '"><div data-csgs-row-list>';
        foreach ($sources ?: [[]] as $index => $source) {
            $this->redirectSourceRow((string) $index, $source);
        }
        echo '</div><template data-csgs-row-template>';
        $this->redirectSourceRow('__row__', []);
        printf('</template><button type="button" class="button" data-csgs-add-row%s>Adicionar origem</button></div></td></tr>',
            disabled(count($sources) >= 99, true, false));
    }

    private function redirectSourceRow(string $index, array $source): void
    {
        $name = "redirect[extra_sources][$index]";
        echo '<fieldset data-csgs-row><legend class="screen-reader-text">Origem adicional</legend>';
        printf('<label>Caminho <input type="text" class="regular-text" name="%s[source]" value="%s" aria-describedby="redirect-extra-help"></label> ',
            esc_attr($name), esc_attr($source['source'] ?? ''));
        printf('<label>Correspondência <select name="%s[match]" aria-describedby="redirect-extra-help">', esc_attr($name));
        foreach (Redirects::MATCHES as $mode => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($mode), selected($source['match'] ?? 'exact', $mode, false), esc_html($label));
        }
        printf('</select></label> <label><input type="checkbox" name="%s[ignore_case]" value="1"%s aria-describedby="redirect-extra-help"> Ignorar caso</label> ',
            esc_attr($name), checked(!empty($source['ignore_case']), true, false));
        echo '<button type="button" class="button-link-delete" data-csgs-remove-row>Remover origem</button></fieldset>';
    }

    public function exportRedirects(): void
    {
        $this->requireSettingsAccess('redirects');
        check_admin_referer('csgs_seo_export_redirects');
        nocache_headers();
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="csgs-seo-redirecionamentos.json"');
        echo wp_json_encode(['version' => 1, 'redirects' => (object) $this->redirects->rules()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function sitemapPage(): void
    {
        $this->requireSettingsAccess('sitemap');
        $options = $this->sitemap->options();
        $key = Sitemap::OPTION;
        echo '<div class="wrap"><h1>Configurações do sitemap</h1>';
        $this->emissionStatus();
        settings_errors();
        printf('<p><a href="%s">Índice do sitemap</a></p><form action="%s" method="post">',
            esc_url(home_url('/sitemap_index.xml')), esc_url(admin_url('options.php')));
        settings_fields(Sitemap::PAGE);
        echo '<h2>Geral</h2><table class="form-table">';
        $this->checkboxRow('sitemap-enabled', $key . '[enabled]', 'Sitemap', $options['enabled'],
            'Ativa o sitemap XML do SEO Maxxing e anuncia seu índice no robots.txt.');
        $this->input('sitemap-limit', $key . '[limit]', 'Links por Sitemap', (string) $options['limit'],
            'Número máximo de endereços em cada arquivo XML. Se um tipo ultrapassar esse limite, o índice lista os arquivos adicionais.', 'number');
        $this->checkboxRow('sitemap-images', $key . '[images]', 'Imagens nos sitemaps', $options['images'],
            'Inclui referências às imagens encontradas no HTML do conteúdo.');
        $this->checkboxRow('sitemap-featured', $key . '[featured]', 'Incluir imagens destacadas', $options['featured'],
            'Inclui também a imagem destacada quando Imagens nos sitemaps estiver ligado.');
        $this->checkboxRow('sitemap-stylesheet', $key . '[stylesheet]', 'Exibir sitemap formatado no navegador', $options['stylesheet'],
            'Aplica uma folha de estilo local ao XML para facilitar a leitura no navegador.');
        $this->input('sitemap-excluded-posts', $key . '[excluded_posts]', 'Excluir posts', implode(', ', $options['excluded_posts']),
            'IDs de posts e páginas que devem ficar fora do sitemap, separados por vírgula.');
        $this->input('sitemap-excluded-terms', $key . '[excluded_terms]', 'Excluir termos', implode(', ', $options['excluded_terms']),
            'IDs de categorias que devem ficar fora do sitemap, separados por vírgula.');
        echo '</table>';
        NewsSitemap::settings($key,$options);
        foreach (Sitemap::providers() as $provider => $label) {
            printf('<h2>%s</h2><table class="form-table">', esc_html($label));
            $this->checkboxRow('sitemap-' . $provider, $key . '[' . $provider . ']', 'Incluir no sitemap', $options[$provider],
                'Inclui as URLs públicas e elegíveis deste grupo no índice do sitemap XML.');
            $type=str_starts_with($provider,'type-')?substr($provider,5):$provider;
            if (in_array($type,Settings::types(),true)) {
                $this->input('sitemap-images-'.$type,$key.'[image_fields]['.$type.']','Campos com imagens',
                    implode(', ',$options['image_fields'][$type]??[]),'Nomes de campos públicos separados por vírgulas. Aceita IDs e URLs de imagens.');
            }
            if ($provider === 'author') {
                $this->input('sitemap-excluded-authors', $key . '[excluded_authors]', 'Excluir usuários', implode(', ', $options['excluded_authors']),
                    'Informe os IDs dos autores que devem ficar fora do sitemap XML, separados por vírgula.');
                $this->excludedRoleFields('sitemap-author-roles', $key . '[excluded_author_roles]', $options['excluded_author_roles']);
                $titles = $this->settings->titles();
                $authorIndex = $titles['contexts']['author']['index'] ?? $titles['robots']['index'] ?? '';
                if ($titles['disable_author']) {
                    printf('<tr><td colspan="2"><p class="description">Os arquivos de autores estão desativados em <a href="%s">Títulos e meta</a>. O índice volta a incluir autores elegíveis quando os arquivos forem ativados.</p></td></tr>',
                        esc_url(add_query_arg('page', self::TITLES, admin_url('admin.php'))));
                } elseif ($authorIndex === 'noindex') {
                    printf('<tr><td colspan="2"><p class="description">Os arquivos de autores herdam noindex de <a href="%s">Títulos e meta</a>. Um autor só entra no sitemap se o próprio perfil permitir indexação.</p></td></tr>',
                        esc_url(add_query_arg('page', self::TITLES, admin_url('admin.php'))));
                }
            }
            echo '</table>';
        }
        echo '<h2>SEO local</h2><table class="form-table">';
        $this->checkboxRow('sitemap-local', $key . '[local]', 'Sitemap local', $options['local'],
            'Inclui o sitemap local no índice e publica locations.kml. Use os dados de uma empresa local ou ative várias unidades no painel de SEO local.');
        echo '</table>';
        submit_button('Salvar alterações');
        echo '</form></div>';
    }

    public function htmlSitemapPage(): void
    {
        $this->requireSettingsAccess('sitemap');
        $options = $this->htmlSitemap->options();
        $key = HtmlSitemap::OPTION;
        echo '<div class="wrap"><h1>Sitemap HTML</h1>';
        $this->emissionStatus();
        settings_errors();
        printf('<form action="%s" method="post">', esc_url(admin_url('options.php')));
        settings_fields(HtmlSitemap::PAGE);
        echo '<table class="form-table">';
        $this->checkboxRow('html-sitemap-enabled', $key . '[enabled]', 'Sitemap HTML', $options['enabled'],
            'Publica uma lista navegável de links em uma página do site.');
        $this->selectRow('html-sitemap-display', $key . '[display]', 'Formato de exibição', $options['display'],
            ['shortcode' => 'Shortcode', 'page' => 'Página'], 'Use um código dentro do conteúdo ou acrescente o sitemap ao fim de uma página selecionada.');
        echo '<tr id="html-sitemap-shortcode-row"><th scope="row">Shortcode</th><td>';
        printf('<code>[%s]</code>', esc_html(HtmlSitemap::SHORTCODE));
        echo '<p class="description">Insira o código no conteúdo ou no widget Shortcode do Elementor.</p></td></tr>';
        echo '<tr id="html-sitemap-page-row"><th scope="row"><label for="html-sitemap-page">Página</label></th><td>';
        $dropdown = wp_dropdown_pages(['name' => $key . '[page]', 'id' => 'html-sitemap-page', 'selected' => $options['page'],
            'show_option_none' => 'Selecionar página', 'option_none_value' => '0', 'echo' => false]);
        echo str_replace('<select ', '<select aria-describedby="html-sitemap-page-help" ', $dropdown);
        $this->description('html-sitemap-page', 'A lista é acrescentada depois do conteúdo principal da página publicada.');
        echo '</td></tr>';
        $this->selectRow('html-sitemap-sort', $key . '[sort]', 'Ordenar por', $options['sort'], HtmlSitemap::SORTS,
            'Controla a ordem das publicações e dos autores. Em listas hierárquicas, as páginas filhas aparecem dentro do item da página pai.');
        $this->checkboxRow('html-sitemap-dates', $key . '[dates]', 'Mostrar datas', $options['dates'],
            'Exibe a data de publicação ao lado dos posts e páginas.');
        $this->selectRow('html-sitemap-titles', $key . '[titles]', 'Títulos do item', $options['titles'],
            ['titles' => 'Títulos do item', 'seo_titles' => 'Títulos de SEO'], 'Escolha o título original ou o configurado para SEO.');
        echo '</table><h2>Tipos de post</h2>';
        foreach ($this->htmlSitemap->postTypes() as $name => $type) {
            printf('<h3>%s</h3><table class="form-table">', esc_html($type->labels->name));
            $this->checkboxRow('html-sitemap-type-' . $name, $key . '[types][]', 'Incluir no sitemap HTML', in_array($name, $options['types'], true),
                'Inclui este tipo de conteúdo no sitemap HTML.', $name);
            echo '</table>';
        }
        echo '<h2>Taxonomias</h2>';
        foreach ($this->htmlSitemap->taxonomies() as $name => $taxonomy) {
            printf('<h3>%s</h3><table class="form-table">', esc_html($taxonomy->labels->name));
            $this->checkboxRow('html-sitemap-tax-' . $name, $key . '[taxonomies][]', 'Incluir no sitemap HTML', in_array($name, $options['taxonomies'], true),
                'Inclui páginas de arquivo desta taxonomia.', $name);
            $this->checkboxRow('html-sitemap-empty-' . $name, $key . '[empty_terms][]', 'Incluir termos vazios', in_array($name, $options['empty_terms'], true),
                'Inclui termos desta taxonomia ainda sem publicações associadas.', $name);
            echo '</table>';
        }
        echo '<h2>Autores</h2><table class="form-table">';
        $this->checkboxRow('html-sitemap-authors', $key . '[authors]', 'Incluir no sitemap HTML', $options['authors'],
            'Exibe os arquivos de autores elegíveis enquanto o arquivo de autor estiver disponível para indexação.');
        $this->checkboxRow('html-sitemap-empty-authors', $key . '[empty_authors]', 'Incluir autores sem posts', $options['empty_authors'],
            'Inclui os autores elegíveis que ainda não publicaram conteúdo.');
        $this->input('html-sitemap-exclude-users', $key . '[exclude_users]', 'Excluir usuários', implode(', ', $options['exclude_users']),
            'Informe os IDs separados por vírgula.');
        $this->excludedRoleFields('html-sitemap-roles', $key . '[exclude_roles]', $options['exclude_roles']);
        echo '</table>';
        printf('<p><a href="%s">Editar as exclusões de posts e termos nas configurações do sitemap</a></p>',
            esc_url(add_query_arg('page', Sitemap::PAGE, admin_url('admin.php'))));
        submit_button('Salvar alterações');
        echo '</form></div>';
    }

    private function excludedRoleFields(string $id, string $field, array $selected): void
    {
        echo '<tr><th scope="row">Excluir funções de usuário</th><td><fieldset><legend class="screen-reader-text">Excluir funções de usuário</legend>';
        $this->description($id, 'Oculta arquivos de autores com qualquer uma das funções selecionadas.');
        foreach (wp_roles()->roles as $name => $role) {
            printf('<label><input type="checkbox" name="%s[]" value="%s" aria-describedby="%s-help" %s> %s</label><br>',
                esc_attr($field), esc_attr($name), esc_attr($id), checked(in_array($name, $selected, true), true, false),
                esc_html(translate_user_role($role['name'])));
        }
        echo '</fieldset></td></tr>';
    }

    private function requireSettingsAccess(string $area): void
    {
        if (!current_user_can('seo_maxxing_'.$area)) {
            wp_die('Você não tem permissão para alterar estas configurações.', '', ['response' => 403]);
        }
    }

    private function fields(array $data, string $name, string $prefix, string $postTypeLabel = ''): void
    {
        // Rótulos da tradução pt_BR do Rank Math SEO 1.0.283, por contexto.
        $isTypeDefault = $postTypeLabel !== '';
        $title = $isTypeDefault ? sprintf('Título único de %s', $postTypeLabel) : 'Título';
        $description = $isTypeDefault ? sprintf('Descrição única de %s', $postTypeLabel) : 'Descrição';
        $robots = $isTypeDefault ? sprintf('Meta robots de %s', $postTypeLabel) : 'Meta robots';
        $titleHelp = $isTypeDefault
            ? 'Define o modelo de título SEO dos conteúdos deste tipo. Use variáveis para adaptar o título a cada conteúdo. Um título salvo individualmente tem prioridade.'
            : 'Título usado na aba do navegador e que pode aparecer no resultado de busca. Em branco, usa o padrão deste tipo de conteúdo.';
        $descriptionHelp = $isTypeDefault
            ? 'Define o modelo de descrição SEO dos conteúdos deste tipo. Uma descrição salva no conteúdo tem prioridade. Se nenhum modelo for definido, o SEO Maxxing usa o resumo do conteúdo, quando disponível.'
            : 'Resumo que o buscador pode usar abaixo do título do resultado. Deixe vazio para usar a descrição padrão ou o resumo disponível.';
        echo '<table class="form-table">';
        $this->input($prefix . '-title', $name . '[title]', $title, $data['title'] ?? '', $titleHelp, tooltip: !$isTypeDefault);
        $this->input($prefix . '-description', $name . '[description]', $description, $data['description'] ?? '', $descriptionHelp, tooltip: !$isTypeDefault);
        if (!$isTypeDefault) {
            $this->focusKeyword($data, $name, $prefix);
            $this->canonical($data, $name, $prefix);
        } else {
            $this->schemaDefault($data, $name, $prefix, 'Grafo básico');
        }
        $this->robotsFields($data, $name, $prefix, $robots, $isTypeDefault);
        $this->advancedRobots($data, $name, $prefix);
        echo '</table>';
        $this->socialFields($data, $name, $prefix, $isTypeDefault);
    }

    private function focusKeyword(array $data, string $name, string $prefix): void
    {
        $this->input($prefix . '-focus-keyword', $name . '[focus_keyword]', 'Palavra-chave de foco', $data['focus_keyword'] ?? '',
            'Informe os termos que orientam a revisão da página. Separe por vírgula e coloque o principal primeiro.', tooltip: true);
    }

    private function postExtras(WP_Post $post, array $data, string $prefix): void
    {
        $this->selectRow($prefix . '-pillar', 'csgs_seo[pillar]', 'Este post é um conteúdo pilar', $data['pillar'] ?? '',
            ['' => 'Padrão', '1' => 'Sim', '0' => 'Não'], 'Identifica um conteúdo central para as outras páginas do assunto.');
        $taxonomy = $this->settings->titles()['primary_taxonomy'][$post->post_type] ?? '';
        $terms = $taxonomy ? get_the_terms($post, $taxonomy) : false;
        if (is_array($terms) && $terms) {
            $choices = [];
            foreach ($terms as $term) {
                $choices[$term->term_id] = $term->name;
            }
            $this->selectRow($prefix . '-primary-term', 'csgs_seo[primary_term]', 'Termo principal', $data['primary_term'] ?? '',
                ['' => 'Nenhum'] + $choices, 'Escolha o termo deste conteúdo usado na trilha de navegação.');
        }
    }

    private function schemaDefault(array $data, string $name, string $prefix, string $emptyLabel): void
    {
        $choices = ['' => $emptyLabel, 'off' => 'Somente modelos explícitos', 'Service' => 'Serviço (preencher no editor)']
            + array_intersect_key(SchemaPresets::LABELS, array_fill_keys(SchemaPresets::ARTICLES, true));
        $this->selectRow($prefix . '-schema-default', $name . '[schema_default]', 'Schema padrão', $data['schema_default'] ?? '', $choices,
            'Serviço oferece o formulário no Elementor e só publica após salvar o modelo. Os tipos de artigo geram a marcação automaticamente.');
    }

    private function advancedRobots(array $data, string $name, string $prefix): void
    {
        foreach (['noarchive' => 'Sem arquivamento', 'nosnippet' => 'Sem fragmento de código', 'noimageindex' => 'Não indexar imagens'] as $key => $label) {
            $this->selectRow($prefix . '-' . $key, $name . "[$key]", $label, $data[$key] ?? '',
                ['' => 'Padrão', '1' => 'Ativar', '0' => 'Desativar'], 'Diretiva avançada de robots. Padrão mantém a regra herdada.');
        }
        foreach (['max-snippet' => 'Tamanho máximo do fragmento', 'max-video-preview' => 'Prévia máxima de vídeo'] as $key => $label) {
            $this->input($prefix . '-' . $key, $name . "[$key]", $label, $data[$key] ?? '',
                'Informe o limite em caracteres ou segundos. Use -1 para deixar sem limite ou em branco para herdar.', 'number');
        }
        $this->selectRow($prefix . '-max-image-preview', $name . '[max-image-preview]', 'Prévia máxima da imagem',
            $data['max-image-preview'] ?? '', ['' => 'Padrão', 'none' => 'Nenhuma', 'standard' => 'Padrão do buscador', 'large' => 'Grande'],
            'Define o tamanho de imagem autorizado na prévia do buscador.');
    }

    private function canonical(array $data, string $name, string $prefix): void
    {
        $this->input($prefix . '-breadcrumb-title', $name . '[breadcrumb_title]', 'Título na trilha de navegação',
            $data['breadcrumb_title'] ?? '', 'Deixe em branco para usar o título ou nome original na trilha e no Schema.', tooltip: true);
        $this->input($prefix . '-canonical', $name . '[canonical]', 'URL canônico', $data['canonical'] ?? '',
            'Indica aos buscadores qual endereço deve ser tratado como o principal quando há páginas iguais ou muito parecidas. Em branco, o WordPress define o endereço. A página continua acessível pela URL original.', 'url', true);
    }

    private function robotsFields(array $data, string $name, string $prefix, string $robots, bool $isTypeDefault): void
    {
        printf('<tr><th scope="row">%s</th><td><fieldset><legend class="screen-reader-text">%s</legend>', esc_html($robots), esc_html($robots));
        if ($isTypeDefault) {
            echo '<p class="description">Define as orientações para os buscadores sobre indexação e acompanhamento de links neste tipo de conteúdo. Na opção Padrão, continuam valendo as diretivas do WordPress.</p>';
        }
        foreach ([
            'index' => ['Indexar', ['index' => 'Indexar', 'noindex' => 'Não indexar'],
                'Indexar permite que os buscadores incluam a página nos resultados. Não indexar pede que a página fique fora do índice. Padrão mantém a regra aplicável ao conteúdo.'],
            'follow' => ['Não seguir', ['follow' => 'Seguir', 'nofollow' => 'Não seguir'],
                'Controla a orientação sobre seguir os links desta página. Não seguir pede aos buscadores que não sigam esses links. Padrão mantém a regra aplicável ao conteúdo.'],
        ] as $key => [$label, $choices, $help]) {
            $id = $prefix . '-' . $key;
            printf('<p><label for="%s">%s</label> ', esc_attr($id), esc_html($label));
            $this->select($id, $name . '[' . $key . ']', $data[$key] ?? '', $choices);
            $this->helpIcon($id, $label, $help);
            echo '</p>';
        }
        echo '</fieldset></td></tr>';
    }

    private function socialFields(array $data, string $name, string $prefix, bool $isTypeDefault): void
    {
        echo '<fieldset><legend><strong>Social</strong></legend><table class="form-table">';
        $this->selectRow($prefix . '-og-type', $name . '[og_type]', 'Tipo Open Graph', $data['og_type'] ?? '',
            ['' => 'Automático'] + Settings::SOCIAL_TYPES, 'Tipo usado no compartilhamento social. Automático mantém o comportamento herdado.');
        $this->input($prefix . '-social_title', $name . '[social_title]', 'Título', $data['social_title'] ?? '',
            'Título da prévia ao compartilhar o conteúdo em redes sociais. Se não houver um título social configurado, a prévia usa o título SEO disponível ou o título do conteúdo.', tooltip: true);
        $this->input($prefix . '-social_description', $name . '[social_description]', 'Descrição', $data['social_description'] ?? '',
            'Texto que acompanha o título na prévia de compartilhamento. Se não houver uma descrição social configurada, a prévia usa a descrição SEO disponível.', tooltip: true);
        $imageLabel = $isTypeDefault ? 'Miniatura para o Facebook' : 'URL da imagem';
        $imageHelp = $isTypeDefault
            ? 'Imagem padrão para compartilhar conteúdos deste tipo no Facebook e em outras redes. Uma imagem social definida no conteúdo tem prioridade. Para uma prévia nítida, use ao menos 1200 × 630 pixels.'
            : 'Endereço da imagem usada na prévia de compartilhamento. Em branco, a imagem segue o padrão deste tipo. Sem esse padrão, o SEO Maxxing tenta a imagem destacada e depois a miniatura do site.';
        $this->input($prefix . '-social_image', $name . '[social_image]', $imageLabel, $data['social_image'] ?? '', $imageHelp, 'image', !$isTypeDefault);
        $overlays=SocialOverlay::choices(SocialMetadata::clean((array)$this->settings->get()['sharing']));
        $positions=array_filter(SocialMetadata::POSITIONS,static fn($id)=>$id!=='',ARRAY_FILTER_USE_KEY);
        $this->selectRow($prefix.'-social-overlay',$name.'[social_overlay]','Sobreposição da imagem',$data['social_overlay']??'',
            $overlays,'Use uma imagem da biblioteca local. O arquivo original permanece intacto.',true);
        $this->selectRow($prefix.'-social-position',$name.'[social_position]','Posição da sobreposição',$data['social_position']??'',
            $positions,'Use a posição da marca ou escolha uma posição para esta imagem.',true);
        $cardId = $prefix . '-card';
        $cardLabel = $isTypeDefault ? 'Tipo de cartão do Twitter' : 'Tipo de cartão';
        printf('<tr><th scope="row"><label for="%s">%s</label></th><td>',
            esc_attr($cardId), esc_html($cardLabel));
        $this->select($cardId, $name . '[card]', $data['card'] ?? '', [
            'summary' => 'Cartão de resumo',
            'summary_large_image' => 'Cartão de resumo com imagem grande',
        ]);
        if ($isTypeDefault) {
            $this->description($cardId, 'Formato usado no X para conteúdos deste tipo que não tenham um cartão próprio. Escolha entre imagem compacta e imagem grande.');
        } else {
            $this->helpIcon($cardId, $cardLabel, 'Define o formato da prévia no X, com imagem compacta ou grande. Padrão mantém o formato configurado para este tipo de conteúdo, se houver.');
        }
        echo '</td></tr></table></fieldset>';
        echo '<fieldset><legend><strong>X</strong></legend><table class="form-table">';
        foreach (['title' => 'Título', 'description' => 'Descrição', 'image' => 'URL da imagem'] as $key => $label) {
            $field = 'twitter_' . $key;
            $this->input($prefix . '-' . $field, $name . "[$field]", $label, $data[$field] ?? '',
                'Campo específico para a prévia do X. Deixe vazio para usar a opção social correspondente.', $key === 'image' ? 'image' : 'text');
        }
        $this->selectRow($prefix.'-twitter-overlay',$name.'[twitter_overlay]','Sobreposição no X',$data['twitter_overlay']??'',
            $overlays,'Deixe no padrão para acompanhar o Facebook.',true);
        $this->selectRow($prefix.'-twitter-position',$name.'[twitter_position]','Posição no X',$data['twitter_position']??'',
            $positions,'Posição própria para a prévia do X.',true);
        echo '</table></fieldset>';
    }

    private function select(string $id, string $name, string $selected, array $choices, bool $withDefault = true): void
    {
        printf('<select id="%s" name="%s" aria-describedby="%s-help">', esc_attr($id), esc_attr($name), esc_attr($id));
        foreach (($withDefault ? ['' => 'Padrão'] + $choices : $choices) as $value => $caption) {
            printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($selected, $value, false), esc_html($caption));
        }
        echo '</select>';
    }

    private function selectRow(string $id, string $name, string $label, string $value, array $choices, string $help, bool $inlineHelp = false): void
    {
        printf('<tr><th scope="row"><label for="%s">%s</label></th><td>', esc_attr($id), esc_html($label));
        $this->select($id, $name, $value, $choices, false);
        if ($inlineHelp) {
            $this->description($id, $help);
        } else {
            $this->helpIcon($id, $label, $help);
        }
        echo '</td></tr>';
    }

    private function checkboxRow(string $id, string $name, string $label, bool $value, string $help, string $checkboxValue = '1'): void
    {
        printf('<tr><th scope="row"><label for="%s">%s</label></th><td><input id="%s" name="%s" type="checkbox" value="%s" aria-describedby="%s-help"%s>',
            esc_attr($id), esc_html($label), esc_attr($id), esc_attr($name), esc_attr($checkboxValue), esc_attr($id), checked($value, true, false));
        $this->description($id, $help);
        echo '</td></tr>';
    }

    private function input(string $id, string $name, string $label, string $value, string $help, string $type = 'text', bool $tooltip = false): void
    {
        printf('<tr><th scope="row"><label for="%s">%s</label></th><td><input class="regular-text" id="%s" name="%s" type="%s" value="%s" aria-describedby="%s-help">',
            esc_attr($id), esc_html($label), esc_attr($id), esc_attr($name), esc_attr($type === 'image' ? 'url' : $type), esc_attr($value), esc_attr($id));
        if ($type === 'image') {
            AdminMedia::button($id, $label);
        }
        if ($tooltip) {
            $this->helpIcon($id, $label, $help);
        } else {
            $this->description($id, $help);
        }
        echo '</td></tr>';
    }

    private function description(string $id, string $help): void
    {
        printf('<p id="%s-help" class="description">%s</p>', esc_attr($id), esc_html($help));
    }

    private function helpIcon(string $id, string $label, string $help): void
    {
        printf(
            ' <span class="csgs-seo-help"><button type="button" aria-label="%s" aria-describedby="%s-help"><span aria-hidden="true">?</span></button><span class="csgs-seo-tooltip" id="%s-help" role="tooltip">%s</span></span>',
            esc_attr(sprintf('Ajuda sobre %s', $label)), esc_attr($id), esc_attr($id), esc_html($help),
        );
    }
}
