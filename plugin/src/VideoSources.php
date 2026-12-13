<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Public metadata only. Never forward private player parameters or follow arbitrary embed URLs. */
final class VideoSources
{
    private static function endpoint(string $key): string
    {
        if (!preg_match('/^(vimeo|dailymotion|videopress|ted):([A-Za-z0-9_-]{1,120})$/D',$key,$m)) return '';
        $id=$m[2];
        return match($m[1]) {
            'vimeo'=>ctype_digit($id)?'https://vimeo.com/api/oembed.json?url='.rawurlencode('https://vimeo.com/'.$id):'',
            'dailymotion'=>'https://api.dailymotion.com/video/'.$id.'?fields=title,description,duration,thumbnail_url,width,height,created_time',
            'videopress'=>'https://public-api.wordpress.com/rest/v1.1/videos/'.$id,
            'ted'=>'https://www.ted.com/services/v1/oembed.json?url='.rawurlencode('https://www.ted.com/talks/'.$id),
            default=>'',
        };
    }

    private static function request(string $url,int $max): string
    {
        $response=wp_safe_remote_get($url,['timeout'=>6,'redirection'=>0,'limit_response_size'=>$max+1,'reject_unsafe_urls'=>true]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) return '';
        $body=wp_remote_retrieve_body($response);
        return strlen($body)>$max?'':$body;
    }

    public static function fetch(string $key): array
    {
        $url=self::endpoint($key);
        if (!$url) return [];
        $raw=json_decode(self::request($url,256*1024),true,24);
        if (!is_array($raw) || !empty($raw['error']) || !empty($raw['private']) || !empty($raw['is_private'])) return [];
        $safe=static fn($v,$n)=>is_string($v)?mb_substr(sanitize_text_field(wp_strip_all_tags($v)),0,$n):'';
        $duration=(int)($raw['duration']??0);
        if (isset($raw['duration_ms'])) $duration=(int)round((int)$raw['duration_ms']/1000);
        $date=$raw['upload_date']??$raw['created_time']??$raw['uploadDate']??$raw['upload_datetime']??$raw['date']??null;
        $time=is_numeric($date)?(int)$date:(is_string($date)?strtotime($date):false);
        $thumbnail=Settings::url($raw['thumbnail_url']??$raw['thumbnail_large']??$raw['poster']??'');
        return array_filter([
            'name'=>$safe($raw['title']??$raw['name']??'',200),'description'=>$safe($raw['description']??'',2048),
            'uploadDate'=>$time && $time>0 && $time<=time()+DAY_IN_SECONDS?gmdate(DATE_W3C,$time):'',
            'thumbnailUrl'=>str_starts_with($thumbnail,'https://')?$thumbnail:'',
            'duration'=>$duration>0 && $duration<=28800?'PT'.$duration.'S':'',
            'width'=>min(16384,max(0,(int)($raw['width']??0))),'height'=>min(16384,max(0,(int)($raw['height']??0))),
        ]);
    }

    public static function thumbnail(string $url,string $name): string
    {
        $p=wp_parse_url($url);
        if (!$p || ($p['scheme']??'')!=='https' || empty($p['host']) || isset($p['port']) || isset($p['user'])
            || isset($p['pass']) || !preg_match('/(?:^|\.)(?:ytimg\.com|vimeocdn\.com|dmcdn\.net|wordpress\.com|videopress\.com|tedcdn\.com|ted\.com)$/iD',$p['host'])) return '';
        $digest=hash('sha256',$url);
        $known=get_posts(['post_type'=>'attachment','post_status'=>'inherit','meta_key'=>'_sx_video_preview','meta_value'=>$digest,'numberposts'=>1,'fields'=>'ids']);
        if ($known && ($image=wp_get_attachment_image_url($known[0],'full'))) return $image;
        $raw=self::request($url,3*MB_IN_BYTES);
        $size=$raw!==''?@getimagesizefromstring($raw):false;
        if (!$size || $size[0]*$size[1]>8000000 || !in_array($size['mime'],['image/jpeg','image/png','image/webp'],true) || !function_exists('imagecreatefromstring')) return '';
        $gd=@imagecreatefromstring($raw);
        if (!$gd) return '';
        ob_start();imagejpeg($gd,null,90);$bytes=ob_get_clean();
        if (!$bytes) return '';
        $upload=wp_upload_bits('video-'.substr($digest,0,20).'.jpg',null,$bytes);
        if (!empty($upload['error'])) return '';
        $id=wp_insert_attachment(['post_mime_type'=>'image/jpeg','post_title'=>sanitize_text_field($name)?:'Vídeo',
            'post_status'=>'inherit','meta_input'=>['_sx_video_preview'=>$digest]],$upload['file'],0,true);
        if (is_wp_error($id) || !$id) { wp_delete_file($upload['file']);return ''; }
        require_once ABSPATH.'wp-admin/includes/image.php';
        wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$upload['file']));
        return (string)wp_get_attachment_image_url($id,'full');
    }

    public static function batch(array $videos,array &$state,array $config): void
    {
        $limit=5;
        $start=microtime(true);
        foreach ($videos as $id=>$found) {
            $before=(array)get_post_meta($id,VideoCatalog::INFO,true);
            $saved=array_intersect_key($before,$found);
            foreach ($found as $key=>$row) {
                $youtube=str_starts_with($key,'youtube:');
                if ($youtube && (empty($config['thumbnails']) || empty($saved[$key]))) continue;
                if (!$youtube && (empty($config['providers']) || !self::endpoint($key) || str_contains($row['embedUrl']??'','?'))) continue;
                $cache='sx_video_'.md5($key.'|'.(int)$config['thumbnails']);
                $result=get_transient($cache);
                if (!is_array($result)) {
                    if ($limit<1 || microtime(true)-$start>13) {
                        if (!wp_next_scheduled(VideoWorker::EVENT,[(int)$id])) wp_schedule_single_event(time()+65,VideoWorker::EVENT,[(int)$id]);
                        break;
                    }
                    --$limit;
                    $result=$youtube?$saved[$key]:self::fetch($key);
                    if ($result && !empty($config['thumbnails']) && !empty($result['thumbnailUrl'])) {
                        $local=self::thumbnail($result['thumbnailUrl'],$result['name']??'');
                        if ($local) $result['thumbnailUrl']=$local;
                    }
                    set_transient($cache,$result,$result?DAY_IN_SECONDS:HOUR_IN_SECONDS);
                    if (!$result) {
                        $state['errors']=($state['errors']??0)+1;
                        do_action('seo_maxxing/diagnostic','video_metadata',502);
                    }
                }
                if ($result && ($saved[$key]??null)!==$result) {
                    $saved[$key]=$result;
                    $state['updated']=($state['updated']??0)+1;
                }
            }
            if ($saved!==$before && ($post=get_post($id)) && VideoCatalog::active($post))
                update_post_meta($id,VideoCatalog::INFO,wp_slash($saved),$before);
        }
    }
}
