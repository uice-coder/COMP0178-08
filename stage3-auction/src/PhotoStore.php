<?php
declare(strict_types=1);

// Stores the optional photo of an auction as a file in a private folder (storage/photos by default).
// The database keeps only the file name, in Auction.photoFile; stage2/photo.php sends the file to the browser.
final class PhotoStore {
    // The largest file accepted here. The server's own upload limit applies as well and may be lower.
    public const MAX_BYTES = 5 * 1024 * 1024;
    // The largest picture that is opened for resizing: more pixels would not fit in PHP's default memory limit.
    public const MAX_PIXELS = 20_000_000;
    // A stored photo is at most this many pixels wide and high.
    public const MAX_SIDE = 1200;
    private const EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    private const CONTENT_TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    private const NAME_PATTERN = '/^[a-f0-9]{32}\.(jpg|png|webp)$/';

    public function __construct(private string $dir) {}

    // A stored file name is 32 random hexadecimal characters and an extension, so it can never point outside the folder.
    public static function validName(string $name): bool {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    public static function contentType(string $name): string {
        return self::CONTENT_TYPES[pathinfo($name, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
    }

    // The largest upload that can arrive: our limit or the server's, whichever is lower.
    public static function maxUploadBytes(): int {
        $limits = [self::MAX_BYTES];
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $bytes = self::iniBytes((string) ini_get($setting));
            if ($bytes > 0) $limits[] = $bytes;
        }
        return min($limits);
    }

    // The same limit as text for a form or a message, for example "2 MB".
    public static function maxUploadText(): string {
        $megabytes = self::maxUploadBytes() / 1048576;
        return ($megabytes >= 1 ? rtrim(rtrim(number_format($megabytes, 1), '0'), '.') . ' MB' : (int) (self::maxUploadBytes() / 1024) . ' KB');
    }

    // php.ini sizes are written as "2M", "512K" or "1G".
    private static function iniBytes(string $value): int {
        $value = trim($value);
        $number = (int) $value;
        return match (strtoupper(substr($value, -1))) {
            'G' => $number * 1073741824,
            'M' => $number * 1048576,
            'K' => $number * 1024,
            default => $number,
        };
    }

    // The full path of a stored photo, or null when the name is not valid or the file is missing.
    public function path(string $name): ?string {
        if (!self::validName($name)) return null;
        $path = $this->dir . '/' . $name;
        return is_file($path) ? $path : null;
    }

    public function delete(?string $name): void {
        if ($name === null) return;
        $path = $this->path($name);
        if ($path !== null) @unlink($path);
    }

    // Takes one entry of $_FILES. Returns the stored file name, or null when the seller chose no file.
    // A DomainException carries a message for the seller; a RuntimeException is a server-side problem.
    public function saveUpload(mixed $file): ?string {
        if ($file === null) return null;
        // A field sent as "name[]" arrives as arrays; only one photo per auction is accepted.
        if (!is_array($file) || !isset($file['error'], $file['tmp_name']) || is_array($file['error'])) {
            throw new DomainException('Send one photo only.');
        }
        switch ($file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_NO_FILE:
                return null;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new DomainException('The photo is too large. Choose one of at most ' . self::maxUploadText() . '.');
            case UPLOAD_ERR_PARTIAL:
                throw new DomainException('The photo did not arrive completely. Please try again.');
            default:
                throw new RuntimeException('Photo upload failed with PHP upload error ' . $file['error'] . '.');
        }
        if (!is_uploaded_file($file['tmp_name'])) throw new DomainException('Send the photo with the form.');
        return $this->save($file['tmp_name']);
    }

    // Checks the picture at $source and stores a copy under a new random name, which is returned.
    public function save(string $source): string {
        $bytes = @filesize($source);
        if ($bytes === false || $bytes === 0) throw new DomainException('The photo is empty. Choose another file.');
        if ($bytes > self::MAX_BYTES) {
            throw new DomainException('The photo is too large. Choose one of at most ' . self::maxUploadText() . '.');
        }
        // getimagesize reads the file itself, so a renamed text file or script is not accepted as a picture.
        $info = @getimagesize($source);
        if ($info === false || !isset(self::EXTENSIONS[$info[2]])) {
            throw new DomainException('The photo must be a JPEG, PNG or WebP picture.');
        }
        [$width, $height, $type] = $info;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw new DomainException('The photo has too many pixels. Choose one of at most 20 megapixels.');
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new RuntimeException('The photo folder ' . $this->dir . ' could not be created.');
        }

        $picture = $this->resized($source, $type, $width, $height);
        $name = bin2hex(random_bytes(16)) . '.' . ($picture === null ? self::EXTENSIONS[$type] : 'jpg');
        $target = $this->dir . '/' . $name;
        $stored = $picture === null ? @copy($source, $target) : @imagejpeg($picture, $target, 82);
        if (!$stored) {
            @unlink($target);
            throw new RuntimeException('The photo could not be written to ' . $this->dir . '.');
        }
        @chmod($target, 0644);
        return $name;
    }

    // With the GD extension the picture is turned upright, fitted inside MAX_SIDE and re-encoded as a JPEG,
    // which also removes its metadata (camera, date, location). Returns null when the file has to be stored
    // as it arrived: GD is not installed (the XAMPP default), or the turn of a JPEG cannot be read.
    private function resized(string $source, int $type, int $width, int $height): ?GdImage {
        $loader = match ($type) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            default => 'imagecreatefromwebp',
        };
        if (!function_exists('imagecreatetruecolor') || !function_exists($loader)) return null;
        // A phone stores a portrait photo sideways with a note saying how to turn it. Without the exif
        // extension that note cannot be read, and the browser can only follow it in the original file.
        if ($type === IMAGETYPE_JPEG && !function_exists('exif_read_data')) return null;

        $original = @$loader($source);
        if ($original === false) throw new DomainException('The photo could not be read. Choose another file.');
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $picture = imagecreatetruecolor($newWidth, $newHeight);
        // Transparent areas of a PNG or WebP become white, since a JPEG has no transparency.
        imagefill($picture, 0, 0, imagecolorallocate($picture, 255, 255, 255));
        imagecopyresampled($picture, $original, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        if ($type === IMAGETYPE_JPEG) {
            $exif = @exif_read_data($source);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
            // Orientations 2, 4, 5 and 7 are mirrored; 3–8 are also turned by 180, 90 or 270 degrees.
            $degrees = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
            if ($degrees !== 0) {
                $turned = imagerotate($picture, $degrees, 0);
                if ($turned !== false) $picture = $turned;
            }
            if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($picture, IMG_FLIP_HORIZONTAL);
        }
        return $picture;
    }
}
