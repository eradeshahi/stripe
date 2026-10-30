<?php

namespace Database\Seeders;

use App\Billing\Support\AccountProvisioner;
use App\Billing\Support\BillingContext;
use App\Models\Customer;
use App\Models\Price;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(AccountProvisioner $provisioner, BillingContext $context): void
    {
        if (User::query()->where('email', 'demo@example.com')->exists()) {
            return;
        }

        $demo = $provisioner->create('Demo Account', 'demo@example.com');

        $context->runAs($demo['account'], false, function (): void {
            $product = Product::create(['name' => 'Pro plan']);
            Price::create([
                'product_id' => $product->id,
                'currency' => 'usd',
                'unit_amount' => 2900,
                'type' => 'recurring',
                'recurring_interval' => 'month',
                'recurring_interval_count' => 1,
                'usage_type' => 'licensed',
                'lookup_key' => 'pro_monthly',
            ]);
            Customer::create(['name' => 'Jenny Rosen', 'email' => 'jenny@example.com']);
        });

        $this->command?->info("Demo login: demo@example.com / {$demo['password']}");
        $this->command?->info("Test key: {$demo['test_key']}");
        $this->command?->info("Live key: {$demo['live_key']}");
    }
}
