<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Support\DTOs\DiscountResponse;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Config;

final class DiscountClient
{
    public function __construct(private readonly HttpFactory $http)
    {
    }

    /**
     * @throws RequestException
     */
    public function validate(string $code, string $customerId, string $planCode): DiscountResponse
    {
        $response = $this->http->acceptJson()
            ->post(Config::get('services.discount.endpoint').'/validate', [
                'discount_code' => $code,
                'customer_id' => $customerId,
                'plan_name' => $planCode,
            ])
            ->throw();

        return DiscountResponse::fromArray($response->json());
    }
}

