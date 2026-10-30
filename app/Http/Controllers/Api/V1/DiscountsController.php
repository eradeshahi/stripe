<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Services\DiscountService;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Subscription;
use Illuminate\Http\JsonResponse;

class DiscountsController extends Controller
{
    public function __construct(private readonly DiscountService $discounts) {}

    public function destroyForCustomer(Customer $customer): JsonResponse
    {
        return $this->deleted($this->discounts->removeCustomerDiscount($customer)->id);
    }

    /** Removes every subscription-level discount; item-level ones go through the item. */
    public function destroyForSubscription(Subscription $subscription): JsonResponse
    {
        return $this->deleted($this->discounts->removeSubscriptionDiscounts($subscription)->first()->id);
    }

    private function deleted(string $id): JsonResponse
    {
        return response()->json(['id' => $id, 'object' => 'discount', 'deleted' => true]);
    }
}
