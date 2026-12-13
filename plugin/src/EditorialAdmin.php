<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;
use WP_Query;
use WP_Screen;

final class EditorialAdmin
{
    private const PAGE = 'csgs-seo-editorial';
    private const SCORE_ORIGINS = ['calculated' => 'Recalculada', 'historical' => 'Histórica', 'none' => 'Sem nota'];
    private const INDEX = ['index' => 'Index', 'noindex' => 'No Index'];
    private const SCHEMA = ['off' => 'Nenhum', 'Service' => 'Serviço (editor)', 'Article' => 'Artigo', 'BlogPosting' => 'Publicação de blog', 'NewsArticle' => 'Artigo de notícias'];

    private array $notices = [];
    private array $preview = [];
    private string $previewToken = '';
    private string $undoLink = '';

    public function __construct(
        private readonly Settings $settings,
        private readonly Metadata $metadata,
        private readonly SeoScore $score,
        private readonly EditorialChanges $changes,
    ) {
    }

    public function register(): void
    {
        add_action('current_screen', [$this, 'listScreen']);
        // Inline AJAX creates the list table directly and does not set the global screen.
        add_action('wp_ajax_inline-save',function() {
            $id=absint($_POST['post_ID']??0);
            if ($id && current_user_can('edit_post',$id) && ($type=get_post_type($id)) && in_array($type,Settings::types(),true)) {
                $this->listScreen(WP_Screen::get('edit-'.$type));
            }
        },1);
        add_action('admin_menu', function (): void {
            $hook = add_submenu_page('options.php', 'Edição editorial de SEO', '', 'read', self::PAGE, [$this, 'page']);
            if ($hook) {
                add_action('load-' . $hook, [$this, 'process']);
            }
            add_action('admin_enqueue_scripts', static function (string $screen) use ($hook): void {
                if ($hook === $screen) {
                    SeoScore::enqueue();
                    wp_enqueue_script('csgs-seo-editorial', plugins_url('assets/editorial.js', dirname(__DIR__) . '/seo-maxxing.php'),
                        ['csgs-seo-score'], '0.17.8', true);
                }
            });
        });
    }

    public function listScreen(WP_Screen $screen): void
    {
        if ($screen->base !== 'edit' || !in_array($screen->post_type, Settings::types(), true)) {
            return;
        }
        $type = $screen->post_type;
        add_filter('manage_' . $type . '_posts_columns', static fn (array $columns): array => $columns + ['csgs_seo' => 'Detalhes de SEO']);
        add_action('manage_' . $type . '_posts_custom_column', [$this, 'column'], 10, 2);
        foreach (['post_row_actions', 'page_row_actions'] as $hook) {
            add_filter($hook, static function (array $actions, WP_Post $post): array {
                if (EditorialChanges::editable($post->ID)) {
                    $actions['csgs_seo'] = sprintf('<a href="%s">Edição rápida de SEO</a>', esc_url(self::url([$post->ID])));
                }
                return $actions;
            }, 10, 2);
        }
        add_filter('bulk_actions-edit-' . $type, static fn (array $actions): array => $actions + [
            'csgs_seo_edit' => 'Editar SEO em lote', 'csgs_seo_score' => 'Recalcular notas SEO',
        ]);
        add_filter('handle_bulk_actions-edit-' . $type, static function (string $url, string $action, array $ids): string {
            return match ($action) {
                'csgs_seo_edit' => self::url($ids),
                'csgs_seo_score' => add_query_arg('score', '1', self::url($ids)),
                default => $url,
            };
        }, 10, 3);
        add_action('restrict_manage_posts', [$this, 'filters'], 10, 2);
        add_filter('posts_where', [$this, 'where'], 10, 2);
    }

