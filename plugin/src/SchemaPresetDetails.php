<?php

declare(strict_types=1);

namespace Csgs\Seo;

use InvalidArgumentException;

final class SchemaPresetDetails
{
    private const REVIEWS = ['Product', 'Book', 'Recipe', 'Course', 'Event', 'SoftwareApplication', 'Movie', 'Restaurant'];
    private const RATING = [
        'reviewAuthor' => ['Autor da avaliação', 'text', 'Nome da pessoa que avaliou o item.'],
        'reviewBody' => ['Texto da avaliação', 'textarea', 'Texto publicado junto ao item.'],
        'reviewScore' => ['Nota da avaliação', 'amount', 'Informe uma nota entre os limites da escala.'],
        'worstRating' => ['Nota mínima', 'amount', 'O padrão é 1.'],
        'bestRating' => ['Nota máxima', 'amount', 'O padrão é 5.'],
        'positiveNotes' => ['Pontos positivos', 'textarea', 'Um item por linha.'],
        'negativeNotes' => ['Pontos negativos', 'textarea', 'Um item por linha.'],
        'reviewLocation' => ['Exibição da avaliação', ['before' => 'Antes do conteúdo', 'after' => 'Depois do conteúdo',
            'both' => 'Antes e depois', 'shortcode' => 'Por shortcode ou bloco'], 'Use [csgs_seo_review id="ID"] com o ID do modelo para escolher a posição.'],
    ];

