<?php

namespace Tests\Feature;

use App\Enums\Order\PaymentMethod;
use App\Enums\Order\ShippingMethod;
use App\Enums\Order\StoreType;
use Tests\TestCase;

class OrderOptionsControllerTest extends TestCase
{
    /**
     * 訂單選項: 訪客可以取得建立訂單所需選項。
     */
    public function test_guest_can_get_order_options(): void
    {
        $response = $this->getJson('/api/orders/options');

        $response->assertOk()
            ->assertExactJson([
                'data' => [
                    'order_statuses' => [
                        ['value' => 1, 'code' => 'CANCELED', 'label' => '已取消'],
                        ['value' => 2, 'code' => 'COMPLETED', 'label' => '已完成'],
                        ['value' => 3, 'code' => 'STOCKING', 'label' => '產品備貨中'],
                        ['value' => 4, 'code' => 'DELIVERING', 'label' => '產品配送中'],
                        ['value' => 5, 'code' => 'DELIVERED', 'label' => '產品已送達'],
                    ],
                    'payment_statuses' => [
                        ['value' => 1, 'code' => 'UNPAID', 'label' => '未付款'],
                        ['value' => 2, 'code' => 'PENDING', 'label' => '付款處理中'],
                        ['value' => 3, 'code' => 'PAID', 'label' => '已付款'],
                        ['value' => 4, 'code' => 'FAILED', 'label' => '付款失敗'],
                        ['value' => 5, 'code' => 'REFUNDED', 'label' => '已退款'],
                    ],
                    'payment_methods' => [
                        [
                            'value' => PaymentMethod::CREDIT_CARD->value,
                            'code' => PaymentMethod::CREDIT_CARD->name,
                            'label' => '信用卡',
                        ],
                        [
                            'value' => PaymentMethod::ATM->value,
                            'code' => PaymentMethod::ATM->name,
                            'label' => 'ATM 轉帳',
                        ],
                        [
                            'value' => PaymentMethod::CVS->value,
                            'code' => PaymentMethod::CVS->name,
                            'label' => '超商代碼',
                        ],
                        [
                            'value' => PaymentMethod::BARCODE->value,
                            'code' => PaymentMethod::BARCODE->name,
                            'label' => '超商條碼',
                        ],
                    ],
                    'shipping_methods' => [
                        [
                            'value' => ShippingMethod::HOME_DELIVERY->value,
                            'code' => ShippingMethod::HOME_DELIVERY->name,
                            'label' => '宅配',
                        ],
                        [
                            'value' => ShippingMethod::CONVENIENCE_STORE->value,
                            'code' => ShippingMethod::CONVENIENCE_STORE->name,
                            'label' => '超商取貨',
                        ],
                    ],
                    'store_types' => [
                        [
                            'value' => StoreType::UNIMART->value,
                            'code' => StoreType::UNIMART->name,
                            'label' => '7-ELEVEN',
                        ],
                        [
                            'value' => StoreType::FAMI->value,
                            'code' => StoreType::FAMI->name,
                            'label' => '全家便利商店',
                        ],
                        [
                            'value' => StoreType::HILIFE->value,
                            'code' => StoreType::HILIFE->name,
                            'label' => '萊爾富',
                        ],
                    ],
                    'defaults' => [
                        'payment_method' => PaymentMethod::CREDIT_CARD->value,
                        'shipping_method' => ShippingMethod::HOME_DELIVERY->value,
                    ],
                ],
            ]);
    }

    /**
     * 訂單選項: 訪客分鐘額度依 IP 隔離，第 121 次受限，到期後恢復。
     */
    public function test_order_options_are_rate_limited(): void
    {
        config()->set('cache.default', 'array');
        $this->freezeTime();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.41']);

        for ($attempt = 0; $attempt < 120; $attempt++) {
            $this->getJson('/api/orders/options')->assertOk();
        }

        $this->getJson('/api/orders/options')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.42'])
            ->getJson('/api/orders/options')->assertOk();

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.41'])
            ->getJson('/api/orders/options')->assertOk();
    }

    /**
     * 訂單選項: IP 小時額度跨分鐘累計，第 1001 次受限，分鐘額度刷新不能解除。
     */
    public function test_order_options_enforce_the_ip_hour_limit_until_it_expires(): void
    {
        config()->set('cache.default', 'array');
        $this->freezeTime();
        $startedAt = now()->toImmutable();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.43']);

        for ($attempt = 0; $attempt < 1000; $attempt++) {
            if ($attempt > 0 && $attempt % 120 === 0) {
                $this->travel(61)->seconds();
            }

            $this->getJson('/api/orders/options')->assertOk();
        }

        $this->getJson('/api/orders/options')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->getJson('/api/orders/options')->assertTooManyRequests();

        $this->travelTo($startedAt->addSeconds(3601));
        $this->getJson('/api/orders/options')->assertOk();
    }
}
