<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Post;

final class Commerce
{
    public const OPTION='seo_maxxing_commerce';
    public const PAGE='csgs-seo-commerce';

    public static function options(): array
    {
        return (array)get_option(self::OPTION,[])+['woo'=>true,'edd'=>true,'brand'=>'product_brand',
            'hidden'=>false,'gallery'=>true,'reviews'=>true,'collections'=>true,'product_base'=>false,'category_base'=>false,'parents'=>false];
    }

    public static function register(): void
    {
        add_action('admin_menu',static function() {
            add_submenu_page('csgs-seo','SEO de lojas','Lojas','manage_options',self::PAGE,[self::class,'page']);
        });
        add_action('admin_post_sx_commerce',[self::class,'save']);
        add_filter('seo_maxxing/sitemap_image_sources',[self::class,'gallery'],10,2);
        if (Settings::rankMathActive() || !(new Settings())->get()['enabled']) return;
        add_filter('woocommerce_structured_data_product',static function($data,$product) {
            return self::replacesNative((int)$product->get_id())?[]:$data;
        },99,2);
        add_filter('edd_generate_download_structured_data',static function($data,$download) {
            return self::replacesNative((int)$download->ID)?[]:$data;
        },99,2);
        add_filter('seo_maxxing/social_tags',[self::class,'tags'],10,3);
        add_filter('seo_maxxing/social_labels',[self::class,'labels'],10,2);
        CatalogLinks::register(self::options());
    }

    public static function supported(WP_Post $post): bool
    {
        if (!in_array($post->post_type,['product','download'],true) || !Modules::enabled('commerce')) return false;
        $o=self::options();
        return $post->post_type==='product' ? $o['woo'] && function_exists('wc_get_product') && did_action('woocommerce_init')
            : $o['edd'] && function_exists('edd_get_download');
    }

    private static function replacesNative(int $id): bool
    {
        if (!$id || $id!==get_queried_object_id() || !is_singular() || is_feed() || is_preview() || is_embed() || is_paged()) return false;
        $post=get_post($id);
        if (!$post || !self::supported($post) || $post->post_status!=='publish' || $post->post_password!==''
            || empty(get_option(Schema::OPTION,[])['enabled'])) return false;
        $settings=new Settings();
        $mode=$settings->post($id)['schema_default']??$settings->get()['types'][$post->post_type]['schema_default']??'';
        return $mode!=='off';
    }

    public static function hidden(WP_Post $post): bool
    {
        if ($post->post_type!=='product' || !self::supported($post) || !self::options()['hidden']) return false;
        $product=wc_get_product($post->ID);
        return $product && $product->get_catalog_visibility()==='hidden';
    }

    public static function gallery(array $urls,WP_Post $post): array
    {
        if ($post->post_type==='product' && self::supported($post) && self::options()['gallery'] && ($product=wc_get_product($post->ID))) {
            foreach ($product->get_gallery_image_ids() as $id) $urls[]=(int)$id;
        }
        return $urls;
    }

    private static function firstTerm(int $id,string $taxonomy): ?\WP_Term
    {
        if (!$taxonomy || !taxonomy_exists($taxonomy)) return null;
        $list=get_the_terms($id,$taxonomy);
        return is_array($list) && $list ? reset($list) : null;
    }

    private static function brand(int $id): array
    {
        $tax=self::options()['brand'];
        if (!$tax || !is_object_in_taxonomy('product',$tax) || !is_taxonomy_viewable($tax)) return [];
        $term=self::firstTerm($id,$tax);
        if (!$term) return [];
        $url=get_term_link($term);
        return array_filter(['@type'=>'Brand','name'=>$term->name,'url'=>is_string($url)?$url:'']);
    }

    private static function gtin($product): array
    {
        $code=method_exists($product,'get_global_unique_id')?$product->get_global_unique_id('edit'):'';
        foreach ([$code,$product->get_meta('_rank_math_gtin_code'),$product->get_meta('rank_math_gtin_code')] as $v) {
            if (is_scalar($v) && ($valid=SchemaPresetDetails::gtin(trim((string)$v)))) return ['gtin'.strlen($valid)=>$valid];
        }
        return [];
    }

    private static function offer(string $url,string $currency,$amount,string $seller,string $status='InStock'): array
    {
        if (!is_numeric($amount) || (float)$amount<0 || !is_finite((float)$amount) || !preg_match('/^[A-Z]{3}$/D',$currency)) return [];
        return array_filter(['@type'=>'Offer','url'=>$url,'price'=>(string)$amount,'priceCurrency'=>$currency,
            'availability'=>'https://schema.org/'.$status,'seller'=>$seller!==''?['@id'=>$seller]:[]]);
    }

