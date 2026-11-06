<?php

namespace App\Http\Resources;

use App\Models\TestClock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TestClock */
class TestClockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'object' => 'test_helpers.test_clock',
            'created' => $this->created_at?->getTimestamp(),
            'deletes_after' => $this->deletes_after->getTimestamp(),
            'frozen_time' => $this->frozen_time->getTimestamp(),
            'livemode' => $this->livemode,
            'name' => $this->name,
            'status' => $this->status,
            'status_details' => $this->status === 'advancing'
                ? ['advancing' => ['target_frozen_time' => $this->advancing_to?->getTimestamp()]]
                : null,
        ];
    }
}
