<?php

namespace App\Models;

use App\Billing\Support\BelongsToAccount;
use App\Billing\Support\HasPrefixedId;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
#[Hidden(['secret'])]
class WebhookEndpoint extends Model
{
    use BelongsToAccount, HasPrefixedId;

    public const ID_PREFIX = 'we';

    protected function casts(): array
    {
        return [
            'enabled_events' => 'array',
            'metadata' => 'array',
        ];
    }

    public function listensTo(string $eventType): bool
    {
        return $this->status === 'enabled'
            && (in_array('*', $this->enabled_events, true) || in_array($eventType, $this->enabled_events, true));
    }
}