    private static function wooOffer($item,string $seller): array
    {
        if ($item->get_price()==='' || $item->is_type('grouped')) return [];
        $status=match ($item->get_stock_status()) {'outofstock'=>'OutOfStock','onbackorder'=>'BackOrder',default=>'InStock'};
        $url=$item->is_type('external')?$item->get_product_url():$item->get_permalink();
        $offer=self::offer($url,get_woocommerce_currency(),wc_format_decimal(wc_get_price_to_display($item),wc_get_price_decimals()),$seller,$status);
        if ($offer && $item->is_on_sale() && ($until=$item->get_date_on_sale_to())) $offer['priceValidUntil']=$until->date('Y-m-d');
        return $offer;
    }

    private static function reviews($product): array
    {
        if (!self::options()['reviews'] || !wc_reviews_enabled() || !wc_review_ratings_enabled() || !$product->get_rating_count()) return [];
        $total=(int)$product->get_rating_count();
        $score=(float)$product->get_average_rating();
        if ($score<1 || $score>5) return [];
        $rating=['@type'=>'AggregateRating','ratingValue'=>$score,'ratingCount'=>$total,'bestRating'=>5,'worstRating'=>1];
        if ($product->get_review_count()) $rating['reviewCount']=(int)$product->get_review_count();
        $items=[];
        foreach (get_comments(['post_id'=>$product->get_id(),'status'=>'approve','type'=>'review','parent'=>0,'number'=>5,'meta_key'=>'rating']) as $review) {
            $stars=(int)get_comment_meta($review->comment_ID,'rating',true);
            if ($stars<1 || $stars>5 || !$review->comment_author || !$review->comment_content) continue;
            $items[]=['@type'=>'Review','author'=>['@type'=>'Person','name'=>wp_strip_all_tags($review->comment_author)],
                'reviewRating'=>['@type'=>'Rating','ratingValue'=>$stars,'bestRating'=>5],'reviewBody'=>wp_strip_all_tags($review->comment_content),
                'datePublished'=>get_comment_date('Y-m-d',$review)];
        }
        return array_filter(['aggregateRating'=>$rating,'review'=>$items]);
    }

    private static function variable(array $node,$product,string $seller): array
    {
        $variants=$varies=[];
        $map=['color'=>'color','colour'=>'color','cor'=>'color','size'=>'size','tamanho'=>'size','fabric'=>'material',
            'material'=>'material','pattern'=>'pattern','estampa'=>'pattern','gender'=>'suggestedGender','genero'=>'suggestedGender'];
        foreach ($product->get_children() as $id) {
            $v=wc_get_product($id);
            if (!$v || $v->get_status()!=='publish' || !$v->is_type('variation') || $v->get_price()===''
                || (!$v->is_in_stock() && get_option('woocommerce_hide_out_of_stock_items')==='yes')) continue;
            $url=$v->get_permalink();
            $variant=['@type'=>'Product','@id'=>$node['url'].'#variation-'.$id,'url'=>$url,
                'name'=>wp_strip_all_tags($v->get_name()),'description'=>wp_strip_all_tags($v->get_description()?:($node['description']??'')),
                'sku'=>$v->get_sku('edit'),'image'=>wp_get_attachment_image_url($v->get_image_id(),'full')?:($node['image']??[]),
                'brand'=>$node['brand']??[],'offers'=>self::wooOffer($v,$seller)]+self::gtin($v);
            foreach ($v->get_attributes() as $field=>$val) {
                $key=preg_replace('/^pa_/','',sanitize_title((string)$field));
                $value=$v->get_attribute($field)?:$val;
                if ($value==='') continue;
                if (isset($map[$key])) {
                    $variant[$map[$key]]=$value;
                    $varies[$key]='https://schema.org/'.$map[$key];
                } else {
                    $label=wc_attribute_label($field,$product);
                    $varies[$key]=$label;
                    $variant['additionalProperty'][]=['@type'=>'PropertyValue','name'=>$label,'value'=>$value];
                }
            }
            $variants[]=array_filter($variant,static fn($x)=>$x!=='' && $x!==[] && $x!==null);
        }
        if (!$variants) return $node;
        $node['@type']='ProductGroup';
        $node['productGroupID']=(string)($product->get_sku()?:$product->get_id());
        $node['hasVariant']=$variants;
        if ($varies) $node['variesBy']=array_values(array_unique($varies));
        return $node;
    }

