<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;
use WP_Post;

final class LocalLocations
{
    public const OPTION = 'csgs_seo_locations';
    private const PAGE_REVISION = 'csgs_seo_location_page_revision';
    public const TEXT = ['name', 'telephone', 'email', 'street', 'city', 'region', 'postal', 'country', 'description'];

    public function __construct(private readonly Settings $settings)
    {
    }

    public static function multiple(array $entity): bool
    {
        return !empty($entity['multiple_locations']) && in_array($entity['type'] ?? '', ['Organization', 'LocalBusiness'], true);
    }

    public function register(): void
    {
        add_action('wp_after_insert_post', [$this, 'pageChanged'], 10, 2);
        add_action('deleted_post', [$this, 'pageChanged'], 10, 2);
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, function (mixed $metaId, int $postId, string $key): void {
                if ($key === Settings::META && ($post = get_post($postId)) instanceof WP_Post) {
                    $this->pageChanged($postId, $post);
                }
            }, 10, 3);
        }
    }

    public function pageChanged(int $id, WP_Post $post): void
    {
        if ($post->post_type === 'page' && $this->modePublished()) {
            foreach ($this->all() as $location) {
                if ($location['enabled'] && $location['page_id'] === $id) {
                    update_option(self::PAGE_REVISION, gmdate(DATE_W3C), false);
                    do_action('csgs_seo_locations_changed');
                    break;
                }
            }
        }
    }

    public function all(): array
    {
        $registry = get_option(self::OPTION, []);
        return is_array($registry) ? ($registry['units'] ?? []) : [];
    }

    public function revision(): string
    {
        $registry = get_option(self::OPTION, []);
        return max((string) ($registry['modified'] ?? ''), (string) get_option(self::PAGE_REVISION, ''));
    }

    public static function fingerprint(array $unit): string
    {
        return $unit ? hash('sha256', serialize($unit)) : '';
    }

    public function save(string $id, array $input, string $snapshot): string|WP_Error
    {
        $before = get_option(self::OPTION, null);
        $registry = is_array($before) ? $before : ['units' => [], 'modified' => ''];
        $old = $registry['units'][$id] ?? null;
        if ($id !== '' && !$old) {
            return new WP_Error('location_missing', 'Unidade não encontrada.');
        }
        if (!hash_equals(self::fingerprint($old ?? []), $snapshot)) {
            return new WP_Error('location_conflict', 'A unidade mudou desde que o formulário foi aberto. Reabra a unidade e tente novamente.');
        }
        if ($id === '' && count($registry['units']) >= 100) {
            return new WP_Error('location_limit', 'O cadastro aceita até 100 unidades.');
        }
        $pageId = filter_var($input['page_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = $pageId !== false ? get_post($pageId) : null;
        $unit = ['enabled' => ($input['enabled'] ?? '') === '1', 'page_id' => $pageId ?: 0];
        if (isset($old['legacy_id'])) $unit['legacy_id']=$old['legacy_id'];
        foreach (self::TEXT as $key) {
            $value = $input[$key] ?? '';
            $text = is_string($value) ? wp_check_invalid_utf8(substr($value, 0, $key === 'description' ? 5000 : 500), true) : '';
            $unit[$key] = $key === 'description' ? sanitize_textarea_field($text) : sanitize_text_field($text);
        }
        $unit['email'] = sanitize_email($unit['email']);
        $unit['has_map'] = Settings::url($input['has_map'] ?? '');
        $hours = $input['opening_hours'] ?? '';
        $unit['opening_hours'] = is_string($hours) ? array_values(array_unique(array_filter(array_map(
            'sanitize_text_field', preg_split('/\R/u', wp_check_invalid_utf8(substr($hours, 0, 5000), true)) ?: [],
        )))) : [];
        $day = '(?:Mo|Tu|We|Th|Fr|Sa|Su)';
        $dayRange = $day . '(?:-' . $day . ')?';
        $time = '(?:[01]\d|2[0-3]):[0-5]\d';
        foreach ($unit['opening_hours'] as $period) {
            if (!preg_match('/^' . $dayRange . '(?:,\s*' . $dayRange . ')* ' . $time . '-(?:' . $time . '|24:00)$/D', $period)) {
                return new WP_Error('location_hours', 'Confira os horários. Use um período por linha no formato Mo-Fr 08:00-18:00.');
            }
        }
        $latitude = trim(is_string($input['latitude'] ?? null) ? $input['latitude'] : '');
        $longitude = trim(is_string($input['longitude'] ?? null) ? $input['longitude'] : '');
        $unit['latitude'] = Schema::coordinate($latitude, 90);
        $unit['longitude'] = Schema::coordinate($longitude, 180);
        if (($latitude !== '' || $longitude !== '') && ($unit['latitude'] === null || $unit['longitude'] === null)) {
            return new WP_Error('location_coordinates', 'Preencha latitude e longitude juntas, dentro dos limites indicados.');
        }
        if ($unit['name'] === '') {
            return new WP_Error('location_name', 'Informe o nome da unidade.');
        }
        if ($unit['enabled'] && (!$page instanceof WP_Post || !$this->publicPage($page, $this->settings->get(),
            $this->settings->titles(), $this->settings->readingPages()))) {
            return new WP_Error('location_page', 'Selecione uma página publicada, indexável e sem senha para ativar a unidade.');
        }
        if ($unit['enabled'] && !Schema::address($unit) && !Schema::coordinates($unit)) {
            return new WP_Error('location_address', 'Informe um endereço ou as coordenadas para ativar a unidade.');
        }
        foreach ($registry['units'] as $key => $existing) {
            if ($key !== $id && $unit['enabled'] && $existing['enabled'] && $existing['page_id'] === $unit['page_id']) {
                return new WP_Error('location_duplicate', 'Já existe uma unidade ativa vinculada à página selecionada.');
            }
        }
        if ($unit === array_diff_key($old ?? [], ['modified' => true])) {
            return $id;
        }
        $changed = $unit['enabled'] || !empty($old['enabled']);
        $id = $id !== '' ? $id : wp_generate_uuid4();
        if ($changed) {
            $registry['modified'] = gmdate(DATE_W3C);
        }
        $unit['modified'] = $unit['enabled'] ? $registry['modified'] : ($old['modified'] ?? '');
        $registry['units'][$id] = $unit;
        if ($before === null) {
            $saved = add_option(self::OPTION, $registry, '', false);
        } else {
            global $wpdb;
            $saved = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",
                $wpdb->options, maybe_serialize($registry), self::OPTION, maybe_serialize($before),
            )) === 1;
            wp_cache_delete(self::OPTION, 'options');
            if (isset(wp_load_alloptions()[self::OPTION])) {
                wp_cache_delete('alloptions', 'options');
            }
        }
        if (!$saved) {
            return new WP_Error('location_conflict', 'O cadastro mudou durante a gravação. Reabra a unidade e tente novamente.');
        }
        if ($changed && $this->modePublished()) {
            do_action('csgs_seo_locations_changed');
        }
        return $id;
    }

    public function publicUnits(?WP_Post $page = null): array
    {
        $units = array_filter($this->all(), static fn (array $unit): bool =>
            $unit['enabled'] && ($page === null || $unit['page_id'] === $page->ID));
        if (!$units) {
            return [];
        }
        $pages = $page !== null ? [$page->ID => $page] : array_column(get_posts([
            'post_type' => 'page', 'post_status' => 'publish', 'has_password' => false,
            'post__in' => array_values(array_unique(array_column($units, 'page_id'))),
            'numberposts' => count($units), 'update_post_term_cache' => false,
        ]), null, 'ID');
        $site = $this->settings->get();
        $titles = $this->settings->titles();
        $reading = $this->settings->readingPages();
        $result = [];
        foreach ($units as $id => $unit) {
            $target = $pages[$unit['page_id']] ?? null;
            if (!$target instanceof WP_Post || !($url = $this->publicPage($target, $site, $titles, $reading))) {
                continue;
            }
            $result[$id] = $unit + [
                'url' => $url, 'address' => Schema::address($unit), 'coordinates' => Schema::coordinates($unit),
                'lastmod' => max($unit['modified'] ?? '', get_post_modified_time(DATE_W3C, true, $target) ?: ''),
            ];
        }
        return $result;
    }

    private function publicPage(WP_Post $post, array $site, array $titles, array $reading): ?string
    {
        if ($post->post_type !== 'page' || $post->post_status !== 'publish' || $post->post_password !== '') {
            return null;
        }
        return Sitemap::indexablePostUrl($post, $this->settings->postFields($post, $site, $titles, $reading));
    }

    private function modePublished(): bool
    {
        $entity = get_option(Schema::OPTION, []);
        return is_array($entity) && !empty($entity['enabled']) && self::multiple($entity);
    }

    public function shortcode(array $entity): string
    {
        $page = get_queried_object();
        if (empty($entity['enabled']) || !$this->settings->get()['enabled'] || Settings::rankMathActive()
            || !self::multiple($entity) || !is_singular('page') || is_feed() || is_preview()
            || !$page instanceof WP_Post || !($units = $this->publicUnits($page))) {
            return '';
        }
        $unit = reset($units);
        $html = '<section class="csgs-seo-location"><h2>' . esc_html($unit['name']) . '</h2>';
        if ($unit['address']) {
            $html .= '<address>' . esc_html(implode(', ', $unit['address'])) . '</address>';
        }
        if ($unit['telephone'] !== '') {
            $html .= '<p>Telefone ' . esc_html($unit['telephone']) . '</p>';
        }
        if ($unit['opening_hours']) {
            $html .= '<ul><li>' . implode('</li><li>', array_map('esc_html', $unit['opening_hours'])) . '</li></ul>';
        }
        if ($unit['has_map'] !== '') {
            $html .= '<p><a href="' . esc_url($unit['has_map']) . '">Abrir mapa</a></p>';
        }
        return $html . '</section>';
    }
}
