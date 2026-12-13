<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class RedirectServerExport
{
    public const ACTION = 'csgs_seo_server_rules';

    public function __construct(private readonly Redirects $redirects)
    {
    }

    public function download(): void
    {
        $server = $_GET['server'] ?? '';
        if (!current_user_can('seo_maxxing_redirects') || !in_array($server, ['apache', 'nginx'], true)) {
            wp_die('Exportação indisponível.', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION . '_' . $server);
        $filename = $server === 'apache' ? 'csgs-redirects.htaccess' : 'csgs-redirects.conf';
        nocache_headers();
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        echo $this->render($server, $this->redirects->rules());
        exit;
    }

    public static function panel(): void
    {
        echo '<p>Baixe para revisar. As regras dependentes do WordPress ficam indicadas em comentários. '
            . 'A execução no servidor deixa de alimentar os contadores do plugin.</p><p>';
        foreach (['apache' => 'Apache (.htaccess)', 'nginx' => 'Nginx (.conf)'] as $server => $name) {
            $url = add_query_arg(['action' => self::ACTION, 'server' => $server], admin_url('admin-post.php'));
            printf('<a class="button" href="%s">Exportar %s</a> ', esc_url(wp_nonce_url($url, self::ACTION . '_' . $server)), $name);
        }
        echo '</p>';
    }

    public function render(string $server, array $rules): string
    {
        $apache = $server === 'apache';
        $base = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        $lines = $apache
            ? ['# SEO Maxxing | .htaccess na raiz do dominio, antes do WordPress', 'RewriteEngine On']
            : ['# SEO Maxxing | incluir no bloco server, antes do WordPress', 'set $csgs_route "$request_method:$uri";',
                'if ($arg_preview != "") { set $csgs_route ""; }'];
        $lines[] = '# Revisar antes de instalar. Somente GET e HEAD. Validar caminhos codificados e parametros.';
        if (preg_match('/[^a-zA-Z0-9_.\/-]/', $base)) {
            return "# Caminho base nao suportado. Manter regras no WordPress.\n";
        }
        $prefix = ($apache ? '^' : '^(?:GET|HEAD):/') . ($base === '' ? '' : preg_quote($base) . '/');
        $guard = '(?=.+)(?!(?i:wp-admin(?:/|$)|wp-json(?:/|$)|wp-login\.php/?$|wp-cron\.php/?$|xmlrpc\.php/?$|robots\.txt/?$|locations\.kml/?$|sitemap\.xsl/?$|(?:.+-)?sitemap[^/]*\.xml/?$))';
        uasort($rules, static fn ($a, $b) => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0));
        foreach ([true, false] as $exact) {
            foreach ($rules as $id => $rule) {
                if (empty($rule['active']) || !empty($rule['trashed'])) {
                    continue;
                }
                $code = (int) $rule['code'];
                $url = $code < 400 ? $rule['destination'] : '';
                $keep = $url !== '' && !empty($rule['preserve_query']);
                foreach ($this->redirects->sources($rule) as $index => $source) {
                    if (($source['match'] === 'exact') !== $exact) {
                        continue;
                    }
                    $pattern = $this->pattern($source);
                    $reason = match (true) {
                        !empty($rule['automatic']) => 'depende de 404',
                        !empty($rule['starts']) || !empty($rule['ends']) => 'agenda',
                        !isset(Redirects::CODES[$code]) || $pattern === null => 'padrao ou codigo nao portavel',
                        $keep && strpbrk($url, '?#') !== false => 'combinacao de parametros',
                        $url !== '' && (!preg_match('~^https?://[a-zA-Z0-9.:\-_/=?&+@,]+$~D', $url)
                            || $this->redirects->loops('/', $rule, $rules)) => 'destino complexo ou ciclo',
                        default => '',
                    };
                    if ($reason !== '') {
                        $lines[] = '# WordPress ' . sanitize_key((string) $id) . '/' . ($index + 1) . ' - ' . $reason;
                        continue;
                    }
                    $expression = $prefix . $guard . ($source['ignore_case'] ? '(?i:' . $pattern . ')' : $pattern);
                    if ($apache) {
                        $lines[] = 'RewriteCond %{REQUEST_METHOD} ^(?:GET|HEAD)$';
                        $lines[] = 'RewriteCond %{QUERY_STRING} !(^|&)preview= [NC]';
                        $lines[] = 'RewriteRule "' . $expression . '" ' . ($url ?: '-') . " [R=$code,L" . ($keep ? '' : ',QSD') . ']';
                    } else {
                        $target = $url === '' ? '' : ' "' . $url . ($keep ? '$is_args$args' : '') . '"';
                        $lines[] = 'if ($csgs_route ~ "' . $expression . '") { return ' . $code . $target . '; }';
                    }
                }
            }
        }
        return implode("\n", $lines) . "\n";
    }

    private function pattern(array $source): ?string
    {
        $value = $source['source'];
        if ($source['match'] === 'regex') {
            // Apply anchors to the path relative to the site, not the server's full request.
            $start = str_starts_with($value, '^');
            $end = str_ends_with($value, '$');
            $body = substr($value, (int) $start, $end ? -1 : null);
            if (!preg_match('~^[a-zA-Z0-9_./+?*()\[\]{}\\\\,|:\-]+$~D', $body)
                || str_contains(str_replace('(?:', '', $body), '(?') || str_contains($value, '(*')
                || str_contains($body, '|') && !preg_match('~^(?:[^|()]*\((?:\?:)?[^()]+\)[^|()]*)$~D', $body)
                || str_ends_with($body, '\\') || str_ends_with($body, '/')
                || preg_match('~\\\\(?![dsw.])~', $value) || @preg_match('~' . $value . '~', '') === false) {
                return null;
            }
            return ($start ? '' : '.*') . '(?:' . $body . ')' . ($end ? '/?$' : '');
        }
        if (!preg_match('~^[a-zA-Z0-9_.+/@,=:-]+$~D', $value)) {
            return null;
        }
        $literal = preg_quote($value);
        return match ($source['match']) {
            'exact' => $literal . '/?$',
            'start' => $literal,
            'end' => '.*' . $literal . '/?$',
            'contains' => '.*' . $literal,
            default => null,
        };
    }
}