    public function column(string $column, int $id): void
    {
        if ($column !== 'csgs_seo') {
            return;
        }
        $post = get_post($id);
        $fields = $this->settings->post($id);
        $historical = $fields['legacy_score'] ?? null;
        $calculated = get_post_meta($id, SeoScore::CALCULATED, true);
        if (is_array($calculated) && isset($calculated['score'])) {
            printf('<strong>%d/100</strong> %s<br>', $calculated['score'],
                $this->score->isCurrent($post, $calculated) ? 'Recalculada' : 'Recalculada · desatualizada');
        }
        if (is_int($historical)) {
            printf('%d/100 Histórica<br>', $historical);
        } elseif (!is_array($calculated)) {
            echo 'Sem nota<br>';
        }
        $keyword = explode(',', $fields['focus_keyword'] ?? '', 2)[0];
        $effective = $this->settings->postFields($post, $this->settings->get(), $this->settings->titles(), $this->settings->readingPages(), $fields);
        $index = (int) get_option('blog_public') === 0 || $post->post_password !== '' || $post->post_status === 'private'
            ? 'noindex' : ($effective['index'] ?? '');
        $schema = $fields['schema_default'] ?? $this->settings->get()['types'][$post->post_type]['schema_default'] ?? '';
        printf('Palavra-chave: %s<br>Meta robots: %s<br>Schema padrão: %s', esc_html($keyword === '' ? '—' : $keyword),
            esc_html((self::INDEX[$index] ?? 'Padrão do WordPress') . (isset($fields['index']) ? '' : ' (herdado)')),
            esc_html((self::SCHEMA[$schema] ?? 'Automático') . (isset($fields['schema_default']) ? '' : ' (herdado)')));
    }

    public function filters(string $type, string $position): void
    {
        if ($position !== 'top') {
            return;
        }
        self::select('csgs_score', 'Origem da nota SEO', ['' => 'Origem da nota SEO', ...self::SCORE_ORIGINS], self::input($_GET, 'csgs_score'));
        self::select('csgs_index', 'Meta robots no conteúdo', ['' => 'Meta robots no conteúdo', 'inherited' => 'Robots herdado', ...self::INDEX], self::input($_GET, 'csgs_index'));
        self::select('csgs_schema', 'Schema padrão no conteúdo', ['' => 'Schema padrão no conteúdo', 'inherited' => 'Schema herdado', ...self::SCHEMA], self::input($_GET, 'csgs_schema'));
        printf('<label class="screen-reader-text" for="csgs_keyword">Palavra-chave de foco</label><input type="search" id="csgs_keyword" name="csgs_keyword" placeholder="Palavra-chave de foco" value="%s" maxlength="100">', esc_attr(self::input($_GET, 'csgs_keyword')));
    }

    public function where(string $where, WP_Query $query): string
    {
        if (!$query->is_main_query()) {
            return $where;
        }
        $origin = self::input($_GET, 'csgs_score');
        $index = self::input($_GET, 'csgs_index');
        $schema = self::input($_GET, 'csgs_schema');
        $keyword = wp_html_excerpt(self::input($_GET, 'csgs_keyword'), 100);
        if (isset(self::SCORE_ORIGINS[$origin])) {
            $calculated = self::exists(SeoScore::CALCULATED);
            $historical = self::exists(Settings::META, serialize('legacy_score') . 'i:[0-9]+;');
            $where .= match ($origin) {
                'calculated' => " AND $calculated",
                'historical' => " AND NOT $calculated AND $historical",
                'none' => " AND NOT $calculated AND NOT $historical",
            };
        }
        foreach (['index' => [$index, self::INDEX], 'schema_default' => [$schema, self::SCHEMA]] as $field => [$value, $choices]) {
            if ($value === 'inherited') {
                $where .= ' AND NOT ' . self::exists(Settings::META, serialize($field));
            } elseif (isset($choices[$value])) {
                $where .= ' AND ' . self::exists(Settings::META, serialize($field) . serialize($value));
            }
        }
        if ($keyword !== '') {
            $where .= ' AND ' . self::exists(Settings::META, serialize('focus_keyword') . 's:[0-9]+:"(?:[^"]|"[^;])*' . self::literal($keyword));
        }
        return $where;
    }

