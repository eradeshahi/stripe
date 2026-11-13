<?php

namespace App\Billing\Support;

use App\Billing\Services\BrandingImages;
use App\Models\Account;

/**
 * An account's branding as customer-facing pages, PDFs and emails use it. Stored values are re-checked on read
 * (file names against the random-name pattern, colors against #rrggbb), so nothing stored can reach a page as
 * CSS or a path. With nothing set, every page looks as it does without branding.
 */
final class Branding
{
    public const KEYS = ['icon', 'logo', 'primary_color', 'secondary_color'];

    private function __construct(
        public readonly string $name,
        public readonly ?string $icon,
        public readonly ?string $logo,
        public readonly ?string $primaryColor,
        public readonly ?string $secondaryColor,
    ) {}

    public static function of(?Account $account): self
    {
        $stored = $account?->settings['branding'] ?? [];

        return new self(
            (string) $account?->name,
            BrandingImages::valid($stored['icon'] ?? null) ? $stored['icon'] : null,
            BrandingImages::valid($stored['logo'] ?? null) ? $stored['logo'] : null,
            PricingTableTheme::color($stored['primary_color'] ?? null),
            PricingTableTheme::color($stored['secondary_color'] ?? null),
        );
    }

    /** @return array{icon: ?string, logo: ?string, primary_color: ?string, secondary_color: ?string} */
    public function stored(): array
    {
        return ['icon' => $this->icon, 'logo' => $this->logo, 'primary_color' => $this->primaryColor, 'secondary_color' => $this->secondaryColor];
    }

    public function isEmpty(): bool
    {
        return array_filter($this->stored()) === [];
    }

    public static function url(?string $file): ?string
    {
        return BrandingImages::valid($file) ? route('branding.image', ['file' => $file]) : null;
    }

    /** The logo, else the icon: what a page header shows. */
    public function mark(): ?string
    {
        return $this->logo ?? $this->icon;
    }

    /**
     * The header image for HTML (a URL) or for PDFs (a data URI, so dompdf never fetches anything).
     *
     * @return array{src: string, width: int, height: int, logo: bool}|null
     */
    public function image(bool $embed = false, int $maxHeight = 48): ?array
    {
        $file = $this->mark();
        $bytes = $file ? app(BrandingImages::class)->contents($file) : null;
        $size = $bytes ? @getimagesizefromstring($bytes) : false;

        if (! $size) {
            return null;
        }

        $logo = $file === $this->logo;
        [$width, $height] = BrandingImages::fit($size[0], $size[1], $logo ? $maxHeight * 5 : $maxHeight, $maxHeight);

        return [
            'src' => $embed ? 'data:'.BrandingImages::mime($file).';base64,'.base64_encode($bytes) : (string) self::url($file),
            'width' => $width,
            'height' => $height,
            'logo' => $logo,
        ];
    }

    /** Text color with enough contrast on the brand color. */
    public function onPrimary(): string
    {
        return $this->primaryColor && PricingTableTheme::light($this->primaryColor) ? '#111827' : '#ffffff';
    }

    /** The brand color for text on white, unless it is too light to read there. */
    public function headingColor(): ?string
    {
        return $this->primaryColor && ! PricingTableTheme::light($this->primaryColor) ? $this->primaryColor : null;
    }

    /** Rules for the hosted pages' shared classes: primary actions in the brand color, an accent bar on the first card. */
    public function css(): string
    {
        $css = '';

        if ($this->primaryColor) {
            $css .= ".btn:not(.secondary):not(.danger) { background: {$this->primaryColor}; color: {$this->onPrimary()}; } ";
        }

        if ($this->secondaryColor) {
            $css .= ".card:not(.card ~ .card) { border-top: 4px solid {$this->secondaryColor}; }";
        }

        return trim($css);
    }

    /**
     * Plain data for the email layout (a queued mail carries no models).
     *
     * @return array{name: string, image: ?string, logo: bool, primary_color: ?string, primary_text: string, secondary_color: ?string}|null
     */
    public function forMail(): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }

        return [
            'name' => $this->name,
            'image' => self::url($this->mark()),
            'logo' => $this->logo !== null,
            'primary_color' => $this->primaryColor,
            'primary_text' => $this->onPrimary(),
            'secondary_color' => $this->secondaryColor,
        ];
    }
}
