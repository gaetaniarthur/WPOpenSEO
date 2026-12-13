<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class IndexNowAdmin
{
    private const PAGE = 'csgs-seo-indexnow';
    private const ACTION = 'csgs_indexnow';
    private const MESSAGES = [
        'saved'=>'Configuração salva.', 'queued'=>'URLs adicionadas à fila. Endereços repetidos são agrupados.',
        'invalid'=>'Confira as URLs públicas do site e o limite de 100 por envio.',
        'failed'=>'Falha no envio ou armazenamento. Confira o histórico e a configuração.',
        'paused'=>'Envio suspenso. Confira a ativação do IndexNow, os metadados do SEO Maxxing, a visibilidade do site e o Rank Math.',
        'received'=>'Resposta de recebimento registrada. Consulte o histórico para ver o código.',
        'retry'=>'Falha temporária. A fila tentará novamente.',
        'busy'=>'Já existe um envio em andamento.', 'empty'=>'Nenhum endereço elegível para envio agora.',
        'wait'=>'Aguarde o intervalo entre envios.', 'cleared'=>'Histórico local limpo.', 'canceled'=>'Fila cancelada.',
        'rotated'=>'Nova chave criada. Confira o arquivo de verificação.',
        'imported'=>'Histórico do Rank Math revisado. Somente registros novos foram acrescentados.',
    ];

    public function __construct(private IndexNow $index)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_submenu_page('csgs-seo', 'IndexNow', 'IndexNow', 'seo_maxxing_indexnow', self::PAGE, [$this, 'page']);
        }, 12);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_init', function (): void {
            if (!current_user_can('seo_maxxing_indexnow') || !$this->index->active()) {
                return;
            }
            foreach (Settings::types() as $type) {
                add_filter('bulk_actions-edit-' . $type, static function (array $actions): array {
                    $actions[self::ACTION] = 'Enviar ao IndexNow';
                    return $actions;
                });
                add_filter('handle_bulk_actions-edit-' . $type, [$this, 'bulk'], 10, 3);
            }
            add_filter('post_row_actions', [$this, 'row'], 10, 2);
            add_filter('page_row_actions', [$this, 'row'], 10, 2);
        });
    }

    public function row(array $actions, WP_Post $post): array
    {
        if (current_user_can('edit_post', $post->ID) && $this->index->published($post)) {
            $url = add_query_arg(['action'=>self::ACTION, 'op'=>'post', 'id'=>$post->ID], admin_url('admin-post.php'));
            $actions[self::ACTION] = '<a href="' . esc_url(wp_nonce_url($url, self::ACTION . $post->ID)) . '">Enviar ao IndexNow</a>';
        }
        return $actions;
    }

    private function queuePosts(array $ids): string
    {
        if (!$this->index->active()) {
            return 'paused';
        }
        if (!$ids || count($ids) > 100) {
            return 'invalid';
        }
        $added = 0;
        foreach ($ids as $id) {
            $id = absint($id);
            if ($id && current_user_can('edit_post', $id) && ($url = $this->index->published(get_post($id)))) {
                if (!$this->index->enqueue($url, 'manual', $id)) {
                    return 'failed';
                }
                ++$added;
            }
        }
        return $added ? 'queued' : 'invalid';
    }

    public function bulk(string $redirect, string $action, array $ids): string
    {
        if ($action !== self::ACTION || !current_user_can('seo_maxxing_indexnow')) {
            return $redirect;
        }
        return $this->location($this->queuePosts($ids));
    }

    private function location(string $result): string
    {
        return add_query_arg(['page'=>self::PAGE, 'result'=>$result], admin_url('admin.php'));
    }

    public function handle(): void
    {
        if (!current_user_can('seo_maxxing_indexnow')) {
            wp_die('Acesso negado.', '', ['response'=>403]);
        }
        $op = sanitize_key((string) ($_POST['op'] ?? $_GET['op'] ?? ''));
        $id = absint($_GET['id'] ?? 0);
        if ($op !== 'post' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die('Use POST.', '', ['response'=>405]);
        }
        check_admin_referer(self::ACTION . ($op === 'post' ? $id : ''));
        $config = $this->index->config();
        $result = 'failed';
        switch ($op) {
            case 'post':
                $result = $this->queuePosts([$id]);
                break;
            case 'save':
                $types = array_filter((array) ($_POST['types'] ?? []), 'is_string');
                if ($this->index->configure(isset($_POST['enabled']), $types)) {
                    $result = 'saved';
                }
                break;
            case 'rotate':
                if ($config['enabled'] && $this->index->configure(true, $config['types'], true)) {
                    $result = 'rotated';
                }
                break;
            case 'manual':
                $result = $this->manual();
                break;
            case 'run':
                $result = $this->index->process();
                break;
            case 'cancel':
                if (isset($_POST['confirm']) && $this->index->cancel()) {
                    $result = 'canceled';
                }
                break;
            case 'clear':
                if (isset($_POST['confirm'])) {
                    delete_option(IndexNow::LOG);
                    $result = 'cleared';
                }
                break;
            case 'import':
                try {
                    IndexNow::import((array) get_option('rank_math_indexnow_log', []), true);
                    $result = 'imported';
                } catch (\Throwable $e) {
                    $result = 'failed';
                }
                break;
        }
        wp_safe_redirect($this->location($result), 303);
        exit;
    }

    private function manual(): string
    {
        if (!$this->index->active()) {
            return 'paused';
        }
        $input = $_POST['urls'] ?? '';
        if (!is_string($input) || strlen($input) > 210000) {
            return 'invalid';
        }
        $urls = array_unique(array_filter(array_map('trim', preg_split('/\R/', wp_unslash($input))), 'strlen'));
        if (!$urls || count($urls) > 100) {
            return 'invalid';
        }
        $valid = [];
        foreach ($urls as $url) {
            if (!$this->index->url($url)) {
                return 'invalid';
            }
            $id = url_to_postid($url);
            if ($id && $this->index->published(get_post($id)) !== $url) {
                return 'invalid';
            }
            $valid[$url] = $id;
        }
        foreach ($valid as $url => $id) {
            if (!$this->index->enqueue($url, 'manual', $id)) {
                return 'failed';
            }
        }
        return 'queued';
    }

    private function form(string $op): void
    {
        printf('<form method="post" action="%s"%s><input type="hidden" name="action" value="%s"><input type="hidden" name="op" value="%s">',
            esc_url(admin_url('admin-post.php')), $op === 'save' ? ' data-csgs-settings' : '', self::ACTION, esc_attr($op));
        printf('<input type="hidden" name="_wpnonce" value="%s">', esc_attr(wp_create_nonce(self::ACTION)));
    }

    private function button(string $op, string $label, bool $confirm = false): void
    {
        $this->form($op);
        if ($confirm) {
            echo '<label><input type="checkbox" name="confirm" required> Confirmo a exclusão</label> ';
        }
        submit_button($label, 'secondary', '', false);
        echo '</form>';
    }

    public function page(): void
    {
        $config = $this->index->config();
        $result = sanitize_key((string) ($_GET['result'] ?? ''));
        echo '<div class="wrap"><h1>IndexNow</h1>';
        if (isset(self::MESSAGES[$result])) {
            $class = in_array($result, ['invalid','failed'], true) ? 'error' : 'info';
            printf('<div class="notice notice-%s"><p>%s</p></div>', $class, esc_html(self::MESSAGES[$result]));
        }
        echo '<p>Notifique os buscadores sobre alterações de URLs. O recebimento não garante indexação.</p>';
        echo '<h2>Configurações</h2>';
        $this->form('save');
        echo '<table class="form-table"><tr><th>IndexNow</th><td><label><input name="enabled" type="checkbox" value="1" '
            . checked($config['enabled'], true, false) . '> Ativar fila e publicar arquivo de verificação</label></td></tr>';
        echo '<tr><th>Envio automático</th><td>';
        foreach (Settings::types() as $type) {
            printf('<label><input name="types[]" type="checkbox" value="%s" %s> %s</label> ',
                esc_attr($type), checked(in_array($type, $config['types'], true), true, false), esc_html(get_post_type_object($type)->labels->name));
        }
        echo '<p class="description">Marque os tipos para notificar publicações, atualizações e remoções. Deixe todos desmarcados para usar apenas o envio manual.</p></td></tr></table>';
        submit_button('Salvar configurações');
        echo '</form>';
        if ($this->index->active()) {
            printf('<p><a href="%s" target="_blank" rel="noopener noreferrer">Conferir arquivo da chave</a></p>', esc_url($this->index->keyUrl()));
            $this->button('rotate', 'Gerar nova chave');
            echo '<h2>Envio manual</h2>';
            $this->form('manual');
            echo '<label for="csgs-indexnow-urls">Até 100 URLs completas deste site, uma por linha, sem fragmentos ou parâmetros de campanha.</label>';
            echo '<textarea class="large-text" id="csgs-indexnow-urls" name="urls" required rows="5"></textarea>';
            submit_button('Adicionar à fila');
            echo '</form>';
        } elseif ($config['enabled']) {
            echo '<p>' . esc_html(self::MESSAGES['paused']) . '</p>';
        }
        $count = $this->index->count();
        echo '<h2>Fila</h2><p>' . $count . ' URL(s) pendentes. O WP-Cron processa até 100 por minuto. Desativar pausa os envios e mantém a fila.</p>';
        if ($count) {
            echo '<details><summary>Ver até 100 endereços pendentes</summary><table class="widefat striped"><thead><tr><th>URL</th><th>Origem</th><th>Tentativas</th><th>Disponível a partir de</th></tr></thead><tbody>';
            foreach ($this->index->pending() as $entry) {
                printf('<tr><td>%s</td><td>%s</td><td>%d</td><td>%s</td></tr>', esc_html($entry->url),
                    esc_html(self::source($entry->source)), $entry->attempts, esc_html(wp_date('d/m/Y H:i:s', $entry->due)));
            }
            echo '</tbody></table></details>';
        }
        if ($this->index->active()) {
            $this->button('run', 'Processar lote agora');
        }
        if ($count) {
            $this->button('cancel', 'Cancelar fila', true);
        }
        echo '<h2>Histórico</h2>';
        $rows = get_option(IndexNow::LOG, []);
        $this->history($rows);
        if ($rows) {
            $this->button('clear', 'Limpar histórico local', true);
        }
        echo '<h2>Histórico do Rank Math</h2>';
        if (get_option('rank_math_indexnow_log', [])) {
            $this->button('import', 'Importar histórico sem reenviar');
        }
        $archive=get_option(IndexNow::ARCHIVE, []);
        $total=count($archive);
        $pages=max(1,(int)ceil($total/100));
        $page=min($pages,max(1,absint($_GET['sx_indexnow_page']??1)));
        $end=$total-100*($page-1);
        $this->history(array_slice($archive,max(0,$end-100),min(100,$end)));
        if ($pages>1) {
            printf('<p>%d registros · Página %d de %d</p>', $total, $page, $pages);
            foreach ([$page-1=>'Anterior',$page+1=>'Próxima'] as $number=>$label) {
                if ($number<1 || $number>$pages) {
                    continue;
                }
                $href=add_query_arg(['page'=>self::PAGE,'sx_indexnow_page'=>$number],admin_url('admin.php'));
                printf('<a class="button" href="%s">%s</a> ',esc_url($href),esc_html($label));
            }
        }
        echo '</div>';
    }

    private static function source(string $value): string
    {
        return strtr($value, ['manual'=>'Manual','auto'=>'Automático','removed'=>'Remoção']);
    }

    private function history(array $rows): void
    {
        if (!$rows) {
            echo '<p>Nenhuma solicitação registrada.</p>';
            return;
        }
        $labels = [0=>'Sem resposta', 200=>'Recebido', 202=>'Verificação pendente', 204=>'Sem conteúdo',
            400=>'Pedido inválido', 403=>'Confira a chave', 422=>'Confira os endereços', 429=>'Limite atingido'];
        echo '<div class="csgs-indexnow-history"><table class="widefat striped"><thead><tr><th>Data</th><th>Origem</th><th>Primeira URL</th><th>Total</th><th>HTTP</th></tr></thead><tbody>';
        foreach (array_reverse($rows) as $row) {
            $source = self::source($row['source']);
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%d · %s</td></tr>',
                esc_html(wp_date('d/m/Y H:i:s', $row['time'])), esc_html($source), esc_html($row['url']),
                $row['count'], $row['status'], esc_html($labels[$row['status']] ?? 'Erro de envio'));
        }
        echo '</tbody></table></div>';
    }
}
