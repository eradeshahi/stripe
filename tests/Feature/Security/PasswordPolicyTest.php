<?php

namespace Tests\Feature\Security;

use App\Security\PasswordPolicy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class PasswordPolicyTest extends TestCase
{
    private function passes(string $password): bool
    {
        return Validator::make(['password' => $password], ['password' => PasswordPolicy::rules('jane.doe@example.com', 'Jane Doe')])->passes();
    }

    public function test_length_blocklist_and_personal_data_are_enforced(): void
    {
        $this->assertFalse($this->passes('elevenchars'));
        $this->assertFalse($this->passes(str_repeat('a', 6).str_repeat('bc', 62)), 'more than 128 characters');
        $this->assertFalse($this->passes('Password1234'));
        $this->assertFalse($this->passes('aaaaaaaaaaaaaaaa'));
        $this->assertFalse($this->passes('my-jane.doe-secret'));
        $this->assertFalse($this->passes('x-JANE DOE-x-x-x'));
        $this->assertTrue($this->passes('purple tortoise ladder'));
    }

    public function test_breached_passwords_are_refused_only_when_the_check_is_on(): void
    {
        $password = 'purple tortoise ladder';
        $suffix = strtoupper(substr(sha1($password), 5));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response($suffix.':42')]);

        $this->assertTrue($this->passes($password));
        Http::assertNothingSent();

        config(['auth.password_breach_check' => true]);
        $this->assertFalse($this->passes($password));
    }
}
