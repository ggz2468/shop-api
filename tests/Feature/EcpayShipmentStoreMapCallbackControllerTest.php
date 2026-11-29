<?php

namespace Tests\Feature;

use App\Enums\Shipment\Provider;
use App\Enums\ShipmentStoreMapRequest\StoreType;
use App\Models\Member;
use App\Models\ShipmentStoreMapRequest;
use App\Services\EcpayShipmentStoreMapCallbackService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\RunsConcurrentRequests;
use Tests\TestCase;

class EcpayShipmentStoreMapCallbackControllerTest extends TestCase
{
    use RefreshDatabase;
    use RunsConcurrentRequests;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();

        parent::tearDown();
    }

    /**
     * 綠界電子地圖回呼：有效選店結果應更新選擇請求並導回前端結帳頁。
     */
    public function test_callback_processes_valid_store_selection_and_redirects_to_checkout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $shipmentStoreMapRequest = $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL01',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_001',
            'expires_at' => Carbon::parse('2026-09-11 12:30:00'),
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => ' SMR20260911REAL01 ',
            'CVSStoreID' => ' 991182 ',
            'CVSStoreName' => ' 測試門市 ',
            'CVSAddress' => ' 台北市中正區測試路1號 ',
            'ExtraData' => ' STORE_MAP_SELECTION_TOKEN_001 ',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertRedirect('http://localhost/checkout');

        $shipmentStoreMapRequest->refresh();
        $this->assertSame('991182', $shipmentStoreMapRequest->selected_store_code);
        $this->assertSame('測試門市', $shipmentStoreMapRequest->selected_store_name);
        $this->assertSame('台北市中正區測試路1號', $shipmentStoreMapRequest->selected_store_address);
        $this->assertSame('SMR20260911REAL01', $shipmentStoreMapRequest->response_payload['MerchantTradeNo']);
        $this->assertSame('991182', $shipmentStoreMapRequest->response_payload['CVSStoreID']);
        $this->assertSame('STORE_MAP_SELECTION_TOKEN_001', $shipmentStoreMapRequest->response_payload['ExtraData']);
        $this->assertArrayNotHasKey('CheckMacValue', $shipmentStoreMapRequest->response_payload);
    }

    /**
     * 綠界電子地圖回呼：相同結果重送或同 token 改送另一家門市時均不覆寫。
     */
    #[DataProvider('repeatedStoreSelectionProvider')]
    public function test_callback_does_not_replace_the_first_selection(array $overrides): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $selection = $this->createShipmentStoreMapRequest();
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => $selection->merchant_trade_no,
            'ExtraData' => $selection->selection_token,
        ]);
        $uri = '/api/shipment-store-map-callbacks/ecpay';

        $this->post($uri, $payload)->assertRedirect('http://localhost/checkout');
        $original = $selection->refresh()->getAttributes();
        $this->assertSame('991182', $selection->selected_store_code);
        $this->travel(1)->seconds();

        $this->post($uri, array_replace($payload, $overrides))->assertRedirect('http://localhost/checkout');

        $this->assertSame($original, $selection->refresh()->getAttributes());
    }

    public static function repeatedStoreSelectionProvider(): array
    {
        return [
            'same store' => [[]],
            'different store' => [[
                'CVSStoreID' => '001234',
                'CVSStoreName' => '另一間門市',
                'CVSAddress' => '台北市中正區測試路2號',
            ]],
        ];
    }

    /**
     * 綠界電子地圖回呼：即使先查到空白狀態，也不得覆寫查詢後已寫入的結果。
     */
    public function test_callback_preserves_a_selection_written_between_its_read_and_update(): void
    {
        $this->setEcpayLogisticsConfig();
        $selection = $this->createShipmentStoreMapRequest();
        $winnerPayload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => $selection->merchant_trade_no,
            'ExtraData' => $selection->selection_token,
        ]);
        $winnerStored = false;

        DB::listen(static function (QueryExecuted $query) use ($selection, $winnerPayload, &$winnerStored): void {
            if ($winnerStored || ! preg_match('/^select\b.*\bfrom\s+[`"]?shipment_store_map_requests\b/i', $query->sql)) {
                return;
            }

            $winnerStored = true;
            $selection->update([
                'selected_store_code' => $winnerPayload['CVSStoreID'],
                'selected_store_name' => $winnerPayload['CVSStoreName'],
                'selected_store_address' => $winnerPayload['CVSAddress'],
                'response_payload' => $winnerPayload,
            ]);
        });

        $this->post('/api/shipment-store-map-callbacks/ecpay', array_replace($winnerPayload, [
            'CVSStoreID' => '001234',
            'CVSStoreName' => '另一間門市',
            'CVSAddress' => '台北市中正區測試路2號',
        ]))->assertRedirect('http://localhost/checkout');

        $this->assertTrue($winnerStored);
        $selection->refresh();
        $this->assertSame($winnerPayload['CVSStoreID'], $selection->selected_store_code);
        $this->assertSame($winnerPayload['CVSStoreName'], $selection->selected_store_name);
        $this->assertSame($winnerPayload['CVSAddress'], $selection->selected_store_address);
        $this->assertEquals($winnerPayload, $selection->response_payload);
    }

    /**
     * 綠界電子地圖回呼：兩個 MySQL 連線競爭相同 token 時，等待方不得覆寫。
     */
    public function test_concurrent_callback_waits_and_preserves_the_committed_selection(): void
    {
        $name = 'store_map_callback_concurrency';
        $this->assertSame('mysql', DB::connection()->getDriverName());
        config()->set("database.connections.{$name}", config('database.connections.'.config('database.default')));
        $connection = DB::connection($name);

        try {
            $member = Member::factory()->connection($name)->create();
            $selection = ShipmentStoreMapRequest::on($name)->create([
                'member_id' => $member->id,
                'provider' => Provider::ECPAY_LOGISTICS->value,
                'store_type' => StoreType::UNIMART->value,
                'merchant_trade_no' => 'SMR20260911RACE01',
                'selection_token' => 'STORE_MAP_SELECTION_RACE',
                'expires_at' => now()->addMinutes(30),
            ]);
            $winner = $this->validStoreMapCallbackPayload([
                'MerchantTradeNo' => $selection->merchant_trade_no,
                'ExtraData' => $selection->selection_token,
            ]);
            $first = $this->startStoreMapCallback($winner, true);
            $this->waitForMarker($first, 'BEFORE_COMMIT');
            $this->assertNull($selection->refresh()->selected_store_code);

            $second = $this->startStoreMapCallback(array_replace($winner, [
                'CVSStoreID' => '001234',
                'CVSStoreName' => '另一間門市',
                'CVSAddress' => '台北市中正區測試路2號',
            ]), false);
            $this->waitForMarker($second, 'BEFORE_UPDATE');
            $this->assertSame(1, preg_match('/^CONNECTION_ID:(\d+)$/m', $second->getOutput(), $matches));
            $deadline = hrtime(true) + 5_000_000_000;

            do {
                $query = $connection->table('information_schema.PROCESSLIST')
                    ->where('ID', (int) $matches[1])
                    ->value('INFO');
                $waiting = is_string($query) && str_starts_with(strtolower($query), 'update `shipment_store_map_requests`');
                if ($waiting) {
                    break;
                }

                usleep(10000);
            } while ($second->isRunning() && hrtime(true) < $deadline);

            $this->assertTrue($waiting, 'MySQL must receive the competing UPDATE before the first callback commits.');
            $this->assertStringNotContainsString('RESULT:', $second->getOutput());
            $this->continueRequest($first);

            $expected = ['status' => 302, 'location' => 'http://localhost/checkout'];
            $this->assertSame($expected, $this->response($first));
            $this->assertSame($expected, $this->response($second));
            $selection->refresh();
            $this->assertSame($winner['CVSStoreID'], $selection->selected_store_code);
            $this->assertSame($winner['CVSStoreName'], $selection->selected_store_name);
            $this->assertSame($winner['CVSAddress'], $selection->selected_store_address);
            $this->assertEquals($winner, $selection->response_payload);
        } finally {
            $this->stopRequestProcesses();
            if (isset($selection)) {
                $selection->delete();
            }
            if (isset($member)) {
                $member->forceDelete();
            }
            DB::purge($name);
        }
    }

    /**
     * 綠界電子地圖回呼：部分保存的歷史門市資料不得當成空白請求覆寫。
     */
    public function test_callback_does_not_overwrite_an_incomplete_selection(): void
    {
        $this->setEcpayLogisticsConfig();
        $selection = $this->createShipmentStoreMapRequest(['selected_store_code' => '005678']);
        $original = $selection->refresh()->getAttributes();

        $this->post('/api/shipment-store-map-callbacks/ecpay', $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => $selection->merchant_trade_no,
            'ExtraData' => $selection->selection_token,
        ]))->assertInternalServerError()->assertContent('0|Internal Server Error');

        $this->assertSame($original, $selection->refresh()->getAttributes());
    }

    /**
     * 綠界電子地圖回呼：缺少必要欄位時應拒絕 callback。
     */
    public function test_callback_rejects_missing_required_field(): void
    {
        $this->setEcpayLogisticsConfig();
        $payload = $this->validStoreMapCallbackPayload([
            'CVSStoreID' => '',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(400)
            ->assertSeeText('0|Missing required field: CVSStoreID');
    }

    /**
     * 綠界電子地圖回呼：MerchantID 不符合設定時應拒絕 callback。
     */
    public function test_callback_rejects_invalid_merchant_id(): void
    {
        $this->setEcpayLogisticsConfig();
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantID' => '9999999',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(400)
            ->assertSeeText('0|Invalid MerchantID');
    }

    /**
     * 綠界電子地圖回呼：找不到對應選擇請求時應拒絕 callback。
     */
    public function test_callback_rejects_unknown_store_map_request(): void
    {
        $this->setEcpayLogisticsConfig();
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911UNKNOWN',
            'ExtraData' => 'STORE_MAP_SELECTION_UNKNOWN',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(404)
            ->assertSeeText('0|Shipment store map request not found');
    }

    /**
     * 綠界電子地圖回呼：選店識別碼不符合特店交易編號時應拒絕 callback。
     */
    public function test_callback_rejects_mismatched_selection_token_without_updating_store_selection(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $shipmentStoreMapRequest = $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL05',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_005',
            'expires_at' => Carbon::parse('2026-09-11 12:30:00'),
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911REAL05',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_OTHER',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(404)
            ->assertSeeText('0|Shipment store map request not found');

        $shipmentStoreMapRequest->refresh();
        $this->assertNull($shipmentStoreMapRequest->selected_store_code);
        $this->assertNull($shipmentStoreMapRequest->response_payload);
    }

    /**
     * 綠界電子地圖回呼：選擇請求已過期時不應更新選店資料。
     */
    public function test_callback_rejects_expired_store_map_request(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $shipmentStoreMapRequest = $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL03',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_003',
            'expires_at' => Carbon::parse('2026-09-11 11:59:59'),
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911REAL03',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_003',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(400)
            ->assertSeeText('0|Shipment store map request expired');

        $shipmentStoreMapRequest->refresh();
        $this->assertNull($shipmentStoreMapRequest->selected_store_code);
        $this->assertNull($shipmentStoreMapRequest->response_payload);
    }

    /**
     * 綠界電子地圖回呼：回傳物流子類型與原選擇超商不符時不應更新選店資料。
     */
    public function test_callback_rejects_logistics_sub_type_mismatch_without_updating_store_selection(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $shipmentStoreMapRequest = $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL06',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_006',
            'store_type' => StoreType::FAMI->value,
            'expires_at' => Carbon::parse('2026-09-11 12:30:00'),
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911REAL06',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_006',
            'LogisticsSubType' => 'UNIMARTC2C',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(400)
            ->assertSeeText('0|LogisticsSubType mismatch');

        $shipmentStoreMapRequest->refresh();
        $this->assertNull($shipmentStoreMapRequest->selected_store_code);
        $this->assertNull($shipmentStoreMapRequest->response_payload);
    }

    /**
     * 綠界電子地圖回呼：未設定過期時間的選擇請求仍可完成選店。
     */
    public function test_callback_allows_store_map_request_without_expiration_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $shipmentStoreMapRequest = $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL07',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_007',
            'expires_at' => null,
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911REAL07',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_007',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertRedirect('http://localhost/checkout');

        $shipmentStoreMapRequest->refresh();
        $this->assertSame('991182', $shipmentStoreMapRequest->selected_store_code);
        $this->assertSame('測試門市', $shipmentStoreMapRequest->selected_store_name);
        $this->assertSame('台北市中正區測試路1號', $shipmentStoreMapRequest->selected_store_address);
    }

    /**
     * 綠界電子地圖回呼：剛好在過期時間當下收到 callback 時仍可完成選店。
     */
    public function test_callback_allows_store_map_request_at_exact_expiration_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        $shipmentStoreMapRequest = $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL08',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_008',
            'expires_at' => Carbon::parse('2026-09-11 12:00:00'),
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911REAL08',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_008',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertRedirect('http://localhost/checkout');

        $shipmentStoreMapRequest->refresh();
        $this->assertSame('991182', $shipmentStoreMapRequest->selected_store_code);
        $this->assertSame('測試門市', $shipmentStoreMapRequest->selected_store_name);
        $this->assertSame('台北市中正區測試路1號', $shipmentStoreMapRequest->selected_store_address);
    }

    /**
     * 綠界電子地圖回呼：缺少前端導向網址設定時應回覆伺服器錯誤。
     */
    public function test_callback_returns_server_error_when_client_redirect_url_is_not_configured(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-11 12:00:00'));
        $this->setEcpayLogisticsConfig();
        config()->set('services.ecpay_logistics.store_map_client_redirect_url', null);
        $this->createShipmentStoreMapRequest([
            'merchant_trade_no' => 'SMR20260911REAL04',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_004',
            'expires_at' => Carbon::parse('2026-09-11 12:30:00'),
        ]);
        $payload = $this->validStoreMapCallbackPayload([
            'MerchantTradeNo' => 'SMR20260911REAL04',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_004',
        ]);

        $response = $this->post('/api/shipment-store-map-callbacks/ecpay', $payload);

        $response->assertStatus(500)
            ->assertSeeText('0|Internal Server Error');
    }

    /**
     * 綠界電子地圖回呼：同一筆選店識別碼會套用 RateLimiter。
     */
    public function test_callback_is_rate_limited_by_extra_data(): void
    {
        $payload = $this->validStoreMapCallbackPayload([
            'ExtraData' => 'STORE_MAP_RATE_LIMIT_TOKEN_001',
        ]);

        $service = Mockery::mock(EcpayShipmentStoreMapCallbackService::class);
        $service->shouldReceive('handle')
            ->times(30)
            ->with($payload)
            ->andReturn([
                'status' => 302,
                'redirect_url' => 'http://localhost/checkout',
            ]);

        $this->app->instance(EcpayShipmentStoreMapCallbackService::class, $service);

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->post('/api/shipment-store-map-callbacks/ecpay', $payload)->assertRedirect('http://localhost/checkout');
        }

        $this->post('/api/shipment-store-map-callbacks/ecpay', $payload)->assertStatus(429);
    }

    /**
     * 綠界電子地圖回呼：不同選店識別碼不應互相消耗選店層級的限制。
     */
    public function test_callback_rate_limit_uses_separate_bucket_for_each_extra_data(): void
    {
        $firstPayload = $this->validStoreMapCallbackPayload([
            'ExtraData' => 'STORE_MAP_RATE_LIMIT_TOKEN_002',
        ]);
        $secondPayload = $this->validStoreMapCallbackPayload([
            'ExtraData' => 'STORE_MAP_RATE_LIMIT_TOKEN_003',
        ]);

        $service = Mockery::mock(EcpayShipmentStoreMapCallbackService::class);
        $service->shouldReceive('handle')
            ->times(30)
            ->with($firstPayload)
            ->andReturn([
                'status' => 302,
                'redirect_url' => 'http://localhost/checkout',
            ]);
        $service->shouldReceive('handle')
            ->once()
            ->with($secondPayload)
            ->andReturn([
                'status' => 302,
                'redirect_url' => 'http://localhost/checkout',
            ]);

        $this->app->instance(EcpayShipmentStoreMapCallbackService::class, $service);

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->post('/api/shipment-store-map-callbacks/ecpay', $firstPayload)->assertRedirect('http://localhost/checkout');
        }

        $this->post('/api/shipment-store-map-callbacks/ecpay', $secondPayload)->assertRedirect('http://localhost/checkout');
    }

    /**
     * 綠界電子地圖回呼：同一 IP 的總量限制跨選店識別碼計算。
     */
    public function test_callback_enforces_the_ip_limit_across_selection_tokens(): void
    {
        config()->set('cache.default', 'array');
        $this->freezeTime();
        $service = Mockery::mock(EcpayShipmentStoreMapCallbackService::class);
        $service->shouldReceive('handle')->times(301)->andReturn([
            'status' => 302,
            'redirect_url' => 'http://localhost/checkout',
        ]);
        $this->app->instance(EcpayShipmentStoreMapCallbackService::class, $service);
        $uri = '/api/shipment-store-map-callbacks/ecpay';
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.61']);

        for ($number = 1; $number <= 300; $number++) {
            $this->post($uri, $this->validStoreMapCallbackPayload([
                'ExtraData' => sprintf('STORE_MAP_RATE_LIMIT_TOKEN_%03d', $number),
            ]))->assertRedirect('http://localhost/checkout');
        }

        $payload = $this->validStoreMapCallbackPayload(['ExtraData' => 'STORE_MAP_RATE_LIMIT_TOKEN_301']);
        $this->post($uri, $payload)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.62'])->post($uri, $payload)->assertRedirect('http://localhost/checkout');
    }

    /**
     * 綠界電子地圖回呼：缺少選店識別碼時會退回以 IP 套用 RateLimiter。
     */
    public function test_callback_without_extra_data_is_rate_limited_by_ip(): void
    {
        $payload = $this->validStoreMapCallbackPayload([
            'ExtraData' => '',
        ]);

        $service = Mockery::mock(EcpayShipmentStoreMapCallbackService::class);
        $service->shouldReceive('handle')
            ->times(30)
            ->with($payload)
            ->andReturn([
                'status' => 400,
                'content' => '0|Missing required field: ExtraData',
            ]);

        $this->app->instance(EcpayShipmentStoreMapCallbackService::class, $service);

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->post('/api/shipment-store-map-callbacks/ecpay', $payload)->assertStatus(400);
        }

        $this->post('/api/shipment-store-map-callbacks/ecpay', $payload)->assertStatus(429);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createShipmentStoreMapRequest(array $attributes = []): ShipmentStoreMapRequest
    {
        return ShipmentStoreMapRequest::query()->create(array_merge([
            'member_id' => Member::factory()->create()->id,
            'provider' => Provider::ECPAY_LOGISTICS->value,
            'store_type' => StoreType::UNIMART->value,
            'merchant_trade_no' => 'SMR20260911REAL00',
            'selection_token' => 'STORE_MAP_SELECTION_TOKEN_000',
            'request_payload' => null,
            'checkout_payload' => null,
            'response_payload' => null,
            'selected_store_code' => null,
            'selected_store_name' => null,
            'selected_store_address' => null,
            'expires_at' => now()->addMinutes(30),
        ], $attributes));
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function validStoreMapCallbackPayload(array $overrides = []): array
    {
        return array_merge([
            'MerchantID' => '2000132',
            'MerchantTradeNo' => 'SMR202609110000',
            'LogisticsSubType' => 'UNIMARTC2C',
            'CVSStoreID' => '991182',
            'CVSStoreName' => '測試門市',
            'CVSAddress' => '台北市中正區測試路1號',
            'CVSTelephone' => '0212345678',
            'CVSOutSide' => '0',
            'ExtraData' => 'STORE_MAP_SELECTION_TOKEN_000',
        ], $overrides);
    }

    private function setEcpayLogisticsConfig(): void
    {
        config()->set('services.ecpay_logistics.merchant_id', '2000132');
        config()->set('services.ecpay_logistics.store_map_client_redirect_url', 'http://localhost/checkout');
    }

    private function startStoreMapCallback(array $payload, bool $pauseBeforeCommit): Process
    {
        $script = self::requestGateScript().<<<'PHP'
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$payload = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
config()->set([
    'cache.default' => 'array',
    'services.ecpay_logistics.merchant_id' => $payload['MerchantID'],
    'services.ecpay_logistics.store_map_client_redirect_url' => 'http://localhost/checkout',
]);
$connection = \Illuminate\Support\Facades\DB::connection();
$connection->statement('SET SESSION innodb_lock_wait_timeout = 10');
echo 'CONNECTION_ID:'.$connection->scalar('SELECT CONNECTION_ID()')."\n";
flush();
$connection->beforeExecuting(static function ($sql): void {
    if (str_starts_with(strtolower($sql), 'update `shipment_store_map_requests`')) {
        echo "BEFORE_UPDATE\n";
        flush();
    }
});
$request = \Illuminate\Http\Request::create('/api/shipment-store-map-callbacks/ecpay', 'POST', $payload);
if ($argv[3] === 'pause') {
    $connection->beginTransaction();
}
$response = $kernel->handle($request);
if ($argv[3] === 'pause') {
    if ($response->getStatusCode() !== 302) {
        throw new \RuntimeException('First callback did not reach the successful write: '.$response->getContent());
    }
    echo "BEFORE_COMMIT\n";
    flush();
    $gate();
    $connection->commit();
}
$kernel->terminate($request, $response);
echo 'RESULT:'.json_encode([
    'status' => $response->getStatusCode(),
    'location' => $response->headers->get('Location'),
], JSON_THROW_ON_ERROR)."\n";
PHP;

        return $this->startRequestProcess($script, [
            json_encode($payload, JSON_THROW_ON_ERROR),
            $pauseBeforeCommit ? 'pause' : 'continue',
        ]);
    }
}
