<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_CLI;

final class RankMathRedirectImport
{
    public function __construct(private readonly Redirects $redirects)
    {
    }

    /**
     * Preview, apply or roll back a batch of Rank Math redirects from the current database.
     *
     * ## OPTIONS
     *
     * [--ids=<ids>]
     * : Comma-separated legacy IDs.
     *
     * [--csv=<path>]
     * : Read a local Rank Math Pro redirections export instead of the database table.
     *
     * [--preserve-inert]
     * : Leave inactive administrative paths and exact regex-like 410 sources out of the batch.
     *
     * [--archive-410]
     * : Keep anchored exact 410 definitions as disabled patterns pending review.
     *
     * [--activate-410]
     * : Explicitly reinterpret selected anchored exact 410 sources as regex. Requires --ids.
     *
     * [--apply]
     * : Apply or roll back the batch.
     *
     * [--rollback=<batch>]
     * : Batch identifier printed by the apply operation.
     */
    public function __invoke(array $args, array $flags): void
    {
        try {
            $report = $this->process($flags);
        } catch (\RuntimeException $error) {
            WP_CLI::error($error->getMessage());
        }
        if (isset($report['preview'])) {
            WP_CLI::line(wp_json_encode($report['preview'], JSON_UNESCAPED_UNICODE));
        }
        if (isset($report['error'])) {
            WP_CLI::error($report['error']);
        }
        if (isset($report['result'])) {
            WP_CLI::line(wp_json_encode($report['result']));
        }
    }

