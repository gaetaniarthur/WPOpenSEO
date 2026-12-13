<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class AdminMedia
{
    public static function enqueue(): void
    {
        if (!current_user_can('upload_files')) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_script('csgs-seo-admin-media', plugins_url('assets/admin-media.js', dirname(__DIR__) . '/seo-maxxing.php'),
            ['media-editor'], '0.17.0', true);
    }

    public static function button(string $id, string $label): void
    {
        if (current_user_can('upload_files')) {
            printf(' <button type="button" class="button" data-csgs-image-field="%s" aria-label="%s" hidden>Selecionar imagem</button>',
                esc_attr($id), esc_attr(sprintf('Selecionar imagem para %s', $label)));
        }
    }
}
