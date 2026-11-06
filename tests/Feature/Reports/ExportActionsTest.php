<?php

namespace Tests\Feature\Reports;

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use App\Billing\Enums\UserRole;
use App\Billing\Exports\TenantExport;
use App\Billing\Exports\TenantPrepareCsvExport;
use App\Billing\Support\BillingContext;
use App\Filament\Exports\CustomerExporter;
use App\Filament\Resources\CreditNotes\Pages\ListCreditNotes;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Models\Customer;
use App\Models\User;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\ExportDispatcher;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

class ExportActionsTest extends ReportsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private ?User $user = null;

    private function signIn(UserRole $role, string $email = 'tester@example.com'): User
    {
        $this->user = User::create([
            'name' => 'Tester', 'email' => $email, 'password' => 'secret-pass',
            'account_id' => $this->billingAccount()->id, 'role' => $role,
        ]);

        return $this->user;
    }

    /** The sync queue runs Filament's export job in this process, which signs the guard out afterwards. */
    private function export(string $page, array $state = []): void
    {
        $this->actingAs($this->user);
        $component = Livewire::test($page);

        foreach ($state as $property => $value) {
            $component->set($property, $value);
        }

        $component->callAction('export')->assertHasNoActionErrors();
    }

    /** @return list<array<string, string>> rows of the latest export */
    private function exported(): array
    {
        $export = TenantExport::query()->latest('id')->firstOrFail();
        $disk = Storage::disk('local');
        $header = str_getcsv(ltrim($disk->get("filament_exports/{$export->id}/headers.csv"), "\xEF\xBB\xBF"), escape: '');
        $body = array_filter(array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim($disk->get("filament_exports/{$export->id}/0000000000000001.csv")))), fn ($row) => $row !== [null]);

        return array_map(fn (array $row) => array_combine($header, $row), array_values($body));
    }

    public function test_every_list_page_exports_its_records_as_csv_for_a_read_only_user(): void
    {
        $this->seedRevenue();
        $this->signIn(UserRole::Viewer);

        $this->export(ListCustomers::class);
        $customers = collect($this->exported())->keyBy('Email');
        $this->assertCount(3, $customers);
        $this->assertSame(['Ada Lovelace', 'false', 'none'], [$customers['ada@example.com']['Name'], $customers['ada@example.com']['Delinquent'], $customers['ada@example.com']['Tax exempt']]);

        $this->export(ListInvoices::class);
        $invoices = collect($this->exported());
        $this->assertCount(4, $invoices);
        $paid = $invoices->firstWhere('Total', '40.00');
        $this->assertSame(['paid', 'ada@example.com', 'usd', '0.00'], [$paid['Status'], $paid['Customer email'], $paid['Currency'], $paid['Amount remaining']]);

        $this->export(ListPayments::class);
        $this->assertSame([['succeeded', '40.00', '5.00']], array_map(fn (array $row) => [$row['Status'], $row['Amount'], $row['Refunded']], $this->exported()));

        $this->export(ListSubscriptions::class);
        $this->assertCount(4, $this->exported());
        $this->assertSame(['active'], array_values(array_unique(array_column($this->exported(), 'Status'))));

        $this->export(ListCreditNotes::class);
        $notes = $this->exported();
        $this->assertCount(1, $notes);
        $this->assertSame(['issued', '3.00', '3.00', '0.00'], [$notes[0]['Status'], $notes[0]['Total'], $notes[0]['Post payment amount'], $notes[0]['Pre payment amount']]);
    }

    public function test_an_export_covers_what_the_table_shows_and_quotes_formulas(): void
    {
        $this->seedRevenue();
        $this->makeCustomer(['name' => '=1+1', 'email' => 'formula@example.com']);
        $this->signIn(UserRole::Admin);

        $this->export(ListCustomers::class, ['tableSearch' => 'Bob']);
        $this->assertSame(['bob@example.com'], array_column($this->exported(), 'Email'));

        $this->export(ListCustomers::class, ['tableSearch' => 'formula']);
        $this->assertSame("'=1+1", $this->exported()[0]['Name']);
    }

    public function test_the_export_is_scoped_to_the_account_and_mode_it_was_made_in_even_on_a_bare_worker(): void
    {
        $this->makeCustomer(['email' => 'mine@example.com']);
        $this->inMode(true, fn () => $this->makeCustomer(['email' => 'live@example.com']));
        $this->inMode(false, fn () => $this->makeCustomer(['email' => 'rival@example.com']), $this->createAccount('Rival'));
        $user = $this->signIn(UserRole::Admin);

        $this->export(ListCustomers::class);
        $export = TenantExport::query()->latest('id')->firstOrFail();

        $this->assertSame([$this->billingAccount()->id, false, $user->id], [$export->account_id, $export->livemode, $export->user_id]);
        $this->assertSame(['mine@example.com'], array_column($this->exported(), 'Email'));

        // What a queue worker does: no request, so no billing context until the job restores it from the export row.
        $bare = TenantExport::create(['user_id' => $user->id, 'exporter' => CustomerExporter::class, 'file_disk' => 'local', 'file_name' => 'bare', 'total_rows' => 1]);
        $query = EloquentSerializeFacade::serialize(Customer::query());
        app(BillingContext::class)->clear();

        app(ExportDispatcher::class)->dispatch(
            $bare, $query, ['email' => 'Email'], [], [ExportFormat::Csv], null, TenantPrepareCsvExport::class, 100, null, null, null, 'web',
        );

        $this->assertSame('mine@example.com', trim(Storage::disk('local')->get("filament_exports/{$bare->id}/0000000000000001.csv")));
    }

    public function test_only_the_user_who_exported_can_download_it(): void
    {
        $this->makeCustomer();
        $owner = $this->signIn(UserRole::Admin, 'owner@example.com');
        $this->export(ListCustomers::class);
        $export = TenantExport::query()->latest('id')->firstOrFail();
        $url = route('filament.exports.download', ['export' => $export->id, 'format' => 'csv']);

        $this->actingAs($owner)->get($url)->assertOk();

        $teammate = User::create(['name' => 'Mate', 'email' => 'mate@example.com', 'password' => 'secret-pass', 'account_id' => $this->billingAccount()->id, 'role' => UserRole::Admin]);
        $stranger = User::create(['name' => 'Eve', 'email' => 'eve@example.com', 'password' => 'secret-pass', 'account_id' => $this->createAccount('Rival')->id, 'role' => UserRole::Owner]);

        foreach ([$teammate, $stranger] as $other) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($other)->get($url)->assertForbidden();
        }

        $this->assertNotSame($owner->id, $stranger->id);
    }
}
