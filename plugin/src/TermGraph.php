<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class TermGraph
{
    public const KEY = '_csgs_seo_term_graph';

    public static function register(): void
    {
        add_action('admin_init',static function () {
            foreach (get_taxonomies(['public'=>true]) as $taxonomy) {
                add_action($taxonomy.'_edit_form_fields',[self::class,'fields'],80);
                add_action('edited_'.$taxonomy,[self::class,'save'],80);
            }
        });
    }

    public static function source(int $id): array
    {
        if (metadata_exists('term',$id,self::KEY)) return [];
        global $wpdb;
        $rows=$wpdb->get_col($wpdb->prepare(
            "SELECT meta_value FROM %i WHERE term_id=%d AND meta_key LIKE %s ORDER BY meta_id LIMIT 101",
            $wpdb->termmeta,$id,$wpdb->esc_like('rank_math_schema_').'%'
        ));
        $nodes=[];
        $size=0;
        foreach ($rows as $raw) {
            if (($size+=strlen($raw))>LegacySchema::MAX_BYTES) throw new \InvalidArgumentException('Schema muito grande.');
            array_push($nodes,...LegacySchema::graph(LegacySchema::decode($raw)));
        }
        return $nodes ? LegacySchema::graph($nodes) : [];
    }

    public static function read(int $id): array
    {
        $nodes=get_term_meta($id,self::KEY,true);
        if (!is_array($nodes) || !$nodes) return [];
        try {return LegacySchema::graph($nodes);} catch (\InvalidArgumentException) {return [];}
    }

    public static function fields(\WP_Term $term): void
    {
        if (!current_user_can('seo_maxxing_schema') || !current_user_can('edit_term',$term->term_id)) return;
        $graph=self::read($term->term_id);
        echo '<tr class="form-field"><th><label for="sx_term_graph">Schema · SEO Maxxing</label></th><td>';
        wp_nonce_field('sx_term_'.$term->term_id,'sx_term_nonce',false);
        echo '<textarea id="sx_term_graph" name="sx_term_graph" rows="10" class="large-text code">'.
            esc_textarea($graph ? wp_json_encode($graph, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : '').
            '</textarea><p>Objeto ou lista JSON-LD do arquivo deste termo. Limpe para remover. Exige Schema ativo.</p></td></tr>';
    }

    public static function save(int $id): void
    {
        if (!isset($_POST['sx_term_graph'],$_POST['sx_term_nonce']) || !is_string($_POST['sx_term_graph'])
            || !is_string($_POST['sx_term_nonce']) || !wp_verify_nonce($_POST['sx_term_nonce'],'sx_term_'.$id)
            || !current_user_can('seo_maxxing_schema') || !current_user_can('edit_term',$id)) return;
        $raw=trim(wp_unslash($_POST['sx_term_graph']));
        if ($raw==='') delete_term_meta($id,self::KEY);
        else {
            try {
                if (strlen($raw)>LegacySchema::MAX_BYTES) throw new \InvalidArgumentException();
                $value=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
                if (!is_array($value)) throw new \InvalidArgumentException();
                $graph=LegacySchema::graph($value);
            } catch (\InvalidArgumentException|\JsonException) {
                wp_die('O termo foi atualizado. O Schema inválido foi recusado e o anterior foi mantido.',['response'=>400,'back_link'=>true]);
            }
            update_term_meta($id,self::KEY,wp_slash($graph));
        }
        do_action('csgs_seo_schema_models_changed');
    }
}
