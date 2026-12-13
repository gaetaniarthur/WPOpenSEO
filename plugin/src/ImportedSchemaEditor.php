<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;

/** The form projects an imported node. The graph stays authoritative, including placeholders and nested offers. */
final class ImportedSchemaEditor
{
    private const TYPES = ['Service', 'FAQPage', 'Article', 'BlogPosting', 'NewsArticle', 'CollectionPage', 'WebPage'];

    private static function formType(array $graph): string
    {
        $type = $graph[0]['@type'] ?? null;
        if (count($graph) > 1 && count($graph) <= 50 && array_is_list($graph)) {
            foreach ($graph as $node) {
                if (!is_string($node['@type'] ?? null)) return 'custom_graph';
            }
            return 'multi_graph';
        }
        if (count($graph) !== 1 || !is_string($type) || $type === 'custom_graph') {
            return 'custom_graph';
        }
        return isset(SchemaPresets::LABELS[$type]) || in_array($type, self::TYPES, true)
            || in_array($type, ['ProductGroup', 'MusicRecording', 'MusicAlbum', 'PodcastEpisode', 'Dataset',
                'JobPosting', 'Recipe', 'VideoObject', 'LocalBusiness', 'Organization', 'Person', 'Review', 'Offer'], true)
            ? $type : 'custom_graph';
    }

    public static function fields(array $model, int $id): array
    {
        return [
            'type' => self::formType($model['graph']),
            'values' => ['json' => wp_json_encode($model['graph'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
            'imported' => $model['editor_import'] ?? ['id' => $id, 'version' => self::version($model)],
        ];
    }

    private static function version(array $model): string
    {
        return hash('sha256', serialize($model));
    }

    private static function source(Schema $schema, array $ref): array
    {
        $id = $ref['id'] ?? 0;
        if (!is_int($id) || $id < 1 || get_post_type($id) !== Schema::MODEL || get_post_status($id) !== 'publish'
            || !current_user_can('edit_post', $id)) {
            throw new InvalidArgumentException('Modelo de origem indisponível.');
        }
        $source = $schema->model($id);
        if (($source['type'] ?? '') !== 'legacy_graph' || empty($source['enabled']) || !empty($source['insertions'])
            || ($ref['version'] ?? '') !== self::version($source)) {
            throw new InvalidArgumentException('O modelo de origem mudou. Reabra o editor antes de continuar.');
        }
        return $source;
    }

    private static function editedGraph(array $input, array $source): array
    {
        $raw = $input['values']['json'] ?? null;
        if (!is_string($raw) || strlen($raw) > LegacySchema::MAX_BYTES) {
            throw new InvalidArgumentException('Conteúdo do modelo inválido ou muito longo.');
        }
        $graph = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        if (!is_array($graph)) {
            throw new InvalidArgumentException('Informe um grafo válido.');
        }
        $graph = LegacySchema::graph($graph);
        $type = self::formType($source['graph']);
        if (($input['type'] ?? '') !== $type || self::formType($graph) !== $type) {
            throw new InvalidArgumentException('Mantenha o tipo do modelo importado ao editar seus campos.');
        }
        if ($type === 'multi_graph' && array_column($source['graph'], '@type') !== array_column($graph, '@type')) {
            throw new InvalidArgumentException('Mantenha os tipos e a ordem dos nós importados.');
        }
        foreach ($graph as $node) {
            if (($node['@type'] ?? '') !== 'FAQPage') continue;
            $items = $node['mainEntity'] ?? [];
            if (!is_array($items) || !$items || count($items) > 100) {
                throw new InvalidArgumentException('Confira a lista de perguntas.');
            }
            foreach (array_is_list($items) ? $items : [$items] as $item) {
                $question = $item['name'] ?? null;
                $answer = $item['acceptedAnswer']['text'] ?? null;
                if (!is_string($question) || trim($question) === '' || !is_string($answer) || trim($answer) === '') {
                    throw new InvalidArgumentException('Informe uma pergunta e uma resposta em cada grupo.');
                }
            }
        }
        return $graph;
    }

    public static function local(Schema $schema, array $input, int $postId, ?array $existing): array
    {
        $ref = $input['imported'];
        if (!is_array($ref) || !is_int($ref['id'] ?? null) || !is_string($ref['version'] ?? null)) {
            throw new InvalidArgumentException('Origem do modelo inválida.');
        }
        $ref = ['id' => $ref['id'], 'version' => $ref['version']];
        // A local exception is independent after the first save. Do not overwrite it on later template changes.
        if (($existing['editor_import'] ?? null) === $ref) {
            $existing['graph'] = self::editedGraph($input, $existing);
            return $existing;
        }
        $source = self::source($schema, $ref);
        $id = $ref['id'];
        $record = get_post_meta($id, LegacySchema::META, true);
        $source['graph'] = self::editedGraph($input, $source);
        $source['editor_import'] = $ref;
        $source['editor_record'] = is_array($record)
            ? array_intersect_key($record, array_flip(['primary_article', 'primary_service', 'meta_id'])) : [];
        $source['rules'] = [];
        $source['source_owner'] = $postId;
        $source['include'] = [$postId];
        $source['aliases'] = [];
        return $source;
    }

    public static function shared(Schema $schema, array $input): array
    {
        $ref = $input['imported'] ?? null;
        if (!is_array($ref)) {
            throw new InvalidArgumentException('Escolha o modelo compartilhado.');
        }
        $old = self::source($schema, $ref);
        $new = $old;
        $new['graph'] = self::editedGraph($input, $old);
        $id = $ref['id'];
        if ($new !== $old && !update_post_meta($id, Schema::META, wp_slash($new), $old)) {
            throw new InvalidArgumentException('O modelo mudou ou não pôde ser gravado. Reabra o editor.');
        }
        return self::fields($new, $id);
    }
}