    private function selection(): array
    {
        $raw = self::input($_GET, 'ids');
        $ids = $raw === '' ? [] : array_values(array_unique(array_filter(array_map('absint', explode(',', $raw)))));
        if ($raw === 'limit' || count($ids) > EditorialChanges::LIMIT) {
            return [[], 0, true];
        }
        $posts = [];
        foreach ($ids as $id) {
            if ($post = EditorialChanges::editable($id)) {
                $posts[$id] = $post;
            }
        }
        return [$posts, count($ids), false];
    }

    public function process(): void
    {
        $operation = self::input($_POST, 'operation');
        $token = self::input($_POST, 'token');
        [$posts, , $overLimit] = $this->selection();
        if ($overLimit) {
            return;
        }
        try {
            if ($operation === 'apply' || $operation === 'undo') {
                check_admin_referer('csgs_seo_' . $operation . '_' . $token);
                $result = EditorialChanges::execute($token, $operation);
                if ($result['expired']) {
                    $this->notices[] = ['O lote expirou ou já foi processado.', 'warning'];
                    return;
                }
                $this->notices[] = [
                    sprintf('%d conteúdo(s) %s.', count($result['completed']), $operation === 'undo' ? 'restaurado(s)' : 'atualizado(s)'),
                    'success',
                ];
                if ($result['rejected']) {
                    $this->notices[] = [sprintf('%d conteúdo(s) ignorado(s) por mudança posterior ou falta de permissão.', count($result['rejected'])), 'warning'];
                }
                if ($operation === 'apply' && $result['completed']) {
                    $undo = EditorialChanges::store('undo', $result['completed']);
                    $this->undoLink = add_query_arg('undo', $undo, self::url(array_keys($posts)));
                }
            } elseif ($operation === 'preview') {
                check_admin_referer('csgs_seo_preview');
                $operations = isset($_POST['operations']) && is_array($_POST['operations']) ? wp_unslash($_POST['operations']) : [];
                $values = isset($_POST['values']) && is_array($_POST['values']) ? wp_unslash($_POST['values']) : [];
                $rows = $this->changes->preview($posts, $operations, $values, self::controls());
                if ($rows) {
                    $this->previewToken = EditorialChanges::store('apply', $rows);
                    $this->preview = $rows;
                } else {
                    $this->notices[] = ['Nenhuma alteração para aplicar.', 'info'];
                }
            }
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            $this->notices[] = [$error->getMessage(), 'error'];
        }
    }

    public function page(): void
    {
        [$posts, $count, $overLimit] = $this->selection();
        $first = reset($posts);
        $list = $first && $first->post_type !== 'post' ? add_query_arg('post_type', $first->post_type, admin_url('edit.php')) : admin_url('edit.php');
        echo '<div class="wrap"><h1>Edição editorial de SEO</h1>';
        printf('<p><a href="%s">Voltar à lista de conteúdos</a></p>', esc_url($list));
        if ($overLimit) {
            self::notice('Selecione até ' . EditorialChanges::LIMIT . ' conteúdos por vez.', 'error');
            echo '</div>';
            return;
        }
        if ($count > count($posts)) {
            self::notice('A seleção inclui conteúdos indisponíveis para a sua conta.', 'warning');
        }
        foreach ($this->notices as [$message, $type]) {
            self::notice($message, $type);
        }
        if ($this->undoLink !== '') {
            printf('<p><a href="%s">Revisar a reversão deste lote</a> (disponível por 24 horas)</p>', esc_url($this->undoLink));
        }
        $undo = self::input($_GET, 'undo');
        if ($undo !== '' && self::input($_POST, 'operation') !== 'undo') {
            $rows = EditorialChanges::readToken($undo, 'undo');
            $rows = array_filter($rows, static fn (int $id): bool => EditorialChanges::editable($id) !== null, ARRAY_FILTER_USE_KEY);
            if ($rows) {
                echo '<h2>Revisar a reversão</h2>';
                $this->diff($rows, true);
                self::confirmation('undo', $undo, 'Restaurar valores anteriores');
            } else {
                self::notice('Não há uma reversão disponível para esta seleção.', 'warning');
            }
        } elseif ($this->preview) {
            echo '<h2>Prévia das alterações</h2>';
            $this->diff($this->preview);
            self::confirmation('apply', $this->previewToken, 'Aplicar alterações');
        }
        if ($posts) {
            $this->scorePanel($posts);
            if (self::input($_GET, 'score') !== '1') {
                $this->editForm($posts);
            }
        }
        echo '</div>';
    }

