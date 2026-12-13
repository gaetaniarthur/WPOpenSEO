<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/Exchange.php';

final class MigrationAdmin
{
    private const PAGE = 'csgs-seo-migration';
    private const GROUPS = [
        'settings' => 'Configurações gerais',
        'metadata' => 'Metadados de posts, termos e usuários',
        'schema' => 'Modelos de Schema',
        'redirects' => 'Redirecionamentos',
        'monitor404' => 'Monitor 404 e histórico',
        'exchange'=>'Outros plugins, arquivos e unidades',
        'exchange_rollback'=>'Reverter lote de outros formatos',
        'schema_rollback' => 'Reverter lote de Schema',
        'redirects_rollback' => 'Reverter lote de redirecionamentos',
        'settings_rollback' => 'Reverter lote de configurações',
        'metadata_rollback' => 'Reverter lote de metadados',
        'monitor404_rollback' => 'Reverter lote do monitor 404',
    ];
    private const REPORT_LABELS = [
        'journal'=>'Identificador do lote de recuperação', 'changes'=>'Registros para restaurar',
        'applied' => 'Aplicado', 'batch' => 'Identificador do lote', 'blocked' => 'Bloqueado',
        'conflict' => 'Conflito', 'destination' => 'Destino', 'destination_id' => 'ID no SEO Maxxing',
        'fields' => 'Campos', 'groups' => 'Grupos de configurações', 'ids' => 'IDs das regras',
        'issues' => 'Itens para revisar', 'items' => 'Modelos', 'matched' => 'Páginas correspondentes',
        'insertions' => 'Inserções do modelo',
        'upgraded' => 'Regras com repasse atualizado', 'excluded' => 'Regras mantidas fora do lote',
        'activate_410' => 'Converter origens exatas para regex e aplicar 410', 'preserve_query' => 'Repassar parâmetros',
        'enabled' => 'Coleta ativa', 'limit' => 'Limite de registros', 'retention' => 'Retenção em dias',
        'paths' => 'Caminhos a importar', 'hits' => 'Ocorrências a somar', 'skipped' => 'Registros incompatíveis',
        'policy_change' => 'Alteração da política', 'source_rows' => 'Registros na origem',
        'meta_id' => 'ID do metadado', 'mode' => 'Operação', 'new' => 'Novas regras',
        'next_after' => 'ID para continuar o próximo lote', 'note' => 'Observação',
        'objects' => 'Campos por ID', 'origins' => 'Origens', 'preview' => 'Prévia',
        'result' => 'Resultado', 'reviewed' => 'Regras analisadas', 'rolled_back' => 'Revertido',
        'rules' => 'Regras', 'source' => 'Caminho', 'source_id' => 'ID de origem',
        'status' => 'Status', 'title' => 'Título', 'warnings' => 'Avisos',
    ];
    private string $confirmation = '';
    private ?array $result = null;
    private string $message = '';
    private bool $error = false;

