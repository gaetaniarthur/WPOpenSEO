<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class DiscoveryBlocks
{
    public function __construct(private Settings $settings, private LocalLocations $locations)
    {
    }

    public function register(): void
    {
        $fields = ['title'=>'string', 'anchor'=>'string', 'unit'=>'string', 'number'=>'integer', 'layout'=>'string',
            'showImage'=>'boolean','showExcerpt'=>'boolean','showDate'=>'boolean','showTerms'=>'boolean','imageSize'=>'string',
            'locationType'=>'string','limit'=>'integer','radius'=>'integer','routes'=>'boolean','name'=>'boolean','website'=>'boolean',
            'address'=>'boolean','telephone'=>'boolean','email'=>'boolean','hours'=>'boolean','map'=>'boolean'];
        foreach (['related-posts'=>'Conteúdos relacionados','local-business'=>'Negócio local'] as $name=>$title) {
            register_block_type('csgs-seo/' . $name, [
                'api_version'=>3, 'title'=>$title, 'category'=>'widgets', 'supports'=>BlockSettings::supports(),
                'attributes'=>array_map(static fn ($type)=>['type'=>$type], $fields),
                'uses_context'=>['postId'], 'editor_script'=>'csgs-seo-schema-blocks',
                'render_callback'=>function (array $a, string $html, \WP_Block $block) use ($name): string {
                    if (!$this->settings->get()['enabled'] || Settings::rankMathActive()) {
                        return '';
                    }
                    $id = (int) ($block->context['postId'] ?? get_the_ID());
                    $content = $name === 'related-posts' ? $this->related($a, $id) : $this->business($a, $id);
                    if ($content === '') {
                        return '';
                    }
                    $heading = trim($a['title'] ?? ($name === 'related-posts' ? 'Conteúdos relacionados' : ''));
                    return '<section ' . BlockSettings::wrapper($a) . '>' . ($heading !== '' ? '<h2>' . esc_html($heading) . '</h2>' : '')
                        . $content . '</section>';
                },
            ]);
        }
        add_action('enqueue_block_editor_assets', function (): void {
            $units = $this->locations->publicUnits();
            wp_add_inline_script('csgs-seo-schema-blocks', 'window.csgsPublicUnits=' .
                wp_json_encode(array_map(static fn ($unit)=>$unit['name'], $units), JSON_HEX_TAG | JSON_HEX_AMP) . ';', 'before');
        });
    }

    private function business(array $a, int $id): string
    {
        return LocalDirectory::render($a,$id,$this->locations);
    }

    private static function words(WP_Post $post): array
    {
        $body = wp_strip_all_tags(strip_shortcodes(mb_substr($post->post_content, 0, 20000)));
        $text = mb_strtolower($post->post_title . ' ' . $post->post_title . ' ' . $post->post_excerpt . ' ' . $body);
        preg_match_all('/[\p{L}\p{N}]{3,50}/u', $text, $matches);
        return array_diff_key(array_count_values($matches[0]), array_flip(explode(' ',
            'com como uma para por dos das que mais seus suas nos nas não são você sobre também pela pelo entre esse esta essa the and for')));
    }

    private function related(array $a, int $id): string
    {
        $post = $id ? get_post($id) : null;
        if (!$post || $post->post_password !== '' || !in_array($post->post_type, Settings::types(), true)) {
            return '';
        }
        $targets=self::recommend($post,$this->settings);
        return self::renderRelated($a,$targets);
    }

    public static function recommend(WP_Post $post,Settings $settings): array
    {
        global $wpdb;
        $id=$post->ID;
        $docs=[$id=>self::words($post)];
        $targets=$boost=[];
        $site=$settings->get();
        $titles=$settings->titles();
        $pages=$settings->readingPages();
        $keywords=clone $post;
        $keywords->post_content=$keywords->post_excerpt='';
        $important=self::words($keywords);
        arsort($docs[$id]);
        $probes=array_slice(array_keys($important+$docs[$id]),0,6);
        if (!$probes) return [];
        // Preselect by topical overlap across the catalog before the more expensive vector comparison.
        $cache=md5(wp_json_encode([$id,$post->post_type,$probes,wp_cache_get_last_changed('posts')]));
        $ids=wp_cache_get($cache,'seo_maxxing_related');
        if ($ids===false) {
            $order=implode(' + ',array_fill(0,count($probes),'(post_title LIKE %s)*4+(post_excerpt LIKE %s)*2+(LEFT(post_content,4000) LIKE %s)'));
            $args=[$wpdb->posts,$post->post_type,$id];
            foreach ($probes as $word) {
                $like='%'.$wpdb->esc_like((string)$word).'%';
                array_push($args,$like,$like,$like);
            }
            $ids=$wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type=%s AND ID<>%d AND post_status='publish' AND post_password=''
                ORDER BY ($order) DESC,post_date DESC,ID DESC LIMIT 200",$args));
            wp_cache_set($cache,$ids,'seo_maxxing_related',HOUR_IN_SECONDS);
        }
        if (!$ids) return [];
        foreach (get_posts(['post_type'=>$post->post_type,'post_status'=>'publish','has_password'=>false,
            'post__in'=>$ids,'numberposts'=>count($ids),'suppress_filters'=>false]) as $candidate) {
            $fields = $settings->postFields($candidate,$site,$titles,$pages);
            if (Sitemap::indexablePostUrl($candidate,$fields) !== null) {
                $docs[$candidate->ID] = self::words($candidate);
                $boost[$candidate->ID]=!empty($fields['pillar'])?1.15:1;
                $targets[$candidate->ID] = $candidate;
            }
        }
        $df = [];
        foreach ($docs as $terms) {
            foreach ($terms as $word=>$freq) {
                $df[$word] = ($df[$word] ?? 0) + 1;
            }
        }
        $base = $scores = [];
        foreach ($docs as $key=>$terms) {
            $square = $dot = 0;
            foreach ($terms as $word=>$freq) {
                $weight = (1 + log($freq)) * (1 + log((count($docs)+1)/($df[$word]+1)));
                $square += $weight ** 2;
                if ($key === $id) {
                    $base[$word] = $weight;
                } else {
                    $dot += ($base[$word] ?? 0) * $weight;
                }
            }
            if ($key === $id) {
                $norm = sqrt($square);
            } elseif ($dot > 0) {
                $scores[$key] = $boost[$key] * $dot / ($norm * sqrt($square));
            }
        }
        arsort($scores);
        return array_replace(array_fill_keys(array_keys($scores),null),array_intersect_key($targets,$scores));
    }

    private static function renderRelated(array $a,array $targets): string
    {
        $grid = ($a['layout'] ?? '') === 'grid';
        $out = '';
        foreach (array_slice(array_keys($targets), 0, max(1,min(12,$a['number'] ?? 3))) as $key) {
            $target = $targets[$key];
            $out .= '<li><a href="' . esc_url(get_permalink($target)) . '">';
            if ($a['showImage'] ?? true) {
                $out .= get_the_post_thumbnail($target, sanitize_key($a['imageSize'] ?? 'thumbnail'));
            }
            $out .= '<strong>' . esc_html($target->post_title) . '</strong></a>';
            if (!empty($a['showDate'])) {
                $out .= '<p>' . esc_html(get_the_date('', $target)) . '</p>';
            }
            if (!empty($a['showTerms'])) {
                $out .= get_the_category_list(', ', '', $key);
            }
            if ($a['showExcerpt'] ?? true) {
                $excerpt = $target->post_excerpt ?: strip_shortcodes($target->post_content);
                $out .= '<p>' . esc_html(wp_trim_words(wp_strip_all_tags($excerpt), 25)) . '</p>';
            }
            $out .= '</li>';
        }
        $style = $grid ? ' style="display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(min(14rem,100%),1fr));list-style:none;padding:0"' : '';
        return $out === '' ? '' : '<ul' . $style . '>' . $out . '</ul>';
    }
}
