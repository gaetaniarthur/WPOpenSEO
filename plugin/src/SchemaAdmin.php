<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class SchemaAdmin
{
    private const PAGE = 'csgs-seo-local';
    private const UNITS = 'csgs-seo-locations';

    public function __construct(
        private readonly Schema $schema,
        private readonly PageSchema $pageSchema,
        private readonly LocalLocations $locations,
    )
    {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 11);
        add_action('admin_init', [$this, 'registerOption']);
        add_action('admin_post_csgs_seo_save_location', [$this, 'saveLocation']);
        add_action('wp_ajax_csgs_seo_search_services', [$this, 'searchServices']);
        add_action('wp_ajax_csgs_seo_schema_preview', [$this, 'preview']);
        add_action('add_meta_boxes_' . Schema::MODEL, [$this, 'registerBox']);
        add_action('save_post_' . Schema::MODEL, [$this, 'saveBox']);
        add_action('admin_enqueue_scripts', function (string $hook): void {
            $screen = get_current_screen();
            if ($screen?->base === 'post' && $screen->post_type === Schema::MODEL) {
                wp_enqueue_script('csgs-seo-schema-model', plugins_url('assets/schema-model.js', dirname(__DIR__) . '/seo-maxxing.php'),
                    [], (string) filemtime(dirname(__DIR__) . '/assets/schema-model.js'), true);
                wp_enqueue_script('csgs-seo-schema-graph', plugins_url('assets/schema-graph.js', dirname(__DIR__) . '/seo-maxxing.php'),
                    ['csgs-seo-schema-model'], (string) filemtime(dirname(__DIR__) . '/assets/schema-graph.js'), true);
                wp_enqueue_style('csgs-seo-schema-graph', plugins_url('assets/schema-graph.css', dirname(__DIR__) . '/seo-maxxing.php'),
                    [], (string) filemtime(dirname(__DIR__) . '/assets/schema-graph.css'));
                wp_enqueue_script('csgs-seo-schema-editor', plugins_url('assets/schema-editor.js', dirname(__DIR__) . '/seo-maxxing.php'),
                    ['csgs-seo-schema-graph'], (string) filemtime(dirname(__DIR__) . '/assets/schema-editor.js'), true);
                AdminMedia::enqueue();
            }
            if ($hook === get_plugin_page_hookname(self::PAGE,'csgs-seo')) {
                AdminMedia::enqueue();
            }
            if ($screen?->base === 'post' && in_array($screen->post_type, ['post', 'page'], true)) {
                $this->enqueueServicePicker();
            }
        });
        foreach (Settings::TYPES as $type) {
            add_action('add_meta_boxes_' . $type, [$this, 'registerPageBox']);
            add_action('save_post_' . $type, [$this, 'savePageBox']);
        }
        add_action('admin_notices', [$this, 'invalidModelNotice']);
    }

    public function menu(): void
    {
        add_submenu_page('csgs-seo', 'SEO local', 'SEO local', 'seo_maxxing_local', self::PAGE, [$this, 'page']);
        add_submenu_page('csgs-seo', 'Unidades de SEO local', 'Unidades', 'seo_maxxing_local', self::UNITS, [$this, 'locationsPage']);
    }

    public function registerOption(): void
    {
        register_setting(self::PAGE, Schema::OPTION, ['type' => 'array', 'sanitize_callback' => [$this->schema, 'sanitizeEntity']]);
    }

    public function page(): void
    {
        if (!current_user_can('seo_maxxing_local')) {
            wp_die('Você não tem permissão para alterar o SEO local.', '', ['response' => 403]);
        }
        $data = $this->schema->entity();
        $key = Schema::OPTION;
        echo '<div class="wrap"><h1>SEO local</h1>';
        settings_errors();
        printf('<form method="post" action="%s">', esc_url(admin_url('options.php')));
        settings_fields(self::PAGE);
        echo '<table class="form-table">';
        $this->checkbox('local-enabled', $key . '[enabled]', 'Publicar dados estruturados', (bool) ($data['enabled'] ?? false),
            'Publica os dados da entidade e os modelos de Schema ativos nas páginas correspondentes. Durante a edição com o Rank Math ativo, o SEO Maxxing suspende o grafo público.');
        $this->select('local-type', $key . '[type]', 'Pessoa ou empresa', $data['type'] ?? 'Organization', Schema::ENTITY_TYPES,
            'Escolha quem o site representa. Empresa local publica uma entidade LocalBusiness.');
        $this->checkbox('local-graph', $key . '[local_graph]', 'Dados estruturados da empresa local', (bool) ($data['local_graph'] ?? false),
            'Quando a entidade é uma empresa local, publica os dados da organização em #organization e os dados do local em #place.');
        $this->checkbox('local-multiple', $key . '[multiple_locations]', 'Usar vários locais', (bool) ($data['multiple_locations'] ?? false),
            'Usa os dados de cada filial na página vinculada. Disponível para Empresa e Empresa local.');
        foreach ([
            'site_name' => ['Nome do site', 'Nome público do site. Em branco, usa o nome definido no WordPress.'],
            'alternate' => ['Nome alternativo do site', 'Sigla ou outra forma conhecida do nome do site.'],
            'name' => ['Nome da pessoa ou organização', 'Nome da pessoa ou empresa que publica o conteúdo.'],
            'url' => ['URL', 'Endereço oficial da pessoa ou empresa. Em branco, usa o endereço inicial do site.', 'url'],
            'logo' => ['Logotipo', 'URL pública do logotipo da empresa ou da imagem da pessoa.', 'image'],
            'logo_caption' => ['Legenda do logotipo', 'Identifica a imagem do logotipo. Se ficar em branco, usa o nome da empresa.'],
            'logo_width' => ['Largura do logotipo', 'Largura da imagem original em pixels.', 'number'],
            'logo_height' => ['Altura do logotipo', 'Altura da imagem original em pixels.', 'number'],
            'description' => ['Descrição', 'Apresentação breve da empresa ou pessoa para o grafo.', 'textarea'],
            'legal_name' => ['Nome legal', 'Razão social pública da empresa local.'],
            'vat_id' => ['Número de identificação fiscal', 'Identificador fiscal público da empresa local, por exemplo o CNPJ.'],
            'telephone' => ['Número de telefone', 'Telefone público com código de área e, quando aplicável, de país.', 'tel'],
            'email' => ['E-mail', 'Endereço público para contato.', 'email'],
            'street' => ['Endereço', 'Rua, número e complemento públicos do local.'],
            'city' => ['Cidade', 'Município do endereço público.'],
            'region' => ['Estado', 'Estado ou região do endereço.'],
            'postal' => ['CEP', 'Código postal da localização.'],
            'country' => ['País', 'Código ou nome do país do endereço, como BR.'],
            'latitude' => ['Latitude', 'Coordenada decimal de −90 a 90. Use ponto como separador.'],
            'longitude' => ['Longitude', 'Coordenada decimal de −180 a 180. Preencha latitude e longitude juntas.'],
            'has_map' => ['Mapa', 'Link público para a localização no mapa.', 'url'],
            'opening_hours' => ['Horário de funcionamento', 'Informe um período por linha no formato Mo-Fr 08:00-18:00.', 'textarea'],
            'breadcrumb_home' => ['Rótulo da página inicial', 'Texto exibido como primeiro item da trilha de navegação. Em branco, usa Início.'],
            'same_as' => ['Perfis sociais', 'Informe um endereço HTTPS ou HTTP por linha. Use os perfis oficiais da entidade.', 'textarea'],
        ] as $field => $details) {
            [$label, $help] = $details;
            $value = $data[$field] ?? '';
            if (is_array($value)) {
                $value = implode("\n", $value);
            }
            $this->input('local-' . $field, $key . '[' . $field . ']', $label, (string) $value, $help, $details[2] ?? 'text');
        }
        $pages = ['' => 'Nenhuma'] + $this->postChoices(['page'], [$data['about'] ?? 0, $data['contact'] ?? 0]);
        $this->select('local-about', $key . '[about]', 'Página “Sobre”', (string) ($data['about'] ?? ''), $pages,
            'Selecione a página pública que apresenta a empresa ou pessoa.');
        $this->select('local-contact', $key . '[contact]', 'Página “Contato”', (string) ($data['contact'] ?? ''), $pages,
            'Selecione a página pública com informações de contato.');
        $this->select('local-page-relationships', $key . '[page_relationships]', 'Relações de Sobre e Contato',
            $data['page_relationships'] ?? 'sitewide', Schema::PAGE_RELATIONSHIPS,
            'Define onde publicar os vínculos do grafo. Os tipos AboutPage e ContactPage continuam disponíveis mesmo quando apenas a classificação é publicada.');
        echo '</table>';
        printf('<p><a href="%s">Gerenciar unidades</a></p>', esc_url($this->locationsUrl()));
        submit_button('Salvar alterações');
        echo '</form></div>';
    }

    public function locationsPage(): void
    {
        $this->requireLocationsAccess();
        $units = $this->locations->all();
        $id = is_string($_GET['unit'] ?? null) && wp_is_uuid($_GET['unit']) && isset($units[$_GET['unit']]) ? $_GET['unit'] : '';
        $unit = $units[$id] ?? [];
        $entity = $this->schema->entity();
        echo '<div class="wrap"><h1>Unidades de SEO local</h1>';
        if (empty($entity['enabled']) || !LocalLocations::multiple($entity)) {
            printf('<p>Para publicar os dados das unidades, habilite a publicação e a opção Usar vários locais no <a href="%s">SEO local</a>.</p>',
                esc_url(add_query_arg('page', self::PAGE, admin_url('admin.php'))));
        }
        if (($_GET['saved'] ?? '') === '1') {
            echo '<div class="notice notice-success"><p>Unidade salva.</p></div>';
        }
        if ($units) {
            printf('<p><a href="%s">Adicionar unidade</a></p>', esc_url($this->locationsUrl()));
            echo '<table class="widefat striped"><thead><tr><th>Unidade</th><th>Página vinculada</th><th>Status</th></tr></thead><tbody>';
            foreach ($units as $key => $entry) {
                $page = $entry['page_id'] ? get_post($entry['page_id']) : null;
                printf('<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td></tr>', esc_url($this->locationsUrl($key)),
                    esc_html($entry['name']), esc_html($page instanceof WP_Post ? get_the_title($page) : 'Sem página'),
                    $entry['enabled'] ? 'Ativa' : 'Inativa');
            }
            echo '</tbody></table>';
        }
        printf('<h2>%s</h2><form method="post" action="%s">', $id === '' ? 'Adicionar unidade' : 'Editar unidade',
            esc_url(admin_url('admin-post.php')));
        printf('<input type="hidden" name="action" value="csgs_seo_save_location"><input type="hidden" name="unit_id" value="%s">', esc_attr($id));
        printf('<input type="hidden" name="unit_snapshot" value="%s">', esc_attr(LocalLocations::fingerprint($unit)));
        wp_nonce_field('csgs_seo_location_' . $id);
        echo '<table class="form-table">';
        $name = 'location';
        $this->checkbox('unit-enabled', $name . '[enabled]', 'Unidade ativa', (bool) ($unit['enabled'] ?? false),
            'Unidades ativas com uma página pública podem aparecer no Schema e no sitemap local.');
        $this->select('unit-page', $name . '[page_id]', 'Página vinculada', (string) ($unit['page_id'] ?? ''),
            ['' => 'Selecione uma página'] + $this->postChoices(['page'], [$unit['page_id'] ?? 0]),
            'Selecione uma página publicada, sem senha e indexável. Uma página pode ter uma unidade ativa.');
        foreach ([
            'name' => ['Nome da unidade', 'Nome público da filial.'],
            'telephone' => ['Número de telefone', 'Telefone público desta unidade.', 'tel'],
            'email' => ['E-mail', 'E-mail público desta unidade.', 'email'],
            'street' => ['Endereço', 'Rua, número e complemento.'],
            'city' => ['Cidade', 'Município do endereço.'],
            'region' => ['Estado', 'Estado ou região do endereço.'],
            'postal' => ['CEP', 'Código postal.'],
            'country' => ['País', 'Código ou nome do país.'],
            'latitude' => ['Latitude', 'Valor decimal de −90 a 90. Use ponto como separador.'],
            'longitude' => ['Longitude', 'Valor decimal de −180 a 180. Use ponto como separador.'],
            'has_map' => ['Mapa', 'Link público para a localização no mapa.', 'url'],
            'opening_hours' => ['Horário de funcionamento', 'Um período por linha, como Mo-Fr 08:00-18:00.', 'textarea'],
            'description' => ['Descrição', 'Descrição pública da unidade.', 'textarea'],
        ] as $key => $field) {
            $value = $unit[$key] ?? '';
            $this->input('unit-' . $key, $name . '[' . $key . ']', $field[0],
                is_array($value) ? implode("\n", $value) : (string) $value, $field[1], $field[2] ?? 'text');
        }
        echo '</table><p>Use <code>[csgs_seo_location]</code> na página vinculada para exibir os dados da unidade.</p>';
        submit_button('Salvar unidade');
        echo '</form></div>';
    }

    public function saveLocation(): void
    {
        $this->requireLocationsAccess();
        $id = $_POST['unit_id'] ?? null;
        $input = $_POST['location'] ?? null;
        $snapshot = $_POST['unit_snapshot'] ?? null;
        if (!is_string($id) || ($id !== '' && !wp_is_uuid($id)) || !is_array($input) || !is_string($snapshot)) {
            wp_die('Cadastro inválido.', '', ['response' => 400, 'back_link' => true]);
        }
        check_admin_referer('csgs_seo_location_' . $id);
        $result = $this->locations->save($id, wp_unslash($input), $snapshot);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', [
                'response' => $result->get_error_code() === 'location_conflict' ? 409 : 400, 'back_link' => true,
            ]);
        }
        wp_safe_redirect(add_query_arg('saved', '1', $this->locationsUrl($result)), 303);
        exit;
    }

    private function requireLocationsAccess(): void
    {
        if (!current_user_can('seo_maxxing_local')) {
            wp_die('Você não tem permissão para editar unidades.', '', ['response' => 403]);
        }
    }

    private function locationsUrl(string $id = ''): string
    {
        return add_query_arg(array_filter(['page' => self::UNITS, 'unit' => $id]), admin_url('admin.php'));
    }

    public function registerBox(): void
    {
        add_meta_box('csgs-schema-model', 'Schema e condições de exibição', [$this, 'modelBox'], Schema::MODEL, 'normal', 'high');
    }

    public function registerPageBox(WP_Post $post): void
    {
        add_meta_box('csgs-page-schema', 'Dados estruturados da página', [$this, 'pageBox'], $post->post_type, 'normal');
    }

    public function pageBox(WP_Post $post): void
    {
        wp_nonce_field('csgs_seo_page_schema', '_csgs_page_schema_nonce');
        $this->pageFields($post, $this->pageSchema->settings($post->ID));
    }

    public function pageFormValues(array $data): array
    {
        $services = [];
        foreach ($data['services'] ?? [] as $id => $label) {
            $services[] = $id . ($label !== '' ? ' | ' . $label : '');
        }
        $data['services'] = implode("\n", $services);
        $data['models'] = implode(', ', $data['models'] ?? []);
        return $data;
    }

    public function pageFields(WP_Post $post, array $data): void
    {
        $key = 'csgs_seo_page_schema';
        $data = $this->pageFormValues($data);
        echo '<table class="form-table">';
        $this->select('schema-page-type', $key . '[page_type]', 'Tipo de página', $data['page_type'] ?? '',
            ['' => 'Automático'] + PageSchema::PAGE_TYPES, 'Escolha o tipo do nó principal desta página no JSON-LD.');
        $this->checkbox('schema-page-breadcrumb', $key . '[breadcrumb]', 'Trilha de navegação', !empty($data['breadcrumb']),
            'Descreve o caminho da página inicial até este conteúdo. Use [csgs_seo_breadcrumb] para exibir a trilha.');
        $this->checkbox('schema-page-faq', $key . '[separate_faq]', 'Schema FAQ independente', !empty($data['separate_faq']),
            'Cria um nó próprio para as perguntas de um modelo de FAQ exibido por [csgs_seo_faq].');
        $this->modelPicker($key . '[models]', $data['models']);
        $choices = [0 => 'Automática'];
        foreach ($this->schema->matching($post) + $this->schema->assignableModels() as $id => $model) {
            if ($model['type'] !== 'FAQPage' && empty($model['insert'])) {
                $choices[$id] = $id < 0 ? $model['type'] . ' · página ' . (-$id) : get_the_title($id) . ' (#' . $id . ')';
            }
        }
        $this->select('schema-primary-model', $key . '[primary_model]', 'Entidade principal',
            (string) ($data['primary_model'] ?? 0), $choices,
            'Escolha o modelo principal desta página. As exclusões continuam valendo. Em grafos, o primeiro nó representa a entidade.');
        foreach ([
            'list_name' => ['Nome da lista de serviços', 'Título público do conjunto de serviços. Em branco, usa o título SEO da página.'],
            'list_description' => ['Descrição da lista de serviços', 'Resumo do conteúdo da lista de serviços.', 'textarea'],
            'faq_name' => ['Nome do FAQ', 'Título do conjunto de perguntas. Em branco, usa o título da página.'],
            'image_url' => ['Imagem principal', 'URL pública da imagem que representa o conteúdo. Em branco, usa a imagem destacada, se houver.', 'image'],
            'image_width' => ['Largura da imagem', 'Largura em pixels quando você informa uma URL.', 'number'],
            'image_height' => ['Altura da imagem', 'Altura em pixels quando você informa uma URL.', 'number'],
        ] as $field => $details) {
            [$label, $help] = $details;
            $this->input('schema-page-' . $field, $key . '[' . $field . ']', $label, (string) ($data[$field] ?? ''), $help, $details[2] ?? 'text');
            if ($field === 'list_description') {
                $this->servicePicker($post, $key . '[services]', $data['services']);
            }
        }
        echo '</table>';
    }

    public function enqueueServicePicker(): void
    {
        wp_enqueue_script('csgs-seo-service-picker', plugins_url('assets/service-picker.js', dirname(__DIR__) . '/seo-maxxing.php'),
            [], '0.17.5', true);
    }

    private function modelPicker(string $name, string $value): void
    {
        $this->openRow('schema-page-models', 'Modelos de Schema');
        echo '<div data-csgs-model-picker><div data-model-controls hidden>';
        echo '<select aria-label="Modelo de Schema"><option value="">Selecione um modelo</option>';
        foreach (array_keys($this->schema->assignableModels()) as $id) {
            printf('<option value="%d">%s</option>', $id, esc_html(sprintf('%s (#%d)', get_the_title($id), $id)));
        }
        echo '</select> <button type="button" class="button" data-add-model>Adicionar</button>';
        echo ' <span role="status" data-model-status></span></div>';
        printf('<input id="schema-page-models" class="regular-text" name="%s" value="%s" aria-describedby="schema-page-models-help"></div>',
            esc_attr($name), esc_attr($value));
        if (current_user_can('seo_maxxing_schema')) {
            printf('<p><a target="_blank" rel="noopener" href="%s">Abrir editor de modelos em nova aba</a></p>',
                esc_url(add_query_arg('post_type', Schema::MODEL, admin_url('edit.php'))));
        }
        $this->closeRow('schema-page-models', 'Use IDs separados por vírgula para escolher e ordenar modelos. Se selecionar mais de um modelo de artigo, o primeiro tem prioridade. As exclusões definidas no modelo continuam valendo.');
    }

    private function servicePicker(WP_Post $post, string $name, string $value): void
    {
        $this->openRow('schema-page-services', 'Páginas de serviço');
        printf('<div data-csgs-services data-endpoint="%s" data-nonce="%s" data-post="%d">',
            esc_url(admin_url('admin-ajax.php')), esc_attr(wp_create_nonce('csgs_seo_find_services_' . $post->ID)), $post->ID);
        echo '<div data-csgs-picker hidden><label for="schema-page-service-search">Buscar pelo título</label> ';
        echo '<input type="search" id="schema-page-service-search" maxlength="100"> <button type="button" class="button" data-find-service>Buscar</button>';
        echo '<p><label for="schema-page-service-result">Resultados</label> <select id="schema-page-service-result" disabled></select> ';
        echo '<button type="button" class="button" data-add-service disabled>Adicionar à lista</button></p>';
        echo '<p role="status" data-picker-status></p></div>';
        printf('<textarea class="large-text" rows="4" id="schema-page-services" name="%s" aria-describedby="schema-page-services-help">%s</textarea></div>',
            esc_attr($name), esc_textarea($value));
        $this->closeRow('schema-page-services', 'A ordem das linhas define a ordem pública. Use ID | Rótulo para personalizar o texto e [csgs_seo_service_list] para exibir a lista.');
    }

    public function searchServices(): void
    {
        $raw = $_POST['post_id'] ?? null;
        $post = is_string($raw) && ctype_digit($raw) ? (int) $raw : 0;
        if (!$post || !current_user_can('edit_post', $post)) {
            wp_send_json_error([], 403);
        }
        check_ajax_referer('csgs_seo_find_services_' . $post);
        $query = $_POST['query'] ?? null;
        if (!is_string($query) || strlen($query) > 400 || trim($query) === '') {
            wp_send_json_error([], 400);
        }
        $results = get_posts(['post_type' => Settings::types(), 'post_status' => 'publish', 'has_password' => false,
            's' => sanitize_text_field(wp_unslash($query)), 'numberposts' => 30, 'post__not_in' => [$post],
            'update_post_meta_cache' => false, 'update_post_term_cache' => false]);
        wp_send_json_success(array_map(static fn (WP_Post $entry): array => [
            'id' => $entry->ID, 'title' => html_entity_decode(get_the_title($entry) ?: '(Sem título)', ENT_QUOTES, 'UTF-8'),
        ], $results));
    }

    public function savePageBox(int $id): void
    {
        $nonce = $_POST['_csgs_page_schema_nonce'] ?? null;
        $data = $_POST['csgs_seo_page_schema'] ?? null;
        if (is_string($nonce) && is_array($data) && !wp_is_post_autosave($id) && !wp_is_post_revision($id)
            && current_user_can('edit_post', $id) && wp_verify_nonce(wp_unslash($nonce), 'csgs_seo_page_schema')) {
            $this->pageSchema->save($id, wp_unslash($data));
        }
    }

    private function editorTools(WP_Post $post, array $data): void
    {
        $types = $taxonomies = $terms = $posts = [];
        foreach (Settings::types() as $type) {
            $types[$type] = get_post_type_object($type)->labels->name;
            foreach (get_object_taxonomies($type, 'objects') as $taxonomy) {
                if (is_taxonomy_viewable($taxonomy)) {
                    $taxonomies[$type][$taxonomy->name] = $taxonomy->labels->name;
                    $terms[$taxonomy->name] ??= [];
                }
            }
        }
        foreach ($terms as $taxonomy => $_) {
            $items = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
            foreach (is_array($items) ? $items : [] as $item) {
                $terms[$taxonomy][$item->term_id] = $item->name . ' (#' . $item->term_id . ')';
            }
        }
        $authors = [];
        foreach (get_users(['fields' => ['ID', 'display_name'], 'capability' => 'edit_posts']) as $author) {
            $authors[$author->ID] = $author->display_name . ' (#' . $author->ID . ')';
        }
        echo '<details class="csgs-preview"><summary>Validar e visualizar JSON-LD</summary>
            <p>Simule o modelo com um conteúdo publicado, incluindo as alterações ainda não salvas. A prévia usa os dados do WordPress e os blocos nativos. Widgets externos podem alterar o resultado publicado.</p>
            <label for="csgs-preview-target">Conteúdo de referência</label> <select id="csgs-preview-target">';
        foreach (get_posts(['post_type' => array_keys($types), 'post_status' => 'publish', 'has_password' => false,
            'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'update_post_term_cache' => false,
            'update_post_meta_cache' => false]) as $entry) {
            $label = ($entry->post_title ?: '(Sem título)') . ' (#' . $entry->ID . ')';
            $posts[$entry->post_type][$entry->ID] = $label;
            printf('<option value="%d">%s</option>', $entry->ID, esc_html($label));
        }
        printf('</select> <button type="button" class="button button-primary" data-preview-model="%d">Validar e visualizar</button>
            <p role="status"></p><pre hidden></pre></details>', $post->ID);
        $archives = array_filter(Schema::archiveScopes(), 'strlen', ARRAY_FILTER_USE_KEY);
        $choices = compact('types', 'taxonomies', 'terms', 'authors', 'posts', 'archives');
        printf('<script type="application/json" id="csgs-schema-choices">%s</script>',
            wp_json_encode($choices, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        if (($data['type'] ?? '') !== 'legacy_graph') {
            printf('<details class="csgs-advanced-rules" %s><summary>Condições avançadas</summary>
                <label><input type="checkbox" id="schema-use-rules" name="csgs_schema_model[use_rules]" value="1" %s>
                Usar regras avançadas em vez da seleção simples</label>
                <p>A regra mais específica prevalece. Empates favorecem a exclusão. Sem inclusões, o modelo só atua por inserção. As exclusões simples continuam valendo para conteúdos.</p>
                <textarea id="schema-rules" class="large-text" aria-label="Condições avançadas em JSON" name="csgs_schema_model[rules]">%s</textarea></details>',
                isset($data['rules']) ? 'open' : '', checked(isset($data['rules']), true, false),
                esc_textarea(wp_json_encode($data['rules'] ?? [])));
        }
    }

    public function modelBox(WP_Post $post): void
    {
        $data = $this->schema->model($post->ID);
        wp_nonce_field('csgs_schema_' . $post->ID, 'csgs_schema_nonce', false);
        $key = 'csgs_schema_model';
        $this->editorTools($post, $data);
        echo '<table class="form-table">';
        $this->checkbox('schema-enabled', $key . '[enabled]', 'Ativar modelo', (bool) ($data['enabled'] ?? false),
            'O modelo publicado será usado nos conteúdos que atenderem às condições abaixo.');
        if (($data['type'] ?? '') === 'legacy_graph') {
            $this->graphField('schema-imported-graph', $key . '[graph]', 'Dados estruturados (Schema)',
                (string) wp_json_encode($data['graph'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'As variáveis reconhecidas são resolvidas no conteúdo em que o modelo aparece.', $post->ID);
            $this->input('schema-imported-rules', $key . '[rules]', 'Condições de exibição',
                (string) wp_json_encode($data['rules'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'A condição mais específica decide a aplicação. Com a mesma especificidade, Excluir tem prioridade.', 'textarea');
            if (($data['source_kind'] ?? '') === 'template') {
                $this->input('schema-imported-insertions', $key . '[insertions]', 'Inserções do modelo',
                    (string) wp_json_encode($data['insertions'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                    'Informe a lista de destinos por tipo. Exemplo: [{"type":"WebPage","authors":[]}]. Os campos do destino têm prioridade.', 'textarea');
            }
            echo '</table>';
            if (!empty($data['aliases'])) {
                printf('<p>Referências de shortcode <code>%s</code></p>', esc_html(implode(', ', $data['aliases'])));
            }
            return;
        }
        $this->select('schema-type', $key . '[type]', 'Tipo de dado estruturado (schema)', $data['type'] ?? 'Service', Schema::TYPES,
            'Escolha o tipo que descreve o conteúdo. Os campos abaixo variam conforme o tipo.');
        echo '<tr id="csgs-preset-conversion" hidden><th scope="row">Conversão de preset</th><td>'
            . '<div data-csgs-conversion-preview></div>'
            . '<button type="button" class="button" data-csgs-conversion-apply>Preencher campos compatíveis</button>'
            . '<p role="status" data-csgs-conversion-status></p>'
            . '</td></tr>';
        $this->select('schema-scope', $key . '[scope]', 'Condições de exibição', $data['scope'] ?? 'selected', Schema::scopes(),
            'Escolha onde aplicar automaticamente. Em Conteúdos selecionados, defina os IDs em Incluir.');
        $posts = $this->postChoices(Settings::types(), [...($data['include'] ?? []), ...($data['exclude'] ?? [])]);
        $this->multiSelect('schema-include', $key . '[include]', 'Incluir', $data['include'] ?? [], $posts,
            'Selecione os conteúdos em que este modelo deve aparecer.');
        $this->multiSelect('schema-exclude', $key . '[exclude]', 'Excluir', $data['exclude'] ?? [], $posts,
            'Selecione os conteúdos que devem ficar de fora. Excluir tem precedência.');
        $termChoices = [];
        foreach (get_taxonomies([], 'objects') as $taxonomy) {
            if (!is_taxonomy_viewable($taxonomy) || !array_intersect($taxonomy->object_type, Settings::types())) {
                continue;
            }
            $terms = get_terms(['taxonomy' => $taxonomy->name, 'hide_empty' => false]);
            foreach (is_array($terms) ? $terms : [] as $term) {
                $termChoices[$taxonomy->name . ':' . $term->term_id] = $taxonomy->labels->singular_name . ' — ' . $term->name . ' (#' . $term->term_id . ')';
            }
        }
        foreach (['include_terms' => 'Incluir termos', 'exclude_terms' => 'Excluir termos'] as $field => $label) {
            $tokens = [];
            foreach ($data[$field] ?? [] as $taxonomy => $terms) {
                foreach ($terms as $term) {
                    $tokens[] = $taxonomy . ':' . $term;
                }
            }
            $this->multiSelect('schema-' . $field, $key . '[' . $field . ']', $label, $tokens, $termChoices,
                'As condições se aplicam aos conteúdos associados aos termos selecionados. As exclusões têm precedência.');
        }
        echo '</table>';
        $this->presetFields($data, $key, $post->ID);
        echo '<details class="csgs-advanced-rules" ' . (!empty($data['insertions']) ? 'open' : '') . '><summary>Inserir em outras entidades</summary><table class="form-table">';
        $this->input('schema-placements', $key . '[insertions]', 'Inserções globais',
            wp_json_encode($data['insertions'] ?? []),
            'Aplicadas quando o destino existe, independentemente das condições de exibição. Presets usam o conteúdo individual. Grafos personalizados também atendem a arquivos. Deixe a propriedade em branco para completar os campos ausentes.', 'textarea');
        echo '</table></details>';
        $extraTypes = array_diff(array_keys(Schema::TYPES), ['custom_graph', 'FAQPage']);
        printf('<details data-csgs-schema-types="%s"><summary>Propriedades avançadas do preset</summary><table class="form-table">', esc_attr(implode(',', $extraTypes)));
        $this->graphField('schema-extra', $key . '[extra]', 'Propriedades adicionais',
            !empty($data['extra']) ? wp_json_encode([$data['extra']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : '[{}]',
            'Acrescente propriedades, listas e grupos. Valores preenchidos aqui prevalecem sobre os campos do preset. A identidade do nó é preservada.', $post->ID);
        echo '</table></details>';
        echo '<div data-csgs-schema-types="Service,combined"><h3>Serviço</h3><table class="form-table">';
        $this->input('schema-name', $key . '[name]', 'Nome do serviço', $data['name'] ?? '',
            'Em branco, usa o título do conteúdo onde o serviço aparece.');
        $this->input('schema-service-type', $key . '[service_type]', 'Tipo de serviço', $data['service_type'] ?? '',
            'Categoria do serviço prestado.');
        $this->input('schema-description', $key . '[description]', 'Descrição', $data['description'] ?? '',
            'Resumo do serviço apresentado na página.', 'textarea');
        $this->input('schema-area', $key . '[area]', 'Área atendida', $data['area'] ?? '', 'Lugar ou região em que o serviço é prestado.');
        echo '</table></div><div data-csgs-schema-types="FAQPage,combined"><h3>Perguntas frequentes</h3><p>Insira <code>[csgs_seo_faq]</code> no conteúdo para mostrar as perguntas e respostas do modelo. Quando o acordeão do Elementor já publicar uma FAQ, ele tem prioridade no HTML.</p>';
        echo '<table class="form-table" data-csgs-schema-types="FAQPage">';
        $this->input('faq-title', $key . '[faqTitle]', 'Nome da FAQ', ($data['type'] ?? '') === 'FAQPage' ? ($data['name'] ?? '') : '', 'Em branco, usa o nome da página.');
        echo '</table>';
        $pairs = $data['faq'] ?? [];
        $slots = min(100, count($pairs) + 3);
        echo '<table class="form-table">';
        for ($i = 0; $i < $slots; $i++) {
            $this->input('faq-question-' . $i, $key . '[questions][]', sprintf('Pergunta %d', $i + 1), $pairs[$i]['question'] ?? '', 'Texto exibido no conteúdo como pergunta.');
            $this->input('faq-answer-' . $i, $key . '[answers][]', sprintf('Resposta %d', $i + 1), $pairs[$i]['answer'] ?? '', 'Resposta visível ao visitante.', 'textarea');
            $this->input('faq-url-' . $i, $key . '[faqUrls][]', 'URL da pergunta', $pairs[$i]['url'] ?? '', 'Link direto opcional.');
            $this->input('faq-image-' . $i, $key . '[faqImages][]', 'Imagem da pergunta', $pairs[$i]['image'] ?? '', 'URL da imagem opcional.');
        }
        echo '</table></div>';
    }

    private function presetFields(array $data, string $key, int $postId): void
    {
        foreach (SchemaPresets::LABELS as $type => $label) {
            $values = ($data['type'] ?? '') === $type ? ($data['preset'] ?? []) : [];
            if ($type === 'custom_graph' && isset($values['graph'])) {
                $values['json'] = (string) wp_json_encode($values['graph'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            printf('<div data-csgs-schema-types="%s"><h3>%s</h3><table class="form-table">', esc_attr($type), esc_html($label));
            foreach (SchemaPresets::fields($type) as $field => [$title, $format, $help]) {
                $id = 'schema-' . strtolower($type) . '-' . $field;
                $name = $key . '[preset][' . $type . '][' . $field . ']';
                $value = $values[$field] ?? '';
                if ($type === 'custom_graph') {
                    $this->graphField($id, $name, $title, $value, $help, $postId);
                } elseif (is_array($format)) {
                    $this->select($id, $name, $title, $value, ['' => 'Selecione'] + $format, $help);
                } else {
                    $inputType = match (true) {
                        $field === 'image' => 'image',
                        $format === 'selectors' => 'textarea',
                        in_array($format, ['textarea', 'url', 'date', 'time'], true) => $format,
                        default => 'text',
                    };
                    $this->input($id, $name, $title, $value, $help, $inputType);
                }
            }
            if ($type === 'custom_graph') {
                $this->select('schema-archive-context', $key . '[archive_context]', 'Arquivo ou listagem',
                    $data['archive_context'] ?? '', Schema::archiveScopes(),
                    'Selecione onde o modelo aparece como Schema de arquivo. Em arquivos de taxonomia, as regras de termos usam o termo exibido. Em Condições de conteúdo, valem os controles de seleção e exclusão acima.');
                $this->input('schema-insert-type', $key . '[insert_type]', 'Tipo de nó de destino', $data['insert']['type'] ?? '',
                    'Para inserir o modelo dentro de outro nó, informe seu tipo Schema.org, como Article ou CollectionPage. Em branco, o grafo é publicado separadamente.');
                $this->input('schema-insert-property', $key . '[insert_property]', 'Propriedade para inserção', $data['insert']['property'] ?? '',
                    'Informe a propriedade que recebe os nós, como subjectOf. Um valor já definido no nó de destino tem prioridade.');
            }
            echo '</table></div>';
        }
    }

    private function graphField(string $id, string $name, string $label, string $value, string $help, int $postId): void
    {
        $this->openRow($id, $label);
        printf('<div class="csgs-schema-graph" data-csgs-graph>
            <div data-graph-visual hidden>
                <div data-graph-nodes></div>
                <button type="button" class="button" data-graph-add>Adicionar nó</button>
                <p class="description">Use @id para ligar nós. Para IDs reutilizáveis em várias páginas, use %%url%% seguido de um fragmento, como %%url%%#servico.</p>
            </div>
            <details data-graph-source open>
                <summary>JSON-LD</summary>
                <textarea class="large-text code" rows="12" id="%1$s" name="%2$s" aria-describedby="%1$s-help">%3$s</textarea>
                <button type="button" class="button" data-graph-load hidden>Carregar no editor visual</button>
            </details>
            <details data-graph-import hidden>
                <summary>Extrair Schema de HTML</summary>
                <label for="%1$s-html">HTML com scripts JSON-LD</label>
                <textarea class="large-text code" rows="5" id="%1$s-html" data-graph-html></textarea>
                <button type="button" class="button" data-graph-extract>Carregar Schema do HTML</button>
            </details>
            <details data-graph-url-import data-post-id="%4$d" data-nonce="%5$s" hidden>
                <summary>Importar Schema de uma URL</summary>
                <label for="%1$s-url">URL pública</label>
                <input class="large-text code" type="text" inputmode="url" id="%1$s-url" data-graph-url maxlength="2048" autocomplete="off" spellcheck="false">
                <button type="button" class="button" data-graph-fetch>Buscar Schema</button>
                <p role="status" data-graph-url-status></p>
                <div data-graph-url-preview hidden>
                    <ul data-graph-url-nodes></ul>
                    <p class="description">A seleção substitui o JSON-LD do campo. Salve o modelo para aplicar a alteração.</p>
                    <button type="button" class="button" data-graph-url-use>Carregar nós selecionados</button>
                </div>
            </details>
            <p role="status" data-graph-status></p>
        </div>', esc_attr($id), esc_attr($name), esc_textarea($value), $postId,
            esc_attr(wp_create_nonce(SchemaUrlImport::ACTION . '_' . $postId)));
        $this->closeRow($id, $help);
    }

    public function saveBox(int $id): void
    {
        $nonce = $_POST['csgs_schema_nonce'] ?? null;
        $model = $_POST['csgs_schema_model'] ?? null;
        if (!current_user_can('edit_post', $id) || wp_is_post_autosave($id) || wp_is_post_revision($id)
            || !is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'csgs_schema_' . $id) || !is_array($model)) {
            return;
        }
        try {
            $this->schema->storeModel($id, $this->validatedModel($id, wp_unslash($model)));
        } catch (\InvalidArgumentException | \JsonException) {
            $error = ($this->schema->model($id)['type'] ?? '') === 'legacy_graph' ? 'legacy' : '1';
            add_filter('redirect_post_location', static fn (string $url): string => add_query_arg('csgs_schema_invalid', $error, $url));
        }
    }

    private function validatedModel(int $id, array $model): array
    {
        $stored = $this->schema->model($id);
        if (($stored['type'] ?? '') !== 'legacy_graph') {
            return $this->schema->modelData($model);
        }
        if (!is_string($model['graph'] ?? null) || strlen($model['graph']) > LegacySchema::MAX_BYTES) {
            throw new \InvalidArgumentException('Dados do modelo inválidos.');
        }
        $graph = json_decode($model['graph'], true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($graph)) {
            throw new \InvalidArgumentException('Grafo inválido.');
        }
        $stored['graph'] = LegacySchema::graph($graph);
        $stored['rules'] = LegacySchema::conditions(Schema::decodeList($model['rules'] ?? null));
        if (($stored['source_kind'] ?? '') === 'template' && array_key_exists('insertions', $model)) {
            $insertions = LegacySchema::insertions(Schema::decodeList($model['insertions']));
            unset($stored['insertions']);
            if ($insertions) {
                $stored['insertions'] = $insertions;
            }
        }
        $stored['enabled'] = ($model['enabled'] ?? '') === '1';
        return $stored;
    }

    public function preview(): void
    {
        $id = LegacySchema::id($_POST['post_id'] ?? null);
        if (!$id || !current_user_can('seo_maxxing_schema') || !current_user_can('edit_post', $id)
            || get_post_type($id) !== Schema::MODEL || !check_ajax_referer('csgs_schema_' . $id, 'nonce', false)) {
            wp_send_json_error(['message' => 'Sem permissão para validar o modelo.'], 403);
        }
        $targetId = LegacySchema::id($_POST['target'] ?? null);
        $target = $targetId ? get_post($targetId) : null;
        if (!$target || !in_array($target->post_type, Settings::types(), true) || $target->post_status !== 'publish'
            || $target->post_password !== '' || !current_user_can('read_post', $target->ID)
            || !is_array($_POST['csgs_schema_model'] ?? null)) {
            wp_send_json_error(['message' => 'Escolha um conteúdo publicado e público.'], 400);
        }
        try {
            $input = wp_unslash($_POST['csgs_schema_model']);
            $model = $this->validatedModel($id, ['enabled' => '1'] + $input);
            $model['enabled'] = ($input['enabled'] ?? '') === '1';
            $result = $this->schema->preview($id, $model, $target);
            wp_send_json_success($result);
        } catch (\JsonException) {
            wp_send_json_error(['message' => 'JSON inválido. Confira a sintaxe dos campos.'], 400);
        } catch (\InvalidArgumentException $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }

    public function invalidModelNotice(): void
    {
        $error = $_GET['csgs_schema_invalid'] ?? '';
        if (get_current_screen()?->post_type === Schema::MODEL && in_array($error, ['1', 'legacy'], true)) {
            $message = $error === 'legacy' ? 'O grafo e as condições anteriores foram mantidos. Confira o JSON, os tipos e os IDs indicados.'
                : 'O modelo anterior foi preservado. Confira os campos do tipo selecionado, as condições e o formato do JSON-LD.';
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
        }
    }

    private function input(string $id, string $name, string $label, string $value, string $help, string $type = 'text'): void
    {
        $this->openRow($id, $label);
        if ($type === 'textarea') {
            printf('<textarea class="large-text" rows="3" id="%s" name="%s" aria-describedby="%s-help">%s</textarea>',
                esc_attr($id), esc_attr($name), esc_attr($id), esc_textarea($value));
        } else {
            printf('<input class="regular-text" id="%s" name="%s" type="%s" value="%s" aria-describedby="%s-help">',
                esc_attr($id), esc_attr($name), esc_attr($type === 'image' ? 'url' : $type), esc_attr($value), esc_attr($id));
            if ($type === 'image') {
                AdminMedia::button($id, $label);
            }
        }
        $this->closeRow($id, $help);
    }

    private function select(string $id, string $name, string $label, string $value, array $items, string $help): void
    {
        $this->openRow($id, $label);
        printf('<select id="%s" name="%s" aria-describedby="%s-help">', esc_attr($id), esc_attr($name), esc_attr($id));
        foreach ($items as $key => $option) {
            printf('<option value="%s"%s>%s</option>', esc_attr($key), selected($value, $key, false), esc_html($option));
        }
        echo '</select>';
        $this->closeRow($id, $help);
    }

    private function postChoices(array $types, array $selected): array
    {
        $choices = [];
        foreach (get_posts(['post_type' => $types, 'post_status' => 'publish', 'has_password' => false, 'numberposts' => -1,
            'orderby' => 'title', 'order' => 'ASC', 'update_post_meta_cache' => false, 'update_post_term_cache' => false]) as $post) {
            $choices[$post->ID] = (get_the_title($post) ?: '(Sem título)') . ' (#' . $post->ID . ')';
        }
        foreach (array_filter($selected) as $id) {
            $choices[$id] ??= get_the_title($id) ?: sprintf('Conteúdo #%d', $id);
        }
        return $choices;
    }

    private function multiSelect(string $id, string $name, string $label, array $values, array $items, string $help): void
    {
        $values = array_map('strval', $values);
        foreach ($values as $value) {
            $items[$value] ??= (string) $value;
        }
        $this->openRow($id, $label);
        printf('<select id="%s" name="%s[]" multiple size="6" aria-describedby="%s-help">', esc_attr($id), esc_attr($name), esc_attr($id));
        foreach ($items as $key => $option) {
            printf('<option value="%s"%s>%s</option>', esc_attr($key), selected(in_array((string) $key, $values, true), true, false), esc_html($option));
        }
        echo '</select>';
        $this->closeRow($id, $help . ' Use Ctrl ou Command para selecionar ou desmarcar vários itens.');
    }

    private function checkbox(string $id, string $name, string $label, bool $value, string $help): void
    {
        $this->openRow($id, $label);
        printf('<input id="%s" name="%s" type="checkbox" value="1" aria-describedby="%s-help"%s>',
            esc_attr($id), esc_attr($name), esc_attr($id), checked($value, true, false));
        $this->closeRow($id, $help);
    }

    private function openRow(string $id, string $label): void
    {
        printf('<tr><th scope="row"><label for="%s">%s</label></th><td>', esc_attr($id), esc_html($label));
    }

    private function closeRow(string $id, string $help): void
    {
        printf('<p id="%s-help" class="description">%s</p></td></tr>', esc_attr($id), esc_html($help));
    }
}
