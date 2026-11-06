<?php

namespace App\Filament\Platform\Resources\Accounts\Pages;

use App\Billing\Services\PlatformAccounts;
use App\Filament\Platform\Resources\Accounts\AccountResource;
use App\Models\Account;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Collection;

class ListAccounts extends ListRecords
{
    protected static string $resource = AccountResource::class;

    /** @var array<string, array<string, int>> live MRR of the rows shown, computed once per request for the whole page */
    private array $liveMrr = [];

    public function getTableRecords(): Collection|Paginator|CursorPaginator
    {
        $records = parent::getTableRecords();
        $missing = collect(method_exists($records, 'items') ? $records->items() : $records)->reject(fn (Account $a) => isset($this->liveMrr[$a->getKey()]))->values();

        if ($missing->isNotEmpty()) {
            $this->liveMrr += app(PlatformAccounts::class)->liveMrrFor($missing);
        }

        return $records;
    }

    /** @return array<string, int> currency => minor units */
    public function liveMrrOf(Account $account): array
    {
        return $this->liveMrr[$account->getKey()] ?? app(PlatformAccounts::class)->liveMrrFor([$account])[$account->getKey()];
    }
}
