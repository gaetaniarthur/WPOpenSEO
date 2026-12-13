<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_CLI;
use WP_Post;

final class RankMathImport
{
    private array $warnings = [];

    private const FIELDS = [
        'rank_math_title' => 'title',
        'rank_math_description' => 'description',
        'rank_math_breadcrumb_title' => 'breadcrumb_title',
        'rank_math_focus_keyword' => 'focus_keyword',
        'rank_math_canonical_url' => 'canonical',
        'rank_math_facebook_title' => 'social_title',
        'rank_math_facebook_description' => 'social_description',
        'rank_math_facebook_image' => 'social_image',
        'rank_math_twitter_card_type' => 'card',
        'rank_math_twitter_title' => 'twitter_title',
        'rank_math_twitter_description' => 'twitter_description',
        'rank_math_twitter_image' => 'twitter_image',
        'rank_math_pillar_content' => 'pillar',
    ];

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * Preview or copy local Rank Math metadata, preserving existing SEO Maxxing fields.
     *
     * ## OPTIONS
     *
     * [--post-id=<id>]
     * : Post or page ID.
     *
     * [--batch=<type>]
     * : Object group: post, term or user.
     *
     * [--after=<id>]
     * : Start after this ID in batch mode.
     *
     * [--limit=<count>]
     * : Process up to 200 objects per batch.
     *
     * [--apply]
     * : Persist fields that are missing in SEO Maxxing. Without this flag, preview only.
     */
    public function __invoke(array $args, array $assoc): void
    {
        try {
            $result = $this->process($assoc);
        } catch (\RuntimeException $error) {
            WP_CLI::error($error->getMessage());
        }
        foreach ($result['warnings'] as $warning) {
            WP_CLI::warning($warning);
        }
        unset($result['warnings']);
        if (!empty($result['journal'])) {
            WP_CLI::line('Identificador do lote: '.$result['journal']);
        }
        if (isset($assoc['batch'])) {
            WP_CLI::line(wp_json_encode($result));
        } else {
            $id = $result['id'];
            $keys = $result['fields'] === [] ? 'nenhum' : implode(', ', $result['fields']);
            WP_CLI::success($result['applied'] ? "Campos importados para #$id: $keys." : "Campos disponíveis para copiar para #$id: $keys.");
        }
    }