    public function __construct(
        private readonly RankMathSettingsImport $settings,
        private readonly RankMathImport $metadata,
        private readonly RankMathSchemaImport $schema,
        private readonly RankMathRedirectImport $redirects,
        private readonly ?Schema $graph=null,
    ) {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            $screen = add_submenu_page('csgs-seo', 'Migração do Rank Math', 'Migração', 'manage_options', self::PAGE, [$this, 'page']);
            if ($screen) {
                add_action('load-' . $screen, [$this, 'handle']);
            }
        });
    }

    public function handle(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Você não tem permissão para migrar dados.', '', ['response' => 403]);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            check_admin_referer('csgs_seo_migration');
            try {
                if (isset($_POST['exchange_export']) && $this->graph) {
                    $out=fopen('php://temp','w+b');
                    ExchangeCsv::write($out,$this->value('export_type'),(int)$this->value('after'),$this->graph);
                    rewind($out);
                    nocache_headers();
                    header('Content-Type: text/csv; charset=UTF-8');
                    header('Content-Disposition: attachment; filename="seo-maxxing-export.csv"');
                    fpassthru($out);fclose($out);exit;
                }
                $token = $this->value('confirmation');
                if ($token !== '') {
                    $this->result = $this->confirm($token);
                    $this->error = isset($this->result['error']) || !empty($this->result['blocked']);
                    $this->message = $this->result['error'] ?? ($this->error ? 'O lote foi bloqueado. Confira o relatório.' : 'Operação concluída. Confira o relatório do lote.');
                    return;
                }
                $this->preview();
            } catch (InvalidArgumentException | RuntimeException $exception) {
                $this->error = true;
                $this->message = $exception->getMessage();
            }
        }
    }

    private function preview(): void
    {
        $group = $this->value('group');
        $flags = $this->flags($group);
        $csv = in_array($group,['redirects','exchange'],true) ? $this->upload() : '';
        $this->result = $this->process($group, $flags, $csv);
        if (!$this->canApply($group, $this->result)) {
            $this->message = 'Prévia concluída. Nenhuma alteração disponível para confirmar.';
            return;
        }
        $token = wp_generate_uuid4();
        if (!set_transient('csgs_seo_migrate_' . $token, [
            'owner' => get_current_user_id(), 'group' => $group, 'flags' => $flags, 'upload' => $this->protect($csv,$token),
            'fingerprint' => $this->fingerprint($this->result),
        ], 20 * MINUTE_IN_SECONDS)) {
            throw new RuntimeException('Não foi possível reservar a prévia. Gere outra antes de confirmar.');
        }
        $this->confirmation = $token;
        $this->message = 'Confira a prévia antes de confirmar.';
    }

    public function page(): void
    {
        echo '<div class="wrap"><h1>Migração do Rank Math</h1>';
        echo '<p>Copie configurações e dados disponíveis neste WordPress. A prévia mostra os dados que podem ser migrados e os conflitos para revisão.</p>';
        if ($this->message !== '') {
            printf('<div class="notice notice-%s"><p>%s</p></div>', $this->error ? 'error' : 'info', esc_html($this->message));
        }
        if ($this->result !== null) {
            echo '<h2>Relatório da operação</h2>';
            $this->report(array_diff_key($this->result, ['_fingerprint' => true]));
        }
        if ($this->confirmation !== '') {
            echo '<form method="post">';
            $this->nonce();
            printf('<input type="hidden" name="confirmation" value="%s">', esc_attr($this->confirmation));
            submit_button('Confirmar operação');
            echo '</form><p>A prévia pode ser confirmada por 20 minutos.</p>';
        }
        echo '<form method="post"><h2>Exportar CSV compatível</h2>';
        $this->nonce();
        echo '<label>Grupo <select name="export_type"><option value="post">Conteúdos</option><option value="term">Termos</option><option value="user">Usuários</option><option value="rules">Regras</option></select></label>
            <label>Após o ID <input type="number" min="0" value="0" name="after"></label>
            <button class="button" name="exchange_export" value="1">Baixar CSV</button><p>Até 500 objetos, ou todas as regras. Use o backup próprio para preservar todo o histórico e os modelos.</p></form>';
        foreach (self::GROUPS as $group => $label) {
            $this->form($group, $label);
        }
        echo '</div>';
    }

    private function form(string $group, string $label): void
    {
        printf('<form method="post"%s><h2>%s</h2><input type="hidden" name="group" value="%s">',
            in_array($group,['redirects','exchange'],true) ? ' enctype="multipart/form-data"' : '', esc_html($label), esc_attr($group));
        $this->nonce();
        if ($group==='exchange') {
            echo '<p><label>Origem <select name="provider">';
            foreach (Exchange::SOURCES as $k=>$name) printf('<option value="%s">%s</option>',esc_attr($k),esc_html($name));
            echo '</select></label> <label>Grupo <select name="object"><option value="post">Conteúdos</option><option value="term">Termos</option><option value="user">Usuários</option></select></label></p>';
            echo '<p><label>CSV ou JSON <input type="file" name="csv" accept=".csv,.txt,.json"></label></p>
                <p>Use até 2 MiB e 500 linhas por arquivo. Para tabelas locais, processe até 100 registros por vez. Por padrão, só campos ausentes serão preenchidos. Contagens importadas são referências históricas. Mantenha o ID e o slug corretos.</p>';
            echo '<p><label><input type="checkbox" name="update-text" value="1"> Somente no CSV editorial, atualizar também títulos, descrições e imagens sociais já existentes. Colunas vazias não apagam dados. Confira os campos na prévia.</label></p>';
            $this->field($group,'after','A partir do ID seguinte','Para dados locais. Use o último ID do lote anterior.','number',min:0);
            $this->field($group,'pages','Unidades e páginas','Use pares como 15=91, 16=92. Sem destino a unidade ficará desativada.');
        } elseif ($group === 'settings') {
            echo '<p>Preenche opções ausentes de publicação, títulos, metadados e sitemap.</p>';
        } elseif ($group === 'metadata') {
            echo '<p><label for="migration-batch">Tipo de conteúdo</label> <select id="migration-batch" name="batch" aria-describedby="migration-batch-help">';
            echo '<option value="post">Posts e páginas</option><option value="term">Termos</option><option value="user">Usuários</option></select></p>';
            echo '<p class="description" id="migration-batch-help">Selecione o grupo para a migração em lote.</p>';
            $this->field($group, 'post-id', 'Post ou página específica', 'Informe um ID para importar um único conteúdo. Em branco, usa o grupo selecionado.', 'number', min: 1);
            $this->field($group, 'after', 'Começar após o ID', 'Use o próximo ID indicado no relatório para continuar um lote.', 'number', min: 0);
            $this->field($group, 'limit', 'Tamanho do lote', 'Escolha de 1 a 200 objetos. O padrão é 100.', 'number', '100', 1, 200);
        } elseif ($group === 'schema') {
            $this->field($group, 'ids', 'IDs dos modelos de origem', 'Separe por vírgulas. Em branco, analisa todos os modelos elegíveis.');
            $this->field($group, 'preview-posts', 'IDs das páginas para conferência', 'Separe por vírgulas para conferir em quais conteúdos os modelos se aplicariam.');
            echo '<p><label><input type="checkbox" name="explicit-shortcodes-only" value="1" aria-describedby="migration-alias-help"> Importar apenas aliases com vínculo explícito</label></p>';
            echo '<p class="description" id="migration-alias-help">Mantém o grafo e omite aliases que aparecem apenas nos metadados do modelo.</p>';
        } elseif ($group === 'redirects') {
            $this->field($group, 'ids', 'IDs das regras de origem', 'Separe por vírgulas. Em branco, inclui todas as regras da origem selecionada, até 1.000.');
            $this->field($group, 'csv', 'Exportação CSV do Rank Math Pro', 'Arquivo opcional de até 2 MiB. Em branco, usa a tabela local do Rank Math.', 'file');
            echo '<p>Consultas de redirecionamentos importados acompanham o destino. A prévia identifica as regras antigas intactas que terão essa opção atualizada.</p>';
            echo '<p><label><input type="checkbox" name="preserve-inert" value="1"> Manter fora do lote as origens administrativas inativas e as regras 410 exatas escritas como padrões entre ^ e $.</label></p>';
            echo '<p><label><input type="checkbox" name="activate-410" value="1"> Converter em regex e ativar somente os IDs 410 informados acima. Esta escolha pode trocar respostas 404 por 410 em famílias inteiras de URLs.</label></p>';
        } elseif ($group === 'monitor404') {
            echo '<p>Importa o monitor simples que ignora parâmetros. Copia o limite de registros e mantém os mais recentes, sem expiração por dias. Usa o último acesso disponível como primeira data conhecida. Não copia parâmetros, agentes de usuário nem referências.</p>';
            echo '<p><label><input type="checkbox" name="replace-policy" value="1"> Substituir a política local se já estiver configurada. O novo limite pode excluir registros antigos.</label></p>';
        } else {
            $this->field($group, 'rollback', 'Identificador do lote', 'Use o UUID informado no relatório da importação.', required: true);
        }
        submit_button('Gerar prévia', 'secondary', 'preview_' . $group);
        echo '</form><hr>';
    }

    private function field(string $group, string $key, string $label, string $help, string $type = 'text', string $value = '',
        ?int $min = null, ?int $max = null, bool $required = false): void
    {
        $id = 'migration-' . $group . '-' . $key;
        printf('<p><label for="%1$s">%2$s</label> <input id="%1$s" name="%3$s" type="%4$s" value="%5$s" aria-describedby="%1$s-help"%6$s%7$s%8$s%9$s></p><p class="description" id="%1$s-help">%10$s</p>',
            esc_attr($id), esc_html($label), esc_attr($key), esc_attr($type), esc_attr($value),
            $min !== null ? ' min="' . $min . '"' : '', $max !== null ? ' max="' . $max . '"' : '',
            $required ? ' required' : '', $type === 'file' ? ' accept=".csv,text/csv"' : '', esc_html($help));
    }

    private function nonce(): void
    {
        printf('<input type="hidden" name="_wpnonce" value="%s">', esc_attr(wp_create_nonce('csgs_seo_migration')));
    }

    private function flags(string $group): array
    {
        if (!isset(self::GROUPS[$group])) {
            throw new InvalidArgumentException('Escolha uma operação de migração.');
        }
        if ($group === 'metadata' && $this->value('post-id') !== '') {
            return ['post-id' => $this->value('post-id')];
        }
        $keys = match ($group) {
            'exchange'=>['provider','object','after','pages','update-text'],
            'metadata' => ['batch', 'after', 'limit'],
            'schema' => ['ids', 'preview-posts', 'explicit-shortcodes-only'],
            'redirects' => ['ids', 'preserve-inert', 'activate-410'],
            'monitor404' => ['replace-policy'],
            'schema_rollback', 'redirects_rollback', 'settings_rollback','metadata_rollback','monitor404_rollback','exchange_rollback' => ['rollback'],
            default => [],
        };
        $flags = array_filter(array_combine($keys, array_map([$this, 'value'], $keys)), static fn (string $value): bool => $value !== '');
        if (str_ends_with($group, '_rollback') && !wp_is_uuid($flags['rollback'] ?? '', 4)) {
            throw new InvalidArgumentException('Informe um identificador válido para o lote.');
        }
        return $flags;
    }

    private function value(string $key): string
    {
        $value = $_POST[$key] ?? '';
        if (!is_string($value) || strlen($value) > 10000) {
            throw new InvalidArgumentException('O valor enviado está fora do formato ou do limite.');
        }
        return trim(wp_unslash($value));
    }

    private function upload(): string
    {
        $file = $_FILES['csv'] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return '';
        }
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new InvalidArgumentException('Não foi possível receber o arquivo.');
        }
        $csv = file_get_contents($path, false, null, 0, 2 * MB_IN_BYTES + 1);
        if (!$csv || strlen($csv) > 2 * MB_IN_BYTES) {
            throw new InvalidArgumentException('Envie um arquivo CSV ou JSON de até 2 MiB.');
        }
        return $csv;
    }

    private function process(string $group, array $flags, string $csv): array
    {
        if (in_array($group,['settings_rollback','metadata_rollback','monitor404_rollback','exchange_rollback'],true)) {
            return ChangeJournal::rollback($flags['rollback'],isset($flags['apply']),substr($group,0,-9));
        }
        if ($group==='exchange' && $this->graph) {
            return (new Exchange($this->graph,$this->settings))->process($flags,$csv);
        }
        if ($group === 'monitor404') {
            require_once __DIR__ . '/RankMathMonitorImport.php';
            return (new RankMathMonitorImport(new Monitor404()))->process($flags);
        }
        $stream = $csv !== '' ? fopen('php://temp', 'w+b') : null;
        if ($csv !== '' && (!$stream || fwrite($stream, $csv) !== strlen($csv) || !rewind($stream))) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new RuntimeException('Não foi possível ler o CSV.');
        }
        try {
            return match ($group) {
                'settings' => $this->settings->process(isset($flags['apply']), true),
                'metadata' => $this->metadata->process($flags, true),
                'schema', 'schema_rollback' => $this->schema->process($flags, true),
                'redirects', 'redirects_rollback' => $this->redirects->process($flags, $stream),
            };
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function uploadKey(string $token): string
    {
        return hash_hmac('sha256','migration|'.get_current_blog_id().'|'.get_current_user_id().'|'.$token,wp_salt('auth'),true);
    }

    private function protect(string $input,string $token): string
    {
        if ($input==='') return '';
        if (!function_exists('sodium_crypto_secretbox')) throw new RuntimeException('A proteção de arquivos exige a extensão Sodium.');
        $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox($input,$nonce,$this->uploadKey($token)));
    }

    private function unprotect(string $encoded,string $token): string
    {
        if ($encoded==='') return '';
        $raw=base64_decode($encoded,true);
        if (!function_exists('sodium_crypto_secretbox_open') || !$raw ||
            strlen($raw)<=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES)
            throw new RuntimeException('Arquivo de prévia inválido. Gere uma nova prévia.');
        $size=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $data=sodium_crypto_secretbox_open(substr($raw,$size),substr($raw,0,$size),$this->uploadKey($token));
        if ($data===false) throw new RuntimeException('Não foi possível confirmar o arquivo. Gere uma nova prévia.');
        return $data;
    }

    private function confirm(string $token): array
    {
        $key = 'csgs_seo_migrate_' . $token;
        $pending = wp_is_uuid($token, 4) ? get_transient($key) : false;
        if (!is_array($pending) || $pending['owner'] !== get_current_user_id() || !delete_transient($key)) {
            throw new RuntimeException('A prévia expirou ou já foi confirmada. Gere outra prévia.');
        }
        ['group' => $group, 'flags' => $flags, 'fingerprint' => $fingerprint] = $pending;
        if (!is_string($pending['upload']??null)) throw new RuntimeException('Gere uma nova prévia após a atualização.');
        $csv=$this->unprotect($pending['upload'],$token);
        $current = $this->process($group, $flags, $csv);
        if (!$this->canApply($group, $current) || !hash_equals($fingerprint, $this->fingerprint($current))) {
            throw new RuntimeException('Os dados ou o destino mudaram. Gere outra prévia antes de aplicar.');
        }
        return $this->process($group, $flags + ['apply' => true], $csv);
    }

    private function canApply(string $group, array $result): bool
    {
        return match ($group) {
            'settings_rollback','metadata_rollback','monitor404_rollback','exchange_rollback' => !empty($result['changes']),
            'exchange'=>!empty($result['changes']),
            'settings' => (bool) (array) $result['groups'],
            'metadata' => !empty($result['fields']) || (bool) (array) ($result['objects'] ?? []),
            'schema', 'schema_rollback' => !$result['blocked'] && in_array('ready', array_column($result['items'], 'status'), true),
            'redirects' => !$result['preview']['conflict'] && !(array) $result['preview']['issues']
                && ($result['preview']['new'] !== [] || $result['preview']['upgraded'] !== []),
            'monitor404' => !$result['blocked'] && ($result['policy_change'] || $result['hits'] > 0),
            'redirects_rollback' => $result['result']['ids'] !== [],
        };
    }

    private function fingerprint(array $result): string
    {
        return hash('sha256', serialize($result));
    }

    private function report(array|object $items): void
    {
        echo '<ul class="ul-disc">';
        foreach ($items as $key => $item) {
            if (!is_int($key) || !array_is_list((array) $items)) {
                printf('<li><strong>%s</strong> ', esc_html(self::REPORT_LABELS[$key] ?? (string) $key));
            } else {
                echo '<li>';
            }
            if (is_array($item) || is_object($item)) {
                if ((array) $item === []) {
                    echo 'Nenhum';
                } else {
                    $this->report($item);
                }
            } else {
                echo esc_html(is_bool($item) ? ($item ? 'Sim' : 'Não') : (string) ($item ?? '—'));
            }
            echo '</li>';
        }
        echo '</ul>';
    }
}
