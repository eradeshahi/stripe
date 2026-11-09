<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Billing\Support\Patch;
use App\Http\Rules\Metadata;
use App\Models\Feature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FeatureService
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    /** @param  array<string, mixed>  $input */
    public function create(array $input): Feature
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:80'],
            'lookup_key' => ['required', 'string', 'max:80'],
            'metadata' => ['nullable', new Metadata],
        ])->validate();

        $taken = fn () => new BillingException(
            "A feature with lookup_key ':lookupKey' already exists.",
            param: 'lookup_key',
            errorCode: 'resource_already_exists',
            replace: ['lookupKey' => $data['lookup_key']],
        );

        if (Feature::query()->where('lookup_key', $data['lookup_key'])->exists()) {
            throw $taken();
        }

        try {
            // Own (sub)transaction: on Postgres a unique violation poisons the surrounding transaction, if any.
            return DB::transaction(fn () => Feature::create([
                'name' => $data['name'],
                'lookup_key' => $data['lookup_key'],
                'active' => true,
                'metadata' => Patch::metadata(null, $data['metadata'] ?? []),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw $taken();
        }
    }

    /**
     * Archiving (`active=false`) or restoring a feature changes what customers hold, so their summaries are re-synced.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(Feature $feature, array $input): Feature
    {
        $data = Validator::make($input, [
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'active' => ['sometimes', 'required', 'boolean'],
            'metadata' => ['nullable', new Metadata],
        ])->validate();

        return DB::transaction(function () use ($feature, $data): Feature {
            foreach (['name', 'active'] as $field) {
                if (array_key_exists($field, $data)) {
                    $feature->{$field} = $data[$field];
                }
            }

            if (array_key_exists('metadata', $data)) {
                $feature->metadata = Patch::metadata($feature->metadata, $data['metadata']);
            }

            $activeChanged = $feature->isDirty('active');

            if ($feature->isDirty()) {
                $feature->save();
            }

            if ($activeChanged) {
                $this->entitlements->syncFeature($feature);
            }

            return $feature;
        });
    }
}