    public function process(array $assoc, bool $withFingerprint = false): array
    {
        if (isset($assoc['apply']) && !ChangeJournal::active()) {
            $type = isset($assoc['batch']) ? $assoc['batch'] : 'post';
            if (!in_array($type,['post','term','user'],true)) {
                throw new \RuntimeException('Tipo de conteúdo inválido.');
            }
            return ChangeJournal::batch('metadata',[_get_meta_table($type)],
                fn()=> $this->process($assoc,$withFingerprint));
        }
        $this->warnings = [];
        if (isset($assoc['batch'])) {
            $result = $this->batch($assoc, $withFingerprint);
            return $result + ['warnings' => $this->warnings];
        }
        $id = filter_var($assoc['post-id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $post = $id !== false ? get_post($id) : null;
        if (!$post instanceof WP_Post || !in_array($post->post_type, Settings::types(), true)) {
            throw new \RuntimeException('Informe o ID de uma página ou de um post existente.');
        }
        $add = $this->prepare('post', $post);
        $apply = isset($assoc['apply']) && $add !== [];
        if ($apply) {
            $this->apply('post', $id, $add);
        }
        $result = ['id' => $id, 'applied' => $apply, 'fields' => array_keys($add), 'warnings' => $this->warnings];
        return $withFingerprint ? $result + ['_fingerprint' => hash('sha256', serialize($add))] : $result;
    }

    private function prepare(string $type, WP_Post|\WP_Term|\WP_User $object): array
    {
        $id = $object instanceof \WP_Term ? $object->term_id : $object->ID;
        if ($object instanceof WP_Post && $object->post_type === 'attachment') {
            return !metadata_exists('post', $id, ImageSources::POLICY) && get_post_meta($id, ImageSources::LEGACY, true)
                ? ['sitemap_image_policy'=>'exclude'] : [];
        }
        $primaryTaxonomy = $object instanceof WP_Post ? ($this->settings->titles()['primary_taxonomy'][$object->post_type] ?? '') : '';
        $primaryField = $primaryTaxonomy !== '' ? 'rank_math_primary_' . $primaryTaxonomy : '';
        $legacy = $this->legacyFields($type, $id, $primaryField);
        $prepared = SocialOverlay::legacy($legacy);
        foreach (self::FIELDS as $old => $new) {
            $value = $legacy[$old] ?? '';
            if (is_string($value) && $value !== '' && $this->hasUnsupportedVariables($value)) {
                $this->warnings[] = "Campo ignorado por conter uma variável ainda indisponível: $old.";
                continue;
            }
            $prepared[$new] = $value;
        }
        foreach (['facebook' => 'social_image', 'twitter' => 'twitter_image'] as $network => $field) {
            $prepared[$field] = SocialImage::legacyUrl($prepared[$field] ?? '', $legacy["rank_math_{$network}_image_id"] ?? null);
        }
        if (($legacy['rank_math_pillar_content'] ?? '') === 'on') {
            $prepared['pillar'] = '1';
        } elseif (($legacy['rank_math_pillar_content'] ?? '') === 'off') {
            // An explicit opt-out must survive a future change to the site default.
            $prepared['pillar'] = '0';
        }
        if (isset($legacy['rank_math_pillar_content']) && !in_array($legacy['rank_math_pillar_content'],['on','off','0','1'],true)) {
            $this->warnings[]="Pilar com valor não reconhecido em #$id.";
            unset($prepared['pillar']);
        }
        if ($object instanceof WP_Post && ($legacy['rank_math_rich_snippet'] ?? null) === 'off') {
            $prepared['schema_default'] = 'off';
        }
        if (($legacy['rank_math_twitter_use_facebook'] ?? '') === 'on') {
            unset($prepared['twitter_title'], $prepared['twitter_description'], $prepared['twitter_image']);
        }
        if ($primaryField !== '' && !empty($legacy[$primaryField])
            && has_term((int) $legacy[$primaryField], $primaryTaxonomy, $id)) {
            $prepared['primary_term'] = $legacy[$primaryField];
        }
        $rawRobots = $legacy['rank_math_robots'] ?? '';
        $robots = is_serialized($rawRobots)
            ? @unserialize($rawRobots, ['allowed_classes' => false, 'max_depth' => 3])
            : [];
        if (is_array($robots)) {
            foreach (['index' => 'noindex', 'follow' => 'nofollow'] as $positive => $negative) {
                if (in_array($negative, $robots, true)) {
                    $prepared[$positive] = $negative;
                } elseif (in_array($positive, $robots, true)) {
                    $prepared[$positive] = $positive;
                }
            }
            foreach (array_intersect(array_filter($robots, 'is_string'), Settings::ROBOTS) as $key) {
                $prepared[$key] = '1';
            }
            if (array_diff(array_filter($robots, 'is_string'), ['index', 'noindex', 'follow', 'nofollow', ...Settings::ROBOTS])) {
                $this->warnings[] = 'Diretivas de robots fora deste incremento foram preservadas na origem.';
            }
        }
        $advanced = $legacy['rank_math_advanced_robots'] ?? '';
        if (is_serialized($advanced)) {
            $limits = @unserialize($advanced, ['allowed_classes' => false, 'max_depth' => 3]);
            if (is_array($limits)) {
                $prepared += array_intersect_key($limits, array_flip(Settings::ROBOTS_LIMITS));
            }
        }

        $target = $object instanceof WP_Post ? $this->settings->post($id) : $this->settings->archive($object);
        $prepared = $this->settings->sanitizeFields($prepared);
        $score = $legacy['rank_math_seo_score'] ?? '';
        if ($object instanceof WP_Post && is_string($score) && ctype_digit($score) && (int) $score <= 100) {
            $prepared['legacy_score'] = (int) $score;
        }
        if ($object instanceof WP_Post && isset($legacy['rank_math_auto_linking_disabled'])
            && !metadata_exists('post',$id,AutoLinks::DISABLED)) {
            $raw=$legacy['rank_math_auto_linking_disabled'];
            if (in_array($raw,['1','on','true','0','off','false',''],true)) {
                $prepared['auto_linking_disabled']=in_array($raw,['1','true','on'],true)?'1':'0';
            } else {
                $this->warnings[]="Exclusão de links automáticos não reconhecida em #$id.";
            }
        }
        if ($object instanceof \WP_Term) {
            try {
                if ($graph=TermGraph::source($id)) $prepared['term_schema']=$graph;
            } catch (\InvalidArgumentException) {
                $this->warnings[]="Schema do termo #$id não importado. Revise o formato e o tamanho na origem.";
            }
        }
        return array_diff_key($prepared, $target);
    }

    private function batch(array $flags, bool $withFingerprint): array
    {
        $type = $flags['batch'];
        if (!in_array($type, ['post', 'term', 'user'], true) || isset($flags['post-id'])) {
            throw new \RuntimeException('Escolha um grupo de importação: post, term ou user.');
        }
        $after = max(0, (int) ($flags['after'] ?? 0));
        $limit = max(1, min(200, (int) ($flags['limit'] ?? 100)));
        global $wpdb;
        [$table, $column] = $this->storage($type);
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT %i FROM %i WHERE %i > %d AND meta_key LIKE %s ORDER BY %i LIMIT %d",
            $column, $table, $column, $after, $wpdb->esc_like('rank_math_') . '%', $column, $limit,
        ));
        $changes = [];
        $plan = [];
        $apply = isset($flags['apply']);
        foreach ($ids as $id) {
            $id = (int) $id;
            $object = match ($type) {
                'post' => get_post($id),
                'term' => get_term($id),
                'user' => get_userdata($id),
            };
            if ($object instanceof WP_Post && $object->post_type !== 'attachment' && !in_array($object->post_type, Settings::types(), true)) {
                continue;
            }
            if ((!$object instanceof WP_Post && !$object instanceof \WP_Term && !$object instanceof \WP_User)
                || !($add = $this->prepare($type, $object))) {
                continue;
            }
            $changes[$id] = array_keys($add);
            if ($withFingerprint) {
                $plan[$id] = $add;
            }
            if ($apply) {
                $this->apply($type, $id, $add);
            }
        }
        $result = ['applied' => $apply, 'objects' => (object) $changes,
            'next_after' => count($ids) === $limit ? (int) end($ids) : null];
        return $withFingerprint ? $result + ['_fingerprint' => hash('sha256', serialize($plan))] : $result;
    }

