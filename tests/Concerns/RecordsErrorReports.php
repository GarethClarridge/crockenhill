<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Laravel\ServiceProvider;
use Sentry\Options;
use Sentry\SentrySdk;

/** Gives Sentry a key and keeps what it would have sent over the network, byte for byte. */
trait RecordsErrorReports
{
    protected HttpClientInterface $sentryNetwork;

    /** @param  array<string, mixed>  $settings  on top of config/sentry.php */
    protected function recordErrorReports(array $settings = []): void
    {
        $this->sentryNetwork = new class implements HttpClientInterface
        {
            /** @var list<string> */
            public array $sent = [];

            public function sendRequest(Request $request, Options $options): Response
            {
                $this->sent[] = (string) $request->getStringBody();

                return new Response(200, [], '');
            }
        };

        config(['sentry' => [
            ...config('sentry'),
            'dsn' => 'https://public-key@sentry.invalid/1',
            'release' => 'commit-of-the-running-image',
            'http_client' => $this->sentryNetwork,
            ...$settings,
        ]]);

        $this->app->register(ServiceProvider::class, force: true);
    }

    /** Sentry's client is static, so a later test would go on sending to this one's. */
    protected function tearDownRecordsErrorReports(): void
    {
        SentrySdk::init();
    }

    /** @return list<string> */
    protected function sentToSentry(): array
    {
        return $this->sentryNetwork->sent;
    }

    /** @return list<array<string, mixed>> each report sent, without its envelope */
    protected function errorReports(): array
    {
        return array_map(function (string $envelope): array {
            $lines = explode("\n", $envelope);
            $this->assertCount(3, $lines, 'An envelope with one item: its header, the item\'s header, the item.');

            return json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
        }, $this->sentToSentry());
    }

    /** @return array<string, mixed> */
    protected function onlyReport(): array
    {
        $this->assertCount(1, $this->sentToSentry());

        return $this->errorReports()[0];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed> the error itself: Sentry lists what caused it first
     */
    protected function errorIn(array $report): array
    {
        return array_last($report['exception']['values']);
    }
}