    private static function controls(): array
    {
        $controls = [
            'title' => ['Título', 'Título exibido nos resultados. Aceita variáveis de modelo.'],
            'description' => ['Descrição', 'Resumo exibido nos resultados. Aceita variáveis de modelo.'],
            'focus_keyword' => ['Palavra-chave de foco', 'Separe os termos por vírgula. O primeiro define a nota principal.'],
            'canonical' => ['URL canônica', 'Endereço absoluto preferido para este conteúdo.'],
            'index' => ['Meta robots', 'Orienta os buscadores sobre a indexação deste conteúdo.', self::INDEX],
            'follow' => ['Links do conteúdo', 'Orienta os buscadores sobre seguir links desta página.', ['follow' => 'Follow', 'nofollow' => 'No Follow']],
            'schema_default' => ['Schema padrão', 'Controla o artigo automático. Os modelos e os nós adicionados no editor de Schema ficam preservados.', self::SCHEMA],
            'max-snippet' => ['Prévia de texto', 'Quantidade máxima de caracteres da prévia. Use -1 para permitir qualquer tamanho.'],
            'max-video-preview' => ['Prévia de vídeo', 'Quantidade máxima de segundos da prévia. Use -1 para permitir qualquer duração.'],
            'max-image-preview' => ['Prévia de imagem', 'Tamanho autorizado para a prévia da imagem.', ['none' => 'Nenhum', 'standard' => 'Padrão', 'large' => 'Grande']],
        ];
        foreach (Settings::ROBOTS as $directive) {
            $controls[$directive] = [$directive, 'Ativa ou desativa esta diretiva. Limpar restaura a herança.', ['1' => 'Ativar', '0' => 'Desativar']];
        }
        return $controls;
    }

    private function editForm(array $posts): void
    {
        $values = count($posts) === 1 ? $this->settings->post(array_key_first($posts)) : [];
        echo '<h2>Editar campos de SEO</h2><p>Escolha uma operação por campo. Limpar remove o valor do conteúdo e restaura a herança.</p><form method="post">';
        wp_nonce_field('csgs_seo_preview');
        echo '<input type="hidden" name="operation" value="preview"><table class="form-table"><tbody>';
        foreach (self::controls() as $field => $control) {
            [$label, $help] = $control;
            $value = self::input($_POST['values'] ?? [], $field);
            if (!isset($_POST['values'][$field])) {
                $value = $values[$field] ?? '';
            }
            $op = self::input($_POST['operations'] ?? [], $field);
            printf('<tr><th scope="row">%s</th><td>', esc_html($label));
            self::select("operations[$field]", 'Operação para ' . $label, ['' => 'Manter', 'set' => 'Definir', 'clear' => 'Limpar'], $op);
            if (isset($control[2])) {
                self::select("values[$field]", $label, ['' => 'Selecione'] + $control[2], $value);
            } elseif ($field === 'description') {
                printf('<textarea class="large-text" rows="2" aria-label="%s" name="values[%s]">%s</textarea>', esc_attr($label), esc_attr($field), esc_textarea($value));
            } else {
                printf('<input class="regular-text" type="text" aria-label="%s" name="values[%s]" value="%s">', esc_attr($label), esc_attr($field), esc_attr($value));
            }
            printf('<p class="description">%s</p></td></tr>', esc_html($help));
        }
        echo '</tbody></table>';
        submit_button('Revisar alterações');
        echo '</form>';
    }

