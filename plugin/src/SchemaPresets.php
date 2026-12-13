<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;
use WP_Post;

final class SchemaPresets
{
    public const LABELS = [
        'Article' => 'Artigo', 'BlogPosting' => 'Post do blog', 'NewsArticle' => 'Notícia',
        'Product' => 'Produto', 'Event' => 'Evento', 'Course' => 'Curso',
        'SoftwareApplication' => 'Aplicativo de software', 'VideoObject' => 'Vídeo', 'custom_graph' => 'Schema personalizado',
    ] + SpecializedSchemaPresets::LABELS;
    public const ARTICLES = ['Article', 'BlogPosting', 'NewsArticle'];
    private const AVAILABILITY = ['InStock' => 'Em estoque', 'OutOfStock' => 'Sem estoque',
        'PreOrder' => 'Pré-venda', 'BackOrder' => 'Sob encomenda', 'SoldOut' => 'Esgotado'];
    private const COMMON = [
        'name' => ['Nome', 'text', 'Em branco, usa o título do conteúdo.'],
        'description' => ['Descrição', 'textarea', 'Em branco, usa o resumo do conteúdo, quando disponível.'],
        'image' => ['Imagem', 'url', 'Em branco, usa a imagem destacada quando disponível.'],
    ];
    private const PRICE = [
        'price' => ['Preço', 'amount', 'Use ponto ou vírgula decimal, sem separador de milhares. Use 0 para uma oferta gratuita.'],
        'currency' => ['Moeda', 'currency', 'Informe o código de três letras, como BRL, quando houver preço.'],
    ];

    public static function fields(string $type): array
    {
        if ($type === 'custom_graph') {
            return ['json' => ['Grafo JSON-LD', 'textarea', 'Cole um objeto Schema.org, uma lista de nós ou um documento com @graph.']];
        }
        if (!isset(self::LABELS[$type])) {
            return [];
        }
        $extra = match ($type) {
            'Product' => [
                'sku' => ['SKU', 'text', 'Código do produto no seu catálogo.'],
                'brand' => ['Marca', 'text', 'Marca exibida na página do produto.'],
                'availability' => ['Disponibilidade', self::AVAILABILITY, 'A disponibilidade acompanha a oferta configurada.'],
            ] + self::PRICE,
            'Course' => self::PRICE,
            'SoftwareApplication' => [
                'applicationCategory' => ['Categoria do aplicativo', 'text', 'Categoria Schema.org do software, como BusinessApplication.'],
                'operatingSystem' => ['Sistema operacional', 'text', 'Plataformas em que o aplicativo funciona.'],
            ] + self::PRICE,
            'Event' => [
                'attendance' => ['Participação', ['Offline' => 'Presencial', 'Online' => 'Online', 'Mixed' => 'Híbrida'], 'Em branco, usa os locais informados.'],
                'startDate' => ['Data de início', 'date', 'Data local do evento.'],
                'startTime' => ['Hora de início', 'time', 'Horário local do site.'],
                'endTime' => ['Hora de término', 'time', 'Horário local do site.'],
                'endDate' => ['Data de término', 'date', 'Use a mesma data ou uma data posterior ao início.'],
                'venue' => ['Nome do local', 'text', 'Informe o local do evento presencial.'],
                'venueUrl' => ['Site do local', 'url', 'Página do espaço físico.'],
                'address' => ['Endereço', 'text', 'Rua e número do local.'],
                'addressLocality' => ['Cidade', 'text', 'Município do evento.'],
                'addressRegion' => ['Estado', 'text', 'Estado ou região.'],
                'postalCode' => ['CEP', 'text', 'Código postal.'],
                'addressCountry' => ['País', 'text', 'Exemplo: BR.'],
                'availability' => ['Disponibilidade', self::AVAILABILITY, 'Disponibilidade dos ingressos.'],
                'online' => ['Endereço do evento online', 'url', 'Informe o endereço público se houver participação online.'],
            ] + self::PRICE,
            'VideoObject' => [
                'uploadDate' => ['Data de publicação', 'date', 'Informe a data de publicação do vídeo. Em branco, usa a data do conteúdo.'],
                'contentUrl' => ['URL do arquivo de vídeo', 'url', 'Informe o endereço direto do vídeo, quando disponível.'],
                'embedUrl' => ['URL de incorporação', 'url', 'Informe o endereço do player incorporável.'],
                'duration' => ['Duração', 'duration', 'Use duração ISO 8601, como PT2M30S.'],
            ],
            default => SpecializedSchemaPresets::FIELDS[$type] ?? [],
        };
        return self::COMMON + $extra + SchemaPresetDetails::fields($type);
    }

