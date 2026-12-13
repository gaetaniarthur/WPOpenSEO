<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;
use RuntimeException;
use WP_CLI;
use WP_Post;
use function WP_CLI\Utils\format_items;

final class RankMathSchemaImport
{
    private const SOURCE = 'rank_math_schema';
    private const PREFIX = 'rank_math_schema_';
    private const SHORTCUT = 'rank_math_shortcode_schema_';

    public function __construct(private readonly Schema $schema)
    {
    }

    /**
     * Simula, importa ou reverte modelos de dado estruturado do Rank Math no banco atual.
     *
     * ## OPTIONS
     *
     * [--ids=<ids>]
     * : IDs de origem separados por vírgula.
     *
     * [--preview-posts=<ids>]
     * : IDs de posts/páginas para avaliar as condições. Não escreve no banco.
     *
     * [--format=<format>]
     * : table ou json.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     * ---
     *
     * [--apply]
     * : Grava ou reverte o lote. Sem a opção, só mostra o resultado previsto.
     *
     * [--explicit-shortcodes-only]
     * : Preserva os shortcodes com vínculo explícito no banco de origem.
     *
     * [--rollback=<batch>]
     * : Identificador de um lote gravado pelo comando.
     */
    public function __invoke(array $args, array $assoc): void
    {
        try {
            $result = $this->process($assoc);
        } catch (InvalidArgumentException | RuntimeException $error) {
            WP_CLI::error($error->getMessage());
        }
        if (($assoc['format'] ?? 'table') === 'json') {
            WP_CLI::line((string) wp_json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $rows = array_map(static function (array $row): array {
                $row['matched'] = implode(', ', $row['matched']);
                $row['aliases'] = implode(', ', $row['aliases']);
                return $row;
            }, $result['items']);
            format_items('table', $rows, ['source_id', 'meta_id', 'destination_id', 'title', 'status', 'matched', 'aliases', 'note']);
            if ($result['batch'] !== null) {
                WP_CLI::line('Lote ' . $result['batch']);
            }
        }
        if (isset($assoc['apply']) && $result['blocked']) {
            WP_CLI::halt(1);
        }
    }

    public function process(array $flags, bool $withFingerprint = false): array
    {
        $ids = $this->parseIds($flags['ids'] ?? null);
        $preview = $this->previewPosts($this->parseIds($flags['preview-posts'] ?? null));
        $rollback = $flags['rollback'] ?? null;
        if ($rollback !== null && (!wp_is_uuid($rollback, 4) || $ids || $preview)) {
            throw new InvalidArgumentException('Informe o UUID do lote sem filtros de IDs ao reverter.');
        }
        $explicitOnly = isset($flags['explicit-shortcodes-only']);
        return isset($flags['apply'])
            ? $this->withLock(function () use ($ids,$preview,$rollback,$explicitOnly,$withFingerprint): array {
                global $wpdb;
                return ChangeJournal::batch($rollback===null?'schema':'schema-revert',[$wpdb->posts,$wpdb->postmeta],
                    fn ():array=>$this->run($ids,$preview,$rollback,true,$explicitOnly,$withFingerprint));
            })
            : $this->run($ids, $preview, $rollback, false, $explicitOnly, $withFingerprint);
    }

    private function run(array $ids, array $preview, ?string $rollback, bool $apply, bool $explicitOnly, bool $withFingerprint): array
    {
        $existing = $this->existing();
        $items = $rollback !== null ? $this->rollbackPlan($existing, $rollback) : $this->plan($ids, $preview, $existing, $explicitOnly);
        $fingerprint = $withFingerprint ? ['_fingerprint' => $this->hash($items)] : [];
        $blocked = !$items || array_intersect(array_column($items, 'status'), ['review', 'conflict']) !== [];
        $batch = $rollback;
        if ($apply && !$blocked && in_array('ready', array_column($items, 'status'), true)) {
            $batch ??= wp_generate_uuid4();
            if ($rollback !== null) {
                $items = $this->revert($items);
            } else {
                $items = $this->apply($items, $batch);
                if (!in_array('imported', array_column($items, 'status'), true)) {
                    $batch = null;
                }
            }
        }
        return ['mode' => $rollback !== null ? ($apply ? 'rollback' : 'rollback-preview') : ($apply ? 'apply' : 'preview'),
            'batch' => $batch, 'blocked' => $blocked, 'items' => array_values(array_map(static function (array $item): array {
                unset($item['model'], $item['record'], $item['previous_record']);
                return $item;
            }, $items))] + $fingerprint;
    }

    private function plan(array $ids, array $preview, array $existing, bool $explicitOnly): array
    {
        $items = [];
        $seen = [];
        $aliases = [];
        foreach ($this->sourceRows($ids) as $index => $row) {
            $source = (int) $row['source_id'];
            $meta = (int) $row['meta_id'];
            $key = $source > 0 ? "$source:$meta" : "reference:$index";
            $seen[$source] = true;
            $item = $this->item($source, $meta, sanitize_text_field($row['title']));
            try {
                if ($source === 0) {
                    $item['aliases'] = $row['aliases'];
                    throw new InvalidArgumentException('O shortcode aponta para um metadado ausente ou fora dos tipos suportados.');
                }
                if ($row['source_status'] !== 'publish' || $row['protected']) {
                    throw new InvalidArgumentException('Origem fora de publicação pública.');
                }
                if ($row['source_type'] === self::SOURCE && (int) $row['payloads'] !== 1) {
                    throw new InvalidArgumentException('O modelo não tem exatamente um metadado de Schema.');
                }
                $raw = LegacySchema::decode((string) $row['payload']);
                $metadata = $raw['metadata'] ?? [];
                if (!is_array($metadata)) {
                    throw new InvalidArgumentException('Metadados do modelo inválidos.');
                }
                $template = $row['source_type'] === self::SOURCE;
                $conditions = $metadata['displayConditions'] ?? [];
                [$rules, $insertions] = $template
                    ? LegacySchema::templateConditions($conditions, $metadata['title'] ?? '')
                    : [LegacySchema::conditions($conditions), []];
                $graph = LegacySchema::graph($raw);
                $names = $row['aliases'];
                $embedded = $metadata['shortcode'] ?? '';
                if ($embedded !== '' && !in_array($embedded, $names, true)) {
                    if ($explicitOnly) {
                        $item['omitted_aliases'] = is_string($embedded) ? [$embedded] : [];
                        $item['note'] = 'Alias embutido sem vínculo explícito; o grafo continua elegível por suas condições.';
                    } else {
                        $names[] = $embedded;
                    }
                }
                if (array_filter($names, static fn ($name): bool => !LegacySchema::alias($name))) {
                    throw new InvalidArgumentException('Identificador de shortcode inválido.');
                }
                $names = array_values(array_unique($names));
                sort($names);
                $model = ['enabled' => true, 'type' => 'legacy_graph', 'scope' => 'selected', 'include' => [], 'exclude' => [], 'faq' => [],
                    'graph' => $graph, 'rules' => $rules, 'aliases' => $names, 'source_owner' => $source,
                    'source_kind' => $template ? 'template' : 'shortcode'];
                if ($insertions) {
                    $model['insertions'] = $item['insertions'] = $insertions;
                }
                $item['model'] = $model;
                $item['aliases'] = $names;
                $item['rules'] = $rules;
                $item['matched'] = array_keys(array_filter($preview, static fn (WP_Post $post): bool =>
                    ($model['source_kind'] === 'shortcode' && $model['source_owner'] === $post->ID) || LegacySchema::matches($post, $rules)));
                $item['record'] = ['source_id' => $source, 'meta_id' => $meta, 'fingerprint' => $this->hash([$item['title'], $model, hash('sha256', $row['payload'])]),
                    'snapshot' => $this->hash([$item['title'], $model])];
                if (in_array($metadata['isPrimary'] ?? null, [true, '1', 1], true)) {
                    if (array_filter(SchemaPresets::ARTICLES, static fn (string $type): bool => LegacySchema::hasType($graph[0], $type))) {
                        $item['record']['primary_article'] = true;
                    } elseif (LegacySchema::hasType($graph[0], 'Service')) {
                        $item['record']['primary_service'] = true;
                    }
                }
                foreach ($names as $name) {
                    $aliases[$name][$key] = true;
                }
                if (isset($existing[$key])) {
                    $old = $existing[$key];
                    $item['destination_id'] = $old['post']->ID;
                    if ($old['duplicate'] || $old['record']['fingerprint'] !== $item['record']['fingerprint']) {
                        $item['status'] = 'conflict';
                        $item['note'] = 'Origem alterada ou vínculo duplicado. A edição local foi preservada.';
                    } elseif ($old['post']->post_status === 'draft' && in_array($old['record']['state'], ['staged', 'reverted'], true)
                        && $this->unmodified($old)) {
                        $item['note'] = 'Reutiliza o modelo em rascunho e conserva seu ID.';
                    } elseif ($old['post']->post_status === 'publish' && $old['record']['state'] === 'active'
                        && $this->primaryFlags($item['record'], $old['record']) && $this->unmodified($old)) {
                        $item['previous_record'] = $old['record'];
                        $item['note'] = 'Recupera a indicação de Schema principal e conserva o modelo, o ID e o lote original.';
                    } else {
                        $item['status'] = 'unchanged';
                        $item['note'] = 'Já importado. O estado e as edições locais foram preservados.';
                    }
                }
            } catch (InvalidArgumentException $error) {
                $item['status'] = 'review';
                $item['note'] = $error->getMessage();
            }
            $items[$key] = $item;
        }
        foreach ($existing as $key => $entry) {
            if ($entry['post']->post_status !== 'trash') {
                foreach ($entry['model']['aliases'] ?? [] as $name) {
                    $aliases[$name][$key] = true;
                }
            }
        }
        foreach ($aliases as $alias => $keys) {
            if (count($keys) < 2) {
                continue;
            }
            foreach (array_keys($keys) as $key) {
                if (isset($items[$key])) {
                    $items[$key]['status'] = 'conflict';
                    $items[$key]['note'] = "Shortcode ambíguo: $alias.";
                }
            }
        }
        foreach (array_diff($ids, array_keys($seen)) as $id) {
            $items[] = array_replace($this->item($id, 0, ''), ['status' => 'review', 'note' => 'ID de origem não encontrado.']);
        }
        return $items;
    }

    private function sourceRows(array $ids): array
    {
        global $wpdb;
        $limit = 1000;
        $shortcut = $wpdb->esc_like(self::SHORTCUT) . '%';
        $aliasRows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_key, LEFT(meta_value, 24) AS target FROM $wpdb->postmeta WHERE meta_key LIKE %s LIMIT %d", $shortcut, $limit + 1,
        ), ARRAY_A);
        if ($wpdb->last_error || count($aliasRows ?? []) > $limit) {
            throw new RuntimeException('Falha ou limite excedido ao ler referências de shortcode.');
        }
        $aliases = [];
        $unlinked = [];
        foreach ($aliasRows ?? [] as $row) {
            $name = substr($row['meta_key'], strlen(self::SHORTCUT));
            $target = LegacySchema::id($row['target']);
            if ($target) {
                $aliases[$target][] = $name;
            } else {
                $unlinked[] = $name;
            }
        }
        $idList = $ids ? implode(',', $ids) : '';
        $metaList = $aliases ? implode(',', array_keys($aliases)) : '0';
        $only = $ids ? "AND p.ID IN ($idList)" : '';
        // Lists are bounded positive integers from parseIds() or LegacySchema::id().
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID AS source_id, p.post_type AS source_type, p.post_title AS title, p.post_status AS source_status,
              (p.post_password <> '') AS protected, m.meta_id,
              CASE WHEN LENGTH(m.meta_value) <= %d THEN m.meta_value ELSE NULL END AS payload,
              COUNT(m.meta_id) OVER (PARTITION BY p.ID) AS payloads
             FROM $wpdb->posts p LEFT JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key LIKE %s
             WHERE (p.post_type = %s OR (p.post_type IN ('post','page') AND m.meta_id IN ($metaList))) $only
             ORDER BY p.ID, m.meta_id LIMIT %d",
            LegacySchema::MAX_BYTES, $wpdb->esc_like(self::PREFIX) . '%', self::SOURCE, $limit + 1,
        ), ARRAY_A);
        if ($wpdb->last_error || count($rows ?? []) > $limit) {
            throw new RuntimeException('Falha ou limite excedido ao ler modelos. Selecione um lote menor com --ids.');
        }
        $rows ??= [];
        $selectedMeta = [];
        foreach ($rows as &$row) {
            $meta = (int) $row['meta_id'];
            $row['aliases'] = $aliases[$meta] ?? [];
            $selectedMeta[$meta] = true;
        }
        unset($row);
        foreach ($ids ? [] : array_diff_key($aliases, $selectedMeta) as $meta => $names) {
            $rows[] = ['source_id' => 0, 'source_type' => '', 'source_status' => '', 'protected' => false, 'title' => '',
                'meta_id' => $meta, 'payload' => null, 'payloads' => 0, 'aliases' => $names];
        }
        foreach ($ids ? [] : $unlinked as $name) {
            $rows[] = ['source_id' => 0, 'source_type' => '', 'source_status' => '', 'protected' => false, 'title' => '',
                'meta_id' => 0, 'payload' => null, 'payloads' => 0, 'aliases' => [$name]];
        }
        return $rows;
    }

    private function existing(): array
    {
        $result = [];
        $posts = get_posts(['post_type' => Schema::MODEL, 'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'numberposts' => -1, 'meta_key' => LegacySchema::META, 'update_post_term_cache' => false]);
        foreach ($posts as $post) {
            $record = get_post_meta($post->ID, LegacySchema::META, true);
            if (!is_array($record) || !isset($record['source_id'], $record['meta_id'], $record['fingerprint'], $record['snapshot'], $record['state'], $record['batch'])) {
                throw new RuntimeException('Foi encontrado um vínculo de importação incompleto.');
            }
            $key = $record['source_id'] . ':' . $record['meta_id'];
            if (isset($result[$key])) {
                $result[$key]['duplicate'] = true;
            } else {
                $result[$key] = ['post' => $post, 'record' => $record, 'model' => $this->schema->model($post->ID), 'duplicate' => false];
            }
        }
        return $result;
    }

    private function primaryFlags(array $incoming, array $stored): array
    {
        return array_diff_key(array_intersect_key($incoming, ['primary_article' => true, 'primary_service' => true]), $stored);
    }

    private function apply(array $items, string $batch): array
    {
        $staged = [];
        $upgraded = [];
        try {
            foreach ($items as $key => &$item) {
                if ($item['status'] !== 'ready') {
                    continue;
                }
                if ($item['destination_id']) {
                    $this->watchModel((int)$item['destination_id']);
                }
                if (isset($item['previous_record'])) {
                    $id = $item['destination_id'];
                    $previous = $item['previous_record'];
                    $record = $previous + $this->primaryFlags($item['record'], $previous);
                    if (get_post_status($id) !== 'publish'
                        || !hash_equals($previous['snapshot'], $this->hash([get_post_field('post_title', $id, 'raw'), $this->schema->model($id)]))
                        || !update_post_meta($id, LegacySchema::META, wp_slash($record), $previous)) {
                        throw new RuntimeException('O vínculo do Schema principal mudou. Gere uma nova prévia.');
                    }
                    $upgraded[$id] = [$previous, $record];
                    if (get_post_meta($id, LegacySchema::META, true) !== $record) {
                        throw new RuntimeException('Não foi possível confirmar o vínculo do Schema principal.');
                    }
                    $item['status'] = 'updated';
                    continue;
                }
                $record = $item['record'] + ['batch' => $batch, 'state' => 'staged'];
                $id = $item['destination_id'];
                if (!$id) {
                    $id = wp_insert_post(wp_slash(['post_type' => Schema::MODEL, 'post_status' => 'draft', 'post_title' => $item['title'],
                        'meta_input' => [Schema::META => $item['model'], LegacySchema::META => $record]]), true);
                    if (is_wp_error($id) || !$id) {
                        throw new RuntimeException('Não foi possível criar o rascunho.');
                    }
                    ChangeJournal::createdModel($id);
                } else {
                    update_post_meta($id, LegacySchema::META, wp_slash($record));
                }
                $staged[$key] = $id;
                if ($this->schema->model($id) !== $item['model'] || get_post_meta($id, LegacySchema::META, true) !== $record) {
                    throw new RuntimeException('Não foi possível confirmar a gravação do modelo e de sua origem.');
                }
                $item['destination_id'] = $id;
            }
            unset($item);
            foreach ($staged as $key => $id) {
                $this->setStatus($id, 'publish');
                $this->setState($id, 'active');
                $items[$key]['status'] = 'imported';
            }
        } catch (RuntimeException $error) {
            foreach ($upgraded as $id => [$previous, $record]) {
                update_post_meta($id, LegacySchema::META, wp_slash($previous), $record);
            }
            foreach ($staged as $id) {
                if (get_post_status($id) === 'publish') {
                    $this->setStatus($id, 'draft');
                }
                $record = get_post_meta($id, LegacySchema::META, true);
                if (is_array($record)) {
                    $this->setState($id, 'staged');
                }
            }
            throw new RuntimeException($error->getMessage() . " Lote $batch.", 0, $error);
        }
        if ($upgraded) {
            do_action('csgs_seo_schema_models_changed');
        }
        return $items;
    }

    private function rollbackPlan(array $existing, string $batch): array
    {
        $items = [];
        foreach ($existing as $key => $entry) {
            $record = $entry['record'];
            if ($record['batch'] !== $batch) {
                continue;
            }
            $post = $entry['post'];
            $item = $this->item($record['source_id'], $record['meta_id'], $post->post_title);
            $item['destination_id'] = $post->ID;
            $item['aliases'] = $entry['model']['aliases'] ?? [];
            if ($entry['duplicate'] || !$this->unmodified($entry) || !in_array($post->post_status, ['publish', 'draft'], true)) {
                $item['status'] = 'conflict';
                $item['note'] = 'O modelo mudou desde a importação. A reversão não sobrescreve edições.';
            } elseif ($record['state'] === 'reverted') {
                $item['status'] = 'unchanged';
                $item['note'] = 'O modelo já está revertido.';
            } elseif ($record['state'] === 'active' && $post->post_status !== 'publish') {
                $item['status'] = 'conflict';
                $item['note'] = 'O status de publicação mudou.';
            }
            $items[$key] = $item;
        }
        return $items;
    }

    private function watchModel(int $id): void
    {
        $p=get_post($id);
        if (!$p || $p->post_type!==Schema::MODEL) {
            throw new RuntimeException('O modelo selecionado não existe mais.');
        }
        ChangeJournal::watch(['model',$id],[['post_title'=>$p->post_title,'post_status'=>$p->post_status,
            'post_name'=>$p->post_name,'menu_order'=>(string)$p->menu_order]]);
        foreach ([Schema::META,LegacySchema::META] as $meta) {
            ChangeJournal::watch(['post',$id,$meta],[get_post_meta($id,$meta,true)]);
        }
    }

    private function revert(array $items): array
    {
        foreach ($items as &$item) {
            if ($item['status'] === 'ready') {
                $id = $item['destination_id'];
                $this->watchModel($id);
                $this->setState($id, 'reverting');
                $this->setStatus($id, 'draft');
                $this->setState($id, 'reverted');
                $item['status'] = 'reverted';
            }
        }
        return $items;
    }

    private function setStatus(int $id, string $status): void
    {
        if (is_wp_error(wp_update_post(['ID' => $id, 'post_status' => $status], true)) || get_post_status($id) !== $status) {
            throw new RuntimeException('Não foi possível atualizar o status do modelo #' . $id . '.');
        }
    }

    private function setState(int $id, string $state): void
    {
        $record = get_post_meta($id, LegacySchema::META, true);
        $record['state'] = $state;
        update_post_meta($id, LegacySchema::META, wp_slash($record));
        if (get_post_meta($id, LegacySchema::META, true) !== $record) {
            throw new RuntimeException('Não foi possível confirmar o estado da importação do modelo #' . $id . '.');
        }
    }

    private function unmodified(array $entry): bool
    {
        return hash_equals($entry['record']['snapshot'], $this->hash([$entry['post']->post_title, $entry['model']]));
    }

    private function withLock(callable $callback): array
    {
        global $wpdb;
        $name = 'csgs_schema_' . substr(hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 35);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name)) !== 1) {
            throw new RuntimeException('Outra importação está em execução ou o banco não pôde reservar a operação.');
        }
        try {
            return $callback();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    private function hash(array $data): string
    {
        return hash('sha256', serialize($data));
    }

    private function item(int $source, int $meta, string $title): array
    {
        return ['source_id' => $source, 'meta_id' => $meta, 'destination_id' => 0, 'title' => $title, 'status' => 'ready',
            'matched' => [], 'aliases' => [], 'rules' => [], 'note' => ''];
    }

    private function parseIds(?string $input): array
    {
        if ($input === null) {
            return [];
        }
        $ids = array_map(static fn (string $id): ?int => LegacySchema::id(trim($id)), explode(',', $input));
        if (count($ids) > 250 || in_array(null, $ids, true) || in_array(0, $ids, true)) {
            throw new InvalidArgumentException('Informe até 250 IDs positivos separados por vírgula.');
        }
        return array_values(array_unique($ids));
    }

    private function previewPosts(array $ids): array
    {
        $posts = [];
        $blog = get_option('show_on_front') === 'page' ? (int) get_option('page_for_posts') : 0;
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post instanceof WP_Post || !in_array($post->post_type, Settings::TYPES, true)) {
                throw new InvalidArgumentException('ID informado para simulação não é de um post ou página.');
            }
            if ($post->post_status === 'publish' && $post->post_password === '' && $id !== $blog) {
                $posts[$id] = $post;
            }
        }
        return $posts;
    }
}
