<?php

namespace App\Filament\Concerns;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;

use function Filament\Support\get_model_label;

/**
 * Add to a Filament Resource: model, plural and navigation labels are looked up in lang/<locale>.json by their
 * English text (declared or derived from the model name).
 */
trait TranslatesResourceLabels
{
    protected static function englishModelLabel(): string
    {
        return static::$modelLabel ?? static::getLabel() ?? get_model_label(static::getModel());
    }

    protected static function englishPluralModelLabel(): string
    {
        return filled(static::$pluralModelLabel) ? static::$pluralModelLabel : Str::plural(static::englishModelLabel());
    }

    public static function getModelLabel(): string
    {
        return __(static::englishModelLabel());
    }

    public static function getPluralModelLabel(): string
    {
        return __(static::englishPluralModelLabel());
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __(static::$navigationLabel ?? Str::ucwords(static::englishPluralModelLabel()));
    }
}
