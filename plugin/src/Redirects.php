<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;
use WP_Post;

final class Redirects
{
    public const OPTION = 'csgs_seo_redirects';
    public const AUTO_SLUG = 'csgs_seo_redirect_changed_slug';
    public const FALLBACK = 'csgs_seo_redirect_fallback_post';
    public const MATCHES = [
        'exact' => 'Exato',
        'contains' => 'Contém',
        'start' => 'Começa com',
        'end' => 'Termina com',
        'regex' => 'Expressão regular (regex)',
    ];
    public const CODES = [
        301 => '301 Movido permanentemente',
        302 => '302 Movimento temporário',
        307 => '307 Redirecionamento temporário',
        410 => '410 Conteúdo excluído',
        451 => '451 Conteúdo indisponível por motivos legais',
    ];

    public function register(): void
    {
        add_action('template_redirect', [$this, 'respond'], 1);
        if ((int) get_option(self::FALLBACK, 0) > 0) {
            add_action('template_redirect', [$this, 'respondFallback'], 99);
        }
        if (get_option(self::AUTO_SLUG) === '1') {
            add_action('post_updated', [$this, 'redirectChangedSlug'], 10, 3);
        }
    }

    public function rules(): array
    {
        $rules = get_option(self::OPTION, []);
        return is_array($rules) ? $rules : [];
    }

    public function update(string $id, array $values, bool $automatic = false): string|WP_Error
    {
        $stored = get_option(self::OPTION, null);
        $rules = is_array($stored) ? $stored : [];
        if ($id !== '' && !isset($rules[$id])) {
            return new WP_Error('missing_rule', 'Redirecionamento não encontrado.');
        }
        $rule = $this->validate($values);
        if (is_wp_error($rule)) {
            return $rule;
        }
        $id = $id !== '' ? $id : wp_generate_uuid4();
        if (isset($rules[$id]['legacy'])) {
            $rule['legacy'] = $rules[$id]['legacy'];
        }
        if ($automatic || !empty($rules[$id]['automatic'])) {
            $rule['automatic'] = true;
        }
        $rules[$id] = $rule;
        $error = $this->checkRules($rules, [$id]);
        if ($error !== null) {
            return $error;
        }
        return $this->store($stored, $rules) ? $id
            : new WP_Error('save_conflict', 'A lista mudou durante a gravação. Reabra a regra e tente novamente.');
    }

    public function redirectChangedSlug(int $id, WP_Post $after, WP_Post $before): void
    {
        if ($before->post_name === $after->post_name || $before->post_status !== 'publish' || $after->post_status !== 'publish'
            || $before->post_password !== '' || $after->post_password !== ''
            || !in_array($after->post_type, Settings::types(), true) || (int) get_option('page_on_front') === $id) {
            return;
        }
        $destination = get_permalink($after);
        $oldPath = $this->permalinkPath(get_permalink($before));
        $newPath = $this->permalinkPath($destination);
        if ($oldPath === null || $newPath === null || $oldPath === $newPath || $this->match($oldPath, $this->rules())) {
            return;
        }
        $this->update('', ['source' => '/' . $oldPath, 'match' => 'exact', 'code' => 301,
            'destination' => $destination, 'active' => '1', 'category' => 'Mudanças de slug'], true);
    }

    public function permalinkPath(string|false $url): ?string
    {
        if ($url === false) {
            return null;
        }
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        if (!is_array($parts) || !is_array($home) || isset($parts['query']) || isset($parts['fragment'])
            || array_intersect_key($parts, array_flip(['scheme', 'host', 'port']))
                !== array_intersect_key($home, array_flip(['scheme', 'host', 'port']))) {
            return null;
        }
        $path = self::requestPath($parts['path'] ?? '/');
        return $path !== null && !self::protectedPath($path) ? $path : null;
    }

    public function checkRules(array $rules, array $changed): ?WP_Error
    {
        $changed = array_fill_keys($changed, true);
        $exact = [];
        foreach ($rules as $id => $rule) {
            if (!$rule['active'] || !empty($rule['trashed'])) {
                continue;
            }
            foreach ($this->sources($rule) as $source) {
                if ($source['match'] !== 'exact') {
                    continue;
                }
                $key = strtolower($source['source']);
                foreach ($exact[$key] ?? [] as [$otherId, $other]) {
                    if (($source['ignore_case'] || $other['ignore_case'] || $source['source'] === $other['source'])
                        && (isset($changed[$id]) || isset($changed[$otherId]))) {
                        return new WP_Error('duplicate_rule', 'Já existe uma regra ativa para a origem /' . $source['source'] . '.');
                    }
                }
                $exact[$key][] = [$id, $source];
                if (isset($changed[$id]) && $this->loops($source['source'], $rule, $rules)) {
                    return new WP_Error('loop_rule', 'A origem /' . $source['source'] . ' criaria um ciclo de redirecionamento.');
                }
            }
        }
        return null;
    }

