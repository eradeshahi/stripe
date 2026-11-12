<?php

namespace App\Billing\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Account icon and logo files. An upload is accepted by its decoded image type (never its name or claimed MIME),
 * then re-encoded with GD so only fresh pixels are stored: no metadata, scripts or polyglot payloads survive.
 * Files get random names on their own disk; which account uses a file is only ever read from its own settings.
 */
final class BrandingImages
{
    public const DISK = 'branding';

    public const MAX_KB = 512;

    public const MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    public const NAME = '/^[A-Za-z0-9]{40}\.(png|jpg)$/';

    private const MAX_SIDE = 2048;

    private const MIN_SIDE = 128;

    /** Stored size limits, so emails and PDFs embed small files. */
    private const BOX = ['icon' => [512, 512], 'logo' => [1200, 600]];

    /** @return string|null why the file at $path cannot be the account's $kind ('icon' or 'logo') */
    public function problem(string $path, string $kind): ?string
    {
        $size = @filesize($path);
        $info = $size ? @getimagesize($path) : false;

        if ($size === false || $size > self::MAX_KB * 1024) {
            return __('The image must be at most :size KB.', ['size' => self::MAX_KB]);
        }

        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            return __('The image must be a PNG, JPG, WebP or GIF file.');
        }

        [$width, $height] = $info;

        if ($width > self::MAX_SIDE || $height > self::MAX_SIDE) {
            return __('The image must be at most :max pixels wide and high.', ['max' => self::MAX_SIDE]);
        }

        if ($kind === 'icon' && ($width !== $height || $width < self::MIN_SIDE)) {
            return __('The icon must be square and at least :min × :min pixels.', ['min' => self::MIN_SIDE]);
        }

        if ($kind === 'logo' && $width < self::MIN_SIDE) {
            return __('The logo must be at least :min pixels wide.', ['min' => self::MIN_SIDE]);
        }

        return null;
    }

    /** Re-encodes the image as PNG (JPEG stays JPEG) and returns its new file name. */
    public function store(string $path, string $kind): string
    {
        if (($problem = $this->problem($path, $kind)) !== null) {
            throw new RuntimeException($problem);
        }

        $type = getimagesize($path)[2];
        $source = @imagecreatefromstring((string) file_get_contents($path));

        if ($source === false) {
            throw new RuntimeException(__('The image must be a PNG, JPG, WebP or GIF file.'));
        }

        imagepalettetotruecolor($source);
        [$width, $height] = [imagesx($source), imagesy($source)];
        [$targetWidth, $targetHeight] = self::fit($width, $height, ...self::BOX[$kind]);

        $image = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        $jpeg = $type === IMAGETYPE_JPEG;
        ob_start();
        $jpeg ? imagejpeg($image, null, 90) : imagepng($image, null, 9);
        $bytes = (string) ob_get_clean();

        $name = Str::random(40).($jpeg ? '.jpg' : '.png');
        Storage::disk(self::DISK)->put($name, $bytes);

        return $name;
    }

    public function delete(?string $name): void
    {
        if (self::valid($name)) {
            Storage::disk(self::DISK)->delete($name);
        }
    }

    public function contents(?string $name): ?string
    {
        return self::valid($name) ? Storage::disk(self::DISK)->get($name) : null;
    }

    public static function valid(mixed $name): bool
    {
        return is_string($name) && preg_match(self::NAME, $name) === 1;
    }

    public static function mime(string $name): string
    {
        return str_ends_with($name, '.jpg') ? 'image/jpeg' : 'image/png';
    }

    /** @return array{0: int, 1: int} $width × $height scaled down (never up) to fit the box */
    public static function fit(int $width, int $height, int $maxWidth, int $maxHeight): array
    {
        $scale = min(1, $maxWidth / max(1, $width), $maxHeight / max(1, $height));

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }
}
