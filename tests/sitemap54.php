<?php
// Run only via WP-CLI inside the disposable project created by e2e_sitemap54.py.
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' || !WP_HTTP_BLOCK_EXTERNAL
    || home_url() !== 'http://127.0.0.1:8811' || DB_NAME !== 'sx54' || !getenv('SX54_DISPOSABLE')) {
    throw new RuntimeException('Apenas no laboratório descartável.');
}
function sx54Check($test, $reason) {
    if (!$test) throw new RuntimeException($reason);
}
function sx54Page($title, $type = 'page', $cat = null) {
    $id = wp_insert_post(['post_title'=>$title, 'post_type'=>$type, 'post_status'=>'publish',
        'post_content'=>'Conteúdo de teste', 'post_category'=>$cat ? [$cat] : []], true);
    sx54Check(is_int($id) && $id > 0, 'Publicação');
    return $id;
}
function sx54Date($id) {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare("SELECT post_modified_gmt FROM $wpdb->posts WHERE ID=%d", $id));
    return (new DateTimeImmutable($raw, new DateTimeZone('UTC')))->format(DATE_W3C);
}
function sx54Run($step, $redis) {
    global $wpdb;
    sx54Check((bool)wp_using_ext_object_cache() === ($redis === 'redis'), 'Cache divergente em '.$step.' / '.$redis.' / '.(int)wp_using_ext_object_cache());
    $ids = get_option('sx54_ids', []);
    switch ($step) {
        case 'setup':
            if (isset($ids['two'])) wp_delete_post($ids['two'], true);
            $ids = [];
            foreach (get_posts(['post_type'=>['post','page'], 'post_status'=>'publish','numberposts'=>-1]) as $post) {
                wp_delete_post($post->ID, true);
            }
            set_transient('sx54_witness', 'intacto', 3600);
            $ids['cat'] = wp_insert_term('Grupo '.$redis, 'category')['term_id'];
            $ids['front'] = sx54Page('Inicial');
            $ids['blog'] = sx54Page('Blog');
            $ids['page'] = sx54Page('Pagina');
            $ids['one'] = sx54Page('Primeiro', 'post', $ids['cat']);
            update_option('page_on_front', $ids['front']);
            update_option('page_for_posts', $ids['blog']);
            update_option('show_on_front', 'page');
            update_option('csgs_seo_sitemap', ['limit'=>2, 'images'=>false]);
            break;
        case 'blog_slug':
            wp_update_post(['ID'=>$ids['blog'], 'post_name'=>'novidades']);
            break;
        case 'blog_hidden':
            update_post_meta($ids['blog'], '_csgs_seo_metadata', ['index'=>'noindex']);
            break;
        case 'blog_only':
            delete_post_meta($ids['blog'], '_csgs_seo_metadata');
            update_post_meta($ids['one'], '_csgs_seo_metadata', ['index'=>'noindex']);
            break;
        case 'blog_reset':
            delete_post_meta($ids['one'], '_csgs_seo_metadata');
            wp_update_post(['ID'=>$ids['blog'], 'post_name'=>'blog']);
            break;
        case 'publish':
            $ids['two'] = sx54Page('Segundo', 'post', $ids['cat']);
            break;
        case 'rest':
            wp_set_current_user(1);
            $request = new WP_REST_Request('POST', '/wp/v2/posts/'.$ids['one']);
            $request->set_param('content', 'Nova versão pela REST API');
            sx54Check(rest_do_request($request)->get_status() === 200, 'REST');
            break;
        case 'elementor':
            update_post_meta($ids['page'], '_elementor_data', wp_slash('[{"elType":"container","id":"abc0011"}]'));
            break;
        case 'blog':
            wp_update_post(['ID'=>$ids['blog'], 'post_content'=>'Dados do blog alterados']);
            break;
        case 'hide':
            update_post_meta($ids['two'], '_csgs_seo_metadata', ['index'=>'noindex']);
            break;
        case 'restore':
            delete_post_meta($ids['two'], '_csgs_seo_metadata');
            break;
        case 'draft':
            wp_update_post(['ID'=>$ids['two'], 'post_status'=>'draft']);
            break;
        case 'move':
            $ids['cat'] = wp_insert_term('Novo '.$redis, 'category')['term_id'];
            sx54Check(!is_wp_error(wp_set_post_categories($ids['one'], [$ids['cat']])), 'Mudança de categoria');
            break;
        case 'rename':
            sx54Check(!is_wp_error(wp_update_term($ids['cat'], 'category', ['slug'=>'alterado-'.$redis])), 'Mudança de slug');
            break;
        case 'suspended':
            get_post($ids['one']);
            $old = wp_suspend_cache_invalidation(true);
            try {
                wp_update_post(['ID'=>$ids['one'], 'post_name'=>'suspenso']);
            } finally {
                wp_suspend_cache_invalidation($old);
            }
            break;
        case 'commit':
        case 'rollback':
        case 'rollback_meta':
            sx54Check($wpdb->query('START TRANSACTION') !== false, 'Início da transação');
            if ($step === 'rollback_meta') {
                update_post_meta($ids['one'], '_csgs_seo_metadata', ['index'=>'noindex']);
                get_post_meta($ids['one'], '_csgs_seo_metadata', true);
            } else {
                wp_update_post(['ID'=>$ids['one'], 'post_name'=>($step === 'commit' ? 'confirmado' : 'descartado')]);
            }
            get_post($ids['one']);
            // A second connection reads and caches the XML before the write finishes.
            $during = file_get_contents('http://127.0.0.1:8811/post-sitemap.xml', false, stream_context_create([
                'http'=>['timeout'=>15, 'follow_location'=>0]
            ]));
            sx54Check(is_string($during) && str_contains($during, '<urlset'), 'Leitura em paralelo');
            sx54Check($wpdb->query($step === 'commit' ? 'COMMIT' : 'ROLLBACK') !== false, 'Fim da transação');
            do_action('csgs_seo/sitemap/after_batch');
            break;
        case 'inspect':
            break;
        default:
            throw new RuntimeException('Etapa inesperada.');
    }
    update_option('sx54_ids', $ids);
    sx54Check(get_transient('sx54_witness') === 'intacto', 'Controle do cache');
    return ['step'=>$step,'cache'=>$redis,'revision'=>get_option('csgs_seo_sitemap_revision'),
        'slug'=>$wpdb->get_var($wpdb->prepare("SELECT post_name FROM $wpdb->posts WHERE ID=%d", $ids['one'])),
        'dates'=>array_map('sx54Date', array_diff_key($ids,['cat'=>0])),
        'category'=>get_category_link($ids['cat']), 'wp'=>get_bloginfo('version')];
}
echo 'STATE '.wp_json_encode(sx54Run($args[0], $args[1])).PHP_EOL;
