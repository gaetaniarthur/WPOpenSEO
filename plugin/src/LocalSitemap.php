<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class LocalSitemap
{
    public const SITEMAP = 'local-sitemap.xml';
    public const KML = 'locations.kml';

    public function __construct(private readonly Schema $schema, private readonly LocalLocations $locations)
    {
    }

    public function document(): array
    {
        $entity = $this->schema->entity();
        if (empty($entity['enabled'])) {
            return [];
        }
        if (LocalLocations::multiple($entity)) {
            $units = $this->locations->publicUnits();
            if (!$units) {
                return [];
            }
            $lastmod = max($this->locations->revision(), $entity['multiple_modified'] ?? '', ...array_column($units, 'lastmod'));
            $pages = [];
            foreach ($units as $id => $unit) {
                $pages[] = ['loc' => $unit['url'], 'lastmod' => max($unit['lastmod'], $entity['multiple_modified'] ?? '')];
                $units[$id]['address'] = implode(', ', $unit['address']);
            }
            return ['places' => $units, 'pages' => $pages, 'lastmod' => $lastmod];
        }
        $location = Schema::publicLocation($entity);
        if ($location) {
            $location['description'] = html_entity_decode(implode(' - ', array_filter([
                (string)get_option('blogname'), (string)get_option('blogdescription'),
            ], 'strlen')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $location ? ['places' => ['single' => $location], 'pages' => [], 'lastmod' => $entity['local_modified'] ?? ''] : [];
    }

    public function kml(array $places, string $method): never
    {
        status_header(200);
        nocache_headers();
        header('Content-Type: application/vnd.google-earth.kml+xml; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        if ($method === 'HEAD') {
            exit;
        }

        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<kml xmlns="http://www.opengis.net/kml/2.2" xmlns:atom="http://www.w3.org/2005/Atom"><Document>';
        foreach ($places as $id => $location) {
            echo $id === 'single' ? '<Placemark>' : '<Placemark id="location-' . $this->xmlText($id) . '">';
            printf('<name>%s</name><atom:link href="%s"/>', $this->xmlText($location['name']), $this->xmlText($location['url']));
            foreach (['address' => 'address', 'telephone' => 'phoneNumber', 'description' => 'description'] as $key => $tag) {
                if ($location[$key] !== '') {
                    printf('<%1$s>%2$s</%1$s>', $tag, $this->xmlText($location[$key]));
                }
            }
            if ($location['coordinates']) {
                $coordinates = $location['coordinates'];
                printf(
                    '<Point><coordinates>%s,%s</coordinates></Point>',
                    $this->decimal($coordinates['longitude']),
                    $this->decimal($coordinates['latitude']),
                );
            }
            echo '</Placemark>';
        }
        echo "</Document></kml>\n";
        exit;
    }

    private function xmlText(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
    }

    private function decimal(float $value): string
    {
        return rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
    }
}
