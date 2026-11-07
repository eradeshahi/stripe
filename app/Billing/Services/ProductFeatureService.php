<?php

namespace App\Billing\Services;

use App\Billing\Exceptions\BillingException;
use App\Models\Feature;
use App\Models\Product;
use App\Models\ProductFeature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ProductFeatureService
{
    public const MAX_PER_PRODUCT = 25;

    public function __construct(private readonly EntitlementService $entitlements) {}

    public function attach(Product $product, string $featureId): ProductFeature
    {
        $feature = Feature::query()->find($featureId)
            ?? throw new BillingException("No such feature: ':id'", param: 'entitlement_feature', errorCode: 'resource_missing', replace: ['id' => $featureId]);

        if (! $feature->active) {
            throw BillingException::invalid('The feature is archived and cannot be attached to a product.', 'entitlement_feature');
        }

        $exists = new BillingException('This feature is already attached to the product.', param: 'entitlement_feature', errorCode: 'resource_already_exists');

        try {
            return DB::transaction(function () use ($product, $feature, $exists): ProductFeature {
                // Serializes concurrent attaches so the cap and the duplicate check hold.
                Product::query()->whereKey($product->id)->lockForUpdate()->first();

                $attached = ProductFeature::query()->where('product_id', $product->id);

                if ((clone $attached)->where('feature_id', $feature->id)->exists()) {
                    throw $exists;
                }

                if ($attached->count() >= self::MAX_PER_PRODUCT) {
                    throw BillingException::invalid('A product can have at most :max features.', 'entitlement_feature', replace: ['max' => self::MAX_PER_PRODUCT]);
                }

                $link = ProductFeature::create(['product_id' => $product->id, 'feature_id' => $feature->id]);
                $this->entitlements->syncFeature($feature);

                return $link->setRelation('feature', $feature);
            });
        } catch (UniqueConstraintViolationException) {
            throw $exists;
        }
    }

    public function detach(ProductFeature $link): void
    {
        DB::transaction(function () use ($link): void {
            // A concurrent detach of the same link must see it gone (404), not delete it a second time.
            $locked = ProductFeature::query()->whereKey($link->id)->lockForUpdate()->first()
                ?? throw new BillingException("No such product feature: ':id'", status: 404, errorCode: 'resource_missing', replace: ['id' => $link->id]);

            $feature = Feature::query()->findOrFail($locked->feature_id);
            $locked->delete();
            $this->entitlements->syncFeature($feature);
        });
    }
}