    /** @param resource|null $csv A validated, open upload stream. */
    public function process(array $flags, $csv = null): array
    {
        if (isset($flags['apply']) && !ChangeJournal::active()) {
            global $wpdb;
            return ChangeJournal::batch(isset($flags['rollback'])?'redirects-revert':'redirects',[$wpdb->options],
                fn():array=>$this->process($flags,$csv));
        }
        $stored = get_option(Redirects::OPTION, null);
        if (isset($flags['apply'])) {
            ChangeJournal::watch(['option',Redirects::OPTION],$stored===null?[]:[$stored]);
        }
        $rules = is_array($stored) ? $stored : [];
        $apply = isset($flags['apply']);
        if (isset($flags['rollback'])) {
            return ['result' => $this->rollback($rules, $stored, (string) $flags['rollback'], $apply)];
        }

        if (isset($flags['ids']) && !preg_match('/^\s*[1-9]\d*(?:\s*,\s*[1-9]\d*)*\s*$/D', (string) $flags['ids'])) {
            throw new \RuntimeException('Informe os IDs de origem separados por vírgula.');
        }
        $ids = wp_parse_id_list($flags['ids'] ?? '');
        $preserve = in_array($flags['preserve-inert'] ?? null, ['1', true], true);
        $activate = in_array($flags['activate-410'] ?? null, ['1', true], true);
        $archive = in_array($flags['archive-410'] ?? null, ['1',true], true);
        if ($activate && (!$ids || $preserve || $archive)) {
            throw new \RuntimeException('Para ativar os padrões 410, selecione apenas os IDs desejados e desmarque a preservação.');
        }
        if (isset($flags['ids']) && !$ids) {
            throw new \RuntimeException('Informe os IDs de origem separados por vírgula.');
        }
        $rows = match (true) {
            $csv !== null => $this->csvRows($csv, $ids),
            isset($flags['csv']) => $this->csvFile((string) $flags['csv'], $ids),
            default => $this->databaseRows($ids),
        };
        if (!$rows || count($rows) > 1000 || ($ids && count($rows) !== count($ids))) {
            throw new \RuntimeException('Confira a origem e selecione entre 1 e 1.000 regras existentes por lote.');
        }

        $batch = wp_generate_uuid4();
        $inserted = [];
        $upgraded = [];
        $excluded = [];
        $issues = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $key = $this->key($id);
            $sources = $this->sources($row['sources']);
            if (!$sources || !in_array($row['status'], ['active', 'inactive', 'trashed'], true)) {
                $issues[$id] = 'A estrutura das origens ou o status precisa de revisão.';
                continue;
            }
            $single = count($sources) === 1 && $sources[0]['match'] === 'exact';
            $pattern = $sources[0]['source'];
            $administrative = $single && $row['status'] === 'inactive' && (int) $row['header_code'] === 301
                && preg_match('~^wp-admin(?:/|$)~i', Redirects::normalize($pattern));
            $anchored = $single && $row['status'] === 'active' && (int) $row['header_code'] === 410
                && str_starts_with($pattern, '^') && str_ends_with($pattern, '$');
            if ($activate && !$anchored) {
                $issues[$id] = 'Selecione somente regras 410 ativas com uma origem exata entre ^ e $.';
                continue;
            }
            $pending = $archive && $anchored;
            if ($preserve && ($administrative || ($anchored && !$pending)) && !isset($rules[$key])) {
                $excluded[$id] = ['source' => $pattern, 'note' => $administrative
                    ? 'Origem administrativa inativa. Mantida fora da aplicação.'
                    : 'Origem exata. Não foi convertida em regex. As rotas da família continuam sem esta regra.'];
                continue;
            }
            if ($activate || $pending) {
                $sources[0]['match'] = 'regex';
            }
            $categories = $row['categories'] ?? array_values(array_filter(array_map('trim', explode(',', $row['category'] ?? '')), 'strlen'));
            if (array_filter($categories, static fn (string $label) => strlen($label) > 128)) {
                $issues[$id] = 'Uma das categorias excede 128 bytes.';
                continue;
            }
            $rule = $this->redirects->validate(array_shift($sources) + [
                'extra_sources' => $sources,
                'destination' => $row['url_to'],
                'code' => $row['header_code'],
                'preserve_query' => (int) $row['header_code'] < 400 ? '1' : '0',
                'active' => !$pending && $row['status'] === 'active' ? '1' : '0',
                'trashed' => $row['status'] === 'trashed' ? '1' : '0',
                'category' => array_shift($categories) ?? '',
                'extra_categories' => $categories,
            ]);
            if (is_wp_error($rule)) {
                $issues[$id] = $rule->get_error_message();
                continue;
            }
            $signature = hash('sha256', serialize($rule));
            if (isset($rules[$key])) {
                $old = $rules[$key];
                $legacy = $old['legacy'] ?? [];
                $oldSignature = $this->signature($old);
                if (($legacy['id'] ?? null) !== $id || ($legacy['signature'] ?? '') !== $oldSignature) {
                    $issues[$id] = 'Regra local ou modificada. Nenhuma alteração automática.';
                } elseif ($oldSignature === $signature) {
                    continue;
                } elseif ($rule['preserve_query'] && $this->signature(array_replace($rule, ['preserve_query' => false])) === $oldSignature) {
                    $legacy['signature'] = $signature;
                    $legacy['query_upgrade'] = $batch;
                    $rules[$key] = $rule + ['legacy' => $legacy];
                    $upgraded[$key] = $id;
                } else {
                    $issues[$id] = 'A origem ou a regra já importada mudou. Revise a diferença.';
                }
                continue;
            }
            $rule['legacy'] = [
                'id' => $id,
                'batch' => $batch,
                'signature' => $signature,
                'hits' => isset($row['hits']) ? (int) $row['hits'] : null,
                'created' => $row['created'] ?? null,
                'updated' => $row['updated'] ?? null,
                'last_accessed' => $row['last_accessed'] ?? null,
            ];
            if ($pending) {
                $rule['legacy']['original_match'] = 'exact';
                $rule['legacy']['original_status'] = 'active';
            }
            $rules[$key] = $rule;
            $inserted[$key] = $id;
        }
        $error = $this->redirects->checkRules($rules, array_keys($inserted));
        $preview = [];
        foreach ($inserted + $upgraded as $key => $id) {
            $rule = $rules[$key];
            $preview[$id] = [
                'origins' => $this->redirects->sources($rule),
                'destination' => $rule['destination'],
                'status' => $rule['trashed'] ? 'trashed' : ($rule['active'] ? 'active' : 'inactive'),
                'code' => $rule['code'],
                'preserve_query' => $rule['preserve_query'],
                'categories' => array_values(array_filter([$rule['category'], ...($rule['extra_categories'] ?? [])], 'strlen')),
            ];
        }
        $report = ['preview' => [
            'reviewed' => count($rows), 'new' => array_values($inserted), 'issues' => (object) $issues,
            'upgraded' => array_values($upgraded), 'excluded' => (object) $excluded,
            'activate_410' => $activate,
            'conflict' => $error?->get_error_message(), 'rules' => (object) $preview,
        ]];
        if (!$apply) {
            return $report;
        }
        if ($issues || $error !== null) {
            return $report + ['error' => 'Revise as regras apontadas na prévia antes de aplicar.'];
        }
        $changed = count($inserted) + count($upgraded);
        if ($changed && !$this->redirects->store($stored, $rules)) {
            return $report + ['error' => 'A lista de redirecionamentos mudou. Gere outra prévia.'];
        }
        return $report + ['result' => ['applied' => $changed, 'batch' => $changed ? $batch : null]];
    }

    private function databaseRows(array $ids): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'rank_math_redirections';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            throw new \RuntimeException('A tabela local de redirecionamentos do Rank Math não foi encontrada.');
        }
        $where = $ids ? ' WHERE id IN (' . implode(',', $ids) . ')' : '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,sources,url_to,header_code,status,hits,created,updated,last_accessed FROM %i$where ORDER BY id LIMIT 1001",
            $table,
        ), ARRAY_A);
        if (!$rows || $wpdb->last_error) {
            return [];
        }
        // Rank Math may be inactive and its taxonomy unregistered during migration.
        $terms = $wpdb->get_results($wpdb->prepare(
            "SELECT t.term_id, t.slug, tt.parent FROM %i t JOIN %i tt ON t.term_id=tt.term_id
             WHERE tt.taxonomy='rank_math_redirection_category'", $wpdb->terms, $wpdb->term_taxonomy,
        ), OBJECT_K);
        if ($terms) {
            $relations = $wpdb->get_results($wpdb->prepare(
                "SELECT r.object_id, tt.term_id FROM %i r JOIN %i tt ON tt.term_taxonomy_id=r.term_taxonomy_id
                 WHERE tt.taxonomy='rank_math_redirection_category' AND r.object_id IN ("
                 . implode(',', array_map('intval', array_column($rows, 'id'))) . ') ORDER BY tt.term_id',
                $wpdb->term_relationships, $wpdb->term_taxonomy,
            ));
            $labels = [];
            foreach ($relations as $relation) {
                $path = [];
                $term = $relation->term_id;
                while (isset($terms[$term]) && !isset($path[$term])) {
                    $path[$term] = rawurldecode($terms[$term]->slug);
                    $term = $terms[$term]->parent;
                }
                $labels[$relation->object_id][] = implode(' / ', array_reverse($path));
            }
            foreach ($rows as &$row) {
                $row['categories'] = $labels[$row['id']] ?? [];
            }
            unset($row);
        }
        return $rows;
    }

    private function csvFile(string $path, array $ids): array
    {
        $file = realpath($path);
        $length = $file && is_file($file) && is_readable($file) ? filesize($file) : false;
        if (!$length || $length > 2 * MB_IN_BYTES || !($stream = fopen($file, 'rb'))) {
            throw new \RuntimeException('Informe um CSV local de até 2 MiB.');
        }
        try {
            return $this->csvRows($stream, $ids);
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private function csvRows($stream, array $ids): array
    {
        $required = ['id', 'source', 'matching', 'destination', 'type', 'status'];
        $header = fgetcsv($stream, null, ',', '"', '');
        if (!is_array($header)) {
            throw new \RuntimeException('O arquivo precisa do cabeçalho de exportação do Rank Math Pro.');
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        if (array_diff($required, $header) || count(array_unique($header)) !== count($header)) {
            throw new \RuntimeException('O arquivo precisa do cabeçalho de exportação do Rank Math Pro.');
        }
        $rows = [];
        $number = 1;
        while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
            ++$number;
            if ($values === [null]) {
                continue;
            }
            if (count($values) !== count($header) || $number > 10001 || !preg_match('//u', implode('', $values))) {
                throw new \RuntimeException("Registro CSV $number inválido ou fora do limite.");
            }
            $value = array_combine($header, $values);
            $id = filter_var($value['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new \RuntimeException("O registro CSV $number precisa de um ID positivo.");
            }
            if ($ids && !in_array($id, $ids, true)) {
                continue;
            }
            $row = ['id' => $id, 'url_to' => $value['destination'], 'header_code' => $value['type'],
                'status' => $value['status'], 'category' => $value['category'] ?? ''];
            if (isset($rows[$id]) && array_intersect_key($rows[$id], $row) !== $row) {
                throw new \RuntimeException("O registro CSV $number contradiz outras origens da regra $id.");
            }
            $rows[$id] ??= $row;
            $rows[$id]['patterns'][] = ['pattern' => $value['source'], 'comparison' => $value['matching'], 'ignore' => $value['ignore'] ?? ''];
            if (count($rows[$id]['patterns']) > 100) {
                throw new \RuntimeException("A regra $id excede 100 origens.");
            }
        }
        ksort($rows, SORT_NUMERIC);
        return array_map(static function (array $row): array {
            $row['sources'] = serialize($row['patterns']);
            unset($row['patterns']);
            return $row;
        }, $rows);
    }

    private function sources(string $serialized): array
    {
        if (strlen($serialized) > 32768 || !is_serialized($serialized)) {
            return [];
        }
        $decoded = @unserialize($serialized, ['allowed_classes' => false, 'max_depth' => 4]);
        if (!is_array($decoded) || count($decoded) > 100) {
            return [];
        }
        $sources = [];
        foreach ($decoded as $source) {
            if (!is_array($source) || !is_string($source['pattern'] ?? null) || !is_string($source['comparison'] ?? null)) {
                return [];
            }
            $sources[] = ['source' => wp_specialchars_decode($source['pattern'], ENT_QUOTES),
                'match' => $source['comparison'], 'ignore_case' => ($source['ignore'] ?? '') === 'case' ? '1' : '0'];
        }
        return $sources;
    }

    private function rollback(array $rules, mixed $stored, string $batch, bool $apply): array
    {
        if (!wp_is_uuid($batch)) {
            throw new \RuntimeException('Informe o identificador do lote.');
        }
        $removed = [];
        foreach ($rules as $key => $rule) {
            $restore = ($rule['legacy']['query_upgrade'] ?? '') === $batch;
            if (!$restore && ($rule['legacy']['batch'] ?? '') !== $batch) {
                continue;
            }
            if ($this->signature($rule) !== $rule['legacy']['signature']) {
                throw new \RuntimeException('O lote tem alterações posteriores. Nenhuma regra foi removida.');
            }
            $removed[] = $rule['legacy']['id'];
            if ($restore) {
                unset($rule['legacy']['query_upgrade']);
                $rule['preserve_query'] = false;
                $rule['legacy']['signature'] = $this->signature($rule);
                $rules[$key] = $rule;
            } else {
                unset($rules[$key]);
            }
        }
        if (!$removed) {
            throw new \RuntimeException('Nenhuma regra desse lote foi encontrada.');
        }
        if ($apply && !$this->redirects->store($stored, $rules)) {
            throw new \RuntimeException('A lista de redirecionamentos mudou. Gere outra prévia.');
        }
        return ['ids' => $removed, 'rolled_back' => $apply];
    }

    private function signature(array $rule): string
    {
        unset($rule['legacy']);
        return hash('sha256', serialize($rule));
    }

    private function key(int $id): string
    {
        $digest = hash('sha256', 'csgs-seo:rank-math-redirect:' . $id);
        return substr($digest, 0, 8) . '-' . substr($digest, 8, 4) . '-4' . substr($digest, 13, 3)
            . '-8' . substr($digest, 17, 3) . '-' . substr($digest, 20, 12);
    }
}
