<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;
use JsonException;
use WP_Error;
use WP_Http;
use WP_HTML_Tag_Processor;

class SchemaUrlImport
{
    public const ACTION = 'csgs_seo_schema_url_preview';
    private const MAX_HTML = 2097152;
    private const MAX_REDIRECTS = 3;
    private const TYPES_DESELECTED = [
        'WebSite', 'WebPage', 'CollectionPage', 'SearchResultsPage', 'AboutPage', 'ContactPage',
        'ProfilePage', 'ItemPage', 'CheckoutPage', 'BreadcrumbList',
    ];
    private const URL_PROPERTIES = [
        '@id', 'url', 'sameAs', 'image', 'logo', 'thumbnail', 'thumbnailUrl', 'contentUrl', 'embedUrl',
        'mainEntityOfPage', 'isPartOf', 'license', 'hasMenu', 'target',
    ];

    public function register(): void
    {
        add_action('wp_ajax_' . self::ACTION, [$this, 'ajax']);
    }

    public function ajax(): void
    {
        $inputId = $_POST['post_id'] ?? '';
        $postId = is_string($inputId) && ctype_digit($inputId) ? (int) $inputId : 0;
        if (!$postId || !current_user_can('seo_maxxing_schema') || !current_user_can('edit_post', $postId)
            || get_post_type($postId) !== Schema::MODEL || !check_ajax_referer(self::ACTION . '_' . $postId, 'nonce', false)) {
            wp_send_json_error(['message' => 'Você não tem permissão para importar o Schema deste modelo.'], 403);
        }
        $value = $_POST['url'] ?? null;
        $result = $this->preview(is_string($value) ? wp_unslash($value) : '');
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 400);
        }
        wp_send_json_success($result);
    }

    public function pasted(string $body, bool $html, string $base): array|WP_Error
    {
        return $this->extract($body, $html ? 'text/html' : 'application/ld+json', $base);
    }

    public function preview(string $url): array|WP_Error
    {
        $url = explode('#', trim($url), 2)[0];
        $seen = [];
        $deadline = microtime(true) + 9;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            if (PublicHttp::address($url) === null) {
                return new WP_Error('schema_url', 'Informe uma URL pública HTTP ou HTTPS, sem credenciais e na porta padrão.');
            }
            $remaining = (int) (($deadline - microtime(true)) * 1000);
            if (isset($seen[$url]) || $remaining < 1) {
                return new WP_Error('schema_redirect', 'A consulta excedeu o tempo ou repetiu um redirecionamento.');
            }
            $seen[$url] = true;
            $response = $this->request($url, min(4000, $remaining));
            if (is_wp_error($response)) {
                return $response;
            }
            $status = $response['status'];
            if (in_array($status, [301, 302, 303, 307, 308], true) && $response['redirect'] !== '') {
                $url = explode('#', $this->resolveUrl($response['redirect'], $url), 2)[0];
                continue;
            }
            if ($status < 200 || $status >= 300) {
                return new WP_Error('schema_status', sprintf('A origem retornou HTTP %d.', $status));
            }
            return $this->extract($response['body'], $response['type'], $url);
        }
        return new WP_Error('schema_redirect', 'A origem excedeu o limite de redirecionamentos.');
    }

    protected function request(string $url, int $timeout): array|WP_Error
    {
        $handle = PublicHttp::connect($url, $timeout);
        if (is_wp_error($handle)) {
            return $handle;
        }
        $body = '';
        $tooLarge = false;
        $options = [
            CURLOPT_USERAGENT => 'SEO Maxxing Schema Import',
            CURLOPT_HTTPHEADER => ['Accept: text/html, application/xhtml+xml, application/ld+json, application/json'],
            CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => static function ($connection, string $chunk) use (&$body, &$tooLarge): int {
                $length = strlen($chunk);
                if (strlen($body) + $length > self::MAX_HTML) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return $length;
            },
        ];
        if (!curl_setopt_array($handle, $options)) {
            return new WP_Error('schema_http', 'Não foi possível configurar a leitura da página.');
        }
        if (curl_exec($handle) === false) {
            return $tooLarge
                ? new WP_Error('schema_size', 'A resposta ultrapassou 2 MiB.')
                : new WP_Error('schema_http', 'Não foi possível baixar a página.');
        }
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body,
            'type' => (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE),
            'redirect' => (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL)];
    }

    private function extract(string $body, string $contentType, string $url): array|WP_Error
    {
        if (strlen($body) > self::MAX_HTML) {
            return new WP_Error('schema_size', 'A resposta ultrapassou 2 MiB.');
        }
        $parts = [];
        $mime = strtolower(trim(explode(';', $contentType, 2)[0]));
        if (in_array($mime, ['application/ld+json', 'application/json'], true)) {
            $parts[] = $body;
        } elseif (in_array($mime, ['', 'text/html', 'application/xhtml+xml'], true)) {
            $processor = new WP_HTML_Tag_Processor($body);
            while ($processor->next_tag('SCRIPT')) {
                $type = $processor->get_attribute('type');
                if (is_string($type) && strcasecmp(trim($type), 'application/ld+json') === 0
                    && $processor->get_attribute('src') === null) {
                    $parts[] = $processor->get_modifiable_text();
                    if (count($parts) > 100) {
                        return new WP_Error('schema_scripts', 'A origem contém mais de 100 scripts JSON-LD.');
                    }
                }
            }
        } else {
            return new WP_Error('schema_mime', 'A origem precisa retornar HTML ou JSON-LD.');
        }
        $nodes = [];
        $indexes = [];
        $anonymous = [];
        $skipped = 0;
        foreach ($parts as $part) {
            try {
                $decoded = json_decode(trim($part, "\xef\xbb\xbf \t\r\n"), true, 24, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                if (!is_array($decoded)) {
                    throw new InvalidArgumentException('Informe um grafo Schema.org.');
                }
                $graph = $this->schemaGraph($decoded);
            } catch (InvalidArgumentException | JsonException) {
                ++$skipped;
                continue;
            }
            foreach ($graph as $node) {
                $node = $this->absoluteUrls($node, $url);
                $id = $node['@id'] ?? '';
                if ($id === '') {
                    $signature = hash('sha256', serialize($node));
                    if (isset($anonymous[$signature])) {
                        continue;
                    }
                    $anonymous[$signature] = true;
                }
                if ($id !== '' && isset($indexes[$id])) {
                    $index = $indexes[$id];
                    $types = array_values(array_unique(array_merge((array) $nodes[$index]['@type'], (array) $node['@type'])));
                    $nodes[$index] += $node;
                    $nodes[$index]['@type'] = count($types) === 1 ? $types[0] : $types;
                } else {
                    if ($id !== '') {
                        $indexes[$id] = count($nodes);
                    }
                    $nodes[] = $node;
                }
                if (count($nodes) > 100) {
                    return new WP_Error('schema_graph_size', 'A origem contém mais de 100 nós de Schema.');
                }
            }
        }
        if ($nodes === []) {
            return new WP_Error('schema_empty', $skipped
                ? 'A origem contém JSON-LD, mas nenhum grafo Schema.org compatível.'
                : 'A origem não contém scripts JSON-LD.');
        }
        try {
            $nodes = LegacySchema::graph($nodes);
        } catch (InvalidArgumentException $error) {
            return new WP_Error('schema_invalid', $error->getMessage());
        }
        $encoded = wp_json_encode($nodes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || strlen($encoded) > LegacySchema::MAX_BYTES) {
            return new WP_Error('schema_graph_size', 'O JSON-LD extraído ultrapassa 256 KiB.');
        }
        return ['skipped' => $skipped, 'nodes' => array_map([$this, 'previewNode'], $nodes)];
    }

    private function schemaGraph(array $decoded): array
    {
        $items = $decoded['@graph'] ?? (array_is_list($decoded) ? $decoded : [$decoded]);
        $contexts = ['http://schema.org', 'http://schema.org/', 'https://schema.org', 'https://schema.org/'];
        foreach ([$decoded, ...(is_array($items) ? $items : [])] as $item) {
            if (is_array($item) && array_key_exists('@context', $item) && !in_array($item['@context'], $contexts, true)) {
                throw new InvalidArgumentException('Contexto JSON-LD fora de Schema.org.');
            }
        }
        if (($decoded['@context'] ?? '') === 'http://schema.org/') {
            $decoded['@context'] = 'http://schema.org';
        }
        return LegacySchema::graph($decoded);
    }

    private function absoluteUrls(array $node, string $base, string $property = ''): array
    {
        foreach ($node as $key => $value) {
            $field = is_string($key) ? $key : $property;
            if (is_array($value)) {
                $node[$key] = $this->absoluteUrls($value, $base, $field);
            } elseif (is_string($value) && in_array($field, self::URL_PROPERTIES, true)
                && preg_match('~^(?!%)[^\s:]+$~uD', $value)) {
                $node[$key] = $this->resolveUrl($value, $base);
            }
        }
        return $node;
    }

    private function resolveUrl(string $value, string $base): string
    {
        return str_starts_with($value, '#') ? $base . $value : WP_Http::make_absolute_url($value, $base);
    }

    private function previewNode(array $node): array
    {
        $types = array_map(static fn (string $type): string => preg_replace('~^https?://schema\.org/~', '', $type), (array) $node['@type']);
        $name = $node['name'] ?? $node['headline'] ?? '';
        return [
            'label' => implode(', ', $types) . (is_string($name) && $name !== '' ? ' — ' . wp_html_excerpt($name, 100, '…') : ''),
            'json' => wp_json_encode($node, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'selected' => (bool) array_diff($types, self::TYPES_DESELECTED),
        ];
    }
}
