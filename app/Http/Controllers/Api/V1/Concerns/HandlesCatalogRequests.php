<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Billing\Support\Expand;
use Illuminate\Http\Request;

trait HandlesCatalogRequests
{
    /**
     * Request input with form-style "true"/"false" turned into booleans (metadata values stay strings).
     *
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
    {
        return $this->booleans($request->except(['expand']));
    }

    /**
     * Validates expand[] up front but hides it while the mutation runs, so recorded events never
     * contain expanded objects.
     *
     * @template T
     *
     * @param  list<string>  $expandable
     * @param  callable(): T  $mutation
     * @return T
     */
    protected function mutate(Request $request, array $expandable, callable $mutation): mixed
    {
        $paths = Expand::parse($request, $expandable);
        $request->attributes->remove('billing.expand');

        try {
            return $mutation();
        } finally {
            $request->attributes->set('billing.expand', $paths);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function booleans(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($key === 'metadata') {
                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->booleans($value);
            } elseif (in_array($key, ['active', 'inclusive', 'transfer_lookup_key'], true) && in_array($value, ['true', 'false'], true)) {
                $data[$key] = $value === 'true';
            }
        }

        return $data;
    }
}
