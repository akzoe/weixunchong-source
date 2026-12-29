<?php

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../Config.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';
require_once __DIR__ . '/../InputSafety/RasterImageSource.php';
require_once __DIR__ . '/../Logging/Logger.php';

class PublicPoster
{
    /** @var callable|null */
    private $rowLoader;

    /** @var callable */
    private $photoReader;

    public function __construct(?callable $rowLoader = null, ?callable $photoReader = null)
    {
        $this->rowLoader = $rowLoader;
        $this->photoReader = $photoReader ?? static function (string $url): array {
            return (new RasterImageSource())->read($url);
        };
    }

    public function load(string $orderNumber): ?array
    {
        if (!$this->isPublicOrderNumber($orderNumber)) {
            return null;
        }

        $row = $this->loadRow($orderNumber);
        return $row === null ? null : $this->prepareData($row);
    }

    /** A version fingerprint identifies photographs; live historic eligibility authorizes every read. */
    public function loadPhoto(string $orderNumber, int $index, string $version): array
    {
        if (!$this->isPublicOrderNumber($orderNumber) || $index < 0 || $index > 999
            || preg_match('/^[a-f0-9]{64}$/', $version) !== 1) {
            return ['kind' => 'not_found'];
        }
        try {
            $row = $this->loadRow($orderNumber, true);
            if ($row === null) { return ['kind' => 'not_found']; }
            $sources = $this->parsePhotos((string) ($row['pay_photos'] ?? ''));
            if (!isset($sources[$index]) || !hash_equals($this->photoVersion($sources), $version)) {
                return ['kind' => 'not_found'];
            }
            $photo = call_user_func($this->photoReader, $sources[$index]);
            if (!is_array($photo) || !isset($photo['content'], $photo['content_type'])
                || !is_string($photo['content']) || $photo['content'] === ''
                || strlen($photo['content']) > RasterImageSource::MAX_BYTES
                || !in_array($photo['content_type'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'], true)) {
                throw new RuntimeException('Historic photo read unavailable');
            }
            // A close, erasure, replacement or managed delivery created during I/O revokes this response.
            $current = $this->loadRow($orderNumber, true);
            if ($current === null || !hash_equals($version, $this->photoVersion($this->parsePhotos((string) ($current['pay_photos'] ?? ''))))) {
                return ['kind' => 'not_found'];
            }
            return ['kind' => 'photo', 'content' => $photo['content'], 'content_type' => $photo['content_type']];
        } catch (Throwable $error) {
            Logger::channel('default')->warning('[PublicPoster] Historic photo read unavailable');
            return ['kind' => 'unavailable'];
        }
    }

    private function photoVersion(array $sources): string
    {
        return hash('sha256', (string) json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function loadRow(string $orderNumber, bool $photosOnly = false): ?array
    {
        if ($this->rowLoader !== null) {
            $row = ($this->rowLoader)($orderNumber);
            return is_array($row) ? $row : null;
        }

        $columns = $photosOnly ? 'pay_photos' :
            'order_number, pay_species, pay_petname, pay_pettype, pay_petsex, pay_petsize,
                    pay_furcolor, pay_losttime, pay_lostarea, pay_lostlocation, pay_number,
                    pay_content, pay_photos, ai_polished_text';
        $row = Database::getInstance()->getRowStrict(
            "SELECT {$columns}
               FROM wx_submitted_info
              WHERE order_number = ?
                AND trade_state = 'SUCCESS'
                AND order_state = 'USING'
                AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d
                    WHERE d.out_trade_no = wx_submitted_info.order_number COLLATE utf8mb4_unicode_ci)
              LIMIT 1",
            [$orderNumber]
        );

        return $row ?: null;
    }

    private function isPublicOrderNumber(string $orderNumber): bool
    {
        // Ten-digit historic locators never become valid identifiers for the current purchase chain.
        return (InputFilter::validateOrderNumber($orderNumber) || preg_match('/^[0-9]{10}$/', $orderNumber) === 1)
            && !preg_match('/^(RF|RP)/i', $orderNumber);
    }

    private function prepareData(array $row): array
    {
        $species = ($row['pay_species'] === 'CAT') ? '猫咪'
                 : (($row['pay_species'] === 'DOG') ? '狗狗' : '宠物');
        $district = $this->extractDistrict((string) ($row['pay_lostarea'] ?? ''));
        $petName = trim((string) ($row['pay_petname'] ?? '')) ?: '爱宠';
        $shareTitle = "急寻{$district}走失{$species} · {$petName}";

        $description = trim((string) ($row['ai_polished_text'] ?? ''));
        if ($description === '') {
            $description = trim((string) ($row['pay_content'] ?? ''));
        }
        if ($description === '') {
            $description = "{$petName}于{$row['pay_losttime']}在" . View::lostAreaDisplay((string) ($row['pay_lostarea'] ?? '')) . "{$row['pay_lostlocation']}走失，恳请帮忙留意。";
        }

        $shareDesc = mb_substr(preg_replace('/\s+/u', ' ', $description), 0, 100);
        $sources = $this->parsePhotos((string) ($row['pay_photos'] ?? ''));
        $version = $this->photoVersion($sources);
        $photos = [];
        foreach ($sources as $index => $source) {
            $photos[] = '/app/poster/page/' . rawurlencode((string) $row['order_number']) . '?photo=' . $index . '&v=' . $version;
        }
        $primaryPhoto = $photos[0] ?? '';

        $lostTimestamp = strtotime((string) ($row['pay_losttime'] ?? ''));
        $lostDays = ($lostTimestamp > 0) ? max(0, (int) floor((time() - $lostTimestamp) / 86400)) : 0;

        return [
            'orderNumber' => (string) $row['order_number'],
            'species' => $species,
            'speciesEn' => (string) ($row['pay_species'] ?? ''),
            'petName' => $petName,
            'petType' => trim((string) ($row['pay_pettype'] ?? '')),
            'petSex' => trim((string) ($row['pay_petsex'] ?? '')),
            'petSize' => trim((string) ($row['pay_petsize'] ?? '')),
            'furColor' => trim((string) ($row['pay_furcolor'] ?? '')),
            'lostTime' => trim((string) ($row['pay_losttime'] ?? '')),
            'lostArea' => View::lostAreaDisplay(trim((string) ($row['pay_lostarea'] ?? ''))),
            'lostLocation' => trim((string) ($row['pay_lostlocation'] ?? '')),
            'contactPhone' => $this->sanitizePhone((string) ($row['pay_number'] ?? '')),
            'description' => $description,
            'photos' => $photos,
            'primaryPhoto' => $primaryPhoto,
            'district' => $district,
            'lostDays' => $lostDays,
            'shareTitle' => $shareTitle,
            'shareDesc' => $shareDesc,
        ];
    }

    private function extractDistrict(string $area): string
    {
        $parts = preg_split('/\s+/', trim($area));
        if ($parts === false || empty($parts)) {
            return '本地';
        }
        $last = trim((string) end($parts));
        return $last !== '' ? $last : '本地';
    }

    private function parsePhotos(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        if ($raw[0] === '[' || $raw[0] === '{') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $urls = [];
                foreach ($decoded as $value) {
                    if (!is_scalar($value)) { continue; }
                    $url = $this->visitorPhotoUrl((string) $value);
                    if (RasterImageSource::acceptsUrlSyntax($url)) { $urls[] = $url; }
                }
                return $urls;
            }
        }
        $parts = preg_split('/[,;\s]+/', $raw);
        if ($parts === false) {
            return [];
        }
        $urls = array_map([$this, 'visitorPhotoUrl'], array_values(array_filter(array_map('trim', $parts), 'strlen')));
        return array_values(array_filter($urls, [RasterImageSource::class, 'acceptsUrlSyntax']));
    }

    /** 站点自有素材改成当前主机相对路径，避免 verify 栈去拉生产域 404。 */
    private function visitorPhotoUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || (isset($url[0]) && $url[0] === '/')) {
            return $url;
        }
        if (preg_match('#^https?://([^/]+)(/app/(?:assets|upload)/.+)$#i', $url, $m) !== 1) {
            return $url;
        }
        $host = strtolower((string) parse_url('http://' . $m[1], PHP_URL_HOST));
        $siteHost = strtolower((string) parse_url('https://' . Config::getSiteDomain(), PHP_URL_HOST));
        if (in_array($host, [$siteHost, 'www.weixunchong.com', 'weixunchong.com', 'localhost', '127.0.0.1'], true)) {
            return $m[2];
        }

        return $url;
    }

    private function sanitizePhone(string $phone): string
    {
        $cleaned = preg_replace('/[^0-9+\-]/', '', $phone);
        return is_string($cleaned) ? $cleaned : '';
    }
}
