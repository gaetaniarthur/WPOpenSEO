<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class VideoWorker
{
    public const EVENT = 'csgs_video_scan';
    public const STATE = 'csgs_video_progress';

    public static function register(): void
    {
        add_action(self::EVENT,[self::class,'batch']);
        add_action('elementor/editor/after_save',static function($id) {
            $post=get_post($id);
            if ($post && VideoCatalog::active($post) && (self::configured() || VideoCatalog::options()['providers']) && !wp_next_scheduled(self::EVENT,[(int)$id]))
                wp_schedule_single_event(time()+30,self::EVENT,[(int)$id]);
        });
        add_action('wp_after_insert_post',static function ($id,$post) {
            if (VideoCatalog::active($post) && (self::configured() || VideoCatalog::options()['providers']) && !wp_next_scheduled(self::EVENT,[$id])) {
                wp_schedule_single_event(time()+30,self::EVENT,[$id]);
            }
        },100,2);
    }

    public static function configured(): bool
    {
        return VideoCatalog::options()['youtube'] && defined('SEO_MAXXING_YOUTUBE_API_KEY') && SEO_MAXXING_YOUTUBE_API_KEY!=='';
    }

    public static function start(): void
    {
        update_option(self::STATE,['running'=>true,'cursor'=>0,'posts'=>0,'found'=>0,'updated'=>0,'errors'=>0,'recent'=>[]],false);
        self::schedule();
    }

    private static function schedule(): void
    {
        if (!wp_next_scheduled(self::EVENT)) {
            wp_schedule_single_event(time()+30,self::EVENT);
        }
    }

    public static function batch(int $single=0): void
    {
        global $wpdb;
        $o = VideoCatalog::options();
        $types = array_values(array_intersect($o['types'],Settings::types()));
        $state = get_option(self::STATE,[]);
        if (!$o['enabled'] || !$types || (!$single && empty($state['running']))) {
            return;
        }
        $lock = 'seo_maxxing_video_'.md5(DB_NAME.$wpdb->prefix);
        if (!(int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))) {
            if (!$single) {
                self::schedule();
            }
            return;
        }
        try {
            $state = get_option(self::STATE,[]);
            if (!$single && empty($state['running'])) {
                return;
            }
            $slots = implode(',',array_fill(0,count($types),'%s'));
            $ids = $single ? [$single] : $wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE ID>%d AND post_type IN ($slots)
                AND post_status='publish' AND post_password='' ORDER BY ID LIMIT 20",[$wpdb->posts,$state['cursor'],...$types]));
            $keys = [];
            $videos = [];
            foreach ($ids as $id) {
                $post = get_post($id);
                if (!$post || !VideoCatalog::active($post)) {
                    continue;
                }
                $meta = (array) get_post_meta($id,VideoCatalog::META,true);
                $videos[$id] = VideoCatalog::detect($post);
                foreach ($meta['items'] ?? [] as $row) {
                    $videos[$id][VideoCatalog::key($row)] = $row;
                }
                $keys += $videos[$id];
                if (!$single) {
                    $state['posts']++;
                    $state['found'] += count($videos[$id]);
                    if ($videos[$id]) {
                        $state['recent'][(int) $id] = count($videos[$id]);
                    }
                }
            }
            if (self::configured()) {
                $youtube = array_values(array_filter(array_keys($keys),static fn($k)=>str_starts_with($k,'youtube:')));
                foreach (array_chunk($youtube,50) as $chunk) {
                    $result = self::youtube($chunk);
                    if ($result===null) {
                        $state['errors'] = ($state['errors'] ?? 0)+1;
                        break;
                    }
                    foreach ($videos as $id=>$found) {
                        $changes = array_intersect_key($result,$found);
                        if ($changes) {
                            $saved = (array) get_post_meta($id,VideoCatalog::INFO,true);
                            update_post_meta($id,VideoCatalog::INFO,wp_slash($changes+array_intersect_key($saved,$found)));
                            $state['updated'] = ($state['updated'] ?? 0)+count($changes);
                        }
                    }
                }
            }
            if ($o['providers'] || $o['thumbnails']) VideoSources::batch($videos,$state,$o);
            if (!$single && get_option(self::STATE)) {
                $state['recent'] = array_slice($state['recent'],-20,null,true);
                $state['running'] = count($ids)===20;
                $state['cursor'] = $ids ? (int) end($ids) : $state['cursor'];
                update_option(self::STATE,$state,false);
                if ($state['running']) {
                    self::schedule();
                }
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

    private static function youtube(array $keys): ?array
    {
        $ids = array_map(static fn($k)=>substr($k,8),$keys);
        $response = wp_safe_remote_get('https://youtube.googleapis.com/youtube/v3/videos?part=snippet,contentDetails,status&id='.rawurlencode(implode(',',$ids)),
            ['headers'=>['X-Goog-Api-Key'=>SEO_MAXXING_YOUTUBE_API_KEY],'timeout'=>5,'redirection'=>0,'limit_response_size'=>2*MB_IN_BYTES]);
        if (wp_remote_retrieve_response_code($response)!==200) {
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response),true);
        if (!is_array($data['items'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($data['items'] as $item) {
            if (!in_array($item['id'] ?? '',$ids,true) || ($item['status']['privacyStatus'] ?? '')!=='public'
                || empty($item['status']['embeddable'])) {
                continue;
            }
            $s = $item['snippet'] ?? [];
            $thumb = $s['thumbnails'] ?? [];
            $duration = $item['contentDetails']['duration'] ?? '';
            $out['youtube:'.$item['id']] = array_filter([
                'name'=>sanitize_text_field($s['title'] ?? ''),
                'description'=>mb_substr(sanitize_text_field($s['description'] ?? ''),0,2048),
                'uploadDate'=>sanitize_text_field($s['publishedAt'] ?? ''),
                'thumbnailUrl'=>Settings::url($thumb['maxres']['url'] ?? $thumb['high']['url'] ?? $thumb['default']['url'] ?? ''),
                'duration'=>VideoCatalog::seconds($duration)?$duration:'',
            ]);
        }
        return $out;
    }
}
