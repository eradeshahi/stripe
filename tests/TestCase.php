<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\InteractsWithBilling;
use Tests\Support\InteractsWithDashboardSecurity;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithBilling, InteractsWithDashboardSecurity, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The dashboard theme is a Vite build; tests render pages without compiled assets.
        $this->withoutVite();
    }
}