    public static function fields(string $type): array
    {
        $fields = match ($type) {
            'Article', 'NewsArticle', 'BlogPosting' => [
                'articleSection' => ['Seção editorial', 'text', 'Em branco, usa a taxonomia principal.'],
                'keywords' => ['Palavras-chave', 'text', 'Separe os termos por vírgula.'],
                'speakable' => ['Leitura em voz alta (Speakable)', ['enable' => 'Ativar', 'disable' => 'Desativar'], 'Opcional. Indique os trechos adequados para leitura em voz alta.'],
                'cssSelector' => ['Seletores CSS', 'selectors', 'Um por linha, por exemplo .resumo ou #introducao p.'],
            ],
            'Product' => [
                'category' => ['Categoria', 'text', 'Categoria comercial do item.'],
                'gtin' => ['GTIN', 'gtin', 'Use 8, 12, 13 ou 14 dígitos, incluindo o dígito verificador.'],
                'mpn' => ['MPN', 'text', 'Referência do fabricante.'],
                'manufacturer' => ['Fabricante', 'text', 'Organização responsável pela fabricação.'],
            ],
            'Course' => [
                'providerType' => ['Tipo de responsável', ['Organization' => 'Organização', 'Person' => 'Pessoa'], 'Quem oferece o curso.'],
                'providerName' => ['Instituição ou responsável', 'text', 'Em branco, usa o publicador do site.'],
                'providerUrl' => ['Site da instituição', 'url', 'URL oficial da instituição.'],
                'courseMode' => ['Modalidade', ['Online' => 'Online', 'Onsite' => 'Presencial', 'Blended' => 'Híbrida'], 'Forma de participação.'],
                'courseWorkload' => ['Carga horária', 'duration', 'Duração ISO 8601, como PT40H.'],
                'scheduleDuration' => ['Duração de cada aula', 'duration', 'Duração ISO 8601, como PT1H.'],
                'scheduleStart' => ['Início da agenda', 'date', 'Primeira aula.'],
                'scheduleEnd' => ['Fim da agenda', 'date', 'Última aula.'],
                'offerCategory' => ['Categoria da oferta', ['Free' => 'Gratuito', 'Paid' => 'Pago', 'Partially Free' => 'Parcialmente gratuito', 'Subscription' => 'Assinatura'], 'Selecione o modelo de acesso.'],
                'repeatCount' => ['Número de aulas', 'integer', 'Quantidade de encontros.'],
                'repeatFrequency' => ['Frequência', 'text', 'Exemplo: Weekly.'],
            ],
            'Event' => [
                'eventType' => ['Tipo de evento', [
                    'Event' => 'Evento', 'BusinessEvent' => 'Negócios', 'ChildrensEvent' => 'Infantil',
                    'ComedyEvent' => 'Comédia', 'DanceEvent' => 'Dança', 'DeliveryEvent' => 'Entrega',
                    'EducationEvent' => 'Educação', 'ExhibitionEvent' => 'Exposição', 'Festival' => 'Festival',
                    'FoodEvent' => 'Gastronomia', 'LiteraryEvent' => 'Literatura', 'MusicEvent' => 'Música',
                    'PublicationEvent' => 'Publicação', 'SaleEvent' => 'Vendas', 'ScreeningEvent' => 'Exibição',
                    'SocialEvent' => 'Social', 'SportsEvent' => 'Esporte', 'TheaterEvent' => 'Teatro',
                    'VisualArtsEvent' => 'Artes visuais',
                ], 'Classificação do evento.'],
                'eventStatus' => ['Situação', ['EventScheduled' => 'Confirmado', 'EventCancelled' => 'Cancelado',
                    'EventPostponed' => 'Adiado', 'EventRescheduled' => 'Remarcado', 'EventMovedOnline' => 'Transferido para a internet'], 'Situação atual do evento.'],
                'performerUrl' => ['Site ou perfil da atração', 'url', 'Página oficial de quem se apresenta.'],
                'performer' => ['Participante ou atração', 'text', 'Nome de quem se apresenta.'],
                'performerType' => ['Tipo de atração', ['Person' => 'Pessoa', 'Organization' => 'Organização', 'PerformingGroup' => 'Grupo'], 'Selecione conforme a atração.'],
            ],
            'VideoObject' => [
                'width' => ['Largura', 'integer', 'Em pixels.'],
                'height' => ['Altura', 'integer', 'Em pixels.'],
                'isFamilyFriendly' => ['Adequado para a família', ['yes' => 'Sim', 'no' => 'Não'], 'Classificação do vídeo.'],
                'clips' => ['Capítulos', 'textarea', 'Um por linha. Use nome | início em segundos | fim em segundos | URL.'],
            ],
            'JobPosting' => [
                'unpublish' => ['Ao vencer a vaga', ['off' => 'Manter a publicação', 'on' => 'Mover para rascunho'],
                    'Opcional. Ao fim do último dia, o WP-Cron move para rascunho apenas os conteúdos escolhidos explicitamente em Incluir.'],
                'identifier' => ['Código da vaga', 'text', 'Identificador da vaga na empresa.'],
                'credentialCategory' => ['Formação exigida', 'text', 'Credencial acadêmica necessária.'],
                'monthsOfExperience' => ['Experiência em meses', 'integer', 'Mínimo exigido para a vaga.'],
                'experienceInPlaceOfEducation' => ['Experiência substitui formação', ['yes' => 'Sim', 'no' => 'Não'], 'Critério da vaga.'],
            ],
            'HowTo' => [
                'stepMedia' => ['Links das etapas', 'textarea', 'Uma linha por etapa com mídia. Use número | URL da etapa | URL da imagem.'],
                'material' => ['Materiais adicionais', 'textarea', 'Um por linha.'],
                'cost' => ['Custo estimado', 'amount', 'Use o valor total dos materiais.'],
                'costCurrency' => ['Moeda do custo', 'currency', 'Use um código como BRL.'],
            ],
            'LocalBusiness' => [
                'alternateName' => ['Nome alternativo', 'text', 'Nome fantasia.'],
                'additionalType' => ['Tipo adicional', 'url', 'URL que descreve a especialidade da empresa.'],
                'logo' => ['Logotipo', 'url', 'URL pública da imagem.'],
                'faxNumber' => ['Fax', 'text', 'Número de fax público.'],
                'currenciesAccepted' => ['Moedas aceitas', 'text', 'Por exemplo BRL, USD.'],
                'vatID' => ['Registro de IVA', 'text', 'Inscrição de imposto sobre valor agregado.'],
                'duns' => ['DUNS', 'text', 'Identificação Dun & Bradstreet.'],
                'globalLocationNumber' => ['GLN', 'text', 'Número global de localização.'],
                'iso6523Code' => ['ISO 6523', 'text', 'Identificação da organização.'],
                'leiCode' => ['LEI', 'text', 'Identificador de entidade jurídica.'],
                'naics' => ['NAICS', 'text', 'Código da atividade econômica.'],
                'areaServed' => ['Área atendida', 'text', 'Região onde a empresa atua.'],
            ],
            'Dataset', 'Person', 'Book', 'Movie', 'PodcastEpisode', 'Music', 'Restaurant' => [
                'alternateName' => ['Nome alternativo', 'text', 'Outro nome público da entidade.'],
            ],
            default => [],
        };
        if (in_array($type, ['Restaurant', 'LocalBusiness'], true)) {
            $fields['hours'] = ['Horários por dia', 'textarea', 'Um período por linha. Use Monday,Tuesday | 09:00 | 17:00 ou 24/7 para todos os dias.'];
        }
        if (in_array($type, ['Recipe', 'HowTo'], true)) {
            $fields += [
                'videoName' => ['Título do vídeo', 'text', 'Vídeo das instruções.'],
                'videoUrl' => ['Vídeo', 'url', 'URL de incorporação.'],
                'videoThumbnail' => ['Miniatura do vídeo', 'url', 'URL da imagem de capa.'],
                'videoUploadDate' => ['Publicação do vídeo', 'date', 'Data de envio.'],
                'videoDuration' => ['Duração do vídeo', 'duration', 'Duração ISO 8601.'],
            ];
        }
        if (in_array($type, ['Product', 'Event', 'Course', 'SoftwareApplication'], true)) {
            $fields += [
                'offerUrl' => ['URL da oferta', 'url', 'Página onde a oferta está disponível.'],
                'validFrom' => ['Início da oferta', 'date', 'Primeiro dia da oferta.'],
                'priceValidUntil' => ['Validade do preço', 'date', 'Último dia do preço informado.'],
                'inventoryLevel' => ['Estoque disponível', 'integer', 'Unidades disponíveis, inclusive zero.'],
            ];
        }
        return $fields + (in_array($type, self::REVIEWS, true) ? self::RATING : []);
    }

