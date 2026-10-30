<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\InteractsWithBilling;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithBilling, RefreshDatabase;
}