    public function store(mixed $stored, array $rules): bool
    {
        if ($stored === $rules) {
            return true;
        }

        // The rule editor writes one small, non-autoloaded option. Compare and swap so
        // simultaneous updates to separate rules cannot silently drop the other edit.
        if ($stored === null) {
            $saved = add_option(self::OPTION, $rules, '', false);
        } else {
            global $wpdb;
            $saved = $wpdb->query($wpdb->prepare(
                "UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
                maybe_serialize($rules), self::OPTION, maybe_serialize($stored),
            )) === 1;
            wp_cache_delete(self::OPTION, 'options');
            if (isset(wp_load_alloptions()[self::OPTION])) {
                wp_cache_delete('alloptions', 'options');
            }
        }
        if (!$saved) {
            return false;
        }
        do_action('csgs_seo_redirects_changed');
        return true;
    }

    public function match(string $path, array $rules): ?array
    {
        $id = $this->matchedId($path, $rules);
        return $id === null ? null : $rules[$id];
    }

    private function matchedId(string $path, array $rules): string|int|null
    {
        if (self::protectedPath($path)) {
            return null;
        }
        uasort($rules, static fn (array $a, array $b): int => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));
        $now = time();
        foreach (['exact', 'pattern'] as $group) {
            foreach ($rules as $id => $rule) {
                if (!$rule['active'] || !empty($rule['trashed']) || ($rule['starts'] ?? 0) > $now
                    || (!empty($rule['ends']) && $rule['ends'] <= $now)) {
                    continue;
                }
                foreach ($this->sources($rule) as $source) {
                    if (($source['match'] === 'exact') !== ($group === 'exact')) {
                        continue;
                    }
                    if ($source['match'] === 'regex') {
                        $expression = $this->regex($source['source'], $source['ignore_case']);
                        if ($expression !== null && @preg_match($expression, $path) === 1) {
                            return $id;
                        }
                        continue;
                    }
                    $left = $source['ignore_case'] ? strtolower($path) : $path;
                    $right = $source['ignore_case'] ? strtolower($source['source']) : $source['source'];
                    $matches = match ($source['match']) {
                        'exact' => $left === $right,
                        'contains' => str_contains($left, $right),
                        'start' => str_starts_with($left, $right),
                        'end' => str_ends_with($left, $right),
                        default => false,
                    };
                    if ($matches) {
                        return $id;
                    }
                }
            }
        }
        return null;
    }

    public function respond(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, ['GET', 'HEAD'], true) || is_preview()) {
            return;
        }
        // Keep the authenticated Elementor iframe reachable when the public page redirects.
        $preview = filter_var($_GET['elementor-preview'] ?? null, FILTER_VALIDATE_INT);
        if ($preview && is_singular() && get_queried_object_id() === $preview && current_user_can('edit_post', $preview)) {
            return;
        }
        $request = $_SERVER['REQUEST_URI'] ?? '';
        $path = self::requestPath($request);
        if ($path === null || self::protectedPath($path)) {
            return;
        }
        $rules = $this->requestRules(is_404());
        $id = $this->matchedId($path, $rules);
        if ($id === null || $this->loops($path, $rules[$id], $rules)) {
            return;
        }
        $rule = $rules[$id];
        nocache_headers();
        if ($rule['code'] >= 400) {
            status_header($rule['code']);
            RedirectHits::record((string) $id);
            if ($method === 'GET' && $rule['code'] === 410 && isset($rule['legacy'])) {
                // The original lets the theme render a 410 or its regular 404 page.
                global $wp_query;
                $wp_query->set_404();
                $template = get_query_template('410') ?: get_404_template();
                if ($template && is_readable($template)) {
                    header('Content-Type: text/html; charset=' . get_option('blog_charset'));
                    load_template($template, false);
                    exit;
                }
            }
            header('Content-Type: text/plain; charset=UTF-8');
            if ($method === 'GET') {
                echo $rule['code'] === 410 ? 'Conteúdo excluído.' : 'Conteúdo indisponível por motivos legais.';
            }
            exit;
        }
        if (wp_redirect($this->destination($request, $rule), $rule['code'], 'SEO Maxxing')) {
            RedirectHits::record((string) $id);
            exit;
        }
    }

    public function simulate(string $input, bool $notFound): array
    {
        $request = trim($input);
        if (!str_starts_with($request, '/')) {
            $url = wp_parse_url($request);
            if (!is_array($url) || !$this->sameOrigin($url) || isset($url['fragment'])) {
                return ['kind' => 'invalid'];
            }
            $request = ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        }
        $path = self::requestPath($request);
        if ($path === null || str_starts_with($request, '//') || str_contains($request, '#') || strlen($request) > 8192) {
            return ['kind' => 'invalid'];
        }
        if (self::protectedPath($path)) {
            return ['kind' => 'protected'];
        }
        $rules = $this->requestRules($notFound);
        $id = $this->matchedId($path, $rules);
        if ($id !== null) {
            $rule = $rules[$id];
            return ['kind' => $this->loops($path, $rule, $rules) ? 'loop' : 'rule', 'id' => $id,
                'destination' => $rule['destination'] === '' ? '' : $this->destination($request, $rule), 'code' => $rule['code']];
        }
        if ($notFound && (int) get_option(self::FALLBACK, 0) > 0) {
            $destination = $this->fallbackFor($path);
            return $destination === '' ? ['kind' => 'fallback_blocked']
                : ['kind' => 'fallback', 'destination' => $destination, 'code' => 302];
        }
        return ['kind' => 'none'];
    }

    public function fallbackDestination(int $id): string
    {
        $post = $id > 0 ? get_post($id) : null;
        if (!$post instanceof WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
            || !in_array($post->post_type, Settings::types(), true)) {
            return '';
        }
        $url = get_permalink($post);
        $parts = $url ? wp_parse_url($url) : false;
        if (!is_array($parts) || !$this->sameOrigin($parts)) {
            return '';
        }
        $path = self::requestPath($parts['path'] ?? '/');
        return $path === null || ($path !== '' && self::protectedPath($path)) ? '' : $url;
    }

    public function respondFallback(): void
    {
        if (!is_404() || is_feed() || is_preview() || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            return;
        }
        $path = self::requestPath($_SERVER['REQUEST_URI'] ?? '');
        if ($path === null || self::protectedPath($path) || $this->matchedId($path, $this->rules()) !== null) {
            return;
        }
        $destination = $this->fallbackFor($path);
        if ($destination !== '') {
            nocache_headers();
            if (wp_safe_redirect($destination, 302, 'SEO Maxxing')) {
                exit;
            }
        }
    }

    private function fallbackFor(string $source): string
    {
        $url = $this->fallbackDestination((int) get_option(self::FALLBACK, 0));
        if ($url === '') {
            return '';
        }
        $path = self::requestPath((string) wp_parse_url($url, PHP_URL_PATH) ?: '/');
        // Published content can have its own manual rule. Do not start a shortcut through that rule.
        return $path === null || $source === $path || $this->matchedId($path, $this->requestRules(false)) !== null ? '' : $url;
    }

    private function sameOrigin(array $url): bool
    {
        $home = wp_parse_url(home_url('/'));
        $scheme = $home['scheme'] ?? '';
        $port = $scheme === 'https' ? 443 : 80;
        return is_array($home) && !isset($url['user']) && !isset($url['pass']) && isset($url['host'])
            && ($url['scheme'] ?? '') === $scheme && strcasecmp($url['host'], $home['host'] ?? '') === 0
            && ($url['port'] ?? $port) === ($home['port'] ?? $port);
    }

    private function requestRules(bool $notFound): array
    {
        $rules = $this->rules();
        return $notFound ? $rules : array_filter($rules, static fn (array $rule): bool => empty($rule['automatic']));
    }

    private function destination(string $request, array $rule): string
    {
        $destination = $rule['destination'];
        $query = explode('?', $request, 2)[1] ?? '';
        if (empty($rule['preserve_query']) || $query === '' || strlen($query) > 4096
            || preg_match('/[\x00-\x20\x7f#\\\\]|%(?![0-9a-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $query)) {
            return $destination;
        }
        // Never round-trip a campaign through PHP's variable parser. It changes
        // dotted names, repeated values, array syntax, spaces and signed URLs.
        [$base, $fragment] = array_pad(explode('#', $destination, 2), 2, null);
        $targetQuery = explode('?', $base, 2)[1] ?? null;
        if ($targetQuery !== null && $targetQuery !== '' && !isset($rule['legacy'])) {
            // Manual rules keep their configured values. Rank Math appends all pairs.
            $name = static fn (string $pair): string => urldecode(explode('=', $pair, 2)[0]);
            $reserved = array_fill_keys(array_map($name, explode('&', $targetQuery)), true);
            $query = implode('&', array_filter(explode('&', $query), static fn ($pair) => !isset($reserved[$name($pair)])));
            if ($query === '') {
                return $destination;
            }
        }
        $separator = $targetQuery === null ? '?' : ($targetQuery === '' || str_ends_with($targetQuery, '&') ? '' : '&');
        return $base . $separator . $query . ($fragment === null ? '' : '#' . $fragment);
    }

    public static function requestPath(string $uri): ?string
    {
        $path = explode('?', $uri, 2)[0];
        if ($path === '' || $path[0] !== '/' || strlen($path) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $path)) {
            return null;
        }
        $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '') {
            if ($path !== $base && !str_starts_with($path, $base . '/')) {
                return null;
            }
            $path = substr($path, strlen($base));
        }
        return self::normalize($path);
    }

    public function sources(array $rule): array
    {
        return [array_intersect_key($rule, array_flip(['source', 'match', 'ignore_case'])), ...($rule['extra_sources'] ?? [])];
    }

    public function validate(array $data): array|WP_Error
    {
        $primary = $this->validateSource($data);
        if (is_wp_error($primary)) {
            return $primary;
        }
        $extra = [];
        $supplied = $data['extra_sources'] ?? [];
        if (is_string($supplied)) {
            $values = preg_split('/\R/u', trim($supplied), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $supplied = [];
            foreach ($values as $value) {
                $parts = explode('|', $value, 3);
                $supplied[] = count($parts) === 3 && isset(self::MATCHES[$parts[0]]) && in_array($parts[1], ['0', '1'], true)
                    ? ['source' => $parts[2], 'match' => $parts[0], 'ignore_case' => $parts[1]]
                    : ['source' => $value, 'match' => $primary['match'], 'ignore_case' => $data['ignore_case'] ?? ''];
            }
        }
        if (!is_array($supplied) || count($supplied) > 99) {
            return new WP_Error('invalid_sources', 'Informe até 100 origens por regra.');
        }
        foreach ($supplied as $source) {
            if (is_array($source) && is_string($source['source'] ?? null) && trim($source['source']) === '') {
                continue;
            }
            $candidate = $this->validateSource(is_array($source) ? $source : []);
            if (is_wp_error($candidate)) {
                return $candidate;
            }
            if ($candidate !== $primary && !in_array($candidate, $extra, true)) {
                $extra[] = $candidate;
            }
        }
        $starts = $this->timestamp($data['starts'] ?? '');
        $ends = $this->timestamp($data['ends'] ?? '');
        if ($starts === null || $ends === null || ($starts && $ends && $starts >= $ends)) {
            return new WP_Error('invalid_schedule', 'Confira as datas e a ordem do agendamento.');
        }
        $code = is_scalar($data['code'] ?? null) ? filter_var($data['code'], FILTER_VALIDATE_INT) : false;
        if (!isset(self::CODES[$code])) {
            return new WP_Error('invalid_rule', 'Selecione um código HTTP válido.');
        }
        $destination = '';
        if ($code < 400) {
            $raw = is_string($data['destination'] ?? null) ? trim($data['destination']) : '';
            if ($raw === '' || strlen($raw) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $raw) || str_starts_with($raw, '//')) {
                return new WP_Error('invalid_destination', 'Informe o caminho do destino começando em / ou uma URL http:// ou https://.');
            }
            if (str_starts_with($raw, '/')) {
                $raw = home_url($raw);
            }
            $parts = wp_parse_url($raw);
            if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass']) || preg_match('/%(?:0a|0d)/i', $raw)) {
                return new WP_Error('invalid_destination', 'Informe uma URL de destino válida.');
            }
            $destination = esc_url_raw($raw, ['http', 'https']);
        }
        $categories = $data['extra_categories'] ?? [];
        if (!is_array($categories) || count($categories) > 50) {
            return new WP_Error('invalid_category', 'Use até 50 categorias adicionais.');
        }
        $category = is_string($data['category'] ?? null) ? sanitize_text_field(substr($data['category'], 0, 128)) : '';
        $extraCategories = [];
        foreach ($categories as $label) {
            if (!is_string($label) || strlen($label) > 128 || $label === '' || sanitize_text_field($label) !== $label) {
                return new WP_Error('invalid_category', 'Confira os nomes das categorias.');
            }
            if ($label !== $category && !in_array($label, $extraCategories, true)) {
                $extraCategories[] = $label;
            }
        }
        return $primary + ($extraCategories ? ['extra_categories' => $extraCategories] : []) + [
            'destination' => $destination,
            'code' => $code,
            'active' => ($data['active'] ?? '') === '1',
            'extra_sources' => $extra,
            'priority' => max(-1000, min(1000, (int) ($data['priority'] ?? 0))),
            'category' => $category,
            'starts' => $starts,
            'ends' => $ends,
            'preserve_query' => ($data['preserve_query'] ?? '') === '1',
            'trashed' => ($data['trashed'] ?? '') === '1',
        ];
    }

    private function timestamp(mixed $value): ?int
    {
        if ($value === '') {
            return 0;
        }
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, wp_timezone()) : false;
        return $date && $date->format('Y-m-d\TH:i') === $value ? $date->getTimestamp() : null;
    }

    private function validateSource(array $data): array|WP_Error
    {
        $match = is_string($data['match'] ?? null) ? $data['match'] : '';
        $source = is_string($data['source'] ?? null) ? trim($data['source']) : '';
        $ignoreCase = ($data['ignore_case'] ?? '') === '1';
        if (!isset(self::MATCHES[$match]) || $source === '' || strlen($source) > 256
            || preg_match('/[\x00-\x20\x7f]/', $source)) {
            return new WP_Error('invalid_rule', 'Informe uma origem, um tipo de correspondência e um código válidos.');
        }
        if ($match === 'regex') {
            $pattern = $this->regex($source, $ignoreCase);
            if ($pattern === null || @preg_match($pattern, '') === false) {
                return new WP_Error('invalid_regex', 'A expressão regular não pôde ser interpretada.');
            }
        } else {
            if (preg_match('~[?\\#\\\\^$*]|^https?://~i', $source)) {
                return new WP_Error('invalid_source', 'Informe somente o caminho, sem domínio ou parâmetros. Para padrões como ^caminho$, selecione Expressão regular (regex).');
            }
            $source = self::normalize($source);
            if ($source === '' || ($match === 'exact' && self::protectedPath($source))) {
                return new WP_Error('reserved_source', 'Escolha uma origem pública diferente das rotas do WordPress e dos sitemaps.');
            }
        }
        return ['source' => $source, 'match' => $match, 'ignore_case' => $ignoreCase];
    }

    private function regex(string $source, bool $ignoreCase): ?string
    {
        foreach (['~', '#', '!', '%', ';'] as $delimiter) {
            if (!str_contains($source, $delimiter)) {
                return $delimiter . '(*LIMIT_MATCH=12000)(*LIMIT_DEPTH=128)(?:' . $source . ')' . $delimiter . ($ignoreCase ? 'i' : '');
            }
        }
        return null;
    }

    public static function normalize(string $path): string
    {
        $path = preg_replace_callback('/%[0-9a-f]{2}/i', static function (array $match): string {
            $character = rawurldecode($match[0]);
            return preg_match('/^[A-Za-z0-9._~-]$/D', $character) ? $character : strtoupper($match[0]);
        }, $path);
        return trim($path, '/');
    }

    public static function protectedPath(string $path): bool
    {
        return $path === '' || preg_match('~^(?:wp-admin(?:/|$)|wp-json(?:/|$)|wp-login\.php$|wp-cron\.php$|xmlrpc\.php$|robots\.txt$|locations\.kml$|sitemap\.xsl$|(?:.+-)?sitemap[^/]*\.xml$)~i', $path) === 1;
    }

    public function loops(string $source, array $rule, array $rules): bool
    {
        $seen = [$source => true];
        $home = wp_parse_url(home_url('/'));
        for ($i = 0; $i < 16 && $rule['destination'] !== ''; $i++) {
            $target = wp_parse_url($rule['destination']);
            if (!$target || strcasecmp($target['host'] ?? '', $home['host'] ?? '') !== 0
                || ($target['port'] ?? null) !== ($home['port'] ?? null)) {
                return false;
            }
            $path = self::requestPath($target['path'] ?? '/');
            if ($path === null || isset($seen[$path])) {
                return $path !== null;
            }
            $seen[$path] = true;
            $rule = $this->match($path, $rules);
            if ($rule === null) {
                return false;
            }
        }
        return $rule['destination'] !== '';
    }
}
