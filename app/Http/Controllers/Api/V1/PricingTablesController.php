<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PricingTableResource;
use App\Models\PricingTable;

class PricingTablesController extends Controller
{
    public function show(PricingTable $pricingTable): PricingTableResource
    {
        return PricingTableResource::make($pricingTable);
    }
}