    public static function product(WP_Post $post,string $pageId,string $seller,string $description=''): array
    {
        if (!self::supported($post) || $post->post_status!=='publish' || $post->post_password!=='') return [];
        $url=get_permalink($post);
        if (!$url) return [];
        $id=$post->ID;
        $woo=$post->post_type==='product';
        $cat=self::firstTerm($id,$woo?'product_cat':'download_category');
        $node=['@type'=>'Product','@id'=>$url.'#product','name'=>wp_strip_all_tags($post->post_title),'url'=>$url,
            'description'=>wp_strip_all_tags($description?:($post->post_excerpt?:wp_trim_words(strip_shortcodes($post->post_content),60))),
            'mainEntityOfPage'=>$pageId?['@id'=>$pageId]:[],'category'=>$cat?->name??''];
        $img=get_the_post_thumbnail_url($id,'full');
        $images=$img?[$img]:[];
        if ($woo) {
            $product=wc_get_product($id);
            if (!$product) return [];
            $node+=self::gtin($product)+self::reviews($product);
            $node['sku']=$product->get_sku();
            $node['brand']=self::brand($id);
            foreach (self::gallery([],$post) as $media) {
                if ($link=wp_get_attachment_image_url($media,'full')) $images[]=$link;
            }
            $node['image']=array_values(array_unique($images));
            if ($product->is_type('variable')) $node=self::variable($node,$product,$seller);
            else $node['offers']=self::wooOffer($product,$seller);
        } else {
            $download=edd_get_download($id);
            if (!$download) return [];
            $node['image']=$images;
            $sku=$download->get_sku();
            if ($sku && $sku!=='-') $node['sku']=$sku;
            if ($download->has_variable_prices()) {
                foreach ((array)$download->get_prices() as $key=>$plan) {
                    $offer=self::offer(add_query_arg('price_id',(int)$key,$url),edd_get_currency(),$plan['amount']??null,$seller);
                    if ($offer) $node['offers'][]=['description'=>wp_strip_all_tags((string)($plan['name']??''))]+$offer;
                }
            } else {
                $node['offers']=self::offer($url,edd_get_currency(),$download->get_price()?:'0',$seller);
            }
        }
        return array_filter($node,static fn($v)=>!in_array($v,['',[],null,false],true));
    }

    public static function collection(): bool
    {
        if (!Modules::enabled('commerce')) return false;
        $o=self::options();
        return $o['collections'] && (($o['woo'] && function_exists('wc_get_product') &&
            (is_post_type_archive('product') || is_tax(['product_cat','product_tag','product_brand']))) ||
            ($o['edd'] && function_exists('edd_get_download') &&
            (is_post_type_archive('download') || is_tax(['download_category','download_tag']))));
    }

    public static function graph(array $nodes,?WP_Post $post,string $pageId,string $seller,string $description): array
    {
        $list=self::collection();
        if (!$list && (!$post || !self::supported($post))) return $nodes;
        foreach ($nodes as $node) {
            if ($list?LegacySchema::hasType($node,'ItemList'):(LegacySchema::hasType($node,'Product') || LegacySchema::hasType($node,'ProductGroup'))) return $nodes;
        }
        if ($list) {
            global $wp_query;
            $items=[];
            foreach ($wp_query->posts as $entry) {
                if (!$entry instanceof WP_Post || !self::supported($entry) || $entry->post_status!=='publish' || $entry->post_password!=='' || self::hidden($entry)) continue;
                $url=get_permalink($entry);
                $item=['@type'=>'Product','url'=>$url,'name'=>wp_strip_all_tags($entry->post_title)];
                if ($image=get_the_post_thumbnail_url($entry,'full')) $item['image']=$image;
                $items[]=['@type'=>'ListItem','position'=>count($items)+1,'item'=>$item];
            }
            if ($items) $nodes[]=['@type'=>'ItemList','@id'=>str_replace('#webpage','#products',$pageId),'itemListElement'=>$items];
        } elseif ($node=self::product($post,$pageId,$seller,$description)) {
            $nodes[]=$node;
        }
        return $nodes;
    }

