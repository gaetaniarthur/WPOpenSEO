<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class LinkReplacementAdmin
{
    public const PAGE = 'csgs-seo-replace-links';
    private const ACTION = 'csgs_seo_replace_links';

    public function __construct(private readonly LinkReplacement $service)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_submenu_page('csgs-seo', 'Correção de links', 'Correção de links', 'seo_maxxing_links', self::PAGE, [$this, 'page']);
        }, 14);
        add_action('admin_post_' . self::ACTION, [$this, 'submit']);
    }

    public function submit(): void
    {
        $this->authorize();
        $operation = $this->input($_POST, 'operation');
        $id = $this->input($_POST, 'batch');
        check_admin_referer(self::ACTION . ':' . $operation . ':' . $id);
        if ($operation === 'forget' && $id === '') {
            $ids = array_filter((array) ($_POST['history'] ?? []), 'is_string');
            if (!isset($_POST['confirm']) || !$this->service->forget($ids)) {
                wp_die('Selecione lotes próprios e confirme a exclusão.', '', ['response' => 400, 'back_link' => true]);
            }
            $result = true;
        } elseif ($operation === 'advanced' && $id === '') {
            $result = $this->service->advanced($this->input($_POST, 'field'), $this->input($_POST, 'mode'),
                $this->input($_POST, 'from'), $this->input($_POST, 'to'), $this->input($_POST, 'ids'), isset($_POST['sensitive']));
            if (!is_wp_error($result)) {
                $id = $result;
            }
        } elseif ($operation === 'preview' && $id === '') {
            $result = $this->service->preview($this->input($_POST, 'from'), $this->input($_POST, 'to'),
                $this->input($_POST, 'ids'), $this->input($_POST, 'occurrence'), $this->input($_POST, 'remove') === '1',
                $this->input($_POST,'new_anchor'),isset($_POST['remove_nofollow']));
            if (!is_wp_error($result)) {
                $id = $result;
            }
        } elseif ($operation === 'csv' && $id === '') {
            $result = $this->csvPreview();
            if (!is_wp_error($result)) {
                $id = $result;
            }
        } elseif (in_array($operation, ['apply', 'undo'], true)) {
            $selected = is_array($_POST['selected'] ?? null) ? array_filter(wp_unslash($_POST['selected']), 'is_string') : [];
            if (!$selected && isset($_POST['selection_required'])) {
                wp_die('Selecione pelo menos um conteúdo.', '', ['response' => 400, 'back_link' => true]);
            }
            if (isset($_POST['background'])) {
                $result = $this->service->schedule($id, $operation === 'undo', $selected);
            } else {
                $result = $this->service->apply($id, $operation === 'undo', $selected);
                if ($result === true) {
                    delete_transient(LinkReplacement::EVENT . $id);
                }
            }
        } else {
            wp_die('Operação desconhecida.', '', ['response' => 400]);
        }
        if (is_wp_error($result)) {
            wp_die('<pre style="white-space:pre-wrap">' . esc_html($result->get_error_message()) . '</pre>', '', [
                'response' => $result->get_error_code() === 'conflict' ? 409 : 400, 'back_link' => true,
            ]);
        }
        wp_safe_redirect($this->url($id), 303);
        exit;
    }

    private function csvPreview(): string|\WP_Error
    {
        $file = $_FILES['corrections'] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
            || ($file['size'] ?? 0) > LinkCsv::MAX_BYTES) {
            return new \WP_Error('csv_upload', 'Envie um CSV de até 2 MiB.');
        }
        $csv = file_get_contents($file['tmp_name'], false, null, 0, LinkCsv::MAX_BYTES + 1);
        $rules = LinkCsv::parse(is_string($csv) ? $csv : '');
        return is_wp_error($rules) ? $rules : $this->service->previewCsv($rules);
    }

    public function page(): void
    {
        $this->authorize();
        $id = $this->input($_GET, 'batch');
        $batch = $id !== '' ? $this->service->read($id) : null;
        echo '<div class="wrap"><h1>Correção de links</h1>';
        if ($batch) {
            $this->batch($id, $batch);
        }
        echo '<h2>Nova prévia</h2>';
        $this->form('preview', '');
        foreach ([
            'from' => ['URL atual', 'url', 'Informe a URL completa que aparece nos links do conteúdo.'],
            'to' => ['Nova URL', 'url', 'Informe o novo destino para trocar a URL. A troca preserva os fragmentos.'],
            'ids' => ['IDs de posts ou páginas', 'text', 'Separe até 25 IDs por vírgula. Em branco, usa as origens encontradas pela auditoria.'],
            'occurrence' => ['Ocorrência', 'number', 'Com um único ID, informe a posição da URL no conteúdo salvo, a partir de 1. Em branco, troca todas.'],
        ] as $key => [$label, $type, $help]) {
            printf('<p><label for="csgs-replace-%1$s">%2$s</label><br><input id="csgs-replace-%1$s" class="regular-text" type="%3$s" name="%1$s" value="%4$s" aria-describedby="csgs-replace-%1$s-help"%5$s></p><p class="description" id="csgs-replace-%1$s-help">%6$s</p>',
                esc_attr($key), esc_html($label), esc_attr($type),
                esc_attr(in_array($key, ['from', 'ids'], true) ? $this->input($_GET, $key) : ''),
                $key === 'occurrence' ? ' min="1" step="1"' : ($key === 'from' ? ' required' : ''), esc_html($help));
        }
        echo '<p><label>Nova âncora de texto <input type="text" name="new_anchor" class="regular-text" maxlength="500"></label></p>
            <p><label><input type="checkbox" name="remove_nofollow" value="1"> Retirar apenas nofollow desta ocorrência</label></p>
            <p class="description">Informe um ID e uma ocorrência para combinar URL, âncora e remoção de nofollow. Deixe a nova URL em branco para manter o destino.</p>';
        echo '<p><label><input type="checkbox" name="remove" value="1"> Remover o link da ocorrência selecionada e preservar seu conteúdo</label></p>';
        submit_button('Gerar prévia');
        echo '</form><h2>Substituição avançada</h2>';
        $this->form('advanced', '');
        echo '<label>Campo <select name="field"><option value="url">URL</option><option value="anchor">Texto da âncora</option></select></label> '
            . '<label>Correspondência <select name="mode">';
        foreach (LinkEdit::MODES as $key => $label) {
            printf('<option value="%s">%s</option>', $key, esc_html($label));
        }
        echo '</select></label> <label><input type="checkbox" name="sensitive" checked> Diferenciar maiúsculas</label>'
            . '<p><label>Procurar <input name="from" required maxlength="256"></label> <label>Substituir por <input name="to" required maxlength="1024"></label></p>'
            . '<label>IDs de até 25 conteúdos <input name="ids" required></label>'
            . '<p class="description">Use regex sem delimitadores e $1 para capturas. Domínio altera apenas o host. Âncoras com marcação interna são preservadas. A prévia exibe até 50 exemplos por conteúdo.</p>';
        submit_button('Ver prévia avançada', 'secondary');
        echo '</form><h2>Importar correções por CSV</h2>';
        $this->form('csv', '', true);
        echo '<p><label for="csgs-link-csv">Arquivo CSV</label> <input id="csgs-link-csv" name="corrections" type="file" accept=".csv,text/csv" aria-describedby="csgs-link-csv-help" required></p>';
        echo '<p class="description" id="csgs-link-csv-help">Use UTF-8 e as colunas post_id, url e new_url. Preencha new_url para trocar todas as ocorrências da URL no conteúdo indicado. Linhas com new_url em branco são ignoradas. Limite de 25 conteúdos e 2 MiB por arquivo.</p>';
        submit_button('Gerar prévia do CSV');
        echo '</form><h2>Histórico de operações</h2>';
        $states = ['' => 'Todos', 'applied' => 'Aplicado', 'partial' => 'Desfeito parcialmente', 'reverted' => 'Desfeito'];
        $state = $this->input($_GET, 'state');
        $page = max(1, min(10000, (int) $this->input($_GET, 'paged')));
        foreach ($states as $key => $label) {
            printf('<a class="button" href="%s">%s</a> ', esc_url(add_query_arg('state', $key, $this->url(''))), esc_html($label));
        }
        $entries = $this->service->history($state, $page);
        $this->form('forget', '');
        echo '<ul>';
        foreach (array_slice($entries, 0, 20) as $entry) {
            $batchId = substr($entry['option_name'], -36);
            $description = $entry['old_url'] === '' ? 'Correções por CSV'
                : $entry['old_url'] . ' → ' . ($entry['new_url'] === '' ? 'Link removido' : $entry['new_url']);
            printf('<li><label><input type="checkbox" name="history[]" value="%s"> %s</label> · <a href="%s">%s</a> (%s) · %d conteúdo(s)</li>', esc_attr($batchId), esc_html(wp_date('d/m/Y H:i', (int) $entry['created'])),
                esc_url($this->url($batchId)), esc_html($description), esc_html($states[$entry['state']]), $entry['contents']);
        }
        echo '</ul><label><input type="checkbox" name="confirm" required> Excluir o histórico selecionado e perder a possibilidade de reversão. Os conteúdos serão mantidos.</label>';
        submit_button('Excluir selecionados', 'secondary');
        echo '</form>';
        foreach ([-1 => 'Anterior', 1 => 'Próxima'] as $offset => $label) {
            if ($offset < 0 ? $page > 1 : count($entries) > 20) {
                printf('<a class="button" href="%s">%s</a> ', esc_url(add_query_arg(['state' => $state, 'paged' => $page + $offset], $this->url(''))), $label);
            }
        }
        echo '</div>';
    }

    private function batch(string $id, array $batch): void
    {
        $preview = $batch['state'] === 'preview' && $batch['created'] >= time() - HOUR_IN_SECONDS;
        $title = match ($batch['state']) {
            'preview' => $preview ? 'Prévia' : 'Prévia expirada',
            'applied' => 'Lote aplicado',
            'partial' => 'Lote desfeito parcialmente',
            default => 'Lote desfeito',
        };
        printf('<h2>%s</h2>', esc_html($title));
        if (isset($batch['operation'])) {
            echo '<p>' . esc_html($batch['operation']) . '</p>';
        }
        $message = get_transient(LinkReplacement::EVENT . $id);
        if ($message) {
            echo '<p role="status">' . esc_html($message) . '</p>';
        }
        if (!empty($batch['applied_at'])) {
            echo '<p>Aplicado em ' . esc_html(wp_date('d/m/Y H:i', $batch['applied_at'])) . '</p>';
        }
        if ($batch['from'] !== '') {
            printf('<p><code>%s</code> → %s</p>', esc_html($batch['from']),
                $batch['to'] === '' ? 'Remover link' : '<code>' . esc_html($batch['to']) . '</code>');
        }
        if (isset($batch['occurrence'])) {
            printf('<p>Ocorrência selecionada: %d</p>', (int) $batch['occurrence']);
        }
        $editable = $preview || in_array($batch['state'], ['applied', 'partial'], true);
        if ($editable) {
            $this->form($preview ? 'apply' : 'undo', $id);
            echo '<input type="hidden" name="selection_required" value="1">';
        }
        echo '<table class="widefat striped"><thead><tr><th>Conteúdo</th><th>Ocorrências</th><th>Editor</th></tr></thead><tbody>';
        foreach ($batch['items'] as $postId => $item) {
            $label = get_the_title($postId) ?: "#$postId";
            echo '<tr><td><label>';
            if (isset($batch['restored'][$postId])) {
                echo 'Restaurado em ' . esc_html(wp_date('d/m/Y H:i', $batch['restored'][$postId])) . ' · ';
            } elseif ($editable) {
                printf('<input type="checkbox" name="selected[]" value="%d" checked> ', $postId);
            }
            echo esc_html($label) . '</label></td><td>' . (int) $item['count'];
            foreach ($item['examples'] ?? [] as [$context, $old, $new]) {
                printf('<p>%s<br><del>%s</del> → <ins>%s</ins></p>', esc_html($context), esc_html($old), esc_html($new));
            }
            if ($batch['from'] === '') {
                echo '<ul>';
                foreach ($item['changes'] as $change) {
                    printf('<li><code>%s</code> → <code>%s</code> (%d)</li>', esc_html($change['from']),
                        esc_html($change['to']), $change['count']);
                }
                echo '</ul>';
            }
            echo '</td><td>';
            echo $item['before']['mode'] === 'builder' ? 'Elementor' : 'WordPress';
            foreach ($item['widgets'] ?? [] as $widget) {
                printf('<br><code>%s</code> %s (%d)', esc_html($widget['name']), esc_html($widget['id']), $widget['count']);
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if ($editable) {
            echo '<p><label><input type="checkbox" name="background" value="1"> Processar em segundo plano pelo WP-Cron</label></p>';
            submit_button($preview ? ($batch['from'] !== '' && $batch['to'] === '' ? 'Remover link selecionado'
                : 'Aplicar troca aos selecionados') : 'Desfazer lote nos conteúdos selecionados');
            echo '</form>';
        }
    }

    private function form(string $operation, string $id, bool $upload = false): void
    {
        printf('<form method="post" action="%s"%s><input type="hidden" name="action" value="%s"><input type="hidden" name="operation" value="%s"><input type="hidden" name="batch" value="%s">',
            esc_url(admin_url('admin-post.php')), $upload ? ' enctype="multipart/form-data"' : '',
            esc_attr(self::ACTION), esc_attr($operation), esc_attr($id));
        wp_nonce_field(self::ACTION . ':' . $operation . ':' . $id);
    }

    private function input(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? trim(wp_unslash($data[$key])) : '';
    }

    private function url(string $id): string
    {
        return add_query_arg(['page' => self::PAGE, 'batch' => $id], admin_url('admin.php'));
    }

    private function authorize(): void
    {
        if (!current_user_can('seo_maxxing_links')) {
            wp_die('Você não tem permissão para corrigir links em lote.', '', ['response' => 403]);
        }
    }
}
