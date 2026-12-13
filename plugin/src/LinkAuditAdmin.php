<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class LinkAuditAdmin
{
    private const START = 'csgs_seo_start_link_audit';
    private const CHECK = 'csgs_seo_check_external_link';

    public function __construct(private readonly LinkAudit $audit, private readonly ExternalLinkBatch $external)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 13);
        add_action('admin_post_' . self::START, [$this, 'start']);
        add_action('admin_post_csgs_seo_export_links', [$this, 'export']);
        add_action('admin_post_' . self::CHECK, [$this, 'checkExternal']);
        add_action('admin_post_' . ExternalLinkBatch::EVENT, [$this, 'externalAction']);
    }

    public function menu(): void
    {
        add_submenu_page('csgs-seo', 'Auditoria de links', 'Auditoria de links', 'seo_maxxing_links', LinkAudit::PAGE, [$this, 'page']);
    }

    public function start(): void
    {
        $this->requireAccess();
        check_admin_referer(self::START);
        if (!$this->audit->start()) {
            wp_die('A auditoria precisa da extensão DOM e do armazenamento do WordPress disponível.', '', ['response' => 500]);
        }
        wp_safe_redirect($this->url(), 303);
        exit;
    }

    public function export(): void
    {
        $this->requireAccess();
        check_admin_referer('csgs_seo_export_links');
        $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
        $kind = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '';
        $source = $this->number('source');
        $target = $this->number('target');
        try {
            $stream=(new LinkExports($this->audit))->editableCsv($status,$source,$target,$kind);
        } catch (\Throwable $error) {
            wp_die('Exportação interrompida. Confira os filtros e aguarde a conclusão do índice antes de repetir.', '',
                ['response'=>409,'back_link'=>true]);
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="csgs-seo-links.csv"');
        header('X-Content-Type-Options: nosniff');
        fpassthru($stream);
        fclose($stream);
        exit;
    }

    public function checkExternal(): void
    {
        $this->requireAccess();
        $source = filter_var($_POST['source'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $hash = $_POST['url_hash'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $source === false || !is_string($hash)
            || !preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            wp_die('Ocorrência inválida.', '', ['response' => 400]);
        }
        check_admin_referer(self::CHECK . ':' . $source . ':' . $hash);
        $url = $this->audit->externalUrl($source, $hash);
        if ($url === null) {
            wp_die('O link mudou ou saiu do índice. Atualize a página.', '', ['response' => 409, 'back_link' => true]);
        }
        $checks=new ExternalLinkChecks();
        $result = match ($_POST['review']??'') {
            'safe'=>$checks->review($url,$hash,true),
            'undo'=>$checks->review($url,$hash,false),
            default=>$checks->check($url, $hash),
        };
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', ['response' => 400, 'back_link' => true]);
        }
        wp_safe_redirect($this->url(['view' => 'links', 'source' => $source, 'kind' => 'external', 'checked' => '1']), 303);
        exit;
    }

    public function externalAction(): void
    {
        $this->requireAccess();
        $id = is_string($_POST['cancel'] ?? null) ? $_POST['cancel'] : '';
        $source = absint($_POST['source'] ?? 0);
        $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        check_admin_referer(ExternalLinkBatch::EVENT . ":$id:$source:$status");
        $ok = $id !== '' ? $this->external->cancel($id) : $this->external->start($source, $status);
        if (!$ok) {
            wp_die('Confira o lote atual e o agendamento do WordPress.', '', ['response' => 409, 'back_link' => true]);
        }
        wp_safe_redirect($this->url(['view' => 'links', 'source' => $source, 'kind' => 'external', 'status' => $status]), 303);
        exit;
    }

    private function externalPanel(int $source, string $status): void
    {
        $job = get_option(ExternalLinkBatch::OPTION);
        $id = $job['id'] ?? '';
        echo '<h2>Verificação externa em segundo plano</h2>';
        echo '<p>O WP-Cron verifica até 3 destinos distintos por rodada. URLs com parâmetros ficam fora. '
            . 'O processo consulta robots.txt e usa HEAD sem seguir redirecionamentos. Atualize a tela para acompanhar.</p>';
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="source" value="%d">'
            . '<input type="hidden" name="status" value="%s"><input type="hidden" name="cancel" value="%s">',
            esc_url(admin_url('admin-post.php')), ExternalLinkBatch::EVENT, $source, esc_attr($status), esc_attr($id));
        wp_nonce_field(ExternalLinkBatch::EVENT . ":$id:$source:$status", '_wpnonce', false);
        if ($job && $job['cancel']) {
            echo '<p role="status">Cancelamento solicitado.</p>';
        } else {
            submit_button($job ? 'Cancelar verificação' : 'Verificar destinos externos do filtro', 'secondary', 'submit', false);
        }
        echo '</form>';
        $runs = (array) get_option(ExternalLinkBatch::HISTORY, []);
        if ($job) {
            array_unshift($runs, $job + ['state' => 'Em andamento']);
        }
        if ($runs) {
            echo '<details open><summary>Últimas verificações</summary><ul>';
            foreach ($runs as $run) {
                printf('<li>%s · %s · %s · %s · %d resultados, %d ignorados, %d falhas de gravação</li>',
                    esc_html(wp_date('d/m/Y H:i', $run['started'])), esc_html($run['state']),
                    $run['source'] ? '#' . (int) $run['source'] : 'Todas as origens',
                    esc_html(LinkAudit::STATUSES[$run['status']] ?? 'Todos os status'),
                    $run['checked'], $run['skipped'], $run['failed']);
            }
            echo '</ul></details>';
        }
    }

    public function page(): void
    {
        $this->requireAccess();
        $source = $this->number('source');
        $target = $this->number('target');
        $page = min(10000, max(1, $this->number('paged')));
        $view = $source || $target || ($_GET['view'] ?? '') === 'links' ? 'links' : 'content';
        $orphans = ($_GET['orphans'] ?? '') === '1';
        $status = $_GET['status'] ?? '';
        $status = is_string($status) && isset(LinkAudit::STATUSES[$status]) ? $status : '';
        $kind = $_GET['kind'] ?? '';
        $kind = in_array($kind, ['internal', 'external'], true) ? $kind : '';
        $ready = $this->audit->ready();
        $complete = $this->audit->extracted();

        echo '<div class="wrap"><h1>Auditoria de links</h1>';
        LinkCheckArchive::panel();
        echo '<p><a class="button" href="'.esc_url(admin_url('admin.php?page=csgs-seo-maps&files=1')).'">Exportar em segundo plano</a></p>';
        if (($_GET['checked'] ?? '') === '1') {
            echo '<p role="status">Checagem externa registrada.</p>';
        }
        if (!$ready) {
            echo '<p>Inicie a auditoria para indexar links de posts e páginas públicos.</p>';
        } elseif (!$complete) {
            echo '<p role="status">Índice em atualização. O filtro de órfãos fica disponível após a conclusão.</p>';
        }
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s">',
            esc_url(admin_url('admin-post.php')), esc_attr(self::START));
        wp_nonce_field(self::START);
        submit_button($ready ? 'Reexaminar site' : 'Iniciar auditoria', 'secondary', 'submit', false);
        echo '</form>';
        if (!$ready) {
            echo '</div>';
            return;
        }

        printf('<p><a href="%s">Conteúdos</a> · <a href="%s">Links</a></p>',
            esc_url($this->url()), esc_url($this->url(['view' => 'links'])));
        if ($view === 'links') {
            $rows = $this->audit->rows($status, $source, $target, $page, $kind);
            $this->linkFilters($status, $source, $target, $kind);
            if (!$target && $kind !== 'internal') {
                $this->externalPanel($source, $status);
            }
            $download = add_query_arg(array_filter(['action' => 'csgs_seo_export_links', 'status' => $status,
                'source' => $source, 'target' => $target, 'kind' => $kind]), admin_url('admin-post.php'));
            printf('<p><a class="button" href="%s">Exportar CSV</a></p>', esc_url(wp_nonce_url($download, 'csgs_seo_export_links')));
            $this->linkTable($rows);
            $args = array_filter(['view' => 'links', 'status' => $status, 'source' => $source, 'target' => $target, 'kind' => $kind]);
        } else {
            $rows = $this->audit->contents($orphans, $page);
            if ($complete) {
                printf('<p><a href="%s">%s</a></p>', esc_url($this->url($orphans ? [] : ['orphans' => '1'])),
                    $orphans ? 'Mostrar todos os conteúdos' : 'Mostrar só conteúdos órfãos');
            }
            $this->contentTable($rows);
            $args = $orphans ? ['orphans' => '1'] : [];
        }
        if ($page > 1 || count($rows) > LinkAudit::PER_PAGE) {
            echo '<p>';
            if ($page > 1) {
                printf('<a class="button" href="%s">Página anterior</a> ', esc_url($this->url($args + ['paged' => $page - 1])));
            }
            if (count($rows) > LinkAudit::PER_PAGE) {
                printf('<a class="button" href="%s">Próxima página</a>', esc_url($this->url($args + ['paged' => $page + 1])));
            }
            echo '</p>';
        }
        echo '</div>';
    }

    private function contentTable(array $rows): void
    {
        echo '<table class="widefat striped"><thead><tr><th>Conteúdo</th><th>Internos de entrada</th><th>Internos de saída</th><th>Externos</th></tr></thead><tbody>';
        foreach (array_slice($rows, 0, LinkAudit::PER_PAGE) as $row) {
            $id = (int) $row['ID'];
            printf('<tr><td>%s</td><td><a href="%s">%d</a></td><td><a href="%s">%d</a></td><td><a href="%s">%d</a></td></tr>',
                $this->editor($id, $row['post_title']), esc_url($this->url(['target' => $id])), (int) $row['incoming'],
                esc_url($this->url(['source' => $id, 'kind' => 'internal'])), (int) $row['outgoing'],
                esc_url($this->url(['source' => $id, 'kind' => 'external'])), (int) $row['external']);
        }
        if (!$rows) {
            echo '<tr><td colspan="4">Nenhum conteúdo encontrado.</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function linkFilters(string $status, int $source, int $target, string $kind): void
    {
        printf('<form method="get" action="%s">', esc_url(admin_url('admin.php')));
        foreach (['page' => LinkAudit::PAGE, 'view' => 'links'] as $key => $value) {
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($key), esc_attr((string) $value));
        }
        echo '<p><label for="csgs-link-status">Status do link</label> <select id="csgs-link-status" name="status" aria-describedby="csgs-link-filter-help">';
        foreach (['' => 'Todos'] + LinkAudit::STATUSES as $value => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($status, $value, false), esc_html($label));
        }
        echo '</select> <label for="csgs-link-kind">Tipo</label> <select id="csgs-link-kind" name="kind" aria-describedby="csgs-link-filter-help">';
        foreach (['' => 'Todos', 'internal' => 'Interno', 'external' => 'Externo'] as $value => $label) {
            printf('<option value="%s"%s>%s</option>', esc_attr($value), selected($kind, $value, false), esc_html($label));
        }
        echo '</select></p><p>';
        foreach (['source' => [$source, 'ID da origem'], 'target' => [$target, 'ID do destino']] as $key => [$id, $label]) {
            printf('<label for="csgs-link-%1$s">%2$s</label> <input class="small-text" type="number" min="1" id="csgs-link-%1$s" name="%1$s" value="%3$s" aria-describedby="csgs-link-filter-help"> ',
                esc_attr($key), esc_html($label), esc_attr($id ?: ''));
        }
        submit_button('Filtrar', 'secondary', 'filter', false);
        echo '</p><p class="description" id="csgs-link-filter-help">Combine status, tipo e IDs para restringir os resultados. O filtro por ID de destino se aplica a conteúdos internos.</p></form>';
    }

    private function linkTable(array $rows): void
    {
        echo '<table class="widefat striped"><thead><tr><th>Origem</th><th>URL de destino</th><th>Âncora</th><th>Rel / target</th><th>Status</th></tr></thead><tbody>';
        foreach (array_slice($rows, 0, LinkAudit::PER_PAGE) as $row) {
            $label = LinkAudit::STATUSES[$row['status']];
            $status = $label . ($row['http_code'] ? ' (' . (int) $row['http_code'] . ')' : '');
            $repair = add_query_arg(['page' => LinkReplacementAdmin::PAGE, 'from' => rawurlencode($row['url'])], admin_url('admin.php'));
            $repairPost = add_query_arg('ids', (int) $row['source_id'], $repair);
            printf('<tr><td>%s</td><td><code>%s</code><br><a href="%s">Corrigir destino</a> · <a href="%s">Corrigir neste conteúdo</a></td><td>%s</td><td>%s</td><td>%s',
                $this->editor((int) $row['source_id'], $row['post_title']), esc_html($row['url']), esc_url($repair),
                esc_url($repairPost), esc_html($row['anchor']),
                esc_html(implode(' / ', array_filter([$row['rel'], $row['link_target']]))), esc_html($status));
            if (!empty($row['checked_at'])) {
                echo '<br>' . esc_html(get_date_from_gmt($row['checked_at'], get_option('date_format') . ' ' . get_option('time_format')));
            }
            if ($row['kind'] === 'external' && ExternalLinkChecks::eligible($row['url'])) {
                printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="source" value="%d"><input type="hidden" name="url_hash" value="%s">',
                    esc_url(admin_url('admin-post.php')), esc_attr(self::CHECK), (int) $row['source_id'], esc_attr($row['url_hash']));
                wp_nonce_field(self::CHECK . ':' . $row['source_id'] . ':' . $row['url_hash'], '_wpnonce', false);
                if ($row['status']==='safe') {
                    echo '<button class="button-link" type="submit" name="review" value="undo">Desmarcar como seguro</button>';
                } else {
                    echo '<button class="button-link" type="submit">' . (empty($row['checked_at']) ? 'Checar destino' : 'Checar novamente') . '</button> · ';
                    echo '<button class="button-link" type="submit" name="review" value="safe">Marcar URL como segura</button>';
                }
                echo '</form>';
            }
            echo '</td></tr>';
        }
        if (!$rows) {
            echo '<tr><td colspan="5">Nenhum link encontrado.</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function editor(int $id, string $title): string
    {
        $label = esc_html($title !== '' ? $title : "ID $id");
        $editor = get_edit_post_link($id, 'raw');
        if (!$editor) {
            return $label;
        }
        $link = '<a href="' . esc_url($editor) . '">' . $label . '</a>';
        if (defined('ELEMENTOR_VERSION') && get_post_meta($id, '_elementor_edit_mode', true) === 'builder') {
            $elementor = add_query_arg(['post' => $id, 'action' => 'elementor'], admin_url('post.php'));
            $link .= ' · <a href="' . esc_url($elementor) . '">Editar com Elementor</a>';
        }
        return $link;
    }

    private function number(string $key): int
    {
        return max(0, (int) filter_var($_GET[$key] ?? 0, FILTER_VALIDATE_INT));
    }

    private function url(array $args = []): string
    {
        return add_query_arg(['page' => LinkAudit::PAGE] + $args, admin_url('admin.php'));
    }

    private function requireAccess(): void
    {
        if (!current_user_can('seo_maxxing_links')) {
            wp_die('Você não tem permissão para acessar a auditoria de links.', '', ['response' => 403]);
        }
    }
}
