<?php

namespace Tests\Feature\Localization;

use App\Billing\Exceptions\BillingException;
use Tests\TestCase;

class ExceptionTemplatesTest extends TestCase
{
    /** Files whose messages only API callers see (parameter filters, key handling, provider callbacks, the customer portal API). */
    private const API_ONLY = ['Http', 'Payments/Providers', 'CatalogSearch', 'CustomerSearch', 'SubscriptionSearch', 'InvoiceSearch', 'Expand', 'AccountAccess', 'Portal', 'CallbackGuard'];

    /** @return array{0: list<string>, 1: list<string>} fixed templates, and interpolated or concatenated first arguments */
    private function scan(): array
    {
        $fixed = $dynamic = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        $pattern = '/BillingException(?:::\w+)?\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")(\s*\.)?/';

        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if (! str_ends_with($path, '.php') || array_filter(self::API_ONLY, fn ($x) => str_contains($path, $x))) {
                continue;
            }

            preg_match_all($pattern, file_get_contents($path), $matches, PREG_SET_ORDER);

            foreach ($matches as $m) {
                $single = ($m[1] ?? '') !== '';
                $text = $single ? str_replace("\\'", "'", $m[1]) : ($m[2] ?? '');

                if (isset($m[3]) && $m[3] !== '' || (! $single && str_contains($text, '$'))) {
                    $dynamic[] = basename($path).': '.$text;
                } else {
                    $fixed[] = $text;
                }
            }
        }

        return [$fixed, $dynamic];
    }

    public function test_every_dashboard_reachable_exception_message_is_a_persian_template(): void
    {
        [$fixed, $dynamic] = $this->scan();
        $translations = json_decode(file_get_contents(lang_path('fa.json')), true);

        $this->assertGreaterThan(300, count($fixed));
        $this->assertSame([], $dynamic, 'Messages built with interpolation: use :name placeholders and replace:');
        $this->assertSame([], array_values(array_unique(array_filter($fixed, fn ($text) => ! isset($translations[$text])))));
    }

    private function thrown(callable $call): BillingException
    {
        $this->withoutExceptionHandling();

        try {
            $call();
        } catch (BillingException $e) {
            return $e;
        }

        $this->fail('Expected a BillingException.');
    }

    public function test_api_text_stays_byte_identical_while_the_dashboard_translates_values_too(): void
    {
        $h = $this->apiHeaders();
        $cursor = $this->thrown(fn () => $this->getJson('/v1/customers?starting_after=cus_zzz', $h));
        $key = $this->thrown(fn () => $this->getJson('/v1/customers', ['Authorization' => 'Bearer sk_test_abcdefghijklmnopqrstuvwxyz']));
        $customer = $this->makeCustomer();
        $this->postJson('/v1/invoiceitems', ['customer' => $customer->id, 'amount' => 1000, 'currency' => 'usd'], $h)->assertOk();
        $invoice = $this->postJson('/v1/invoices', ['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include'], $h)->json('id');
        $this->postJson("/v1/invoices/{$invoice}/finalize", [], $h)->assertOk();
        $state = $this->thrown(fn () => $this->postJson("/v1/invoices/{$invoice}/finalize", [], $h));

        $this->assertSame("No such customer: 'cus_zzz'", $cursor->getMessage());
        $this->assertSame('Invalid API Key provided: sk_test_****wxyz', $key->getMessage());
        $this->assertSame("Invoice {$invoice} is open; only drafts can be finalized.", $state->getMessage());

        app()->setLocale('en');
        $this->assertSame($state->getMessage(), $state->dashboardMessage());

        app()->setLocale('fa');
        $this->assertSame('چنین customer وجود ندارد: «cus_zzz»', $cursor->dashboardMessage());
        $this->assertSame('کلید API نامعتبر است: sk_test_****wxyz', $key->dashboardMessage());
        $this->assertSame("فاکتور {$invoice} در وضعیت باز است؛ فقط پیش‌نویس‌ها قابل نهایی‌سازی‌اند.", $state->dashboardMessage());
        $this->assertSame("Invoice {$invoice} is open; only drafts can be finalized.", json_decode($state->render()->getContent(), true)['error']['message']);
    }
}