    private function diff(array $rows, bool $undo = false): void
    {
        echo '<table class="widefat striped"><thead><tr><th scope="col">Conteúdo</th><th scope="col">Campo</th><th scope="col">Antes</th><th scope="col">Depois</th></tr></thead><tbody>';
        foreach ($rows as $id => $row) {
            $before = $row[$undo ? 'after' : 'before'];
            $after = $row[$undo ? 'before' : 'after'];
            $title = get_the_title($id);
            foreach (self::controls() as $field => $control) {
                $old = $before[$field] ?? '';
                $new = $after[$field] ?? '';
                if ($old !== $new) {
                    self::diffRow($title, $control[0], $control[2][$old] ?? $old, $control[2][$new] ?? $new);
                }
            }
            $post = get_post($id);
            $oldSeo = $this->metadata->editorial($post, $before ?? []);
            $newSeo = $this->metadata->editorial($post, $after ?? []);
            foreach (['title' => 'Título resolvido', 'description' => 'Descrição resolvida', 'canonical' => 'Canônica resolvida'] as $key => $label) {
                if ($oldSeo[$key] !== $newSeo[$key]) {
                    self::diffRow($title, $label, $oldSeo[$key], $newSeo[$key]);
                }
            }
        }
        echo '</tbody></table>';
    }

    private static function diffRow(string $title, string $field, string $old, string $new): void
    {
        printf('<tr><td>%s</td><th scope="row">%s</th><td>%s</td><td>%s</td></tr>', esc_html($title), esc_html($field),
            esc_html($old === '' ? '—' : $old), esc_html($new === '' ? '—' : $new));
    }

    private function scorePanel(array $posts): void
    {
        printf('<section data-editorial-score data-endpoint="%s"><h2>Notas SEO dos conteúdos selecionados</h2>', esc_url(admin_url('admin-ajax.php')));
        echo '<p>O recálculo usa o conteúdo salvo e a primeira palavra-chave de foco. A nota importada continua disponível.</p><ol>';
        foreach ($posts as $post) {
            $historical = $this->settings->post($post->ID)['legacy_score'] ?? null;
            printf('<li data-id="%d" data-nonce="%s">%s%s <span data-item-score></span></li>', $post->ID,
                esc_attr(wp_create_nonce('csgs_seo_score_' . $post->ID)), esc_html(get_the_title($post)),
                is_int($historical) ? esc_html(sprintf(' · Histórica %d/100', $historical)) : '');
        }
        echo '</ol><p><button type="button" class="button" data-editorial-run>Recalcular notas SEO</button> <span role="status"></span></p></section>';
    }

    private static function confirmation(string $operation, string $token, string $label): void
    {
        printf('<form method="post"><input type="hidden" name="operation" value="%s"><input type="hidden" name="token" value="%s">', esc_attr($operation), esc_attr($token));
        wp_nonce_field('csgs_seo_' . $operation . '_' . $token);
        submit_button($label);
        echo '</form>';
    }

    private static function notice(string $message, string $type): void
    {
        printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($type), esc_html($message));
    }

    private static function exists(string $key, string $pattern = ''): string
    {
        global $wpdb;
        $sql = $wpdb->prepare("EXISTS (SELECT 1 FROM %i csgs_meta WHERE csgs_meta.post_id = {$wpdb->posts}.ID AND csgs_meta.meta_key = %s", $wpdb->postmeta, $key);
        if ($pattern !== '') {
            $sql .= $wpdb->prepare(' AND csgs_meta.meta_value REGEXP %s', $pattern);
        }
        return $sql . ')';
    }

    private static function literal(string $text): string
    {
        return addcslashes($text, '\\.^$|()[]{}*+?');
    }

    private static function url(array $ids): string
    {
        return add_query_arg(['page' => self::PAGE, 'ids' => count($ids) > EditorialChanges::LIMIT ? 'limit' : implode(',', $ids)], admin_url('admin.php'));
    }

    private static function input(mixed $source, string $name): string
    {
        return is_array($source) && is_string($source[$name] ?? null) ? sanitize_text_field(substr(wp_unslash($source[$name]), 0, 8192)) : '';
    }

    private static function select(string $name, string $label, array $options, string $value = ''): void
    {
        printf('<label class="screen-reader-text" for="%s">%s</label><select id="%s" name="%s">',
            esc_attr($name), esc_html($label), esc_attr($name), esc_attr($name));
        foreach ($options as $option => $description) {
            printf('<option value="%s" %s>%s</option>', esc_attr($option), selected($option, $value, false), esc_html($description));
        }
        echo '</select> ';
    }
}
