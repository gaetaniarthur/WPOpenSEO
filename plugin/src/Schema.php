<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Block;
use WP_Post;

final class Schema
{
    public const OPTION = 'csgs_seo_entity';
    public const MODEL = 'csgs_seo_schema';
    public const META = '_csgs_seo_schema_model';
    public const EXPIRE_JOB = 'csgs_seo_expire_job';
    public const TYPES = ['Service' => 'Serviço', 'FAQPage' => 'FAQ', 'combined' => 'Serviço e FAQ'] + SchemaPresets::LABELS;
    public const SCOPES = ['selected' => 'Conteúdos selecionados', 'page' => 'Páginas', 'post' => 'Posts', 'all' => 'Posts e páginas'];
    public const ENTITY_TYPES = ['Organization' => 'Empresa', 'Person' => 'Pessoa', 'LocalBusiness' => 'Empresa local'];
    public const PAGE_RELATIONSHIPS = [
        'page_types' => 'Somente classificar as páginas',
        'dedicated' => 'Vincular na página Sobre',
        'sitewide' => 'Vincular em todo o site',
    ];

    private array $modelsByPost = [];
    private ?array $catalog = null;
    private array $referenced = [];
    private array $resolvedLegacy = [];
    private array $cardAnchors = [];
    private bool $faqRendered = false;
    private bool $faqAnchorRendered = false;
    private bool $documentFaq = false;
    private ?WP_Post $post = null;

    public function __construct(
        private readonly LegacySchema $legacy,
        private readonly PageSchema $pageSchema,
        private readonly LocalLocations $locations,
        private readonly Settings $settings,
        private readonly Metadata $metadata,
        private readonly SchemaBlocks $blocks,
    )
    {
        $metadata->bindSchema($this);
    }

    /** Imported templates can affect JSON-LD without replacing the per-object social metadata. */
    public function socialNodes(WP_Post $post): array
    {
        if ($post->post_password!=='' || $post->post_status!=='publish' || empty($this->entity()['enabled'])) return [];
        $out=[];
        foreach ($this->matching($post) as $id=>$model) {
            if ($model['type']==='legacy_graph') {
                if (($model['source_kind']??'')!=='shortcode' || ($model['source_owner']??0)!==$post->ID) continue;
                $list=$this->legacy->resolve($model['graph'],$post);
            } elseif ($model['type']==='custom_graph') {
                $list=$this->legacy->resolve($model['preset']['graph']??[],$post);
            } elseif (in_array($model['type'],[...SchemaPresets::ARTICLES,'Product'],true)) {
                $list=$this->editorGraph($id,$model,$post);
            } else continue;
            foreach ($list as $node) {
                foreach ([...SchemaPresets::ARTICLES,'Product','VideoObject'] as $type) {
                    if (LegacySchema::hasType($node,$type)) {
                        $out[$type]??=$node;
                        break;
                    }
                }
            }
        }
        return $out;
    }

