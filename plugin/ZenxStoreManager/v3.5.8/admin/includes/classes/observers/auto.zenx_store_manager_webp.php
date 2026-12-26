<?php
/**
 * zenX Store Manager: admin image-upload auto-resize + WebP
 * handling (v3.5.4: WebP kept by default, optional convert to JPG;
 * v3.5.3 per-type settings).
 *
 * The Store Manager desktop app resizes uploads to 1200px max before
 * sending them, but a plain Zen Cart admin upload stored the camera
 * original (often 4000px+). This observer is constructed during admin
 * init (before any page upload handling), so it processes the
 * uploaded temp file in place; core's upload class then saves the
 * processed image and the image field (products_image /
 * categories_image / manufacturers_image / attributes_image / ...)
 * points at it with no core edits.
 *
 * What it does to known single/multi image fields only (downloads,
 * media and other file uploads are never touched):
 *  - JPEG/PNG larger than the max dimensions are resized down
 *    (aspect preserved, never upscaled). JPEG re-encodes at the
 *    configured quality with EXIF orientation applied (so a phone
 *    photo does not come out sideways); PNG keeps its format and
 *    alpha (lossless). Images already within the limits are left
 *    byte-for-byte untouched.
 *  - WebP (by bytes or .webp name) is KEPT as WebP by default
 *    (v3.5.4): stored .webp, resized down in WebP format (GD
 *    imagewebp at the type's quality, transparency kept) only when
 *    over the type's max dimensions, byte-for-byte within them,
 *    renamed to .webp when the name said otherwise, -2/-3 suffix
 *    on a filename collision — an existing (possibly shared) file
 *    is never overwritten. Only when the admin turns on "Convert
 *    WebP uploads to JPG" (ZENX_STORE_MANAGER_WEBP_CONVERT_TO_JPG)
 *    does it convert as before: transparency flattened onto white,
 *    configured quality, same limits, renamed .jpg, same collision
 *    rule. Non-WebP bytes under a .webp name follow the true bytes
 *    in keep mode (renamed to the true extension).
 *  - GIF is left completely untouched (animation preserved).
 *    Animated PNG (APNG) and CMYK JPEG are also left untouched:
 *    GD would drop the animation / mangle CMYK colours.
 *
 * Settings (Tools > zenX Store Manager > Overview > Image uploads,
 * stored as ZENX_STORE_MANAGER_IMAGE_<TYPE>_* configuration keys)
 * are per image type: products (main + additional), categories,
 * manufacturers and attributes each have their own max width /
 * max height / JPEG quality. Fresh-install defaults: products
 * 1200x1200, categories 800x800, manufacturers 600x600, attributes
 * 600x600, quality 90 (0 = that dimension unbounded; both 0 =
 * resize off for that type; WebP keep/convert is its own setting,
 * default keep). Banner/type/
 * artist/record-company fields use the legacy single setting
 * (IMAGE_MAX_WIDTH etc.), kept in step with the products values.
 * A missing per-type key falls back to that legacy setting when it
 * exists (the v3.5.2 -> v3.5.3 migration seed, so an upgraded store
 * keeps its exact previous limits for every type until edited),
 * then to the fresh-install default — so the resize works even
 * before the Plugin Manager upgrade is run.
 * If GD cannot process an image, the upload is left untouched (core
 * then handles/rejects it exactly as before this plugin).
 * @license GNU General Public License v2.0
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

class zcObserverZenxStoreManagerWebp extends base
{
    /** Single-file image fields in admin, field => settings type.
     *  'other' (banner/type/artist/record company) uses the legacy
     *  single setting, kept in step with the products values. */
    private const IMAGE_FIELDS = [
        'products_image' => 'products',
        'categories_image' => 'categories',
        'manufacturers_image' => 'manufacturers',
        'attributes_image' => 'attributes',
        'banners_image' => 'other',
        'type_image' => 'other',
        'artists_image' => 'other',
        'record_company_image' => 'other',
    ];
    /** Multi-file (array) image fields in admin (product gallery). */
    private const IMAGE_ARRAY_FIELDS = [
        'additional_images', 'zenx_additional_images',
    ];
    /** Fresh-install defaults per type when no keys exist yet. */
    private const TYPE_DEFAULTS = [
        'products' => [1200, 1200, 90],
        'categories' => [800, 800, 90],
        'manufacturers' => [600, 600, 90],
        'attributes' => [600, 600, 90],
        'other' => [1200, 1200, 90],
    ];
    private const TYPE_KEY = [
        'products' => 'IMAGE_PRODUCTS_',
        'categories' => 'IMAGE_CATEGORIES_',
        'manufacturers' => 'IMAGE_MANUFACTURERS_',
        'attributes' => 'IMAGE_ATTRIBUTES_',
    ];
    /** Refuse to decode absurd pixel counts (GD memory guard). */
    private const MAX_PIXELS = 60000000;

    /** @var array<string,array{max_width:int,max_height:int,quality:int}>|null */
    private ?array $settings = null;
    /** Convert WebP to JPG? Default false = keep WebP (v3.5.4). */
    private bool $webpConvert = false;

    public function __construct()
    {
        try {
            $this->processUploads();
        } catch (Throwable $e) {
            // Never break an admin page over an image resize/convert.
        }
    }

    private function processUploads(): void
    {
        if (empty($_FILES) || !is_array($_FILES)) return;
        foreach (self::IMAGE_FIELDS as $field => $type) {
            if (!empty($_FILES[$field]) && is_array($_FILES[$field])
                && isset($_FILES[$field]['name'])
                && is_string($_FILES[$field]['name'])) {
                $this->processOne($_FILES[$field], $type);
            }
        }
        foreach (self::IMAGE_ARRAY_FIELDS as $field) {
            if (empty($_FILES[$field]['name'])
                || !is_array($_FILES[$field]['name'])) continue;
            foreach (array_keys($_FILES[$field]['name']) as $i) {
                $one = [
                    'name' => $_FILES[$field]['name'][$i] ?? '',
                    'type' => $_FILES[$field]['type'][$i] ?? '',
                    'tmp_name' => $_FILES[$field]['tmp_name'][$i] ?? '',
                    'error' => $_FILES[$field]['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $_FILES[$field]['size'][$i] ?? 0,
                ];
                if ($this->processOne($one, 'products')) {
                    $_FILES[$field]['name'][$i] = $one['name'];
                    $_FILES[$field]['type'][$i] = $one['type'];
                    $_FILES[$field]['size'][$i] = $one['size'];
                }
            }
        }
    }

    /**
     * Per-type image settings from the configuration table (the
     * observer can run before configuration constants are defined,
     * so read the rows directly when the DB is up), then constants,
     * then the legacy single setting, then the fresh-install
     * defaults. 0 width/height = unbounded.
     * @return array{max_width:int,max_height:int,quality:int}
     */
    private function settings(string $type = 'products'): array
    {
        if ($this->settings === null) {
            $values = [];
            try {
                global $db;
                if (isset($db) && is_object($db) && defined('TABLE_CONFIGURATION')) {
                    $keys = ['ZENX_STORE_MANAGER_IMAGE_MAX_WIDTH',
                        'ZENX_STORE_MANAGER_IMAGE_MAX_HEIGHT',
                        'ZENX_STORE_MANAGER_IMAGE_QUALITY',
                        'ZENX_STORE_MANAGER_WEBP_CONVERT_TO_JPG'];
                    foreach (self::TYPE_KEY as $infix) {
                        foreach (['MAX_WIDTH', 'MAX_HEIGHT', 'QUALITY'] as $suffix) {
                            $keys[] = 'ZENX_STORE_MANAGER_' . $infix . $suffix;
                        }
                    }
                    $rows = $db->Execute("SELECT configuration_key, configuration_value FROM "
                        . TABLE_CONFIGURATION
                        . " WHERE configuration_key IN ('"
                        . implode("','", $keys) . "')");
                    while (!$rows->EOF) {
                        $values[(string)$rows->fields['configuration_key']]
                            = (string)$rows->fields['configuration_value'];
                        $rows->MoveNext();
                    }
                }
            } catch (Throwable $e) {
                $values = [];
            }
            $raw = static function (string $key) use ($values) {
                return $values[$key] ?? (defined($key) ? constant($key) : null);
            };
            $pick = static function ($value, int $default, int $lo, int $hi): int {
                return is_numeric($value)
                    ? max($lo, min($hi, (int)$value)) : $default;
            };
            $this->webpConvert = (string)($raw(
                'ZENX_STORE_MANAGER_WEBP_CONVERT_TO_JPG') ?? '0') === '1';
            $legacy = [
                $raw('ZENX_STORE_MANAGER_IMAGE_MAX_WIDTH'),
                $raw('ZENX_STORE_MANAGER_IMAGE_MAX_HEIGHT'),
                $raw('ZENX_STORE_MANAGER_IMAGE_QUALITY'),
            ];
            $this->settings = [];
            foreach (self::TYPE_DEFAULTS as $t => $dflt) {
                $infix = self::TYPE_KEY[$t] ?? null;
                $vals = $infix === null ? $legacy : [
                    $raw('ZENX_STORE_MANAGER_' . $infix . 'MAX_WIDTH') ?? $legacy[0],
                    $raw('ZENX_STORE_MANAGER_' . $infix . 'MAX_HEIGHT') ?? $legacy[1],
                    $raw('ZENX_STORE_MANAGER_' . $infix . 'QUALITY') ?? $legacy[2],
                ];
                $this->settings[$t] = [
                    'max_width' => $pick($vals[0], $dflt[0], 0, 10000),
                    'max_height' => $pick($vals[1], $dflt[1], 0, 10000),
                    'quality' => $pick($vals[2], $dflt[2], 1, 100),
                ];
            }
        }
        return $this->settings[$type] ?? $this->settings['products'];
    }

    /** Process one $_FILES entry in place. Returns true when changed. */
    private function processOne(array &$file, string $settingsType = 'products'): bool
    {
        $changed = $this->processOneInner($file, $settingsType);
        // Keep mode: non-WebP bytes uploaded under a .webp name were
        // processed as their true format above; rename the entry to
        // the true extension (collision-suffixed) so core does not
        // store e.g. JPEG bytes under a .webp filename.
        $this->settings($settingsType); // ensure $webpConvert is loaded
        if (!$this->webpConvert
            && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
            && in_array(strtolower(pathinfo((string)($file['name'] ?? ''),
                PATHINFO_EXTENSION)), ['webp', 'avif'], true)
            && !empty($file['tmp_name']) && is_file((string)$file['tmp_name'])) {
            $data = @file_get_contents((string)$file['tmp_name']);
            $info = $data === false ? false : @getimagesizefromstring($data);
            $trueExt = $info === false ? ''
                : ([1 => 'gif', 2 => 'jpg', 3 => 'png',
                    18 => 'webp', 19 => 'avif'][(int)$info[2]] ?? '');
            if ($trueExt !== ''
                && strtolower(pathinfo((string)$file['name'],
                    PATHINFO_EXTENSION)) !== $trueExt) {
                $stem = pathinfo((string)$file['name'], PATHINFO_FILENAME);
                if ($stem === '') $stem = 'image';
                $file['name'] = $this->uniqueName($stem . '.' . $trueExt);
                $file['type'] = [1 => 'image/gif', 2 => 'image/jpeg',
                    3 => 'image/png', 18 => 'image/webp',
                    19 => 'image/avif'][(int)$info[2]];
                $changed = true;
            }
        }
        return $changed;
    }

    private function processOneInner(array &$file, string $settingsType = 'products'): bool
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return false;
        $name = basename(str_replace('\\', '/', (string)($file['name'] ?? '')));
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($name === '' || $tmp === '' || !is_file($tmp)) return false;
        $data = @file_get_contents($tmp);
        if ($data === false || $data === '') return false;
        $info = @getimagesizefromstring($data);
        if ($info === false) return false;
        $width = (int)$info[0];
        $height = (int)$info[1];
        $type = (int)$info[2];
        if ($width < 1 || $height < 1
            || $width * $height > self::MAX_PIXELS) return false;
        $nameExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $modernExt = $type === 18 ? 'webp' : ($type === 19 ? 'avif' : '');
        $isWebp = $modernExt !== ''
            || in_array($nameExt, ['webp', 'avif'], true);
        $s = $this->settings($settingsType);

        if ($modernExt !== '') {
            return $this->webpConvert
                ? $this->convertWebp($file, $name, $tmp, $data, $s)
                : $this->keepModern($file, $name, $tmp, $data, $s,
                    $width, $height, $modernExt);
        }
        if ($isWebp && $this->webpConvert) {
            // .webp name over other bytes, convert on: previous
            // behaviour (re-encode to JPG).
            return $this->convertWebp($file, $name, $tmp, $data, $s);
        }
        // Keep mode, .webp name over JPEG/PNG/GIF bytes: fall through
        // to the normal handling for the true format; processOne()
        // renames the entry to the true extension afterwards.
        // IMAGETYPE_GIF = 1: never touched (animation).
        if ($type === 1) return false;
        // Only JPEG (2) and PNG (3) resize; anything else is core's.
        if ($type !== 2 && $type !== 3) return false;
        // CMYK JPEG (4 channels): GD mangles the colours — leave it.
        if ($type === 2 && (int)($info['channels'] ?? 3) === 4) return false;
        // Animated PNG: GD would keep only the first frame.
        if ($type === 3 && str_contains($data, 'acTL')) return false;

        // EXIF orientation can swap the displayed width/height; the
        // limit applies to the displayed size.
        $orientation = $type === 2 ? $this->exifOrientation($tmp) : 1;
        $swap = $orientation >= 5 && $orientation <= 8;
        [$dispW, $dispH] = $swap ? [$height, $width] : [$width, $height];
        [$newW, $newH] = self::targetSize($dispW, $dispH,
            $s['max_width'], $s['max_height']);
        if ($newW === $dispW && $newH === $dispH) return false; // already fits

        if (!extension_loaded('gd')) return false;
        $src = @imagecreatefromstring($data);
        if ($src === false) return false;
        if ($orientation !== 1) {
            $src = $this->applyOrientation($src, $orientation);
            if ($src === false) return false;
        }
        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) return false;
        if ($type === 3) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $newW, $newH, $clear);
        } else {
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $dispW, $dispH);
        ob_start();
        $encoded = $type === 3
            ? imagepng($dst, null, 6)
            : imagejpeg($dst, null, $s['quality']);
        $out = ob_get_clean();
        unset($src, $dst);
        if (!$encoded || !is_string($out) || $out === '') return false;
        if (@file_put_contents($tmp, $out) === false) return false;
        $file['type'] = $type === 3 ? 'image/png' : 'image/jpeg';
        $file['size'] = strlen($out);
        return true;
    }

    /**
     * Keep WebP (default): stored .webp, resized in WebP format only
     * when over the type cap (never upscaled), byte-for-byte within
     * it, collision-suffixed, never overwriting. Without GD WebP
     * support the original bytes are kept (renamed .webp if needed).
     */
    private function keepModern(array &$file, string $name, string $tmp,
                              string $data, array $s,
                              int $width, int $height,
                              string $modernExt = 'webp'): bool
    {
        $stem = pathinfo($name, PATHINFO_FILENAME);
        if ($stem === '') $stem = 'image';
        $file['name'] = $this->uniqueName($stem . '.' . $modernExt);
        $file['type'] = 'image/' . $modernExt;
        [$newW, $newH] = self::targetSize($width, $height,
            $s['max_width'], $s['max_height']);
        if ($newW === $width && $newH === $height) {
            return true; // within limits: bytes untouched
        }
        if (!class_exists('ZenxStoreManager', false)) {
            $classFile = dirname(__DIR__, 4)
                . '/catalog/includes/classes/ZenxStoreManager.php';
            if (!is_file($classFile)) return true;
            require_once $classFile;
        }
        $resized = $modernExt === 'avif'
            ? ZenxStoreManager::avifResize($data, $s['quality'],
                $s['max_width'], $s['max_height'])
            : ZenxStoreManager::webpResize($data, $s['quality'],
                $s['max_width'], $s['max_height']);
        if ($resized === null) return true; // keep original bytes
        if (@file_put_contents($tmp, $resized[0]) === false) return true;
        $file['size'] = strlen($resized[0]);
        return true;
    }

    /** WebP -> JPG (white flatten, quality, resize, never overwrite). */
    private function convertWebp(array &$file, string $name, string $tmp,
                                 string $data, array $s): bool
    {
        if (!class_exists('ZenxStoreManager', false)) {
            $classFile = dirname(__DIR__, 4)
                . '/catalog/includes/classes/ZenxStoreManager.php';
            if (!is_file($classFile)) return false;
            require_once $classFile;
        }
        $conv = ZenxStoreManager::webpToJpeg($data, $s['quality'],
            $s['max_width'], $s['max_height']);
        if ($conv === null) return false;
        if (@file_put_contents($tmp, $conv[0]) === false) return false;
        $stem = pathinfo($name, PATHINFO_FILENAME);
        if ($stem === '') $stem = 'image';
        $file['name'] = $this->uniqueName($stem . '.jpg');
        $file['type'] = 'image/jpeg';
        $file['size'] = strlen($conv[0]);
        return true;
    }

    /** Aspect-preserved target size, never upscales; 0 = unbounded. */
    private static function targetSize(int $width, int $height,
                                       int $maxWidth, int $maxHeight): array
    {
        $scale = 1.0;
        if ($maxWidth > 0 && $width > $maxWidth) $scale = min($scale, $maxWidth / $width);
        if ($maxHeight > 0 && $height > $maxHeight) $scale = min($scale, $maxHeight / $height);
        return [max(1, (int)round($width * $scale)),
                max(1, (int)round($height * $scale))];
    }

    private function exifOrientation(string $tmp): int
    {
        if (!function_exists('exif_read_data')) return 1;
        $exif = @exif_read_data($tmp);
        $orientation = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /** Rotate/flip a GD image per EXIF orientation. False on failure. */
    private function applyOrientation($src, int $orientation)
    {
        // imagerotate() turns counter-clockwise.
        switch ($orientation) {
            case 2: imageflip($src, IMG_FLIP_HORIZONTAL); return $src;
            case 3: return imagerotate($src, 180, 0);
            case 4: imageflip($src, IMG_FLIP_VERTICAL); return $src;
            case 5:
                $rot = imagerotate($src, 270, 0);
                if ($rot !== false) imageflip($rot, IMG_FLIP_HORIZONTAL);
                return $rot;
            case 6: return imagerotate($src, 270, 0);
            case 7:
                $rot = imagerotate($src, 90, 0);
                if ($rot !== false) imageflip($rot, IMG_FLIP_HORIZONTAL);
                return $rot;
            case 8: return imagerotate($src, 90, 0);
            default: return $src;
        }
    }

    /**
     * Never overwrite an existing file in the destination folder the
     * admin form selected (img_dir under images/): suffix -2, -3, ...
     * until the name is free. When the destination cannot be known,
     * the plain name is used (core behaviour).
     */
    private function uniqueName(string $name): string
    {
        if (!defined('DIR_FS_CATALOG_IMAGES')) return $name;
        $imgDir = isset($_POST['img_dir']) && is_string($_POST['img_dir'])
            ? trim(str_replace('\\', '/', $_POST['img_dir']), '/') : '';
        if (str_contains($imgDir, '..')) $imgDir = '';
        // The exact destination varies by field (img_dir for product/
        // category/manufacturer, attributes/ for attribute images...),
        // so treat the name as taken if it exists in any of them.
        $base = rtrim((string)DIR_FS_CATALOG_IMAGES, '/\\') . '/';
        $dirs = [$base, $base . 'categories/', $base . 'manufacturers/',
            $base . 'attributes/'];
        if ($imgDir !== '') $dirs[] = $base . $imgDir . '/';
        $taken = static function (string $candidate) use ($dirs): bool {
            foreach ($dirs as $dir) {
                if (is_file($dir . $candidate)) return true;
            }
            return false;
        };
        if (!$taken($name)) return $name;
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $n = 2;
        while ($taken($stem . '-' . $n . '.' . $ext)) $n++;
        return $stem . '-' . $n . '.' . $ext;
    }
}
