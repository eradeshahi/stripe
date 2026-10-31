<?php

namespace Tests\Feature\Platform;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_unhealthy_until_the_engine_has_run_and_reveals_no_tenant_data(): void
    {
        $this->artisan('billing:health')->assertExitCode(1);
        $this->getJson('/health')->assertStatus(503)->assertJsonPath('checks.scheduler', false);

        $this->artisan('billing:advance')->assertExitCode(0);

        $this->artisan('billing:health')->assertExitCode(0);
        $this->getJson('/health')->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertDontSee($this->billingAccount()->id);

        $this->travel(10)->minutes();
        $this->artisan('billing:health')->assertExitCode(1);
    }

    public function test_a_live_renewal_the_engine_missed_marks_dunning_unhealthy(): void
    {
        $this->inMode(true, fn () => $this->makeSubscription());
        $this->artisan('billing:advance');

        $this->travel(1)->month();
        $this->travel(1)->hour();

        $this->getJson('/health')->assertStatus(503)
            ->assertJsonPath('checks.dunning', false);
        $this->artisan('billing:health --json')->expectsOutputToContain('"overdue_renewals": 1')->assertExitCode(1);
    }

    public function test_warns_without_failing_when_the_cache_store_is_per_process(): void
    {
        $this->artisan('billing:advance');

        $this->artisan('billing:health')->expectsOutputToContain('per-process')->assertExitCode(0);
    }
}
