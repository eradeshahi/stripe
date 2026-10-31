<?php

namespace Tests\Feature\Probe;

use App\Billing\Support\DnsResolver;
use App\Billing\Support\SafeWebhookTransport;
use Tests\TestCase;

class CoreWebhooksProbeTest extends TestCase
{
    public function test_a_2xx_answer_with_a_large_body_counts_as_delivered(): void
    {
        config(['billing.webhooks.allow_private_in_test' => true]);
        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function resolve(string $host): array
            {
                return ['127.0.0.1'];
            }
        });

        $dir = storage_path('framework/testing/probe-recv');
        @mkdir($dir, 0777, true);
        file_put_contents("{$dir}/index.php", '<?php echo str_repeat("A", 2 * 1024 * 1024);');
        $port = random_int(20000, 40000);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $dir], [['pipe', 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);

        try {
            for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
                usleep(100_000);
            }

            $result = app(SafeWebhookTransport::class)->send("http://receiver.example.com:{$port}/hook", '{}', [], false);
        } finally {
            proc_terminate($server);
            @unlink("{$dir}/index.php");
        }

        // docs/webhooks.md: "A delivery succeeds on any 2xx"; only the stored excerpt is capped.
        $this->assertSame(200, $result->status, (string) $result->message);
        $this->assertTrue($result->succeeded());
    }

    public function test_bare_v1_path_errors_use_the_api_error_envelope(): void
    {
        $this->get('/v1/')
            ->assertNotFound()
            ->assertHeader('Request-Id')
            ->assertJsonPath('error.code', 'url_invalid');
    }
}