    public function register(): void
    {
        add_action('init', [$this, 'registerPostType']);
        add_action('init', [$this, 'registerModelBlock']);
        if (!Modules::enabled('schema')) return;
        if (!Settings::rankMathActive()) {
            add_action('enqueue_block_editor_assets', [SchemaLinkRelations::class, 'enqueueEditor']);
            add_action('admin_enqueue_scripts', [SchemaLinkRelations::class, 'enqueueClassic']);
        }
        add_action(self::EXPIRE_JOB, [$this, 'expireJob']);
        add_action('transition_post_status', function (string $new, string $old, WP_Post $post): void {
            if ($new !== $old && $post->post_type === self::MODEL && in_array('publish', [$new, $old], true)) {
                $this->scheduleJob($post->ID);
                do_action('csgs_seo_schema_models_changed');
            }
        }, 10, 3);
        add_action('deleted_post', static function (int $id, WP_Post $post): void {
            if ($post->post_type === self::MODEL) {
                wp_clear_scheduled_hook(self::EXPIRE_JOB, [$id]);
            }
            if ($post->post_type === self::MODEL && $post->post_status === 'publish') {
                do_action('csgs_seo_schema_models_changed');
            }
        }, 10, 2);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, function (mixed $metaId, int $id, string $key): void {
                if ($key === self::META && get_post_type($id) === self::MODEL && get_post_status($id) === 'publish') {
                    $this->scheduleJob($id);
                    do_action('csgs_seo_schema_models_changed');
                }
            }, 10, 3);
        }
        add_shortcode('csgs_seo_schema', [$this, 'editorCard']);
        add_shortcode('csgs_seo_faq', [$this, 'renderFaq']);
        add_shortcode('csgs_seo_review', [$this, 'renderReview']);
        add_shortcode('csgs_seo_location', fn (): string => $this->locations->shortcode($this->entity()));
        if (!Settings::rankMathActive()) {
            add_shortcode('rank_math_rich_snippet', [$this, 'renderLegacy']);
            add_shortcode('rank_math_review_snippet', [$this, 'renderLegacy']);
        }
    }

    private function jobDeadline(int $id, array $model): int
    {
        if (get_post_status($id) !== 'publish' || empty($model['enabled']) || ($model['type'] ?? '') !== 'JobPosting'
            || ($model['preset']['unpublish'] ?? '') !== 'on' || empty($model['preset']['validThrough'])
            || $model['scope'] !== 'selected' || isset($model['rules']) || empty($model['include']) || !empty($model['include_terms'])) {
            return 0;
        }
        return (new \DateTimeImmutable($model['preset']['validThrough'], wp_timezone()))->modify('+1 day')->getTimestamp();
    }

    private function scheduleJob(int $id): void
    {
        $deadline = $this->jobDeadline($id, $this->model($id));
        if (wp_next_scheduled(self::EXPIRE_JOB, [$id])) {
            wp_clear_scheduled_hook(self::EXPIRE_JOB, [$id]);
        }
        if ($deadline) {
            wp_schedule_single_event($deadline, self::EXPIRE_JOB, [$id]);
        }
    }

    public function expireJob(int $id): void
    {
        $model = $this->model($id);
        $deadline = $this->jobDeadline($id, $model);
        if (!$deadline || time() < $deadline || Settings::rankMathActive() || !$this->settings->get()['enabled'] || empty($this->entity()['enabled'])) {
            return;
        }
        foreach ($model['include'] as $target) {
            $entry = get_post($target);
            if ($entry && $this->isPublic($entry) && in_array($entry->post_type, Settings::types(), true)
                && !in_array($target, $model['exclude'], true) && !$this->hasTerm($entry, $model['exclude_terms'])) {
                wp_update_post(['ID' => $target, 'post_status' => 'draft']);
            }
        }
    }

    public function registerModelBlock(): void
    {
        register_block_type('csgs-seo/schema', [
            'title' => 'Ficha de Schema', 'api_version' => 3, 'category' => 'text',
            'attributes' => ['modelId' => ['type' => 'number'], 'legacyOwner' => ['type' => 'number'],
                'legacyAlias' => ['type' => 'string'], 'fields' => ['type' => 'string'], 'anchor' => ['type' => 'string'],
                'title' => ['type' => 'string']] + BlockSettings::attributes(),
            'supports' => BlockSettings::supports(), 'uses_context' => ['postId'],
            'editor_script' => 'csgs-seo-schema-blocks', 'render_callback' => [$this, 'renderModelBlock'],
        ]);
        add_action('enqueue_block_editor_assets', function (): void {
            $models = [];
            foreach ($this->assignableModels() as $id => $model) {
                $models[] = ['value' => $id, 'label' => wp_strip_all_tags(get_the_title($id)) . ' (#' . $id . ')'];
            }
            wp_add_inline_script('csgs-seo-schema-blocks', 'window.csgsSeoBlockModels = '
                . wp_json_encode($models, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        });
    }

    public function registerPostType(): void
    {
        $capabilities = array_fill_keys([
            'edit_post', 'delete_post', 'read_post', 'create_posts', 'edit_posts', 'edit_others_posts',
            'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts',
            'delete_others_posts', 'edit_private_posts', 'edit_published_posts',
        ], 'seo_maxxing_schema');
        register_post_type(self::MODEL, [
            'labels' => ['name' => 'Modelos de dado estruturado (schema)', 'singular_name' => 'Modelo de Schema',
                'add_new_item' => 'Adicionar modelo de Schema', 'edit_item' => 'Editar modelo de Schema'],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'csgs-seo',
            'show_in_admin_bar' => false,
            'capabilities' => $capabilities,
            'map_meta_cap' => false,
            'rewrite' => false,
            'query_var' => false,
            'supports' => ['title'],
        ]);
    }

    public function entity(): array
    {
        $entity = get_option(self::OPTION, []);
        if (!is_array($entity)) return [];
        // Media may arrive after settings during a staged migration.
        if (is_string($entity['logo'] ?? null) && $entity['logo'] !== ''
            && (empty($entity['logo_width']) || empty($entity['logo_height']))) {
            $image = SocialImage::properties($entity['logo']);
            foreach (['width', 'height'] as $axis) {
                if (empty($entity['logo_'.$axis]) && !empty($image[$axis])) {
                    $entity['logo_'.$axis] = (int) $image[$axis];
                }
            }
        }
        return $entity;
    }

    public function sanitizeEntity(mixed $input): array
    {
        $input = is_array($input) ? $input : [];
        $type = $input['type'] ?? '';
        $entity = [
            'enabled' => ($input['enabled'] ?? '') === '1' || ($input['enabled'] ?? null) === true,
            'type' => is_string($type) && isset(self::ENTITY_TYPES[$type]) ? $type : 'Organization',
            'local_graph' => in_array($input['local_graph'] ?? false, ['1', true], true),
            'multiple_locations' => in_array($input['multiple_locations'] ?? false, ['1', true], true),
        ];
        $relationships = $input['page_relationships'] ?? '';
        $entity['page_relationships'] = is_string($relationships) && isset(self::PAGE_RELATIONSHIPS[$relationships])
            ? $relationships : 'sitewide';
        foreach (['site_name', 'alternate', 'name', 'telephone', 'street', 'city', 'region', 'postal', 'country',
            'legal_name', 'vat_id', 'logo_caption', 'breadcrumb_home'] as $key) {
            $entity[$key] = $this->text($input[$key] ?? '');
        }
        $entity['description'] = $this->text($input['description'] ?? '', true);
        $entity['email'] = sanitize_email($this->text($input['email'] ?? ''));
        foreach (['logo', 'url', 'has_map'] as $key) {
            $entity[$key] = Settings::url($input[$key] ?? '');
        }
        $entity['latitude'] = self::coordinate($input['latitude'] ?? null, 90);
        $entity['longitude'] = self::coordinate($input['longitude'] ?? null, 180);
        $entity['logo_width'] = PageSchema::dimension($input['logo_width'] ?? null);
        $entity['logo_height'] = PageSchema::dimension($input['logo_height'] ?? null);
        $entity['opening_hours'] = array_values(array_unique(array_filter(array_map(
            [$this, 'text'], $this->lines($input['opening_hours'] ?? ''),
        ))));
        $entity['same_as'] = array_values(array_unique(array_filter(array_map(
            [Settings::class, 'url'], $this->lines($input['same_as'] ?? ''),
        ))));
        foreach (['about', 'contact'] as $key) {
            $entity[$key] = $this->ids($input[$key] ?? '')[0] ?? 0;
        }
        $old = $this->entity();
        if (LocalLocations::multiple($entity)) {
            $entity['multiple_modified'] = LocalLocations::multiple($old) && !empty($old['multiple_modified'])
                ? $old['multiple_modified'] : gmdate(DATE_W3C);
        }
        $location = self::publicLocation($entity);
        if ($location) {
            $entity['local_modified'] = self::publicLocation($old) === $location && !empty($old['local_modified'])
                ? $old['local_modified']
                : gmdate(DATE_W3C);
        }
        return $entity;
    }

    public function model(int $id): array
    {
        $model = get_post_meta($id, self::META, true);
        return is_array($model) ? $model : [];
    }

    public function saveModel(int $id, array $input): void
    {
        $this->storeModel($id, $this->modelData($input));
    }

    public function modelData(array $input): array
    {
        $type = $input['type'] ?? 'Service';
        $type = is_string($type) && isset(self::TYPES[$type]) ? $type : 'Service';
        $scope = $input['scope'] ?? '';
        $enabled = ($input['enabled'] ?? '') === '1';
        $preset = isset(SchemaPresets::LABELS[$type]) ? SchemaPresets::sanitize($type, $input['preset'][$type] ?? [], $enabled) : [];
        $questions = $this->lines($input['questions'] ?? []);
        $answers = $this->lines($input['answers'] ?? []);
        $links = ['url' => $this->lines($input['faqUrls'] ?? []), 'image' => $this->lines($input['faqImages'] ?? [])];
        $pairs = [];
        foreach ($questions as $i => $question) {
            $question = $this->text($question);
            $answer = $this->text($answers[$i] ?? '', true);
            if ($question !== '' && $answer !== '') {
                $pair = ['question' => $question, 'answer' => $answer];
                foreach ($links as $key => $items) {
                    $raw = $items[$i] ?? '';
                    if (!is_string($raw) || (trim($raw) !== '' && !($pair[$key] = SchemaPresetDetails::itemUrl(trim($raw))))) {
                        throw new \InvalidArgumentException('Confira a URL da pergunta ou da imagem.');
                    }
                }
                $pairs[] = $pair;
            }
        }
        $data = [
            'enabled' => $enabled,
            'type' => $type,
            'scope' => is_string($scope) && isset(self::scopes()[$scope]) ? $scope : 'selected',
            'include' => $this->ids($input['include'] ?? ''),
            'exclude' => $this->ids($input['exclude'] ?? ''),
            'include_terms' => $this->termRules($input['include_terms'] ?? ''),
            'exclude_terms' => $this->termRules($input['exclude_terms'] ?? ''),
            'name' => $this->text($type === 'FAQPage' ? ($input['faqTitle'] ?? $input['name'] ?? '') : ($input['name'] ?? '')),
            'service_type' => $this->text($input['service_type'] ?? ''),
            'description' => $this->text($input['description'] ?? '', true),
            'area' => $this->text($input['area'] ?? ''),
            'faq' => $pairs,
        ];
        if (isset(SchemaPresets::LABELS[$type])) {
            $data['preset'] = $preset;
        }
        if ($type === 'custom_graph') {
            $context = $input['archive_context'] ?? '';
            if (is_string($context) && isset(self::archiveScopes()[$context]) && $context !== '') {
                $data['archive_context'] = $context;
            }
            $target = $input['insert_type'] ?? '';
            $property = $input['insert_property'] ?? '';
            if ($target !== '' || $property !== '') {
                if (!is_string($target) || !preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $target)
                    || !is_string($property) || !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $property)) {
                    throw new \InvalidArgumentException('Informe o tipo de destino e a propriedade para inserir o modelo.');
                }
                $data['insert'] = ['type' => $target, 'property' => $property];
            }
        }
        if (!empty($input['use_rules'])) {
            $data['rules'] = LegacySchema::conditions(self::decodeList($input['rules'] ?? '[]'));
            unset($data['archive_context']);
            if ($type !== 'custom_graph' && in_array('archive', array_column($data['rules'], 'category'), true)) {
                throw new \InvalidArgumentException('Use Schema personalizado para aplicar regras de arquivo ou busca.');
            }
        }
        if (($preset['unpublish'] ?? '') === 'on') {
            if (empty($preset['validThrough']) || !$data['include'] || $data['scope'] !== 'selected' || $data['include_terms'] || isset($data['rules'])) {
                throw new \InvalidArgumentException('Para retirar vagas, informe a validade e selecione individualmente os conteúdos em Incluir.');
            }
            foreach ($data['include'] as $target) {
                if (!current_user_can('edit_post', $target) || !in_array(get_post_type($target), Settings::types(), true)) {
                    throw new \InvalidArgumentException('Confira as permissões de edição das vagas selecionadas.');
                }
            }
        }
        if (isset($input['insertions'])) {
            $placements = LegacySchema::insertions(self::decodeList($input['insertions']));
            if ($placements) {
                $data['insertions'] = $placements;
            }
        }
        if (!in_array($type, ['custom_graph', 'FAQPage'], true) && !empty($input['extra'])) {
            $extra = self::decodeList($input['extra']);
            if ($extra && (!array_is_list($extra) || count($extra) !== 1 || !is_array($extra[0])
                || array_intersect_key($extra[0], array_flip(['@id', '@type', '@context', '@graph', 'mainEntityOfPage'])))) {
                throw new \InvalidArgumentException('Use um único grupo de propriedades adicionais, sem substituir a identidade do modelo.');
            }
            if (!empty($extra[0])) {
                $extra = LegacySchema::graph(['@type' => 'Thing'] + $extra[0])[0];
                unset($extra['@type']);
                $data['extra'] = $extra;
            }
        }
        return $data;
    }

    public static function decodeList(mixed $raw): array
    {
        if (!is_string($raw) || strlen($raw) > LegacySchema::MAX_BYTES || !str_starts_with(ltrim($raw), '[')) {
            throw new \InvalidArgumentException('Informe uma lista JSON válida dentro do limite do modelo.');
        }
        $list = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException('Lista JSON inválida.');
        }
        return $list;
    }

    public static function scopes(): array
    {
        $scopes = self::SCOPES;
        foreach (array_diff(Settings::types(), ['post', 'page']) as $type) {
            $scopes['type:' . $type] = get_post_type_object($type)->labels->name;
        }
        return $scopes;
    }

    public static function archiveScopes(): array
    {
        $scopes = ['' => 'Condições de conteúdo', 'front' => 'Página inicial de posts', 'blog' => 'Blog',
            'category' => 'Categorias', 'post_tag' => 'Tags', 'author' => 'Autores', 'date' => 'Datas',
            'search' => 'Resultados de pesquisa'];
        foreach (get_taxonomies(['public' => true], 'objects') as $name => $taxonomy) {
            if (is_taxonomy_viewable($taxonomy)) {
                $scopes[$name] ??= $taxonomy->labels->name;
            }
        }
        foreach (Settings::types() as $type) {
            if (get_post_type_object($type)->has_archive) {
                $scopes['archive-' . $type] ??= get_post_type_object($type)->labels->name;
            }
        }
        return $scopes;
    }

    public function storeModel(int $id, array $data): void
    {
        if (update_post_meta($id, self::META, wp_slash($data))) {
            $this->catalog = null;
            $this->modelsByPost = $this->resolvedLegacy = [];
        }
    }

    public function prepare(): void
    {
        if (is_feed() || is_embed() || is_preview() || is_404()) {
            return;
        }
        $entity = $this->entity();
        if (empty($entity['enabled'])) {
            return;
        }
        $post = get_queried_object();
        $listing = Listing::context();
        $controls = $listing === '' ? [] : ($this->settings->titles()['listings'][$listing] ?? []);
        $archives = $listing === '' || is_singular() ? [] : $this->matchingArchives($listing, $post);
        if ($listing !== '' && $post instanceof \WP_Term && ($termGraph=TermGraph::read($post->term_id))) {
            $archives[0] = ['type'=>'custom_graph','graph'=>$termGraph];
        }
        $placements = $this->legacyPlacementModels(is_singular(Settings::types()) && $post instanceof WP_Post ? $post : null);
        $archivePlacement = $listing !== '' && !is_singular() && $this->archivePlacement($placements, $listing, $entity);
        $page = max(1, (int) get_query_var('paged'));
        $collection = (!empty($controls['collection']) || $archives || $archivePlacement || Commerce::collection()) ? Listing::url($page, $listing, $controls['query_args'] ?? []) : '';
        if ($collection !== '' && $listing === 'search' && $page === 1 && empty($controls['canonical']) && empty($controls['query_args'])) {
            $collection = Settings::url(get_search_link()) ?: $collection;
        }
        if ($collection === '' && !is_singular(Settings::types()) && !is_front_page() && !is_home()) {
            if ($listing !== '' && $this->pageSchema->breadcrumbsEnabled()) {
                $url = Listing::url($page, $listing, $controls['query_args'] ?? []);
                if ($url !== '') {
                    add_action('wp_footer', fn () => $this->printNodes($this->pageSchema->breadcrumbNodes($url)), 25);
                }
            }
            return;
        }
        if ($post instanceof WP_Post && !$this->isPublic($post)) {
            return;
        }
        $this->post = $post instanceof WP_Post ? $post : null;
        if ($this->post && !is_paged()) {
            $this->pageSchema->prepare($this->post, $entity['breadcrumb_home'] ?? '');
            add_filter('the_content', [$this, 'placeReviews'], 20);
        }
        $accordion = $this->post && is_singular() && !is_paged() ? ElementorBridge::questions($this->post) : [];
        if ($accordion) {
            $this->blocks->addQuestions($accordion);
        }
        $breadcrumbs = $this->post && $this->pageSchema->breadcrumbsEnabled();
        if ($this->post && ($accordion || $breadcrumbs || $this->pageSchema->hasServices() || $this->questions($this->post)
            || $this->hasLegacyFaq($this->matching($this->post)))) {
            add_filter('elementor/frontend/the_content', [$this, 'detectDocumentSchema'], 99);
            if ($accordion || $breadcrumbs || $this->pageSchema->separateFaq() || $this->pageSchema->hasServices() || $this->hasLegacyFaq($this->matching($this->post))) {
                add_filter('the_content', [$this, 'detectDocumentSchema'], PHP_INT_MAX);
            }
        }
        if ($this->post && is_singular() && !is_paged() && VideoCatalog::active($this->post)) {
            add_action('wp_head',function (): void {
                $post = $this->post;
                $models = $this->videoNodes($post,(string) get_permalink($post));
                $videos = VideoCatalog::records($post,$models);
                $video = reset($videos);
                if (!$video) {
                    return;
                }
                $tags = ['og:video'=>Settings::url($video['embedUrl'] ?? '') ?: Settings::url($video['contentUrl'] ?? ''),
                    'ya:ovs:allow_embed'=>empty($video['embedUrl'])?'false':'true',
                    'ya:ovs:upload_date'=>is_string($video['uploadDate'] ?? null)?$video['uploadDate']:''];
                if (isset($video['isFamilyFriendly'])) {
                    $tags['ya:ovs:adult'] = in_array($video['isFamilyFriendly'],[true,'yes','true',1,'1'],true)?'false':'true';
                }
                foreach (array_filter($tags) as $name=>$content) {
                    printf('<meta property="%s" content="%s">'."\n",$name,esc_attr($content));
                }
            },6);
        }
        add_action('wp_footer', fn () => $this->printGraph($entity, $collection, $archives, $placements), 25);
    }

    private function legacyPlacementModels(?WP_Post $post): array
    {
        $placements = [];
        foreach ($this->catalog() as $id => $model) {
            if (empty($model['insertions']) || ($model['source_kind'] ?? 'template') !== 'template') {
                continue;
            }
            if (!$post && !in_array($model['type'], ['custom_graph', 'legacy_graph'], true)) {
                continue;
            }
            foreach ($model['insertions'] ?? [] as $rule) {
                if ($rule['type'] === 'ProfilePage' && (!$post
                    || ($rule['authors'] && !in_array((int) $post->post_author, $rule['authors'], true)))) {
                    continue;
                }
                $placements[] = [$rule['type'], $id, $model, $rule['property'] ?? ''];
            }
        }
        return $placements;
    }

    private function archivePlacement(array $placements, string $listing, array $entity): bool
    {
        $type = $listing === 'search' ? 'SearchResultsPage' : 'CollectionPage';
        $publisher = self::publishesLocalBusiness($entity) ? 'LocalBusiness' : ($entity['type'] ?? 'Organization');
        return (bool) array_intersect(array_column($placements, 0), ['WebPage', 'WebSite', $type, $publisher]);
    }

    public function renderReview(array|string $attributes): string
    {
        $id = LegacySchema::id($attributes['id'] ?? null);
        if (!$id || !$this->post || get_the_ID() !== $this->post->ID) {
            return '';
        }
        $model = $this->matching($this->post)[$id] ?? [];
        if (!isset($model['preset']['reviewScore'])) {
            return '';
        }
        $page = ['url' => get_permalink($this->post), 'name' => get_the_title($this->post)];
        $page['@id'] = $page['url'] . '#webpage';
        return SchemaBlockCard::review($this->blockModelNodes($id, $model, $this->post, $page)[0]);
    }

    public function placeReviews(string $content): string
    {
        if (!$this->post || !is_main_query() || !in_the_loop() || get_the_ID() !== $this->post->ID) {
            return $content;
        }
        $before = $after = '';
        foreach ($this->matching($this->post) as $id => $model) {
            $location = $model['preset']['reviewLocation'] ?? '';
            if (!in_array($location, ['before', 'after', 'both'], true)) {
                continue;
            }
            $review = $this->renderReview(['id' => $id]);
            if ($location !== 'after') {
                $before .= $review;
            }
            if ($location !== 'before') {
                $after .= $review;
            }
        }
        return $before . $content . $after;
    }

    public function editorCard(array|string $attributes): string
    {
        $page = get_post();
        $key = filter_var($attributes['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$page instanceof WP_Post || !$this->isPublic($page) || get_queried_object_id() !== $page->ID
            || !is_singular(Settings::types()) || !$key || $key >= 0) {
            return '';
        }
        $model = $this->matching($page)[$key] ?? null;
        if (!$model) {
            return '';
        }
        $url = get_permalink($page);
        $info = ['@id' => $url . '#webpage', 'url' => $url, 'name' => wp_strip_all_tags(get_the_title($page))];
        $html = '';
        foreach ($this->blockModelNodes($key, $model, $page, $info) as $node) {
            $html .= $this->blockCard($node);
        }
        return $html;
    }

    public function renderFaq(): string
    {
        $post = get_post();
        if (!$post instanceof WP_Post || $post->ID !== get_queried_object_id() || !$this->isPublic($post)
            || !in_array($post->post_type, Settings::TYPES, true)) {
            return '';
        }
        $items = $this->questions($post);
        if ($items === []) {
            return '';
        }
        $anchor = '';
        if ($this->pageSchema->separateFaq()) {
            if (!$this->faqAnchorRendered) {
                $anchor = ' id="faq"';
                $this->faqAnchorRendered = true;
            }
        } else {
            $this->faqRendered = true;
        }
        $html = '<dl class="csgs-seo-faq"' . $anchor . ' ' . $this->faqMarker($items) . '>';
        foreach ($items as $item) {
            $html .= '<dt>' . esc_html($item['question']) . '</dt><dd>' . nl2br(esc_html($item['answer']), false) . '</dd>';
        }
        return $html . '</dl>';
    }

    public function renderLegacy(array|string $attributes): string
    {
        $page = get_queried_object();
        if (!$page instanceof WP_Post || !$this->isPublic($page) || !is_singular(Settings::TYPES)) {
            return '';
        }
        $atts = shortcode_atts(['id' => '', 'post_id' => '', 'fields' => ''], is_array($attributes) ? $attributes : []);
        $alias = $atts['id'];
        $owner = $atts['post_id'] === '' ? $page->ID : LegacySchema::id($atts['post_id']);
        if (($alias !== '' && !LegacySchema::alias($alias)) || ($alias === '' && !$owner)) {
            return '';
        }
        $selected = $this->legacyBlockModels($alias, $owner ?? 0);
        if (!$selected) {
            return '';
        }
        if ($this->post && $this->hasLegacyFaq($selected)) {
            add_filter('elementor/frontend/the_content', [$this, 'detectDocumentSchema'], 99);
        }
        $this->referenced += $selected;
        $fields = is_string($atts['fields']) && $atts['fields'] !== ''
            ? array_fill_keys(['@type', ...array_map('trim', explode(',', $atts['fields']))], true) : [];
        $html = '';
        foreach ($selected as $id => $model) {
            foreach ($this->resolvedLegacy($id, $model, $page) as $node) {
                if ($fields) {
                    $node = array_intersect_key($node, $fields);
                }
                if (LegacySchema::hasType($node, 'Service')) {
                    $html .= $this->legacyServiceHtml($node);
                }
                if (LegacySchema::hasType($node, 'FAQPage')) {
                    $html .= $this->legacyFaqHtml($node['mainEntity'] ?? []);
                }
            }
        }
        return $html;
    }

    public function legacyBlockModels(string $alias, int $owner): array
    {
        if (($alias !== '' && !LegacySchema::alias($alias)) || ($alias === '' && !$owner)) {
            return [];
        }
        $selected = array_filter($this->catalog(), fn (array $model): bool => $model['type'] === 'legacy_graph'
            && $this->legacyOwnerPublic($model) && ($alias !== '' ? in_array($alias, $model['aliases'], true)
                : (int) $model['source_owner'] === $owner));
        if ($selected && $this->post) {
            $settings = $this->pageSchema->settings($this->post->ID);
            foreach ($settings['removed_models'] ?? [] as $hidden) {
                if (!isset($selected[$hidden])) {
                    continue;
                }
                unset($selected[$hidden]);
                foreach ($settings['local_models'] ?? [] as $key => $local) {
                    if (($local['editor_import']['id'] ?? null) === $hidden) {
                        $selected[$key] = $local;
                        break;
                    }
                }
            }
        }
        return $alias === '' || count($selected) === 1 ? $selected : [];
    }

    public function renderModelBlock(array $attributes, string $content, WP_Block $block): string
    {
        $page = get_queried_object();
        if (!$page instanceof WP_Post || $page->ID !== (int) ($block->context['postId'] ?? 0)
            || !$this->isPublic($page) || !is_singular(Settings::types())) {
            return '';
        }
        $id = (int) ($attributes['modelId'] ?? 0);
        $url = get_permalink($page);
        if (!$url) {
            return '';
        }
        $pageInfo = ['@id' => $url . '#webpage', 'url' => $url, 'name' => wp_strip_all_tags(get_the_title($page))];
        $html = '';
        if ($id > 0) {
            $model = $this->assignableModels()[$id] ?? null;
            if (!$model || in_array($page->ID, $model['exclude'] ?? [], true) || $this->hasTerm($page, $model['exclude_terms'] ?? [])
                || (isset($model['rules']) && !LegacySchema::matches($page, $model['rules']))) {
                return '';
            }
            $nodes = $this->blockModelNodes($id, $model, $page, $pageInfo);
            if (!$nodes) {
                return '';
            }
            $this->referenced[$id] = $model;
            foreach ($nodes as $node) {
                $html .= $this->blockCard($node);
            }
        } else {
            $alias = $attributes['legacyAlias'] ?? '';
            $owner = (int) ($attributes['legacyOwner'] ?? 0) ?: $page->ID;
            $selected = $this->legacyBlockModels($alias, $owner);
            $this->referenced += $selected;
            $fields = !empty($attributes['fields']) ? array_fill_keys(['@type', ...array_map('trim', explode(',', $attributes['fields']))], true) : [];
            foreach ($selected as $modelId => $model) {
                foreach ($this->resolvedLegacy($modelId, $model, $page) as $node) {
                    $html .= $this->blockCard($fields ? array_intersect_key($node, $fields) : $node);
                }
            }
        }
        $anchor = sanitize_title($attributes['anchor'] ?? '');
        if ($html !== '' && $id > 0 && isset($model) && in_array($model['type'], SchemaComposition::CAROUSEL_TYPES, true)) {
            if (!isset($this->cardAnchors[$id])) {
                $anchor = $anchor ?: 'schema-' . $id;
                $this->cardAnchors[$id] = $anchor;
            } elseif ($anchor === $this->cardAnchors[$id]) {
                $anchor = '';
            }
        }
        if ($html === '') {
            return '';
        }
        $attributes['anchor'] = $anchor;
        $title = sanitize_text_field($attributes['title'] ?? '');
        if ($title !== '') {
            $tag = BlockSettings::tag($attributes['headingTag'] ?? '', 'h2');
            $html = '<' . $tag . BlockSettings::classes($attributes['titleCssClasses'] ?? '') . '>' . esc_html($title) . '</' . $tag . '>' . $html;
        }
        return '<div ' . BlockSettings::wrapper($attributes) . '>' . $html . '</div>';
    }

    public function editorGraph(int $id, array $model, WP_Post $post): array
    {
        if (in_array($model['type'], ['FAQPage', 'combined', 'custom_graph'], true)) {
            throw new \InvalidArgumentException('Este tipo não permite conversão direta.');
        }
        $url = get_permalink($post);
        $page = ['@id' => $url . '#webpage', 'url' => $url, 'name' => wp_strip_all_tags(get_the_title($post))];
        $nodes = $this->blockModelNodes($id, $model, $post, $page);
        if ($model['type'] === 'Service') {
            $entity = $this->entity();
            $publisher = home_url('/') . (self::publishesLocalBusiness($entity) || LocalLocations::multiple($entity) ? '#organization' : '#publisher');
            $nodes[0]['provider'] ??= ['@id' => $publisher];
        }
        foreach ($nodes as &$node) {
            unset($node['@id'], $node['mainEntityOfPage']);
        }
        unset($node);
        return LegacySchema::graph($nodes);
    }

    private function blockModelNodes(int $id, array $model, WP_Post $post, array $page): array
    {
        $type = $model['type'];
        if ($type === 'legacy_graph') {
            return $this->legacyOwnerPublic($model) ? $this->resolvedLegacy($id, $model, $post) : [];
        }
        if ($type === 'custom_graph') {
            return $this->legacy->resolve($model['preset']['graph'] ?? [], $post);
        }
        if (isset(SchemaPresets::LABELS[$type])) {
            $entity = $this->entity();
            $publisher = home_url('/') . (self::publishesLocalBusiness($entity) || LocalLocations::multiple($entity) ? '#organization' : '#publisher');
            return [$this->extendedNode(SchemaPresets::node($type, $model['preset'] ?? [], $post, $page, $publisher, $id), $model, $post)];
        }
        $nodes = [];
        if ($type !== 'FAQPage') {
            $nodes[] = $this->extendedNode(['@type' => 'Service', 'name' => $model['name'] ?: $page['name'],
                'description' => $model['description'], 'serviceType' => $model['service_type'], 'areaServed' => $model['area']], $model, $post);
        }
        if ($type !== 'Service' && !empty($model['faq'])) {
            $this->blocks->addQuestions($model['faq']);
            $nodes[] = ['@type' => 'FAQPage', 'mainEntity' => array_map(static fn (array $item): array =>
                ['name' => $item['question'], 'acceptedAnswer' => ['text' => esc_html($item['answer'])]], $model['faq'])];
        }
        return $nodes;
    }

    private function extendedNode(array $node, array $model, WP_Post $post): array
    {
        if (in_array($model['type'], ['Service', 'combined'], true)) {
            foreach (['name', 'description', 'serviceType', 'areaServed'] as $field) {
                if (is_string($node[$field] ?? null) && str_contains($node[$field], '%')) {
                    $node = $this->legacy->resolve([$node], $post)[0];
                    break;
                }
            }
        }
        if (empty($model['extra'])) {
            return $node;
        }
        $extra = $this->legacy->resolve([$model['extra']], $post)[0];
        return SchemaComposition::overlay($node, $extra);
    }

    private function blockCard(array $node): string
    {
        if (LegacySchema::hasType($node, 'Service')) {
            return $this->legacyServiceHtml($node);
        }
        if (LegacySchema::hasType($node, 'FAQPage') && !empty($node['mainEntity'])) {
            return $this->legacyFaqHtml($node['mainEntity']);
        }
        return SchemaBlockCard::render($node);
    }

    private function legacyServiceHtml(array $node): string
    {
        $html = '';
        if (is_string($node['name'] ?? null) && $node['name'] !== '') {
            $html .= '<h3>' . esc_html($node['name']) . '</h3>';
        }
        $image = $node['image'] ?? '';
        $url = Settings::url(is_array($image) ? ($image['url'] ?? $image['contentUrl'] ?? '') : $image);
        if ($url !== '') {
            $html .= '<img loading="lazy" src="' . esc_url($url) . '" alt="">';
        }
        if (is_string($node['description'] ?? null) && $node['description'] !== '') {
            $html .= wpautop(wp_kses_post($node['description']));
        }
        $offers = is_array($node['offers'] ?? null) ? $node['offers'] : [];
        $details = '';
        foreach (['Tipo de serviço' => $node['serviceType'] ?? '', 'Preço' => $offers['price'] ?? '', 'Moeda' => $offers['priceCurrency'] ?? ''] as $label => $value) {
            if ((is_string($value) && $value !== '') || is_int($value) || is_float($value)) {
                $details .= '<dt>' . esc_html($label) . '</dt><dd>' . esc_html((string) $value) . '</dd>';
            }
        }
        if ($details !== '') {
            $html .= '<dl>' . $details . '</dl>';
        }
        return $html === '' ? '' : '<section class="csgs-seo-service">' . $html . '</section>';
    }

    private function legacyFaqHtml(mixed $questions): string
    {
        $html = '';
        foreach (is_array($questions) && array_is_list($questions) ? $questions : [$questions] as $question) {
            $name = $question['name'] ?? null;
            $answer = $question['acceptedAnswer']['text'] ?? null;
            if (is_string($name) && is_string($answer)) {
                $html .= '<dt>' . esc_html($name) . '</dt><dd>' . wp_kses_post($answer) . '</dd>';
            }
        }
        return $html === '' ? '' : '<dl class="csgs-seo-faq">' . $html . '</dl>';
    }

    public function detectDocumentSchema(string $html): string
    {
        // The completed document also contains HTML returned by Elementor's widget cache.
        if (!$this->post || get_the_ID() !== $this->post->ID) {
            return $html;
        }
        if (!$this->faqRendered && str_contains($html, 'data-csgs-seo-faq=')) {
            $items = $this->questions($this->post);
            $this->faqRendered = $items !== [] && str_contains($html, $this->faqMarker($items));
        }
        if (!str_contains($html, 'application/ld+json')) {
            return $html;
        }
        preg_match_all('~<script\b[^>]*\btype\s*=\s*[\x22\x27]application/ld\+json[\x22\x27][^>]*>(.*?)</script\s*>~is', $html, $matches);
        foreach ($matches[1] ?? [] as $json) {
            $data = json_decode($json, true, 24);
            if (!is_array($data)) {
                continue;
            }
            foreach (is_array($data['@graph'] ?? null) ? $data['@graph'] : [$data] as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (LegacySchema::hasType($node, 'FAQPage') && !empty($node['mainEntity'])) {
                    $this->documentFaq = true;
                }
                if (LegacySchema::hasType($node, 'ItemList') && !empty($node['itemListElement'])) {
                    $this->pageSchema->noteExistingItemList($node['@id'] ?? null);
                }
                if (LegacySchema::hasType($node, 'BreadcrumbList') && !empty($node['itemListElement'])) {
                    $this->pageSchema->noteDocumentBreadcrumb($node['@id'] ?? null);
                }
            }
        }
        return $html;
    }

    private function faqMarker(array $items): string
    {
        return 'data-csgs-seo-faq="' . hash('sha256', serialize($items)) . '"';
    }

    private function printGraph(array $entity, string $collection, array $archives, array $placements): void
    {
        $this->printNodes($this->buildGraph($entity, $collection, $archives, $placements));
    }

    private function printNodes(array $nodes): void
    {
        if (!$nodes) {
            return;
        }
        $json = wp_json_encode(['@context' => 'https://schema.org', '@graph' => $nodes], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if ($json !== false) {
            printf("\n<script type=\"application/ld+json\" id=\"csgs-seo-schema\">%s</script>\n", $json);
        }
    }

    public function preview(int $id, array $model, WP_Post $target, ?array $pageDraft = null): array
    {
        global $wp_query, $post;
        $previousQuery = $wp_query;
        $previousPost = $post;
        $entity = $this->entity();
        $this->catalog();
        $this->catalog[$id] = $model;
        ksort($this->catalog, SORT_NUMERIC);
        $this->modelsByPost = $this->resolvedLegacy = [];
        try {
            $wp_query = new \WP_Query(['p' => $target->ID, 'post_type' => $target->post_type, 'post_status' => 'publish',
                'no_found_rows' => true, 'ignore_sticky_posts' => true]);
            $post = $this->post = $target;
            $this->pageSchema->prepare($target, $entity['breadcrumb_home'] ?? '');
            if ($pageDraft !== null) {
                $matches = array_filter($this->matching($target), static fn ($key) => $key > 0, ARRAY_FILTER_USE_KEY);
                $this->modelsByPost[$target->ID] = $pageDraft['local_models']
                    + array_diff_key($matches, array_flip($pageDraft['removed_models']));
            }
            $applies = isset($this->matching($target)[$id]);
            $placements = $this->legacyPlacementModels($target);
            $inserting = in_array($id, array_column($placements, 1), true);
            if (!$applies && empty($model['insertions'])) {
                $this->referenced[$id] = $model;
            }
            $this->faqRendered = has_shortcode($target->post_content, 'csgs_seo_faq');
            $missingFaq = in_array($model['type'], ['FAQPage', 'combined'], true) && !$this->faqRendered;
            if (!$applies && empty($model['insertions']) && !$missingFaq) {
                $this->modelsByPost[$target->ID][$id] = $model;
            }
            $this->blocks->toc->render($this->previewBlocks(parse_blocks($target->post_content)));
            $nodes = $this->buildGraph($entity, '', [], $placements);
            $warnings = [];
            if ($missingFaq && !has_block('csgs-seo/schema', $target)) {
                $warnings[] = 'O FAQ exige perguntas visíveis. Insira [csgs_seo_faq] ou uma ficha de Schema no conteúdo.';
            }
            if (in_array($model['type'], SchemaPresets::ARTICLES, true)
                && !in_array($this->previewId($target, $id), array_column($nodes, '@id'), true)) {
                $warnings[] = 'Outro artigo tem prioridade. Confira a entidade principal selecionada no conteúdo.';
            }
            return ['graph' => ['@context' => 'https://schema.org', '@graph' => $nodes],
                'applies' => $applies, 'inserting' => $inserting, 'warnings' => $warnings,
                'enabled' => !empty($entity['enabled']) && $model['enabled'] && $this->settings->get()['enabled'] && !Settings::rankMathActive()];
        } finally {
            $wp_query = $previousQuery;
            $post = $previousPost;
        }
    }

    private function previewId(WP_Post $post, int $id): string
    {
        $canonical = $this->metadata->resolve($post)['canonical'] ?? '';
        return (($canonical && !$this->metadata->canonicalOmitted()) ? $canonical : get_permalink($post)) . '#schema-' . $id;
    }

    private function previewBlocks(array $blocks): string
    {
        $html = '';
        foreach ($blocks as $block) {
            if (in_array($block['blockName'], ['csgs-seo/faq', 'csgs-seo/howto', 'csgs-seo/schema', 'csgs-seo/table-of-contents'], true)) {
                $html .= render_block($block);
            } elseif (!empty($block['innerBlocks'])) {
                $html .= $this->previewBlocks($block['innerBlocks']);
            } else {
                $html .= $block['innerHTML'] ?? '';
            }
        }
        return $html;
    }

    private function buildGraph(array $entity, string $collection, array $archives, array $placements): array
    {
        $home = home_url('/');
        $pageUrl = $this->post ? get_permalink($this->post) : $home;
        $singular = $this->post && is_singular();
        $seo = $singular ? $this->metadata->resolve($this->post) : [];
        if (!empty($seo['canonical']) && !$this->metadata->canonicalOmitted()) {
            $pageUrl = $seo['canonical'];
        }
        if (!$pageUrl) {
            return [];
        }
        if ($collection !== '') {
            $pageUrl = $collection;
        } elseif (is_paged()) {
            $pageUrl = get_pagenum_link((int) get_query_var('paged'), false);
        }
        $websiteId = $home . '#website';
        $multiple = LocalLocations::multiple($entity);
        $local = self::publishesLocalBusiness($entity);
        $entityId = $home . ($local || $multiple ? '#organization' : '#publisher');
        $pageId = $pageUrl . '#webpage';
        $blockNodes = $singular ? $this->blocks->nodes($pageUrl, $pageId) : [];
        $role = $singular && is_singular('page') ? $this->pageRole($entity, $this->post->ID) : '';
        $models = $this->post && !is_paged() && !$collection ? $this->matching($this->post) + $this->referenced : [];
        $mode = $singular ? ($this->settings->post($this->post->ID)['schema_default']
            ?? $this->settings->get()['types'][$this->post->post_type]['schema_default'] ?? '') : '';
        // Service is an editor suggestion until the author saves a model.
        if ($mode === 'Service') {
            $mode = 'off';
        }
        if ($mode === 'off' && !$models && !$blockNodes && !$placements && $role === '' && !is_front_page()
            && !array_filter($this->pageSchema->settings($this->post->ID))) {
            return $this->pageSchema->breadcrumbNodes($pageUrl);
        }
        $siteName = ($entity['site_name'] ?? '') ?: get_bloginfo('name');
        $website = ['@type' => 'WebSite', '@id' => $websiteId, 'url' => home_url(), 'name' => $siteName,
            'publisher' => ['@id' => $entityId], 'inLanguage' => get_bloginfo('language')];
        if (!empty($entity['alternate'])) {
            $website['alternateName'] = $entity['alternate'];
        }
        if (is_front_page() && !is_paged() && !empty($this->settings->titles()['listings']['search']['collection'])) {
            $website['potentialAction'] = [
                '@type' => 'SearchAction',
                'target' => home_url('/?s={search_term_string}'),
                'query-input' => 'required name=search_term_string',
            ];
        }
        $publisher = $this->publisher($entity, $entityId, $siteName);
        if ($multiple) {
            $publisher['@type'] = 'Organization';
            unset($publisher['address'], $publisher['telephone'], $publisher['email']);
        }
        $place = $local ? $this->localBusiness($publisher, $entity, $home) : [];
        $name = $this->post ? get_the_title($this->post) : $siteName;
        if (!$singular) {
            $name = wp_get_document_title() ?: $name;
            if ($local) {
                $publisher['@type'] = 'LocalBusiness';
            }
        }
        $type = match (true) {
            is_search() => 'SearchResultsPage',
            is_author() => 'ProfilePage',
            $collection !== '' => 'CollectionPage',
            default => 'WebPage',
        };
        $page = ['@type' => $type, '@id' => $pageId, 'url' => $pageUrl,
            'name' => wp_strip_all_tags(wp_specialchars_decode(($seo['title'] ?? '') ?: $name, ENT_QUOTES)),
            'isPartOf' => ['@id' => $websiteId], 'inLanguage' => get_bloginfo('language')];
        if (is_front_page()) {
            $page['about'] = ['@id' => $entityId];
        }
        if ($singular) {
            foreach (['datePublished' => 'date', 'dateModified' => 'modified'] as $property => $field) {
                if ($date = get_post_datetime($this->post, $field)) {
                    $page[$property] = $date->format(DATE_W3C);
                }
            }
        }
        $this->linkEntityPages($entity, $role, $page, $publisher);
        $nodes = $place ? [$website, $place, $publisher] : [$website, $publisher];
        $insertions = [];
        $author = is_author() ? get_queried_object() : null;
        if ($author instanceof \WP_User) {
            $profile = $this->authorNode($author, $page, $entityId, $publisher['@type']);
            $profile['mainEntityOfPage'] = ['@id' => $pageId];
            $page['mainEntity'] = ['@id' => $profile['@id']];
            $nodes[] = $profile;
        }
        $primaryId = '';
        if ($this->post && !is_paged() && !$collection) {
            $primary = $this->pageSchema->settings($this->post->ID)['primary_model'] ?? 0;
            $primaryModel = $models[$primary] ?? null;
            if ($primaryModel && empty($primaryModel['insert'])) {
                $primaryId = match ($primaryModel['type']) {
                    'Service', 'combined' => $pageUrl . '#service-' . $primary,
                    'custom_graph', 'legacy_graph' => $this->primaryGraphId($primary, $primaryModel, $pageUrl),
                    'FAQPage' => '',
                    default => $pageUrl . '#schema-' . $primary,
                };
            }
            [$legacy, $articleTemplates] = $this->legacyNodes($models, $this->post, $pageUrl);
            $custom = $this->customNodes($models, $this->post, $page, $insertions);
            $articles = array_filter(array_merge($legacy, $custom), [self::class, 'isArticle']);
            $article = in_array($primaryModel['type'] ?? '', SchemaPresets::ARTICLES, true)
                ? $primary : ($articles ? null : $this->articleModel($models, $this->post->ID));
            foreach ($models as $id => $model) {
                $type = $model['type'];
                if (isset(SchemaPresets::LABELS[$type]) && $type !== 'custom_graph') {
                    if (!in_array($type, SchemaPresets::ARTICLES, true) || $id === $article) {
                        $node = SchemaPresets::node($type, $model['preset'] ?? [], $this->post, $page, $entityId, $id);
                        $node = $this->extendedNode($node, $model, $this->post);
                        if (self::isArticle($node)) {
                            $this->connectArticle($node, $page, $entityId, $publisher['@type'], $nodes);
                        }
                        if ($type === 'HowTo') {
                            foreach ($blockNodes as $index => $blockNode) {
                                if ($blockNode['@type'] === 'HowTo' && $blockNode['name'] === $node['name']
                                    && $this->howToText($blockNode['step']) === $this->howToText($node['step'] ?? [])) {
                                    $node['step'] = $blockNode['step'];
                                    $node += $blockNode;
                                    unset($blockNodes[$index]);
                                }
                            }
                        }
                        $nodes[] = $node;
                    }
                    continue;
                }
                if (!in_array($model['type'], ['Service', 'combined'], true)) {
                    continue;
                }
                $nodes[] = $this->extendedNode(array_filter([
                    '@type' => 'Service', '@id' => $pageUrl . '#service-' . $id,
                    'name' => $model['name'] ?: $page['name'], 'description' => $model['description'],
                    'serviceType' => $model['service_type'], 'areaServed' => $model['area'],
                    'provider' => ['@id' => $entityId], 'mainEntityOfPage' => ['@id' => $pageId],
                ]), $model, $this->post);
            }
            if ($this->faqRendered && !$this->documentFaq && !array_filter(array_merge($legacy, $custom), static fn (array $node): bool => LegacySchema::hasType($node, 'FAQPage'))) {
                $questions = array_map(static fn (array $item): array => [
                    '@type' => 'Question', 'name' => $item['question'],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['answer']],
                ] + array_intersect_key($item, ['url' => true, 'image' => true]), $this->questions($this->post));
                $faqTitle = $this->faqModelTitle($this->post);
                if ($questions && ($primaryId !== '' || $this->pageSchema->separateFaq() || $faqTitle !== '')) {
                    $nodes[] = [
                        '@type' => 'FAQPage', '@id' => $pageUrl . '#faq', 'url' => $pageUrl . '#faq',
                        'name' => $this->pageSchema->faqName($faqTitle ?: $page['name']),
                        'isPartOf' => ['@id' => $pageId], 'about' => ['@id' => $entityId],
                        'inLanguage' => get_bloginfo('language'), 'mainEntity' => $questions,
                    ];
                } elseif ($questions) {
                    $page['@type'] = [$page['@type'], 'FAQPage'];
                    $page['mainEntity'] = $questions;
                }
            }
            $pageNodes = $this->pageSchema->graph($page, $entityId);
            if ($singular && $role === '' && !$articles && $article === null && in_array($mode, SchemaPresets::ARTICLES, true)) {
                $node = SchemaPresets::node($mode, array_filter(['description' => $seo['description'] ?? '']), $this->post, $page, $entityId, 0);
                $node['@id'] = $pageUrl . '#richSnippet';
                $node += array_filter([
                    'keywords' => $this->settings->post($this->post->ID)['focus_keyword'] ?? '',
                ]);
                $this->connectArticle($node, $page, $entityId, $publisher['@type'], $nodes);
                $nodes[] = $node;
            }
            foreach ($legacy as $index => &$node) {
                if (!isset($articleTemplates[$index]) && self::isArticle($node)) {
                    $this->connectArticle($node, $page, $entityId, $publisher['@type'], $nodes);
                }
            }
            unset($node);
            if ($primaryId === '') {
                $this->connectLegacyFaq($legacy, $page);
            }
            $nodes = array_merge($nodes, $pageNodes, $legacy, $custom);
        }
        if ($archives) {
            $nodes = array_merge($nodes, $this->customNodes($archives, null, $page, $insertions));
        }
        if ($role !== '' && in_array('WebPage', (array) $page['@type'], true)) {
            $types = array_map(static fn (string $type): string => $type === 'WebPage' ? $role : $type, (array) $page['@type']);
            $page['@type'] = count($types) === 1 ? $types[0] : $types;
        }
        if ($multiple && $this->post && !is_paged() && is_singular('page')
            && ($units = $this->locations->publicUnits($this->post))) {
            $id = array_key_first($units);
            $unit = $units[$id];
            $unitId = $home . '#location-' . $id;
            $unitPlaceId = $unitId . '-place';
            $address = $unit['address'] ? ['@type' => 'PostalAddress'] + $unit['address'] : [];
            $geo = $unit['coordinates'] ? ['@type' => 'GeoCoordinates'] + $unit['coordinates'] : [];
            $nodes[] = array_filter([
                '@type' => 'LocalBusiness', '@id' => $unitId, 'url' => $unit['url'], 'name' => $unit['name'],
                'description' => $unit['description'], 'telephone' => $unit['telephone'], 'email' => $unit['email'],
                'openingHours' => self::groupOpeningHours($unit['opening_hours']), 'parentOrganization' => ['@id' => $entityId],
                'location' => ['@id' => $unitPlaceId], 'mainEntityOfPage' => ['@id' => $pageId],
                'address' => $address, 'geo' => $geo, 'hasMap' => $unit['has_map'],
            ]);
            $nodes[] = array_filter([
                '@type' => 'Place', '@id' => $unitPlaceId, 'hasMap' => $unit['has_map'],
                'address' => $address, 'geo' => $geo,
            ]);
            $page['about'] = isset($page['about']) ? [$page['about'], ['@id' => $unitId]] : ['@id' => $unitId];
        }
        $nodes = array_merge($nodes, $this->pageSchema->breadcrumbNodes($pageUrl, $nodes, $page));
        $nodes[] = $page;
        foreach ($blockNodes as $blockNode) {
            if (LegacySchema::hasType($blockNode, 'FAQPage')) {
                if ($singular && ($title = $this->faqModelTitle($this->post)) !== '') {
                    $blockNode['name'] = $this->pageSchema->faqName($title);
                }
                if ($this->documentFaq || $this->mergeBlockFaq($nodes, $blockNode['mainEntity'])) {
                    continue;
                }
            }
            $nodes[] = $blockNode;
        }
        $authorId = '';
        foreach ($placements as [$type, $id, $model, $property]) {
            $graph = $model['graph'] ?? $model['preset']['graph'] ?? [];
            if ($singular && !$graph) {
                $children = $this->blockModelNodes($id, $model, $this->post, $page);
                foreach ($children as &$child) {
                    unset($child['@id'], $child['mainEntityOfPage']);
                    if (LegacySchema::hasType($child, 'FAQPage')) {
                        foreach ($child['mainEntity'] as &$question) {
                            $question['@type'] = 'Question';
                            $question['acceptedAnswer']['@type'] = 'Answer';
                        }
                        unset($question);
                    }
                }
                unset($child);
            } else {
                $children = $singular ? $this->legacy->resolve($graph, $this->post) : $this->legacy->resolveArchive($graph, $page);
            }
            if ($children) {
                $insertions[] = [['type' => $type, 'merge' => $property === '', 'property' => $property, 'placement' => true], $children];
            }
            if ($type === 'ProfilePage' && $authorId === '' && $this->post && ($user = get_userdata((int) $this->post->post_author))) {
                $author = $this->authorNode($user, $page, $entityId, $publisher['@type']);
                $authorId = $author['@id'];
                if (!in_array($authorId, array_column($nodes, '@id'), true)) {
                    $nodes[] = $author;
                }
            }
        }
        if ($singular && !is_paged() && $mode!=='off') {
            $nodes = VideoCatalog::graph($this->post,$nodes);
        }
        $nodes = $this->uniqueNodes($nodes);
        SchemaComposition::insert($nodes, $insertions, $pageId, $authorId);
        if (($singular && !is_paged() && $mode!=='off') || $collection!=='') {
            $nodes=Commerce::graph($nodes,$singular?$this->post:null,$pageId,$entityId,$seo['description']??'');
        }
        if ($primaryId !== '') {
            SchemaComposition::primary($nodes, $primaryId, $pageId);
        }
        if ($singular) {
            SchemaLinkRelations::apply($nodes, $pageId, $this->post->post_content, (string) get_permalink($this->post));
        }
        $anchors = [];
        foreach ($this->cardAnchors as $id => $fragment) {
            $anchors[$pageUrl . '#schema-' . $id] = $fragment;
        }
        $nodes = SchemaComposition::carousel($nodes, $pageUrl, $anchors);
        return apply_filters('csgs_seo/json_ld', $nodes, $this->post);
    }

    private function mergeBlockFaq(array &$nodes, array $questions): bool
    {
        foreach ($nodes as &$node) {
            if (!LegacySchema::hasType($node, 'FAQPage')) {
                continue;
            }
            $seen = [];
            $current = (array) ($node['mainEntity'] ?? []);
            foreach ([...(array_is_list($current) ? $current : [$current]), ...$questions] as $question) {
                if (!is_array($question)) {
                    $seen[hash('sha256', serialize($question))] = $question;
                    continue;
                }
                $label = $question['name'] ?? null;
                $answer = $question['acceptedAnswer']['text'] ?? null;
                if (is_string($label) && is_string($answer)) {
                    $key = hash('sha256', serialize(array_map(static fn (string $text): string =>
                        trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8')), [$label, $answer])));
                } else {
                    $key = hash('sha256', serialize($question));
                }
                $seen[$key] = isset($seen[$key]) ? $seen[$key] + $question : $question;
            }
            $node['mainEntity'] = array_values($seen);
            return true;
        }
        return false;
    }

    private function howToText(mixed $steps): array
    {
        return array_map(static function (mixed $step): string {
            $text = is_array($step) ? ($step['text'] ?? $step['itemListElement'][0]['text'] ?? '') : $step;
            return is_string($text) ? trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8')) : '';
        }, (array) $steps);
    }

    private function pageRole(array $entity, int $id): string
    {
        return match ($id) {
            (int) ($entity['about'] ?? 0) => 'AboutPage',
            (int) ($entity['contact'] ?? 0) => 'ContactPage',
            default => '',
        };
    }

    private function linkEntityPages(array $entity, string $role, array &$page, array &$publisher): void
    {
        $mode = $entity['page_relationships'] ?? 'sitewide';
        if ($mode !== 'sitewide' && ($mode !== 'dedicated' || $role !== 'AboutPage')) {
            return;
        }
        foreach (['about', 'contact'] as $setting) {
            $reference = !empty($entity[$setting]) ? get_post((int) $entity[$setting]) : null;
            if (!$reference instanceof WP_Post || $reference->post_type !== 'page' || !$this->isPublic($reference)) {
                continue;
            }
            if ($setting === 'about') {
                $page['about'] = ['@id' => $publisher['@id']];
                $publisher['subjectOf'] = ['@type' => 'WebPage', '@id' => $role === 'AboutPage' ? $page['@id'] : get_permalink($reference) . '#webpage'];
            } elseif ($role !== 'ContactPage') {
                $page['significantLink'] = get_permalink($reference);
            }
        }
    }

    private function connectArticle(array &$node, array $page, string $publisherId, string|array $publisherType, array &$nodes): void
    {
        $primary = $page['primaryImageOfPage'] ?? null;
        $image = $node['image'] ?? '';
        if ($primary && ($image === '' || $image === $primary['@id'] || $image === ['@type' => 'ImageObject'])) {
            $node['image'] = $primary;
        }
        $node += array_filter([
            'name' => $node['headline'] ?? '',
            'publisher' => ['@id' => $publisherId],
            'isPartOf' => ['@id' => $page['@id']],
            'inLanguage' => $page['inLanguage'],
            'articleSection' => $this->settings->primaryTaxonomyTerms($this->post, $this->settings->titles()),
        ]);
        $author = $node['author'] ?? null;
        if (!is_array($author) || isset($author['@id']) || !isset($author['name']) || !$this->post) {
            return;
        }
        $user = get_userdata((int) $this->post->post_author);
        if (!$user || $user->display_name !== $author['name']
            || (!empty($author['@type']) && !LegacySchema::hasType($author, 'Person'))) {
            return;
        }
        $profile = $this->authorNode($user, $page, $publisherId, $publisherType);
        $nodes[] = $author + $profile;
        $node['author'] = ['@id' => $profile['@id'], 'name' => $author['name']];
    }

    private function authorNode(\WP_User $user, array $page, string $publisherId, string|array $publisherType): array
    {
        $titles = $this->settings->titles();
        $url = $titles['disable_author'] || $titles['schema_author_local_ids'] ? '' : get_author_posts_url($user->ID);
        $website = Settings::url($user->user_url);
        $photo = $this->settings->archive($user)['schema_author_image'] ?? '';
        if ($photo === '' && $titles['schema_author_wp_avatar'] && get_option('show_avatars')) {
            $photo = Settings::url(get_avatar_url($user->ID));
        }
        return array_filter([
            '@type' => 'Person',
            '@id' => $url ?: $page['url'] . '#author',
            'name' => $user->display_name,
            'description' => wp_strip_all_tags($user->description, true),
            'url' => $url,
            'image' => $photo !== '' ? ['@type' => 'ImageObject', '@id' => $photo, 'url' => $photo,
                'caption' => $user->display_name, 'inLanguage' => $page['inLanguage']] : [],
            'sameAs' => $website !== '' ? [$website] : [],
            'worksFor' => in_array('Person', (array) $publisherType, true) ? [] : ['@id' => $publisherId],
        ]);
    }

    private function publisher(array $entity, string $id, string $siteName): array
    {
        $type = $entity['type'] ?? 'Organization';
        $publisher = array_filter([
            '@type' => $type, '@id' => $id, 'name' => ($entity['name'] ?? '') ?: $siteName, 'url' => ($entity['url'] ?? '') ?: home_url(),
            'description' => $entity['description'] ?? '', 'telephone' => $entity['telephone'] ?? '',
            'email' => $entity['email'] ?? '', 'sameAs' => $entity['same_as'] ?? [],
        ]);
        if (!empty($entity['logo'])) {
            $publisher[$type === 'Person' ? 'image' : 'logo'] = array_filter([
                '@type' => 'ImageObject', 'url' => $entity['logo'],
                'width' => $entity['logo_width'] ?? 0, 'height' => $entity['logo_height'] ?? 0,
            ]);
        }
        $address = self::address($entity);
        if ($address !== []) {
            $publisher['address'] = ['@type' => 'PostalAddress'] + $address;
        }
        return $publisher;
    }

    private function localBusiness(array &$publisher, array $entity, string $home): array
    {
        $publisher['@type'] = ['LocalBusiness', 'Organization'];
        $publisher += array_filter([
            'legalName' => $entity['legal_name'] ?? '',
            'vatID' => $entity['vat_id'] ?? '',
            'openingHours' => self::groupOpeningHours($entity['opening_hours'] ?? []),
        ]);
        if (!empty($entity['logo'])) {
            $id = $home . '#logo';
            $publisher['logo'] = array_filter([
                '@type' => 'ImageObject', '@id' => $id, 'url' => $entity['logo'], 'contentUrl' => $entity['logo'],
                'caption' => ($entity['logo_caption'] ?? '') ?: $publisher['name'],
                'inLanguage' => get_bloginfo('language'), 'width' => $entity['logo_width'] ?? 0,
                'height' => $entity['logo_height'] ?? 0,
            ]);
            $publisher['image'] = ['@id' => $id];
        }
        $place = array_filter(['address' => $publisher['address'] ?? [], 'hasMap' => $entity['has_map'] ?? '']);
        if ($coordinates = self::coordinates($entity)) {
            $place['geo'] = ['@type' => 'GeoCoordinates'] + $coordinates;
            $place['hasMap'] ??= 'https://www.google.com/maps/search/?api=1&query=' . implode(',', $coordinates);
        }
        if ($place === []) {
            return [];
        }
        $id = $home . '#place';
        $publisher['location'] = ['@id' => $id];
        return ['@type' => 'Place', '@id' => $id] + $place;
    }

    private static function publishesLocalBusiness(array $entity): bool
    {
        return !empty($entity['enabled']) && ($entity['type'] ?? '') === 'LocalBusiness' && !empty($entity['local_graph'])
            && !LocalLocations::multiple($entity);
    }

    private static function groupOpeningHours(array $hours): array
    {
        $schedule = [];
        foreach ($hours as $hour) {
            if (is_string($hour) && preg_match('/^((?:Mo|Tu|We|Th|Fr|Sa|Su)(?:,(?:Mo|Tu|We|Th|Fr|Sa|Su))*) (\d\d:\d\d-\d\d:\d\d)$/D', $hour, $parts)) {
                $schedule[$parts[2]] = ($schedule[$parts[2]] ?? []) + array_fill_keys(explode(',', $parts[1]), true);
            } else {
                $schedule[] = $hour;
            }
        }
        $result = [];
        foreach ($schedule as $period => $days) {
            $result[] = is_array($days) ? implode(',', array_keys($days)) . ' ' . $period : $days;
        }
        return $result;
    }

    public static function publicLocation(array $entity): array
    {
        $address = self::address($entity);
        $coordinates = self::coordinates($entity);
        if (!self::publishesLocalBusiness($entity) || (!$address && !$coordinates)) {
            return [];
        }
        return [
            'name' => ($entity['name'] ?? '') ?: (($entity['site_name'] ?? '') ?: get_bloginfo('name')),
            'url' => Settings::url($entity['url'] ?? '') ?: home_url('/'),
            'address' => implode(', ', $address),
            'telephone' => $entity['telephone'] ?? '',
            'description' => $entity['description'] ?? '',
            'coordinates' => $coordinates,
        ];
    }

    public static function address(array $entity): array
    {
        return array_filter([
            'streetAddress' => $entity['street'] ?? '', 'addressLocality' => $entity['city'] ?? '',
            'addressRegion' => $entity['region'] ?? '', 'postalCode' => $entity['postal'] ?? '',
            'addressCountry' => $entity['country'] ?? '',
        ], static fn (mixed $field): bool => is_string($field) && $field !== '');
    }

    public static function coordinates(array $entity): array
    {
        $latitude = self::coordinate($entity['latitude'] ?? null, 90);
        $longitude = self::coordinate($entity['longitude'] ?? null, 180);
        return $latitude === null || $longitude === null ? [] : ['latitude' => $latitude, 'longitude' => $longitude];
    }

    public static function coordinate(mixed $value, int $limit): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $coordinate = (float) $value;
        return is_finite($coordinate) && abs($coordinate) <= $limit ? $coordinate : null;
    }

    public function videoNodes(WP_Post $post,string $url): array
    {
        $models = $this->matching($post,true);
        $nodes = [];
        $page = ['name'=>wp_strip_all_tags(get_the_title($post)),'url'=>$url,'@id'=>$url.'#webpage'];
        foreach ($models as $id=>$model) {
            if ($model['type']==='VideoObject') {
                $node = SchemaPresets::node('VideoObject',$model['preset'] ?? [],$post,$page,home_url('/').'#publisher',$id);
                $nodes[] = $this->extendedNode($node,$model,$post);
            } elseif (in_array($model['type'],['legacy_graph','custom_graph'],true)) {
                if ($model['type']==='legacy_graph' && !$this->legacyOwnerPublic($model)) {
                    continue;
                }
                $graph = $model['graph'] ?? $model['preset']['graph'] ?? [];
                foreach ($graph as $index=>$node) {
                    if (is_array($node) && LegacySchema::hasType($node,'VideoObject')) {
                        $nodes[] = $model['type']==='legacy_graph' ? ($this->resolvedLegacy($id,$model,$post)[$index] ?? [])
                            : ($this->legacy->resolve([$node],$post)[0] ?? []);
                    }
                }
            }
        }
        return $nodes;
    }

    public function matching(WP_Post $post, bool $forVideo = false, bool $inheritedOnly = false): array
    {
        if (!$inheritedOnly && isset($this->modelsByPost[$post->ID])) {
            return $this->modelsByPost[$post->ID];
        }
        $matches = [];
        $settings = $this->pageSchema->settings($post->ID);
        $assigned = array_fill_keys($settings['models'] ?? [], true);
        if (!empty($settings['primary_model'])) {
            $assigned[$settings['primary_model']] = true;
        }
        $allowLegacy = $forVideo || is_admin() || !did_action('wp') || is_singular(Settings::types());
        foreach ($this->catalog() as $id => $model) {
            if (!empty($model['archive_context']) && !isset($model['rules'])) {
                continue;
            }
            if ($model['type'] === 'legacy_graph') {
                if ($allowLegacy && (($model['source_kind'] === 'shortcode' && $model['source_owner'] === $post->ID)
                    || LegacySchema::matches($post, $model['rules']))) {
                    $matches[$id] = $model;
                }
                continue;
            }
            if (in_array($post->ID, $model['exclude'], true) || $this->hasTerm($post, $model['exclude_terms'] ?? [])) {
                continue;
            }
            if (isset($model['rules'])) {
                if (LegacySchema::matches($post, $model['rules'])) {
                    $matches[$id] = $model;
                }
                continue;
            }
            $terms = $model['include_terms'] ?? [];
            $scope = in_array($model['scope'], [$post->post_type, 'type:' . $post->post_type], true)
                || ($model['scope'] === 'all' && in_array($post->post_type, Settings::TYPES, true))
                || ($model['scope'] === 'selected' && $terms !== []);
            if (isset($assigned[$id]) || in_array($post->ID, $model['include'], true) || ($scope && (!$terms || $this->hasTerm($post, $terms)))) {
                $matches[$id] = $model;
            }
        }
        if ($inheritedOnly) {
            return $matches;
        }
        $matches = array_diff_key($matches, array_flip($settings['removed_models'] ?? []));
        return $this->modelsByPost[$post->ID] = ($settings['local_models'] ?? [])
            + array_replace(array_intersect_key($assigned, $matches), $matches);
    }

    public function assignableModels(bool $editorCopies = false): array
    {
        return array_filter($this->catalog(), fn (array $model): bool => empty($model['archive_context'])
            && ($model['type'] !== 'legacy_graph' || ($editorCopies && $this->legacyOwnerPublic($model))));
    }

    private function matchingArchives(string $context, mixed $queried): array
    {
        return array_filter($this->catalog(), static function (array $model) use ($context, $queried): bool {
            if ($model['type'] === 'legacy_graph') {
                return $model['source_kind'] === 'template' && LegacySchema::matchesArchive($context, $queried, $model['rules']);
            }
            if ($model['type'] === 'custom_graph' && isset($model['rules'])) {
                return LegacySchema::matchesArchive($context, $queried, $model['rules']);
            }
            if ($model['type'] !== 'custom_graph' || ($model['archive_context'] ?? '') !== $context) {
                return false;
            }
            if (!$queried instanceof \WP_Term) {
                return true;
            }
            $include = $model['include_terms'] ?? [];
            $exclude = $model['exclude_terms'] ?? [];
            return !in_array($queried->term_id, $exclude[$queried->taxonomy] ?? [], true)
                && (!$include || in_array($queried->term_id, $include[$queried->taxonomy] ?? [], true));
        });
    }

    private function catalog(): array
    {
        if ($this->catalog === null) {
            $this->catalog = [];
            foreach (get_posts(['post_type' => self::MODEL, 'post_status' => 'publish', 'numberposts' => -1,
                'orderby' => 'ID', 'order' => 'ASC', 'update_post_term_cache' => false, 'suppress_filters' => false]) as $entry) {
                $model = $this->model($entry->ID);
                if (!empty($model['enabled'])) {
                    $this->catalog[$entry->ID] = $model;
                }
            }
        }
        return $this->catalog;
    }

    private function hasLegacyFaq(array $models): bool
    {
        foreach ($models as $model) {
            foreach ($model['graph'] ?? $model['preset']['graph'] ?? [] as $node) {
                if (LegacySchema::hasType($node, 'FAQPage')) {
                    return true;
                }
            }
        }
        return false;
    }

    private function primaryGraphId(int $id, array $model, string $url): string
    {
        $nodes = $model['type'] === 'legacy_graph' ? $this->resolvedLegacy($id, $model, $this->post)
            : $this->legacy->resolve($model['preset']['graph'] ?? [], $this->post);
        return $nodes[0]['@id'] ?? $url . '#schema-' . $id . '-1';
    }

    private function legacyNodes(array $models, WP_Post $post, string $url): array
    {
        $nodes = [];
        $articleTemplates = [];
        $faqIndex = null;
        foreach ($models as $id => $model) {
            if ($model['type'] !== 'legacy_graph' || !$this->legacyOwnerPublic($model)) {
                continue;
            }
            $record = $id < 0 ? ($model['editor_record'] ?? []) : get_post_meta($id, LegacySchema::META, true);
            foreach ($this->resolvedLegacy($id, $model, $post) as $index => $node) {
                if ($index === 0 && ($this->pageSchema->settings($post->ID)['primary_model'] ?? 0) === $id) {
                    $node['@id'] ??= $url . '#schema-' . $id . '-1';
                }
                if ($index === 0 && ((self::isArticle($node) && !empty($record['primary_article']))
                    || (LegacySchema::hasType($node, 'Service') && !empty($record['primary_service'])))) {
                    $node['mainEntityOfPage'] ??= ['@id' => $url . '#webpage'];
                }
                if (self::isArticle($node) && $model['source_kind'] === 'shortcode') {
                    $source = is_array($record) ? LegacySchema::id($record['meta_id'] ?? null) : null;
                    if ($source) {
                        $node['@id'] ??= $url . '#schema-' . $source;
                    }
                }
                if (!LegacySchema::hasType($node, 'FAQPage')) {
                    if ($model['source_kind'] === 'template' && self::isArticle($node)) {
                        $articleTemplates[count($nodes)] = true;
                        $node += array_filter(['name' => $node['headline'] ?? '']);
                    }
                    $nodes[] = $node;
                    continue;
                }
                if ($this->documentFaq) {
                    $types = array_filter((array) $node['@type'], static fn (string $type): bool => !LegacySchema::hasType(['@type' => $type], 'FAQPage'));
                    if ($types) {
                        $node['@type'] = array_values($types);
                        unset($node['mainEntity']);
                        $nodes[] = $node;
                    }
                    continue;
                }
                // Keep distinct explicit identifiers so other nodes can still reference them.
                if ($faqIndex !== null && empty($node['@id']) && empty($nodes[$faqIndex]['@id'])) {
                    $previous = (array) ($nodes[$faqIndex]['mainEntity'] ?? []);
                    $entity = (array) ($node['mainEntity'] ?? []);
                    $nodes[$faqIndex]['mainEntity'] = array_values(array_unique(array_merge(
                        array_is_list($previous) ? $previous : [$previous], array_is_list($entity) ? $entity : [$entity],
                    ), SORT_REGULAR));
                    continue;
                }
                $faqIndex = count($nodes);
                $nodes[] = $node;
            }
        }
        return [$nodes, $articleTemplates];
    }

    private function connectLegacyFaq(array &$nodes, array &$page): void
    {
        if ($this->pageSchema->separateFaq()) {
            return;
        }
        $article = null;
        $faqs = [];
        foreach ($nodes as $index => $node) {
            if (self::isArticle($node) && ($node['mainEntityOfPage']['@id'] ?? '') === $page['@id']) {
                $article ??= $index;
            }
            if (($node['@type'] ?? '') === 'FAQPage' && empty($node['@id']) && !empty($node['mainEntity'])) {
                $faqs[] = $index;
            }
        }
        foreach ($faqs as $index) {
            if ($article !== null) {
                $previous = $nodes[$article]['subjectOf'] ?? [];
                $subjects = is_array($previous) && array_is_list($previous) ? $previous : [$previous];
                $nodes[$article]['subjectOf'] = [...$subjects, $nodes[$index]];
            } elseif (!isset($page['mainEntity'])) {
                $page['@type'] = array_values(array_unique([...(array) $page['@type'], 'FAQPage']));
                $page['mainEntity'] = $nodes[$index]['mainEntity'];
            } else {
                continue;
            }
            unset($nodes[$index]);
        }
    }

    private function customNodes(array $models, ?WP_Post $post, array $page, array &$insertions): array
    {
        $result = [];
        foreach ($models as $id => $model) {
            if ($model['type'] !== 'custom_graph' && ($post !== null || $model['type'] !== 'legacy_graph')) {
                continue;
            }
            $graph = $model['graph'] ?? $model['preset']['graph'] ?? [];
            $resolved = $post ? $this->legacy->resolve($graph, $post) : $this->legacy->resolveArchive($graph, $page);
            $eligible = [];
            foreach ($resolved as $index => $node) {
                if ($this->documentFaq && LegacySchema::hasType($node, 'FAQPage')) {
                    $remaining = array_values(array_filter((array) $node['@type'], static fn (string $type): bool =>
                        !LegacySchema::hasType(['@type' => $type], 'FAQPage')));
                    if (!$remaining) {
                        continue;
                    }
                    $node['@type'] = $remaining;
                    unset($node['mainEntity']);
                }
                $node['@id'] ??= $page['url'] . '#schema-' . $id . '-' . ($index + 1);
                $eligible[] = $node;
            }
            if (!empty($model['insert']) && $eligible) {
                $insertions[] = [$model['insert'], $eligible];
                continue;
            }
            array_push($result, ...$eligible);
        }
        return $result;
    }

    private static function isArticle(array $node): bool
    {
        foreach (SchemaPresets::ARTICLES as $type) {
            if (LegacySchema::hasType($node, $type)) {
                return true;
            }
        }
        return false;
    }

    private function articleModel(array $models, int $postId): ?int
    {
        $assigned = $this->pageSchema->settings($postId)['models'] ?? [];
        $selected = null;
        $priority = -1;
        foreach ($models as $id => $model) {
            if (!in_array($model['type'], SchemaPresets::ARTICLES, true)) {
                continue;
            }
            $rank = in_array($id, $assigned, true) ? 3 : (in_array($postId, $model['include'], true) ? 2 : ($model['scope'] === 'all' ? 0 : 1));
            if ($rank > $priority) {
                $selected = $id;
                $priority = $rank;
            }
        }
        return $selected;
    }

    private function legacyOwnerPublic(array $model): bool
    {
        if ($model['source_kind'] === 'template') {
            return true;
        }
        $owner = get_post($model['source_owner']);
        return $owner instanceof WP_Post && in_array($owner->post_type, Settings::TYPES, true) && $this->isPublic($owner);
    }

    private function resolvedLegacy(int $id, array $model, WP_Post $page): array
    {
        $context = $model['source_kind'] === 'shortcode' ? get_post($model['source_owner']) : $page;
        if (!$context instanceof WP_Post) {
            return [];
        }
        return $this->resolvedLegacy[$id][$context->ID] ??= $this->legacy->resolve($model['graph'], $context);
    }

    private function uniqueNodes(array $nodes): array
    {
        $indexes = [];
        $result = [];
        foreach ($nodes as $node) {
            $id = $node['@id'] ?? '';
            if (is_string($id) && $id !== '') {
                if (isset($indexes[$id])) {
                    $index = $indexes[$id];
                    $types = array_values(array_unique(array_merge((array) $result[$index]['@type'], (array) $node['@type'])));
                    $result[$index] += $node;
                    $result[$index]['@type'] = count($types) === 1 ? $types[0] : $types;
                    continue;
                }
                $indexes[$id] = count($result);
            }
            $result[] = $node;
        }
        return $result;
    }

    private function faqModelTitle(WP_Post $post): string
    {
        foreach ($this->matching($post) as $model) {
            if ($model['type'] === 'FAQPage' && !empty($model['name']) && !empty($model['faq'])) {
                return $model['name'];
            }
        }
        return '';
    }

    private function questions(WP_Post $post): array
    {
        $items = [];
        foreach ($this->matching($post) as $model) {
            if (in_array($model['type'], ['FAQPage', 'combined'], true)) {
                foreach ($model['faq'] as $item) {
                    $key = strtolower(remove_accents($item['question']));
                    $items[$key] ??= $item;
                }
            }
        }
        return array_values($items);
    }

    private function isPublic(WP_Post $post): bool
    {
        return $post->post_status === 'publish' && $post->post_password === '';
    }

    private function text(mixed $value, bool $multiline = false): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = wp_check_invalid_utf8(substr($value, 0, $multiline ? 5000 : 500), true);
        return $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
    }

    private function lines(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/\R/', substr($value, 0, 20000)) ?: [];
        }
        return is_array($value) ? array_slice($value, 0, 100) : [];
    }

    private function ids(mixed $value): array
    {
        if (is_int($value) && $value > 0) {
            return [$value];
        }
        $parts = is_string($value) ? preg_split('/[\s,]+/', trim(substr($value, 0, 10000))) : $value;
        $ids = array_map('intval', array_filter(is_array($parts) ? $parts : [], static fn ($part): bool => is_string($part) && ctype_digit($part)));
        return array_values(array_unique(array_filter($ids)));
    }

    private function termRules(mixed $input): array
    {
        if ((!is_array($input) && !is_string($input)) || (is_string($input) && strlen($input) > 5000)) {
            throw new \InvalidArgumentException('As condições de termos estão fora do formato ou do limite.');
        }
        $tokens = is_array($input) ? $input : (preg_split('/[\s,]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if (count($tokens) > 100) {
            throw new \InvalidArgumentException('O modelo aceita até 100 condições de termos por campo.');
        }
        $rules = [];
        foreach ($tokens as $token) {
            if (!is_string($token) || strlen($token) > 64) {
                throw new \InvalidArgumentException('A condição de termo está fora do formato.');
            }
            [$taxonomy, $raw] = array_pad(explode(':', $token, 2), 2, '');
            $id = LegacySchema::id($raw);
            if (!$id || !is_taxonomy_viewable($taxonomy) || !(get_term($id, $taxonomy) instanceof \WP_Term)) {
                throw new \InvalidArgumentException('A condição de termo não corresponde a um termo público deste WordPress.');
            }
            if (!in_array($id, $rules[$taxonomy] ?? [], true)) {
                $rules[$taxonomy][] = $id;
            }
        }
        return $rules;
    }

    private function hasTerm(WP_Post $post, array $rules): bool
    {
        foreach ($rules as $taxonomy => $ids) {
            if (has_term($ids, $taxonomy, $post)) {
                return true;
            }
        }
        return false;
    }
}