    public static function sanitize(string $type, mixed $input, bool $enabled): array
    {
        $input = is_array($input) ? $input : [];
        if ($type === 'custom_graph') {
            $json = $input['json'] ?? '';
            if ($json === '' && !$enabled) {
                return [];
            }
            if (!is_string($json) || strlen($json) > LegacySchema::MAX_BYTES) {
                throw new InvalidArgumentException('O JSON-LD ultrapassou o limite do modelo.');
            }
            $decoded = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new InvalidArgumentException('O JSON-LD deve conter objetos Schema.org.');
            }
            return ['graph' => LegacySchema::graph($decoded)];
        }
        $values = [];
        foreach (self::fields($type) as $property => [$label, $format]) {
            $raw = $input[$property] ?? '';
            if (!is_string($raw)) {
                throw new InvalidArgumentException("Confira o campo $label.");
            }
            $value = trim($raw);
            if ($value === '') {
                continue;
            }
            if (in_array($property, ['step', 'recipeInstructions'], true) && strlen($value) > 5000) {
                throw new InvalidArgumentException('Reduza o tamanho das instruções.');
            }
            $clean = match (true) {
                is_array($format) => array_key_exists($value, $format) ? $value : '',
                $format === 'url' => Settings::url($value),
                $format === 'selectors' => SchemaPresetDetails::selectors($value),
                $format === 'gtin' => SchemaPresetDetails::gtin($value),
                $format === 'date' => self::date($value),
                $format === 'time' => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value) ? $value : '',
                $format === 'amount' => preg_match('/^\d{1,10}(?:[.,]\d{1,4})?$/D', $value) ? str_replace(',', '.', $value) : '',
                $format === 'currency' => preg_match('/^[A-Z]{3}$/D', strtoupper($value)) ? strtoupper($value) : '',
                $format === 'duration' => preg_match('/^PT(?=\d)(?:\d+H)?(?:\d+M)?(?:\d+(?:\.\d+)?S)?$/D', $value) ? $value : '',
                $format === 'integer' => preg_match('/^\d{1,9}$/D', $value) ? $value : '',
                $format === 'rating' => preg_match('/^(?:[0-4](?:[.,]\d{1,2})?|5(?:[.,]0{1,2})?)$/D', $value) ? str_replace(',', '.', $value) : '',
                $format === 'email' => is_email($value) ?: '',
                $format === 'latitude' => self::coordinate($value, 90),
                $format === 'longitude' => self::coordinate($value, 180),
                $format === 'textarea' => sanitize_textarea_field(wp_check_invalid_utf8(substr($value, 0, 5000), true)),
                default => sanitize_text_field(wp_check_invalid_utf8(substr($value, 0, 500), true)),
            };
            if ($clean === '') {
                throw new InvalidArgumentException("Confira o campo $label.");
            }
            $values[$property] = $clean;
        }
        if (isset($values['price']) !== isset($values['currency']) || (isset($values['availability']) && !isset($values['price']))) {
            throw new InvalidArgumentException('Preencha preço e moeda juntos para cadastrar uma oferta.');
        }
        if (isset($values['endDate']) && $values['endDate'] < ($values['startDate'] ?? '9999')) {
            throw new InvalidArgumentException('A data final deve ser igual ou posterior à data inicial.');
        }
        if ($type === 'Event') {
            foreach (['start', 'end'] as $part) {
                if (!isset($values[$part . 'Time'])) {
                    continue;
                }
                $stamp = ($values[$part . 'Date'] ?? '') . ' ' . $values[$part . 'Time'];
                $local = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $stamp, wp_timezone());
                if (!$local || $local->format('Y-m-d H:i') !== $stamp) {
                    throw new InvalidArgumentException('Confira data e horário no fuso do site.');
                }
            }
            if (isset($values['endDate'], $values['startTime']) && $values['startDate'] === $values['endDate']
                && $values['startTime'] > ($values['endTime'] ?? '00:00')) {
                throw new InvalidArgumentException('O término não pode ser anterior ao início do evento.');
            }
            $physical = isset($values['venue']);
            $virtual = isset($values['online']);
            $mode = $physical ? ($virtual ? 'Mixed' : 'Offline') : ($virtual ? 'Online' : '');
            if (isset($values['attendance']) && $values['attendance'] !== $mode) {
                throw new InvalidArgumentException('Confira os locais da modalidade selecionada. Eventos híbridos exigem local e URL.');
            }
            if ((!$physical && array_intersect_key($values, array_flip(['venueUrl', 'address', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'])))
                || (isset($values['performerUrl']) && !isset($values['performer']))) {
                throw new InvalidArgumentException('Informe o nome do local ou da atração para completar os dados.');
            }
        }
        if ($enabled && $type === 'Event' && (empty($values['startDate']) || (empty($values['venue']) && empty($values['online'])))) {
            throw new InvalidArgumentException('Informe a data inicial e um local físico ou online.');
        }
        if ($enabled && $type === 'VideoObject' && empty($values['contentUrl']) && empty($values['embedUrl'])) {
            throw new InvalidArgumentException('Informe a URL do arquivo de vídeo ou da incorporação.');
        }
        SpecializedSchemaPresets::validate($type, $values, $enabled);
        SchemaPresetDetails::validate($values);
        return $values;
    }

    private static function coordinate(string $value, int $limit): string
    {
        $value = str_replace(',', '.', $value);
        $coordinate = Schema::coordinate($value, $limit);
        return $coordinate === null ? '' : $value;
    }

    private static function date(string $value): string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) || str_starts_with($value, '0000-')) {
            return '';
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
        return $date && $date->format('Y-m-d') === $value ? $value : '';
    }

    public static function node(string $type, array $values, WP_Post $post, array $page, string $publisherId, int $id): array
    {
        return SchemaPresetDetails::enrich(self::baseNode($type, $values, $post, $page, $publisherId, $id), $values);
    }

    private static function baseNode(string $type, array $values, WP_Post $post, array $page, string $publisherId, int $id): array
    {
        $image = $values['image'] ?? (get_the_post_thumbnail_url($post, 'full') ?: '');
        $name = $values['name'] ?? $page['name'];
        $description = $values['description'] ?? trim(wp_strip_all_tags($post->post_excerpt));
        $node = ['@type' => $type, '@id' => $page['url'] . '#schema-' . $id, 'mainEntityOfPage' => ['@id' => $page['@id']]];
        if ($image !== '') {
            $node[$type === 'VideoObject' ? 'thumbnailUrl' : 'image'] = $image;
        }
        if ($description !== '') {
            $node['description'] = $description;
        }
        if (in_array($type, self::ARTICLES, true)) {
            $node['headline'] = $name;
            $node['datePublished'] = get_post_time(DATE_W3C, false, $post);
            $node['dateModified'] = get_post_modified_time(DATE_W3C, false, $post);
            $node['publisher'] = ['@id' => $publisherId];
            $author = get_userdata((int) $post->post_author);
            if ($author) {
                $node['author'] = ['@type' => 'Person', 'name' => $author->display_name];
            }
            return $node;
        }
        $node['name'] = $name;
        if (isset(SpecializedSchemaPresets::LABELS[$type])) {
            return SpecializedSchemaPresets::node($type, $node, $values, $post, $page);
        }
        if (isset($values['price'], $values['currency'])) {
            $node['offers'] = ['@type' => 'Offer', 'price' => (float) $values['price'], 'priceCurrency' => $values['currency'], 'url' => $page['url']];
            if (isset($values['availability'])) {
                $node['offers']['availability'] = 'https://schema.org/' . $values['availability'];
            }
        }
        switch ($type) {
            case 'Course':
                $node['provider'] = ['@id' => $publisherId];
                break;
            case 'Product':
                if (isset($values['brand'])) {
                    $node['brand'] = ['@type' => 'Brand', 'name' => $values['brand']];
                }
                $node += array_intersect_key($values, ['sku' => true]);
                break;
            case 'SoftwareApplication':
                $node += array_intersect_key($values, ['applicationCategory' => true, 'operatingSystem' => true]);
                break;
            case 'VideoObject':
                $node['uploadDate'] = $values['uploadDate'] ?? get_post_time(DATE_W3C, false, $post);
                $node += array_intersect_key($values, ['embedUrl' => true, 'contentUrl' => true, 'duration' => true]);
                break;
            case 'Event':
                foreach (['startDate', 'endDate'] as $key) {
                    if (!empty($values[$key])) {
                        $time = $values[$key === 'startDate' ? 'startTime' : 'endTime'] ?? '00:00';
                        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $values[$key] . ' ' . $time, wp_timezone());
                        $node[$key] = $date && $date->format('Y-m-d') === $values[$key]
                            ? $date->format(DATE_W3C) : $values[$key];
                    }
                }
                $node['organizer'] = ['@id' => $publisherId];
                $locations = [];
                if (isset($values['venue'])) {
                    $place = ['@type' => 'Place', 'name' => $values['venue']] + array_intersect_key($values, ['address' => true]);
                    if (isset($values['venueUrl'])) {
                        $place['url'] = $values['venueUrl'];
                    }
                    $postal = array_intersect_key($values, array_flip(['addressLocality', 'addressRegion', 'postalCode', 'addressCountry']));
                    if ($postal) {
                        $place['address'] = ['@type' => 'PostalAddress'] + $postal;
                        if (isset($values['address'])) {
                            $place['address']['streetAddress'] = $values['address'];
                        }
                    }
                    $locations[] = $place;
                }
                if (isset($values['online'])) {
                    $locations[] = ['@type' => 'VirtualLocation', 'url' => $values['online']];
                }
                if ($locations !== []) {
                    $mode = count($locations) === 2 ? 'Mixed' : (isset($values['online']) ? 'Online' : 'Offline');
                    $node['eventAttendanceMode'] = 'https://schema.org/' . $mode . 'EventAttendanceMode';
                    $node['location'] = count($locations) === 1 ? $locations[0] : $locations;
                }
                break;
        }
        return $node;
    }
}
