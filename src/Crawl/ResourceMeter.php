<?php

namespace App\Crawl;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Télécharge en parallèle les ressources des pages d'un lot, puis les polices et feuilles importées
// que déclarent leurs CSS.
final class ResourceMeter
{
    private const CACHE_TTL = 3600;

    public function __construct(
        private readonly HttpClientInterface $siteClient,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @param array<string, ResourceType> $resources adresse → type attendu
     *
     * @return array<string, ResourceMeasure> les ressources mesurées avant $deadline (microtime)
     */
    public function measure(array $resources, float $deadline): array
    {
        $measures = [];
        // Deux vagues : les ressources des pages, puis celles que déclarent leurs feuilles de style.
        for ($wave = 0; $wave < 2 && [] !== $resources; ++$wave) {
            $measures += $this->measureWave($resources, $deadline);

            $children = [];
            foreach ($measures as $measure) {
                $children += $measure->children;
            }
            $resources = array_diff_key($children, $measures);
        }

        return $measures;
    }

    /**
     * @param array<string, ResourceType> $resources
     *
     * @return array<string, ResourceMeasure>
     */
    private function measureWave(array $resources, float $deadline): array
    {
        $measures = [];
        $keys = array_map(self::cacheKey(...), array_keys($resources));
        foreach ($this->cache->getItems($keys) as $item) {
            $measure = $item->get();
            if ($item->isHit() && $measure instanceof ResourceMeasure) {
                $measures[$measure->url] = $measure;
            }
        }

        $responses = [];
        foreach (array_diff_key($resources, $measures) as $url => $type) {
            try {
                $responses[] = $this->siteClient->request('GET', $url, [
                    'max_redirects' => 3,
                    // Comme Chrome : un serveur qui choisit le format selon l'en-tête Accept sert alors AVIF ou WebP.
                    'headers' => ResourceType::Image === $type ? ['Accept' => 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8'] : [],
                    // Seul le texte des feuilles de style est lu (polices, @import).
                    'buffer' => ResourceType::Css === $type,
                    'user_data' => [$url, $type],
                ]);
            } catch (TransportExceptionInterface) {
                $measures[$url] = new ResourceMeasure($url, $type, 0, 0, 0);
            }
        }

        $pending = [];
        $received = [];
        foreach ($responses as $response) {
            $pending[spl_object_id($response)] = $response;
            $received[spl_object_id($response)] = 0;
        }
        foreach ($this->siteClient->stream($responses, 1.0) as $response => $chunk) {
            if (microtime(true) > $deadline) {
                break;
            }
            [$url, $type] = $response->getInfo('user_data');
            try {
                if ($chunk->isTimeout()) {
                    continue;
                }
                if ($chunk->isFirst()) {
                    // Code lu ici : une 404 est une mesure, pas une exception.
                    $response->getStatusCode();
                }
                $received[spl_object_id($response)] += \strlen($chunk->getContent());
                if (!$chunk->isLast()) {
                    continue;
                }
                $measure = $this->measureOf($response, $url, $type, $received[spl_object_id($response)]);
            } catch (TransportExceptionInterface) {
                $measure = new ResourceMeasure($url, $type, 0, 0, 0);
            }
            unset($pending[spl_object_id($response)]);
            $measures[$url] = $measure;
            $this->save($measure);
        }
        // Les ressources encore en route à l'échéance restent non mesurées.
        foreach ($pending as $response) {
            $response->cancel();
        }

        return $measures;
    }

    private function measureOf(ResponseInterface $response, string $url, ResourceType $expected, int $received): ResourceMeasure
    {
        $status = $response->getStatusCode();
        $headers = $response->getHeaders(false);
        $type = $status < 400 ? ResourceType::fromContentType($headers['content-type'][0] ?? null, $expected) : $expected;
        $info = $response->getInfo();
        [$children, $fontFaces] = ResourceType::Css === $type && $status < 400
            ? self::cssChildren($response->getContent(false), (string) ($info['url'] ?? $url))
            : [[], []];

        return new ResourceMeasure(
            $url,
            $type,
            self::transferred($info, $received),
            self::milliseconds($info),
            $status,
            $children,
            strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0])) ?: null,
            ResourceMeasure::cacheTtl($headers),
            $fontFaces,
        );
    }

    // Feuilles importées et polices d'une feuille de style. Une police par @font-face : sa première source, car
    // le navigateur prend le premier format qu'il sait lire (woff2 aujourd'hui), avec son unicode-range quand
    // elle en a un. Les images de fond ne sont pas comptées : seules celles des sélecteurs utilisés sont chargées.
    /** @return array{array<string, ResourceType>, list<array{url: string, key: string, ranges: list<array{int, int}>}>} */
    private static function cssChildren(string $css, string $base): array
    {
        $children = [];
        preg_match_all('/@import\s+(?:url\(\s*)?["\']?([^"\')\s;]+)/i', $css, $imports);
        foreach ($imports[1] as $href) {
            $url = Url::resolve($base, $href);
            if (null !== $url) {
                $children[$url] = ResourceType::Css;
            }
        }

        $fontFaces = [];
        preg_match_all('/@font-face\s*\{([^}]*)\}/i', $css, $faces);
        foreach ($faces[1] as $face) {
            $url = preg_match('/src\s*:[^;]*?url\(\s*["\']?([^"\')]+)["\']?\s*\)/i', $face, $src) ? Url::resolve($base, $src[1]) : null;
            if (null === $url) {
                continue;
            }
            $children[$url] ??= ResourceType::Font;
            $fontFaces[] = [
                'url' => $url,
                // Une même police : famille, graisse, style et largeur identiques.
                'key' => implode('|', array_map(
                    static fn (string $descriptor): string => preg_match('/(?:^|;)\s*'.$descriptor.'\s*:\s*([^;]+)/i', $face, $value) ? strtolower(trim($value[1], " \t\n\r'\"")) : '',
                    ['font-family', 'font-weight', 'font-style', 'font-stretch'],
                )),
                'ranges' => preg_match('/unicode-range\s*:\s*([^;]+)/i', $face, $range) ? self::unicodeRanges($range[1]) : [],
            ];
        }

        return [$children, $fontFaces];
    }

    // « U+0000-00FF, U+0131, U+04?? » : liste de plages [début, fin] de points de code.
    /** @return list<array{int, int}> */
    public static function unicodeRanges(string $value): array
    {
        $ranges = [];
        foreach (explode(',', $value) as $part) {
            if (!preg_match('/^\s*U\+([0-9A-F?]{1,6})(?:-([0-9A-F]{1,6}))?\s*$/i', $part, $match)) {
                continue;
            }
            $end = $match[2] ?? '';
            $ranges[] = [
                (int) hexdec(str_replace('?', '0', $match[1])),
                (int) hexdec('' !== $end ? $end : str_replace('?', 'F', $match[1])),
            ];
        }

        return $ranges;
    }

    // Toutes les ressources partent en même temps : sans retirer la file d'attente des connexions (6 par serveur)
    // et leur ouverture, que le navigateur fait une fois pour toutes, les dernières paraîtraient lentes.
    /** @param array<string, mixed> $info */
    public static function milliseconds(array $info): int
    {
        $total = (float) ($info['total_time'] ?? 0);
        $queued = (float) ($info['pretransfer_time'] ?? 0);

        return (int) round(max(0.0, $total - $queued) * 1000);
    }

    // curl compte les octets reçus avant décompression ; sans curl, on compte ceux du contenu.
    /** @param array<string, mixed> $info */
    public static function transferred(array $info, int $received): int
    {
        return isset($info['size_download']) ? (int) $info['size_download'] : $received;
    }

    private function save(ResourceMeasure $measure): void
    {
        // Une panne passagère ne doit pas être gardée une heure.
        if (0 === $measure->status) {
            return;
        }
        $item = $this->cache->getItem(self::cacheKey($measure->url));
        $this->cache->save($item->set($measure)->expiresAfter(self::CACHE_TTL));
    }

    private static function cacheKey(string $url): string
    {
        // Le numéro change avec la forme de ResourceMeasure : les mesures en cache d'une version précédente sont ignorées.
        return 'resource.v4.'.hash('xxh128', $url);
    }
}
