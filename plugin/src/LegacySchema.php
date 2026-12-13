<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;
use WP_Post;

final class LegacySchema
{
    public const META = '_csgs_seo_rank_math_schema_import';
    public const MAX_BYTES = 262144;
    private const DATE = '%date(Y-m-dTH:i:sP)%';
    private const MODIFIED = '%modified(Y-m-dTH:i:sP)%';
    private const ISO_DATE = '%date(Y-m-d\TH:i:sP)%';
    private const ISO_MODIFIED = '%modified(Y-m-d\TH:i:sP)%';
    private const TOKENS = ['%title%', '%sitename%', '%sitedesc%', '%sep%', '%separator%', '%excerpt%',
        '%excerpt_only%', '%url%', '%seo_title%', '%seo_description%', '%post_thumbnail%', '%keywords%',
        '%name%', '%post_author%', '%primary_taxonomy_terms%', self::DATE, self::MODIFIED, self::ISO_DATE, self::ISO_MODIFIED];

    public function __construct(private readonly Metadata $metadata, private readonly Settings $settings)
    {
    }

    public static function decode(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES || !str_starts_with($raw, 'a:') || !is_serialized($raw)) {
            throw new InvalidArgumentException('Metadado ausente, fora do formato ou acima do limite.');
        }
        $value = @unserialize($raw, ['allowed_classes' => false, 'max_depth' => 24]);
        if (!is_array($value)) {
            throw new InvalidArgumentException('Não foi possível ler o array serializado.');
        }
        $budget = 12000;
        self::validateTree($value, 0, $budget);
        return $value;
    }

    public static function graph(array $value): array
    {
        if (isset($value['@context']) && !in_array($value['@context'], ['https://schema.org', 'http://schema.org', 'https://schema.org/'], true)) {
            throw new InvalidArgumentException('Contexto JSON-LD fora de Schema.org.');
        }
        $nodes = $value['@graph'] ?? (array_is_list($value) ? $value : [$value]);
        if (!is_array($nodes) || !array_is_list($nodes) || !$nodes || count($nodes) > 100) {
            throw new InvalidArgumentException('O grafo deve conter de 1 a 100 nós.');
        }
        $budget = 12000;
        self::validateTree($nodes, 0, $budget);
        foreach ($nodes as $i => $node) {
            if (!is_array($node) || !isset($node['@type'])) {
                throw new InvalidArgumentException('Cada nó principal precisa de @type.');
            }
            unset($node['metadata'], $node['@context']);
            self::validateNode($node);
            $nodes[$i] = $node;
        }
        return $nodes;
    }

    public static function conditions(mixed $values): array
    {
        if (!is_array($values) || count($values) > 250) {
            throw new InvalidArgumentException('Lista de condições inválida.');
        }
        $result = [];
        foreach ($values as $rule) {
            if (!is_array($rule) || !in_array($rule['category'] ?? '', ['singular', 'archive', 'general'], true)
                || !in_array($rule['condition'] ?? '', ['include', 'exclude'], true)) {
                throw new InvalidArgumentException('Categoria ou operação de condição ainda não suportada.');
            }
            $category = $rule['category'];
            $type = $rule['type'] ?? '';
            $taxonomy = empty($rule['postTaxonomy']) ? '' : $rule['postTaxonomy'];
            $raw = $rule['value'] ?? '';
            $id = $raw === '' || $raw === false ? 0 : self::id($raw);
            if (!is_string($type) || !is_string($taxonomy) || $id === null) {
                throw new InvalidArgumentException('Alvo de condição inválido.');
            }
            if ($category !== 'singular') {
                self::validateContext($category, $type, $taxonomy, $id);
                $result[] = ['condition' => $rule['condition'], 'category' => $category, 'type' => $type,
                    'value' => $id, 'postTaxonomy' => $taxonomy];
                continue;
            }
            if (($type !== 'all' && !in_array($type, Settings::types(), true))
                || ($type === 'all' && ($taxonomy !== '' || $id !== 0))) {
                throw new InvalidArgumentException('Alvo singular inválido ou tipo de conteúdo fora do recorte.');
            }
            if ($taxonomy !== '' && ($id === 0 || !is_object_in_taxonomy($type, $taxonomy) || !term_exists($id, $taxonomy))) {
                throw new InvalidArgumentException('Termo ou taxonomia da condição não existe neste WordPress.');
            }
            if ($taxonomy === '' && $id > 0) {
                $target = get_post($id);
                if (!$target instanceof WP_Post || $target->post_type !== $type || $target->post_status === 'trash') {
                    throw new InvalidArgumentException('ID da condição não existe no tipo indicado neste WordPress.');
                }
            }
            $result[] = ['condition' => $rule['condition'], 'category' => 'singular', 'type' => $type, 'value' => $id, 'postTaxonomy' => $taxonomy];
        }
        return $result;
    }

    public static function templateConditions(mixed $values, mixed $title): array
    {
        if (!is_array($values) || count($values) > 250) {
            throw new InvalidArgumentException('Lista de condições inválida.');
        }
        $visibility = [];
        $insertions = [];
        foreach ($values as $rule) {
            if (!is_array($rule) || ($rule['condition'] ?? '') !== 'insert') {
                $visibility[] = $rule;
                continue;
            }
            if (!is_string($title) || trim($title) === '') {
                throw new InvalidArgumentException('A origem não tem o título exigido para inserir um modelo.');
            }
            $category = $rule['category'] ?? '';
            if (!in_array($category, ['WebPage', 'ProfilePage', 'custom'], true)) {
                throw new InvalidArgumentException('Categoria de inserção do Rank Math não suportada.');
            }
            $insertions[] = ['type' => $category === 'custom' ? ($rule['value'] ?? '') : $category,
                'authors' => $rule['authorID'] ?? []];
        }
        return [self::conditions($visibility), self::insertions($insertions)];
    }

    public static function insertions(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > 250) {
            throw new InvalidArgumentException('Lista de inserções inválida.');
        }
        $rules = [];
        foreach ($values as $rule) {
            $type = is_array($rule) ? ($rule['type'] ?? '') : '';
            if (!is_string($type) || !preg_match('/^[A-Za-z][A-Za-z0-9]{0,99}$/D', $type)) {
                throw new InvalidArgumentException('Informe um tipo Schema.org de destino, como WebPage ou Product.');
            }
            $authors = $rule['authors'] ?? [];
            if (is_string($authors)) {
                $authors = preg_split('/[\s,]+/', trim($authors), -1, PREG_SPLIT_NO_EMPTY);
            }
            if (!is_array($authors) || !array_is_list($authors) || count($authors) > 250 || ($authors && $type !== 'ProfilePage')) {
                throw new InvalidArgumentException('A lista de autores só se aplica à inserção no perfil do autor.');
            }
            $ids = [];
            foreach ($authors as $author) {
                $id = self::id($author);
                if (!$id || !get_userdata($id)) {
                    throw new InvalidArgumentException('Um ID de autor da inserção não existe neste WordPress.');
                }
                $ids[$id] = $id;
            }
            sort($ids, SORT_NUMERIC);
            $property = $rule['property'] ?? '';
            if (!is_string($property) || ($property !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,98}$/D', $property))) {
                throw new InvalidArgumentException('Propriedade de inserção inválida.');
            }
            $rules[] = ['type' => $type, 'authors' => $ids] + ($property !== '' ? ['property' => $property] : []);
        }
        return array_values(array_unique($rules, SORT_REGULAR));
    }

    private static function validateContext(string $category, string $type, string $taxonomy, int $id): void
    {
        if ($category === 'general') {
            if ($id !== 0 || $taxonomy !== '') {
                throw new InvalidArgumentException('A condição de site inteiro não aceita um objeto.');
            }
            return;
        }
        $scopes = Schema::archiveScopes();
        $context = isset($scopes[$type]) ? $type : 'archive-' . $type;
        $term = get_taxonomy($type);
        if ($term && is_taxonomy_viewable($term) && ($taxonomy === '' || $taxonomy === $type)
            && ($id === 0 || term_exists($id, $type))) {
            return;
        }
        if ($taxonomy === '' && $type !== '' && ($type === 'all' || isset($scopes[$context]))
            && ($id === 0 || ($type === 'author' && get_userdata($id)))) {
            return;
        }
        throw new InvalidArgumentException('Arquivo, taxonomia ou objeto da condição não suportado neste WordPress.');
    }

    public static function matches(WP_Post $post, array $rules): bool
    {
        return self::winningRule($rules, static function (array $rule) use ($post): ?int {
            if ($rule['category'] === 'general') {
                return 4;
            }
            if ($rule['category'] !== 'singular') {
                return null;
            }
            if ($rule['type'] !== 'all' && $rule['type'] !== $post->post_type) {
                return null;
            }
            $id = $rule['value'];
            $taxonomy = $rule['postTaxonomy'];
            return match (true) {
                $taxonomy !== '' => has_term($id, $taxonomy, $post) ? 1 : null,
                $id > 0 => $post->ID === $id ? 0 : null,
                $rule['type'] !== 'all' => 2,
                default => 3,
            };
        });
    }

    public static function matchesArchive(string $context, mixed $object, array $rules): bool
    {
        return self::winningRule($rules, static function (array $rule) use ($context, $object): ?int {
            if ($rule['category'] === 'general') {
                return 4;
            }
            if ($rule['category'] !== 'archive') {
                return null;
            }
            if ($rule['type'] === 'all') {
                return in_array($context, ['search', 'blog', 'front'], true) ? null : 3;
            }
            if ($rule['type'] !== $context && 'archive-' . $rule['type'] !== $context) {
                return null;
            }
            $id = $rule['value'];
            if ($id === 0) {
                return 2;
            }
            return ($object instanceof \WP_Term && $object->term_id === $id)
                || ($object instanceof \WP_User && $object->ID === $id) ? 0 : null;
        });
    }

    private static function winningRule(array $rules, callable $specificity): bool
    {
        $winner = null;
        foreach ($rules as $rule) {
            $priority = $specificity($rule);
            if ($priority === null) {
                continue;
            }
            $include = $rule['condition'] === 'include';
            $precedence = $priority * 2 + (int) $include;
            if ($winner === null || $precedence < $winner) {
                $winner = $precedence;
            }
        }
        return $winner !== null && $winner % 2 === 1;
    }

    public static function alias(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    public static function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || !ctype_digit($value) || strlen($value) > 19) {
            return null;
        }
        $trimmed = ltrim($value, '0');
        $id = (int) $value;
        return $trimmed === '' || (string) $id === $trimmed ? $id : null;
    }

    public static function hasType(array $node, string $type): bool
    {
        foreach ((array) ($node['@type'] ?? []) as $value) {
            if ($value === $type || $value === 'https://schema.org/' . $type || $value === 'http://schema.org/' . $type) {
                return true;
            }
        }
        return false;
    }

    public function resolve(array $nodes, WP_Post $post): array
    {
        $titles = $this->settings->titles();
        $vars = $this->metadata->postVariables($post, $titles);
        $seo = $this->metadata->resolve($post);
        $vars['%excerpt_only%'] = $vars['%excerpt%'];
        if ($vars['%excerpt%'] === '') {
            $vars['%excerpt%'] = $this->excerpt($post);
        }
        $vars['%url%'] = $seo['canonical'] ?: (get_permalink($post) ?: '');
        $vars['%seo_title%'] = $seo['title'] ?: trim($vars['%title%'] . ' ' . $vars['%sep%'] . ' ' . $vars['%sitename%']);
        $vars['%seo_description%'] = $seo['description'] ?: $vars['%excerpt%'];
        $vars['%post_thumbnail%'] = get_the_post_thumbnail_url($post, 'full') ?: '';
        $vars['%keywords%'] = $this->settings->post($post->ID)['focus_keyword'] ?? '';
        $vars['%post_author%'] = $vars['%name%'] = (string) get_the_author_meta('display_name', (int) $post->post_author);
        $vars['%primary_taxonomy_terms%'] = $this->settings->primaryTaxonomyTerms($post, $titles);
        $modified = max($post->post_modified, $post->post_date);
        $vars[self::DATE] = (string) mysql2date('Y-m-dTH:i:sP', $post->post_date);
        $vars[self::MODIFIED] = (string) mysql2date('Y-m-dTH:i:sP', $modified);
        $vars[self::ISO_DATE] = (string) mysql2date(DATE_W3C, $post->post_date);
        $vars[self::ISO_MODIFIED] = (string) mysql2date(DATE_W3C, $modified);
        return $this->replace($nodes, $vars);
    }

    public function resolveArchive(array $nodes, array $page): array
    {
        $title = $page['name'];
        return $this->replace($nodes, [
            '%title%' => $title, '%seo_title%' => $title, '%url%' => $page['url'],
            '%sitename%' => get_bloginfo('name'), '%sitedesc%' => get_bloginfo('description'),
            '%name%' => $title,
        ] + array_fill_keys(self::TOKENS, ''));
    }

    private function replace(array $nodes, array $vars): array
    {
        $list = array_is_list($nodes);
        foreach ($nodes as $key => $value) {
            if (is_array($value)) {
                $nodes[$key] = $this->replace($value, $vars);
            } elseif (is_string($value)) {
                $token = match (true) {
                    $value === self::DATE && in_array($key, ['datePublished', 'uploadDate'], true) => self::ISO_DATE,
                    $value === self::MODIFIED && $key === 'dateModified' => self::ISO_MODIFIED,
                    default => $value,
                };
                $result = strtr($token, $vars);
                if ($result === '') {
                    unset($nodes[$key]);
                } else {
                    $nodes[$key] = $result;
                }
            }
        }
        return $list ? array_values($nodes) : $nodes;
    }

    private function excerpt(WP_Post $post): string
    {
        $content = preg_replace('/<!--[\s\S]*?-->/', '', $post->post_content) ?? '';
        $content = preg_replace('/\[\/?[\w-]+\b[^\]]*\]/', '', strip_shortcodes($content)) ?? '';
        $paragraphs = wp_kses(wpautop($content), ['p' => []]);
        preg_match_all('/<p>(.*?)<\/p>/s', $paragraphs, $matches);
        $texts = array_filter(array_map(static fn (string $text): string => trim(wp_specialchars_decode($text, ENT_QUOTES)), $matches[1] ?? []));
        $keyword = trim(explode(',', $this->settings->post($post->ID)['focus_keyword'] ?? '')[0]);
        if ($keyword !== '') {
            foreach ($texts as $text) {
                if (preg_match('/' . preg_quote($keyword, '/') . '/iu', $text)) {
                    return $text;
                }
            }
        }
        return reset($texts) ?: trim(wp_strip_all_tags($content));
    }

    private static function validateTree(mixed $value, int $depth, int &$budget): void
    {
        if (--$budget < 0 || $depth > 22 || is_object($value) || is_resource($value)
            || (is_float($value) && !is_finite($value)) || (is_string($value) && preg_match('//u', $value) !== 1)) {
            throw new InvalidArgumentException('O modelo contém estrutura, profundidade ou valores inválidos.');
        }
        if (!is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            if (\ReflectionReference::fromArrayElement($value, $key) !== null) {
                throw new InvalidArgumentException('Referências PHP não são aceitas nos dados do modelo.');
            }
            self::validateTree($child, $depth + 1, $budget);
        }
    }

    private static function validateNode(array $node): void
    {
        foreach ($node as $key => $value) {
            if ($key === '@type') {
                $types = is_string($value) ? [$value] : $value;
                if (!is_array($types) || !array_is_list($types) || !$types) {
                    throw new InvalidArgumentException('Tipo de Schema inválido.');
                }
                foreach ($types as $type) {
                    if (!is_string($type) || !preg_match('~^(?:https?://schema\.org/)?[A-Za-z][A-Za-z0-9]*$~D', $type)) {
                        throw new InvalidArgumentException('Tipo de Schema fora de Schema.org.');
                    }
                }
            } elseif ($key === '@id' && (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value))) {
                throw new InvalidArgumentException('Identificador @id inválido.');
            } elseif (is_string($key) && !in_array($key, ['@id', '@value', '@language', '@list'], true)
                && !preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $key)) {
                throw new InvalidArgumentException('Propriedade JSON-LD fora do formato aceito.');
            }
            if (is_array($value)) {
                self::validateNode($value);
            } elseif (is_string($value)) {
                preg_match_all('/%[a-z][a-z0-9_-]*(?:\([^%]*\))?%/i', $value, $tokens);
                if (array_diff($tokens[0], self::TOKENS)) {
                    throw new InvalidArgumentException('O grafo contém variáveis ainda não mapeadas.');
                }
            }
        }
    }
}