    private static function social(?WP_Post $post): array
    {
        if (!$post || !self::supported($post) || $post->post_password!=='' || $post->post_status!=='publish') return [];
        $tags=[];
        if ($post->post_type==='product') {
            $item=wc_get_product($post->ID);
            if (!$item) return [];
            $tags['product:retailer_item_id']=$item->get_sku();
            $tags['product:brand']=self::brand($post->ID)['name']??'';
            $tags['product:availability']=$item->is_in_stock()?'instock':'out of stock';
            if (!$item->is_type(['variable','grouped']) && ($offer=self::wooOffer($item,''))) {
                $tags['product:price:amount']=$offer['price'];
                $tags['product:price:currency']=$offer['priceCurrency'];
            }
        } else {
            $download=edd_get_download($post->ID);
            if (!$download) return [];
            if (!$download->has_variable_prices()) {
                $tags['product:price:amount']=(string)($download->get_price()?:'0');
                $tags['product:price:currency']=edd_get_currency();
            }
            $tags['product:availability']='instock';
        }
        return array_filter($tags,'strlen');
    }

    public static function tags(array $tags,?WP_Post $post,array $data): array
    {
        if (($data['og_type']??'')!=='product') return $tags;
        $tags+=self::social($post);
        if ($post) foreach (self::gallery([],$post) as $id) {
            $image=wp_get_attachment_image_url($id,'full');
            if ($image && $image!==($data['social_image']??'')) $tags['og:image'][]=$image;
        }
        return $tags;
    }

    public static function labels(array $labels,?WP_Post $post): array
    {
        $tags=self::social($post);
        if (!$tags) return $labels;
        $labels=[];
        if (isset($tags['product:price:amount'])) $labels['Preço']=$tags['product:price:currency'].' '.$tags['product:price:amount'];
        $labels['Disponibilidade']=$tags['product:availability']==='instock'?'Em estoque':'Esgotado';
        return $labels;
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options') || !Modules::enabled('commerce')) wp_die('Sem permissão.','',['response'=>403]);
        check_admin_referer('sx_commerce');
        $input=wp_unslash($_POST);
        $options=self::options();
        foreach ($options as $key=>$value) $options[$key]=$key==='brand'?sanitize_key($input[$key]??''):!empty($input[$key]);
        update_option(self::OPTION,$options,false);
        do_action('csgs_seo/sitemap/after_batch');
        do_action('csgs_seo_schema_models_changed');
        wp_safe_redirect(add_query_arg(['page'=>self::PAGE,'saved'=>1],admin_url('admin.php')),303);
        exit;
    }

    public static function page(): void
    {
        if (!current_user_can('manage_options')) wp_die('Sem permissão.','',['response'=>403]);
        $o=self::options();
        echo '<div class="wrap"><h1>SEO de lojas</h1>';
        if (!empty($_GET['saved'])) echo '<div class="notice notice-success"><p>Preferências salvas.</p></div>';
        if (empty(get_option(Schema::OPTION,[])['enabled'])) echo '<p>Ative os dados estruturados na identidade do site para publicar os produtos com o SEO Maxxing. Enquanto isso a loja usa seu próprio Schema.</p>';
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="sx_commerce">',esc_url(admin_url('admin-post.php')));
        wp_nonce_field('sx_commerce');
        foreach (['woo'=>'WooCommerce','edd'=>'Easy Digital Downloads','hidden'=>'Aplicar noindex e nofollow aos produtos ocultos do WooCommerce',
            'reviews'=>'Incluir notas e avaliações públicas','gallery'=>'Usar a galeria do produto em Schema, compartilhamento e sitemap',
            'collections'=>'Criar lista dos produtos de cada arquivo','product_base'=>'Remover base dos produtos WooCommerce',
            'category_base'=>'Remover base da categoria de produto','parents'=>'Retirar categorias ascendentes da URL da categoria de produto'] as $key=>$label) {
            if ($key==='product_base') echo '<h2>Links permanentes</h2><p>Confira os endereços antes de ativar. Em caso de conflito com uma página, o endereço da loja é preservado.</p>';
            $installed=match ($key) {'woo'=>function_exists('wc_get_product'),'edd'=>function_exists('edd_get_download'),default=>true};
            printf('<p><label><input type="checkbox" name="%s" value="1" %s> %s</label> %s</p>',$key,checked($o[$key],true,false),esc_html($label),$installed?'':'(plugin inativo)');
        }
        echo '<p><label>Taxonomia de marca <select name="brand"><option value="">Sem marca</option>';
        foreach (get_object_taxonomies('product','objects') as $taxonomy) {
            if (is_taxonomy_viewable($taxonomy)) printf('<option value="%s" %s>%s</option>',esc_attr($taxonomy->name),selected($taxonomy->name,$o['brand'],false),esc_html($taxonomy->label));
        }
        echo '</select></label></p>';
        submit_button('Salvar ajustes da loja');
        echo '</form></div>';
    }
}
