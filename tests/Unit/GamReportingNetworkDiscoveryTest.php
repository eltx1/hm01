<?php

namespace Tests\Unit;

use App\Services\Gam\Exceptions\GamTransportException;
use App\Services\Gam\GamReportingNetworkDiscovery;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GamReportingNetworkDiscoveryTest extends TestCase
{
    private const URL = 'https://admanager.googleapis.com/v1/networks*';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public static function unavailable(): array
    {
        return [
            'project without REST enabled' => [403, ['status' => 'PERMISSION_DENIED', 'details' => [[
                'reason' => 'SERVICE_DISABLED', 'domain' => 'googleapis.com', 'metadata' => ['service' => 'admanager.googleapis.com'],
            ]]]],
            'unimplemented method' => [501, ['status' => 'UNIMPLEMENTED']],
            'unavailable service' => [503, ['status' => 'UNAVAILABLE']],
        ];
    }

    #[DataProvider('unavailable')]
    public function test_only_unavailable_reads_can_use_the_legacy_reader(int $status, array $error): void
    {
        Http::fake([self::URL => Http::response(['error' => $error], $status)]);
        $calls = 0;
        $networks = (new GamReportingNetworkDiscovery)->listNetworks('ephemeral', function () use (&$calls) {
            $calls++;

            return [['networkCode' => '505']];
        });
        $this->assertSame([['networkCode' => '505']], $networks);
        $this->assertSame(1, $calls);
        Http::assertSentCount(1);
    }

    public static function rejected(): array
    {
        return [
            'non-numeric network code' => [200, ['networks' => [['networkCode' => '12/34']]]],
            'invalid resource name' => [200, ['networks' => [['networkCode' => '101', 'name' => 'networks/202']]]],
            'network ID cannot substitute for code' => [200, ['networks' => [['networkId' => '303']]]],
            'mixed invalid and valid' => [200, ['networks' => [['networkCode' => '101'], ['networkCode' => false]]]],
            'conflicting duplicate' => [200, ['networks' => [['networkCode' => '101'], ['networkCode' => '101', 'currencyCode' => 'EUR']]]],
            'invalid pagination token' => [200, ['networks' => [], 'nextPageToken' => 1]],
            'redirect' => [302, []],
            'not authenticated' => [401, ['error' => ['status' => 'UNAUTHENTICATED']]],
            'permission denied' => [403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'SERVICE_DISABLED']]],
            'wrong service' => [403, ['error' => ['details' => [['reason' => 'SERVICE_DISABLED', 'metadata' => ['service' => 'unrelated.googleapis.com']]]]]],
            'quota' => [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED']]],
        ];
    }

    #[DataProvider('rejected')]
    public function test_errors_never_retry_or_disclose_a_bearer_or_offer_partial_networks(int $status, array $body): void
    {
        Http::fake([self::URL => Http::response($body, $status, ['Location' => 'https://invalid.example/'])]);
        try {
            (new GamReportingNetworkDiscovery)->listNetworks('ephemeral', fn () => $this->fail('Unexpected SOAP fallback'));
            $this->fail('Unexpected successful discovery');
        } catch (GamTransportException $exception) {
            $this->assertStringNotContainsString('ephemeral', $exception->getMessage());
            Http::assertSentCount(1);
        }
    }

    public function test_empty_network_list_is_authoritative(): void
    {
        Http::fake([self::URL => Http::response(['networks' => []])]);
        $this->assertSame([], (new GamReportingNetworkDiscovery)->listNetworks('test', fn () => $this->fail('Unexpected SOAP fallback')));
        Http::assertSentCount(1);
    }

    public function test_repeated_page_token_never_returns_a_truncated_list(): void
    {
        Http::fake([self::URL => Http::response(['networks' => [['networkCode' => '101']], 'nextPageToken' => 'same'])]);
        $this->expectException(GamTransportException::class);
        try {
            (new GamReportingNetworkDiscovery)->listNetworks('test', fn () => $this->fail('Unexpected SOAP fallback'));
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_unavailable_second_page_cannot_mix_rest_and_soap_data(): void
    {
        Http::fake([self::URL => Http::sequence()
            ->push(['networks' => [['networkCode' => '101']], 'nextPageToken' => 'next'])
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)]);
        $this->expectException(GamTransportException::class);
        (new GamReportingNetworkDiscovery)->listNetworks('test', fn () => $this->fail('Unexpected SOAP fallback'));
    }
}