    public static function gtin(string $value): string
    {
        if (!preg_match('/^(?:\d{8}|\d{12,14})$/D', $value)) {
            return '';
        }
        $sum = 0;
        foreach (str_split(strrev($value)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }
        return $sum % 10 === 0 ? $value : '';
    }

    public static function selectors(string $value): string
    {
        $lines = self::lines($value);
        foreach ($lines as $line) {
            if (strlen($line) > 300 || preg_match('/[{}<;\x00-\x1f]|^[>+~]|[>+~,]$/', $line)
                || substr_count($line, '[') !== substr_count($line, ']') || substr_count($line, '(') !== substr_count($line, ')')) {
                throw new InvalidArgumentException('Confira os seletores CSS de leitura em voz alta.');
            }
        }
        return implode("\n", $lines);
    }

    private static function lines(string $raw): array
    {
        $lines = array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', $raw)), 'strlen')));
        if (count($lines) > 50) {
            throw new InvalidArgumentException('Use até 50 linhas por lista.');
        }
        return $lines;
    }

    public static function itemUrl(string $value): string
    {
        [$base, $fragment] = array_pad(explode('#', $value, 2), 2, '');
        $url = Settings::url($base);
        if (!$url || strlen($value) > 2048 || preg_match('/[\s<>"|]/u', $fragment)) {
            return '';
        }
        return $fragment === '' ? $url : esc_url_raw($url . '#' . $fragment, ['https', 'http']);
    }

    private static function stepMedia(array $v): array
    {
        $count = count(SpecializedSchemaPresets::steps($v['step'] ?? ''));
        $media = [];
        foreach (array_filter(array_map('trim', preg_split('/\R/u', $v['stepMedia'])), 'strlen') as $line) {
            $parts = array_map('trim', explode('|', $line));
            $index = (int) $parts[0] - 1;
            if (count($parts) !== 3 || !ctype_digit($parts[0]) || $index < 0 || $index >= $count || isset($media[$index])) {
                throw new InvalidArgumentException('Confira o número de cada etapa com mídia.');
            }
            foreach (['url' => $parts[1], 'image' => $parts[2]] as $key => $value) {
                if ($value !== '') {
                    $media[$index][$key] = self::itemUrl($value);
                    if (!$media[$index][$key]) {
                        throw new InvalidArgumentException('Confira a URL da etapa ou da imagem.');
                    }
                }
            }
        }
        return $media;
    }

    public static function validate(array $v): void
    {
        if (isset($v['stepMedia'])) {
            self::stepMedia($v);
        }
        foreach (['material', 'positiveNotes', 'negativeNotes'] as $field) {
            if (isset($v[$field])) {
                self::lines($v[$field]);
            }
        }
        if (($v['speakable'] ?? '') === 'enable' && empty($v['cssSelector'])) {
            throw new InvalidArgumentException('Informe ao menos um seletor CSS para Speakable.');
        }
        if (isset($v['scheduleStart'], $v['scheduleEnd']) && $v['scheduleEnd'] < $v['scheduleStart']) {
            throw new InvalidArgumentException('O fim da agenda não pode ser anterior ao início.');
        }
        if (($v['offerCategory'] ?? '') === 'Free' && (float) ($v['price'] ?? 0) > 0) {
            throw new InvalidArgumentException('Uma oferta gratuita não pode ter preço positivo.');
        }
        if (isset($v['cost']) !== isset($v['costCurrency']) || ((isset($v['providerUrl']) || ($v['providerType'] ?? '') === 'Person') && !isset($v['providerName']))
            || isset($v['repeatCount']) !== isset($v['repeatFrequency']) || ($v['repeatCount'] ?? '1') === '0') {
            throw new InvalidArgumentException('Confira custo e moeda, instituição e frequência das aulas.');
        }
        if ((!isset($v['price']) && array_intersect_key($v, array_flip(['validFrom', 'priceValidUntil', 'inventoryLevel', 'offerUrl'])))
            || (isset($v['validFrom'], $v['priceValidUntil']) && $v['validFrom'] > $v['priceValidUntil'])) {
            throw new InvalidArgumentException('Confira o preço e o período da oferta.');
        }
        // Choosing where a review would appear does not create a review.
        if (array_intersect_key($v, array_diff_key(self::RATING, ['reviewLocation' => true]))) {
            $min = (float) ($v['worstRating'] ?? 1);
            $max = (float) ($v['bestRating'] ?? 5);
            if (!isset($v['reviewAuthor'], $v['reviewScore']) || $min >= $max || (float) $v['reviewScore'] < $min || (float) $v['reviewScore'] > $max) {
                throw new InvalidArgumentException('Informe autor e nota da avaliação dentro da escala.');
            }
        }
        if (isset($v['hours'])) {
            self::hours($v['hours']);
        }
        if (array_intersect_key($v, array_flip(['videoName', 'videoUrl', 'videoThumbnail', 'videoUploadDate', 'videoDuration']))
            && !isset($v['videoName'], $v['videoUrl'])) {
            throw new InvalidArgumentException('Informe o nome do vídeo e o endereço de incorporação.');
        }
        if (isset($v['clips'])) {
            self::clips($v['clips']);
        }
    }

    private static function hours(string $raw): array
    {
        $week = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $periods = [];
        foreach (self::lines($raw) as $line) {
            [$days, $opens, $closes] = $line === '24/7' ? [implode(',', $week), '00:00', '23:59']
                : array_pad(array_map('trim', explode('|', $line, 3)), 3, '');
            $days = array_values(array_unique(array_map('trim', explode(',', $days))));
            $time = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';
            if (array_diff($days, $week) || !preg_match($time, $opens) || !preg_match($time, $closes)) {
                throw new InvalidArgumentException('Confira os dias da semana e os horários de funcionamento.');
            }
            $periods[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $days, 'opens' => $opens, 'closes' => $closes];
        }
        return $periods;
    }

    private static function clips(string $raw): array
    {
        $clips = [];
        foreach (self::lines($raw) as $line) {
            [$name, $start, $end, $url] = array_pad(array_map('trim', explode('|', $line, 4)), 4, '');
            if ($name === '' || !ctype_digit($start) || !ctype_digit($end) || (int) $start >= (int) $end || !Settings::url($url)) {
                throw new InvalidArgumentException('Confira nome, intervalo e URL de cada capítulo.');
            }
            $clips[] = ['@type' => 'Clip', 'name' => $name, 'startOffset' => (int) $start, 'endOffset' => (int) $end, 'url' => Settings::url($url)];
        }
        return $clips;
    }

    public static function enrich(array $node, array $v): array
    {
        $node += array_intersect_key($v, array_flip(['alternateName', 'articleSection', 'keywords', 'category', 'mpn',
            'additionalType', 'logo', 'faxNumber', 'currenciesAccepted', 'vatID', 'duns', 'globalLocationNumber',
            'iso6523Code', 'leiCode', 'naics', 'areaServed']));
        if (isset($v['hours'])) {
            $node['openingHoursSpecification'] = self::hours($v['hours']);
        }
        if (isset($v['videoName'], $v['videoUrl'])) {
            $node['video'] = array_filter(['@type' => 'VideoObject', 'name' => $v['videoName'], 'embedUrl' => $v['videoUrl'],
                'thumbnailUrl' => $v['videoThumbnail'] ?? '', 'uploadDate' => $v['videoUploadDate'] ?? '', 'duration' => $v['videoDuration'] ?? '']);
        }
        if (($v['speakable'] ?? '') === 'enable') {
            $node['speakable'] = ['@type' => 'SpeakableSpecification', 'cssSelector' => self::lines($v['cssSelector'])];
        }
        if (isset($v['reviewScore'])) {
            $review = ['@type' => 'Review', 'author' => ['@type' => 'Person', 'name' => $v['reviewAuthor']],
                'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (float) $v['reviewScore'],
                    'bestRating' => (float) ($v['bestRating'] ?? 5), 'worstRating' => (float) ($v['worstRating'] ?? 1)]];
            foreach (['positiveNotes', 'negativeNotes'] as $key) {
                if (isset($v[$key])) {
                    $items = [];
                    foreach (self::lines($v[$key]) as $line) {
                        $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => $line];
                    }
                    $review[$key] = ['@type' => 'ItemList', 'itemListElement' => $items];
                }
            }
            $node['review'] = $review + array_intersect_key($v, ['reviewBody' => true]);
        }
        if (isset($v['gtin'])) {
            $node['gtin' . strlen($v['gtin'])] = $v['gtin'];
        }
        if (isset($v['manufacturer'])) {
            $node['manufacturer'] = ['@type' => 'Organization', 'name' => $v['manufacturer']];
        }
        if (isset($node['offers'])) {
            $node['offers'] += array_intersect_key($v, ['validFrom' => true, 'priceValidUntil' => true]);
            if (isset($v['offerUrl'])) {
                $node['offers']['url'] = $v['offerUrl'];
            }
            if (isset($v['inventoryLevel'])) {
                $node['offers']['inventoryLevel'] = ['@type' => 'QuantitativeValue', 'value' => (int) $v['inventoryLevel']];
            }
        }
        if (isset($v['offerCategory'])) {
            $node['offers'] ??= ['@type' => 'Offer'];
            $node['offers']['category'] = $v['offerCategory'];
        }
        if (isset($v['providerName'])) {
            $node['provider'] = array_filter(['@type' => $v['providerType'] ?? 'Organization', 'name' => $v['providerName'], 'url' => $v['providerUrl'] ?? '']);
            if (isset($v['providerUrl'])) {
                $node['provider']['sameAs'] = $v['providerUrl'];
            }
        }
        $instance = array_intersect_key($v, ['courseMode' => true, 'courseWorkload' => true]);
        if (isset($v['repeatCount'])) {
            $instance['courseSchedule'] = ['@type' => 'Schedule', 'repeatCount' => (int) $v['repeatCount'], 'repeatFrequency' => $v['repeatFrequency']];
        }
        foreach (['scheduleDuration' => 'duration', 'scheduleStart' => 'startDate', 'scheduleEnd' => 'endDate'] as $key => $field) {
            if (isset($v[$key])) {
                $instance['courseSchedule'] ??= ['@type' => 'Schedule'];
                $instance['courseSchedule'][$field] = $v[$key];
            }
        }
        if ($instance) {
            $node['hasCourseInstance'] = ['@type' => 'CourseInstance'] + $instance;
        }
        if (isset($v['eventType'])) {
            $node['@type'] = $v['eventType'];
        }
        if (isset($v['eventStatus'])) {
            $node['eventStatus'] = 'https://schema.org/' . $v['eventStatus'];
        }
        if (isset($v['performer'])) {
            $node['performer'] = ['@type' => $v['performerType'] ?? 'Person', 'name' => $v['performer']];
            if (isset($v['performerUrl'])) {
                $node['performer']['sameAs'] = $v['performerUrl'];
            }
        }
        foreach (['width', 'height'] as $dimension) {
            if (isset($v[$dimension])) {
                $node[$dimension] = (int) $v[$dimension];
            }
        }
        if (isset($v['clips'])) {
            $node['hasPart'] = self::clips($v['clips']);
        }
        foreach (['isFamilyFriendly', 'experienceInPlaceOfEducation'] as $key) {
            if (isset($v[$key])) {
                $node[$key] = $v[$key] === 'yes';
            }
        }
        if (isset($v['credentialCategory'])) {
            $node['educationRequirements'] = ['@type' => 'EducationalOccupationalCredential', 'credentialCategory' => $v['credentialCategory']];
        }
        if (isset($v['monthsOfExperience'])) {
            $node['experienceRequirements'] = ['@type' => 'OccupationalExperienceRequirements', 'monthsOfExperience' => (int) $v['monthsOfExperience']];
        }
        if (isset($v['identifier']) && $node['@type'] === 'JobPosting') {
            $node['identifier'] = ['@type' => 'PropertyValue', 'name' => $v['hiringOrganization'] ?? '', 'value' => $v['identifier']];
        }
        if (isset($v['cost'])) {
            $node['estimatedCost'] = ['@type' => 'MonetaryAmount', 'value' => (float) $v['cost'], 'currency' => $v['costCurrency']];
        }
        if (isset($v['stepMedia'])) {
            foreach (self::stepMedia($v) as $index => $media) {
                $node['step'][$index] += $media;
            }
        }
        if (isset($v['material'])) {
            $node['material'] = self::lines($v['material']);
        }
        return $node;
    }
}