    private function apply(string $type, int $id, array $add): void
    {
        if ($type==='post' && isset($add['sitemap_image_policy'])) {
            ChangeJournal::watch(['post',$id,ImageSources::POLICY],[]);
            if (!add_post_meta($id, ImageSources::POLICY, 'exclude', true)) {
                throw new \RuntimeException("A política da mídia #$id mudou durante a importação.");
            }
            return;
        }
        if ($type==='term' && isset($add['term_schema'])) {
            ChangeJournal::watch(['term',$id,TermGraph::KEY],[]);
            $saved=add_term_meta($id,TermGraph::KEY,wp_slash($add['term_schema']),true);
            if (!$saved || is_wp_error($saved)) throw new \RuntimeException("Schema do termo #$id mudou durante a importação.");
            unset($add['term_schema']);
            if (!$add) return;
        }
        if ($type==='post' && isset($add['auto_linking_disabled'])) {
            ChangeJournal::watch(['post',$id,AutoLinks::DISABLED],[]);
            if (!add_post_meta($id,AutoLinks::DISABLED,$add['auto_linking_disabled'],true)) {
                throw new \RuntimeException("A exclusão de links do objeto #$id mudou durante a importação.");
            }
            unset($add['auto_linking_disabled']);
            if (!$add) {
                return;
            }
        }
        $exists = metadata_exists($type, $id, Settings::META);
        $before = $exists ? get_metadata($type, $id, Settings::META, true) : [];
        if (class_exists(ChangeJournal::class)) {
            ChangeJournal::watch([$type,$id,Settings::META],$exists ? [$before] : []);
        }
        if (!is_array($before)) {
            throw new \RuntimeException("O metadado existente de $type #$id precisa de revisão.");
        }
        $after = $before + $add;
        if ($after === $before) {
            return;
        }
        $saved = $exists ? update_metadata($type, $id, Settings::META, wp_slash($after), $before)
            : add_metadata($type, $id, Settings::META, wp_slash($after), true);
        if (!$saved) {
            throw new \RuntimeException("Não foi possível salvar $type #$id. Confira o estado atual antes de repetir o lote.");
        }
    }

    private function storage(string $type): array
    {
        global $wpdb;
        return match ($type) {
            'post' => [$wpdb->postmeta, 'post_id'],
            'term' => [$wpdb->termmeta, 'term_id'],
            'user' => [$wpdb->usermeta, 'user_id'],
        };
    }

    private function legacyFields(string $type, int $id, string $primary): array
    {
        global $wpdb;
        [$table, $column] = $this->storage($type);
        $fields = [...array_keys(self::FIELDS), 'rank_math_robots', 'rank_math_advanced_robots', 'rank_math_twitter_use_facebook',
            'rank_math_facebook_image_id', 'rank_math_twitter_image_id','rank_math_facebook_enable_image_overlay',
            'rank_math_facebook_image_overlay','rank_math_twitter_enable_image_overlay','rank_math_twitter_image_overlay'];
        if ($type === 'post') {
            $fields[] = 'rank_math_rich_snippet';
            $fields[] = 'rank_math_seo_score';
            $fields[] = 'rank_math_auto_linking_disabled';
        }
        if ($primary !== '') {
            $fields[] = $primary;
        }
        $placeholders = implode(', ', array_fill(0, count($fields), '%s'));
        // Read the legacy bytes without WordPress automatically deserializing objects.
        $query = $wpdb->prepare(
            "SELECT meta_key, meta_value FROM %i WHERE %i = %d AND meta_key IN ($placeholders)
             AND LENGTH(meta_value) <= 65536 ORDER BY " . ($type === 'user' ? 'umeta_id' : 'meta_id'),
            $table, $column, $id,
            ...$fields,
        );
        $values = [];
        foreach ($wpdb->get_results($query, ARRAY_A) ?? [] as $row) {
            $values[$row['meta_key']] ??= $row['meta_value'];
        }
        return $values;
    }

    private function hasUnsupportedVariables(string $value): bool
    {
        preg_match_all('/%[a-z][a-z0-9_-]*(?:\([^%]*\))?%/i', $value, $matches);
        return (bool) array_diff(array_filter($matches[0],static fn($token)=>!TemplateTokens::supported($token)), ['%title%', '%sitename%', '%sitedesc%', '%excerpt%', '%sep%', '%separator%',
            '%page%', '%pagenumber%', '%date%', '%modified%', '%name%', '%postname%', '%posttype%', '%term%', '%term_description%']);
    }
}
