<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;
use WP_Post;

final class BlockMigrationAdmin
{
    private const PAGE = 'csgs-seo-block-migration';
    private const BACKUP = '_csgs_seo_block_migration';
    private const PREVIEW = 'csgs_seo_block_preview_';

    private array $preview = [];
    private string $message = '';
    private bool $failed = false;
    private int $postId = 0;

    public function __construct(private readonly LegacyBlockConverter $converter)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 12);
    }

    public function menu(): void
    {
        $hook = add_submenu_page('csgs-seo', 'Migração de blocos', 'Migração de blocos', 'seo_maxxing_blocks', self::PAGE, [$this, 'page']);
        if ($hook) {
            add_action('load-' . $hook, [$this, 'process']);
        }
    }

    public function process(): void
    {
        if (!current_user_can('seo_maxxing_blocks')) {
            wp_die('Você não tem permissão para migrar blocos.', '', ['response' => 403]);
        }
        $this->postId = LegacySchema::id($_REQUEST['post_id'] ?? null) ?: 0;
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->message = match ($_GET['result'] ?? '') {
                'applied' => 'Conversão aplicada.',
                'undo' => 'Conteúdo original restaurado.',
                default => '',
            };
            return;
        }
        check_admin_referer(self::PAGE);
        $post = $this->editable($this->postId);
        if (!$post) {
            $this->fail('Informe o ID de um conteúdo disponível para edição.');
            return;
        }
        $operation = $_POST['operation'] ?? '';
        if ($operation === 'preview') {
            $this->prepare($post);
            return;
        }
        if (!in_array($operation, ['apply', 'undo'], true)) {
            $this->fail('Operação de migração inválida.');
            return;
        }
        $token = $_POST['batch'] ?? '';
        if (!is_string($token) || !wp_is_uuid($token, 4)) {
            $this->fail('Informe uma referência de migração válida.');
            return;
        }
        $result = $this->write($post, $token, $operation === 'undo');
        if (is_wp_error($result)) {
            $this->fail($result->get_error_message());
            return;
        }
        wp_safe_redirect(add_query_arg(['post_id' => $post->ID, 'result' => $operation === 'undo' ? 'undo' : 'applied'], $this->url()));
        exit;
    }

    public function page(): void
    {
        echo '<div class="wrap"><h1>Migração de blocos</h1>'
            . '<p>Converta blocos do Rank Math, FAQ, passo a passo e índice do Yoast ou FAQ e índice do AIOSEO em blocos do SEO Maxxing. A prévia sinaliza os blocos que precisam de revisão.</p>';
        if ($this->message !== '') {
            echo '<div class="notice ' . ($this->failed ? 'notice-error' : 'notice-success') . '"><p>'
                . esc_html($this->message) . '</p></div>';
        }
        $this->form('preview');
        echo '<label for="csgs-block-post">ID do conteúdo</label> <input type="number" id="csgs-block-post" name="post_id" min="1" required value="'
            . esc_attr($this->postId ?: '') . '"> ';
        submit_button('Gerar prévia', 'primary', 'submit', false);
        echo '</form>';
        if ($this->preview) {
            echo '<h2>Prévia</h2><p>' . esc_html(sprintf('%d bloco(s) pronto(s) para converter.', $this->preview['count'])) . '</p>';
            if ($this->preview['report']) {
                echo '<table class="widefat striped"><thead><tr><th>Original</th><th>Destino</th><th>Situação</th></tr></thead><tbody>';
                foreach ($this->preview['report'] as $row) {
                    echo '<tr><td>' . esc_html($row['from']) . '</td><td>' . esc_html($row['to']) . '</td><td>'
                        . esc_html($row['error'] ?: 'Pronto') . '</td></tr>';
                }
                echo '</tbody></table>';
            }
            if ($this->preview['count'] > 0) {
                $this->form('apply', $this->preview['token']);
                submit_button('Aplicar conversão');
                echo '</form>';
            }
        }
        $post = $this->editable($this->postId);
        $history = $post ? get_post_meta($post->ID, self::BACKUP) : [];
        $last = end($history);
        if (is_array($last) && !empty($last['token'])) {
            echo '<h2>Reversão</h2><p>Restaura a última conversão deste conteúdo enquanto o resultado estiver intacto.</p>';
            $this->form('undo', $last['token']);
            submit_button('Reverter última conversão', 'secondary');
            echo '</form>';
        }
        echo '</div>';
    }

    private function prepare(WP_Post $post): void
    {
        if (strlen($post->post_content) > 1048576) {
            $this->fail('O conteúdo ultrapassa 1 MiB.');
            return;
        }
        $plan = $this->converter->plan($post->ID, $post->post_content);
        if (is_wp_error($plan)) {
            $this->fail($plan->get_error_message());
            return;
        }
        $token = wp_generate_uuid4();
        if ($plan['count'] > 0 && !set_transient(self::PREVIEW . $token, [
            'post' => $post->ID, 'actor' => get_current_user_id(), 'before' => hash('sha256', $post->post_content),
            'after' => hash('sha256', $plan['content']),
        ], 20 * MINUTE_IN_SECONDS)) {
            $this->fail('A prévia não pôde ser registrada.');
            return;
        }
        $this->preview = array_intersect_key($plan, ['report' => true, 'count' => true]) + ['token' => $token];
    }

    private function write(WP_Post $post, string $token, bool $undo): true|WP_Error
    {
        global $wpdb;
        $preview = !$undo ? get_transient(self::PREVIEW . $token) : null;
        if (!$undo && ((!is_array($preview)) || $preview['post'] !== $post->ID || $preview['actor'] !== get_current_user_id())) {
            return new WP_Error('preview', 'A prévia expirou ou pertence a outro conteúdo ou usuário.');
        }
        $engines = $wpdb->get_col($wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s)',
            $wpdb->posts, $wpdb->postmeta,
        ));
        if (count($engines) !== 2 || array_diff(array_map('strtolower', $engines), ['innodb']) || $wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('storage', 'A migração exige tabelas InnoDB disponíveis.');
        }
        $committed = false;
        try {
            $current = $wpdb->get_row($wpdb->prepare('SELECT post_content,post_status,post_type FROM %i WHERE ID=%d FOR UPDATE', $wpdb->posts, $post->ID), ARRAY_A);
            if (!$current || $current['post_status'] !== $post->post_status || $current['post_type'] !== $post->post_type) {
                return new WP_Error('conflict', 'O conteúdo mudou. Gere uma nova prévia.');
            }
            $before = $current['post_content'];
            if ($undo) {
                $after = $this->rollback($post->ID, $token, $before);
            } else {
                $after = $this->conversion($post->ID, $token, $before, $preview);
            }
            if (is_wp_error($after)) {
                return $after;
            }
            if ($wpdb->update($wpdb->posts, ['post_content' => $after, 'post_modified' => current_time('mysql'),
                'post_modified_gmt' => current_time('mysql', true)], ['ID' => $post->ID]) !== 1 || $wpdb->query('COMMIT') === false) {
                return new WP_Error('storage', 'A alteração não pôde ser gravada.');
            }
            $committed = true;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
        if (!$undo) {
            delete_transient(self::PREVIEW . $token);
        }
        clean_post_cache($post->ID);
        wp_cache_delete($post->ID, 'post_meta');
        do_action('csgs_seo_link_content_changed', $post->ID);
        if ($post->post_type === 'wp_block') {
            do_action('csgs_seo_schema_models_changed');
        } elseif ($post->post_status === 'publish' && is_callable([\Csgs\Seo\CacheEvents::class, 'renovar_urls'])) {
            \Csgs\Seo\CacheEvents::renovar_urls([get_permalink($post->ID)]);
        }
        return true;
    }

    private function conversion(int $id, string $token, string $before, array $preview): string|WP_Error
    {
        global $wpdb;
        if (hash('sha256', $before) !== $preview['before']) {
            return new WP_Error('conflict', 'O conteúdo mudou desde a prévia. Gere uma nova prévia.');
        }
        $plan = $this->converter->plan($id, $before);
        if (is_wp_error($plan) || hash('sha256', $plan['content']) !== $preview['after']) {
            return new WP_Error('conflict', 'A conversão mudou desde a prévia. Confira as referências e gere uma nova prévia.');
        }
        $backup = ['token' => $token, 'content' => $before, 'after' => $preview['after']];
        if ($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => self::BACKUP, 'meta_value' => maybe_serialize($backup)]) !== 1) {
            return new WP_Error('storage', 'A cópia para reversão não pôde ser gravada.');
        }
        return $plan['content'];
    }

    private function rollback(int $id, string $token, string $current): string|WP_Error
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT meta_id,meta_value FROM %i WHERE post_id=%d AND meta_key=%s ORDER BY meta_id DESC LIMIT 1 FOR UPDATE',
            $wpdb->postmeta, $id, self::BACKUP), ARRAY_A);
        $backup = $row ? maybe_unserialize($row['meta_value']) : null;
        if (!is_array($backup) || $backup['token'] !== $token || $backup['after'] !== hash('sha256', $current)) {
            return new WP_Error('conflict', 'A reversão exige que a última conversão ainda esteja intacta.');
        }
        if ($wpdb->delete($wpdb->postmeta, ['meta_id' => $row['meta_id']]) !== 1) {
            return new WP_Error('storage', 'A cópia para reversão não pôde ser atualizada.');
        }
        return $backup['content'];
    }

    private function editable(int $id): ?WP_Post
    {
        $post = $id > 0 ? get_post($id) : null;
        return $post instanceof WP_Post && in_array($post->post_type, [...Settings::types(), 'wp_block'], true)
            && in_array($post->post_status, ['publish', 'draft', 'pending', 'future', 'private'], true)
            && current_user_can('edit_post', $id) ? $post : null;
    }

    private function form(string $operation, string $token = ''): void
    {
        echo '<form method="post" action="' . esc_url($this->url()) . '">';
        wp_nonce_field(self::PAGE);
        echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        if ($token !== '') {
            echo '<input type="hidden" name="post_id" value="' . esc_attr($this->postId) . '">'
                . '<input type="hidden" name="batch" value="' . esc_attr($token) . '">';
        }
    }

    private function url(): string
    {
        return add_query_arg('page', self::PAGE, admin_url('admin.php'));
    }

    private function fail(string $message): void
    {
        $this->failed = true;
        $this->message = $message;
    }
}
