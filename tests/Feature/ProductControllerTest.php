<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Product;
use App\Models\ProductSpec;
use App\Models\ProductVariant;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;

class ProductControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
    }

    /**
     * 產品列表：無舊快取時，排除軟刪除商品並穩定排序；超出末頁回傳 200 與空清單。
     */
    public function test_index_orders_and_paginates_visible_products_from_the_database(): void
    {
        $older = Product::factory()->create(['view_counts' => 30]);
        $newer = Product::factory()->create(['view_counts' => 30]);
        $popular = Product::factory()->create(['view_counts' => 50]);
        Product::factory()->create(['view_counts' => 100])->delete();

        foreach ([1 => [$popular->id, $older->id], 2 => [$newer->id]] as $page => $ids) {
            $response = $this->getJson("/api/products?row_counts_per_page=2&page={$page}")
                ->assertOk()
                ->assertJsonPath('meta.current_page', $page)
                ->assertJsonPath('meta.per_page', 2)
                ->assertJsonPath('meta.total', 3)
                ->assertJsonPath('meta.last_page', 2);

            $this->assertSame($ids, array_column($response->json('data'), 'id'));
        }

        $this->getJson('/api/products?row_counts_per_page=2&page=3')
            ->assertOk()
            ->assertJsonStructure(['meta' => ['from', 'to']])
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('meta.total', 3);
    }

    /**
     * 產品詳情：排除軟刪除規格，無圖時使用預設圖；命中快取仍累計瀏覽，商品軟刪除後則回傳 404。
     */
    public function test_show_returns_visible_variants_and_counts_each_view_even_on_cache_hit(): void
    {
        $variant = ProductVariant::factory()->create(['stock_quantity' => 4]);
        $product = $variant->product;
        $product->update(['view_counts' => 15]);
        ProductVariant::factory()->for($product)->create()->delete();
        Redis::shouldReceive('zIncrby')->twice()->with('product_view_counts', 1, (string) $product->id);
        $url = "/api/products/{$product->id}";

        $first = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.view_counts', 15)
            ->assertJsonPath('data.image_path', '/images/products/default.svg')
            ->assertJsonCount(1, 'data.variants')
            ->assertJsonPath('data.variants.0.id', $variant->id)
            ->assertJsonPath('data.variants.0.stock_quantity', 4);

        $product->update(['name' => 'Changed after caching']);
        $this->getJson($url)->assertOk()->assertExactJson($first->json());
        $this->assertSame(15, $product->refresh()->view_counts);

        $product->delete();
        $this->getJson($url)->assertNotFound();
    }

    /**
     * 產品查詢：同一匿名 IP 的列表與詳情共用每分鐘 120 次額度，第 121 次回傳 429，到期後可再次查詢。
     */
    public function test_product_reads_share_the_minute_limit_and_recover_after_expiry(): void
    {
        $product = Product::factory()->create();
        $this->stubProductReadsForRateLimit();
        $this->freezeSecond();
        $detail = "/api/products/{$product->id}";

        for ($count = 0; $count < 60; $count++) {
            $this->getJson('/api/products')->assertOk();
            $this->getJson($detail)->assertOk();
        }

        $this->getJson($detail)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->travel(61)->seconds();
        $this->getJson($detail)->assertOk();
    }

    /**
     * 產品查詢：會員換 IP 不重置分鐘額度；共用同一 IP 的不同會員各有自己的分鐘額度。
     */
    public function test_product_reads_share_the_minute_limit_by_member_across_ips(): void
    {
        $product = Product::factory()->create();
        $member = Member::factory()->create();
        $otherMember = Member::factory()->create();
        $this->stubProductReadsForRateLimit();
        $this->freezeSecond();
        $detail = "/api/products/{$product->id}";

        $this->actingAs($member, 'web')->withServerVariables(['REMOTE_ADDR' => '192.0.2.21']);
        for ($count = 0; $count < 60; $count++) {
            $this->getJson('/api/products')->assertOk();
            $this->getJson($detail)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.22'])
            ->getJson($detail)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');

        $this->actingAs($otherMember, 'web')->withServerVariables(['REMOTE_ADDR' => '192.0.2.21'])
            ->getJson('/api/products')
            ->assertOk();
    }

    /**
     * 產品查詢：列表與詳情共用每 IP 每小時 1,000 次額度，超限不影響其他 IP，且到期後恢復。
     */
    public function test_product_reads_share_the_hour_limit_and_isolate_it_by_ip(): void
    {
        $product = Product::factory()->create();
        $this->stubProductReadsForRateLimit();
        $start = now()->startOfSecond();
        $detail = "/api/products/{$product->id}";
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.21']);

        for ($count = 0; $count < 500; $count++) {
            $this->travelTo($start->copy()->addSeconds(intdiv($count, 60) * 61));
            $this->getJson('/api/products')->assertOk();
            $this->getJson($detail)->assertOk();
        }

        $this->getJson('/api/products')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.22'])->getJson($detail)->assertOk();
        $this->travelTo($start->copy()->addSeconds(3601));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.21'])->getJson('/api/products')->assertOk();
    }

    private function stubProductReadsForRateLimit(): void
    {
        $service = Mockery::mock(ProductService::class);
        $service->shouldReceive('getPopularProducts')->andReturn(['products' => [], 'total_row_counts' => 0]);
        $service->shouldReceive('getProductData')->andReturn([
            'id' => 1,
            'name' => 'Product',
            'description' => '',
            'view_counts' => 0,
            'image_path' => '/images/products/default.svg',
            'variants' => [],
        ]);
        $this->app->instance(ProductService::class, $service);
    }

    /**
     * 商品路由: 非數字 ID 應回傳 404，不得轉型後查詢或修改有效商品。
     */
    public function test_product_routes_reject_non_numeric_identifiers(): void
    {
        $product = Product::factory()->create();
        $before = $product->refresh()->getAttributes();
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getProductData')->never();
        $this->app->instance(ProductService::class, $productService);

        foreach (['not-a-product', "-{$product->id}", "{$product->id}.5"] as $identifier) {
            foreach (['GET', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $this->json($method, "/api/products/{$identifier}")->assertNotFound();
            }
        }

        $this->assertSame($before, $product->refresh()->getAttributes());
    }

    /**
     * 產品列表：資料格式錯誤時應回傳 422。
     */
    public function test_index_returns_422_when_validation_fails(): void
    {
        $response = $this->getJson('/api/products?row_counts_per_page=31&page=0');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['row_counts_per_page', 'page']);
    }

    /**
     * 產品列表：驗證失敗時不應呼叫 service。
     */
    public function test_index_does_not_call_service_when_validation_fails(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')->never();

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products?row_counts_per_page=abc&page=0');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['row_counts_per_page', 'page']);
    }

    /**
     * 產品列表：未帶參數時應使用預設分頁參數並回傳資源集合。
     */
    public function test_index_uses_default_parameters_and_returns_resource_collection(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(10, 1)
            ->andReturn([
                'products' => [
                    [
                        'id' => 11,
                        'name' => '產品A',
                        'description' => '產品A描述',
                        'view_counts' => 55,
                        'image_path' => '/storage/images/products/a.png',
                        'variants' => [],
                    ],
                ],
                'total_row_counts' => 1,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products');

        $response->assertOk()
            ->assertJsonPath('data.0.id', 11)
            ->assertJsonPath('data.0.name', '產品A')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 1);
    }

    /**
     * 產品列表：帶入自訂分頁參數時應正確呼叫 service 並回傳分頁資訊。
     */
    public function test_index_passes_custom_parameters_to_service_and_returns_pagination_meta(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(3, 2)
            ->andReturn([
                'products' => [
                    [
                        'id' => 21,
                        'name' => '產品B',
                        'description' => '產品B描述',
                        'view_counts' => 88,
                        'image_path' => '/storage/images/products/b.png',
                        'variants' => [],
                    ],
                    [
                        'id' => 22,
                        'name' => '產品C',
                        'description' => '產品C描述',
                        'view_counts' => 66,
                        'image_path' => '/storage/images/products/c.png',
                        'variants' => [],
                    ],
                ],
                'total_row_counts' => 8,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products?row_counts_per_page=3&page=2');

        $response->assertOk()
            ->assertJsonPath('data.0.id', 21)
            ->assertJsonPath('data.1.id', 22)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonPath('meta.total', 8);
    }

    /**
     * 產品列表：row_counts_per_page 允許最小邊界值 1。
     */
    public function test_index_accepts_minimum_row_count_boundary(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(1, 1)
            ->andReturn([
                'products' => [],
                'total_row_counts' => 0,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products?row_counts_per_page=1');

        $response->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 0);
    }

    /**
     * 產品列表：row_counts_per_page 允許最大邊界值 30。
     */
    public function test_index_accepts_maximum_row_count_boundary(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(30, 1)
            ->andReturn([
                'products' => [],
                'total_row_counts' => 0,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products?row_counts_per_page=30');

        $response->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 30)
            ->assertJsonPath('meta.total', 0);
    }

    /**
     * 產品列表：僅帶 row_counts_per_page 時，page 應使用預設值。
     */
    public function test_index_uses_default_page_when_only_row_count_is_provided(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(5, 1)
            ->andReturn([
                'products' => [],
                'total_row_counts' => 0,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products?row_counts_per_page=5');

        $response->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonPath('meta.total', 0);
    }

    /**
     * 產品列表：僅帶 page 時，row_counts_per_page 應使用預設值。
     */
    public function test_index_uses_default_row_count_when_only_page_is_provided(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(10, 3)
            ->andReturn([
                'products' => [],
                'total_row_counts' => 0,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products?page=3');

        $response->assertOk()
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 0);
    }

    /**
     * 產品列表：應回傳完整 ProductResource 欄位。
     */
    public function test_index_returns_full_product_resource_fields(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->with(10, 1)
            ->andReturn([
                'products' => [
                    [
                        'id' => 31,
                        'name' => '產品E',
                        'description' => '產品E描述',
                        'view_counts' => 101,
                        'image_path' => '/storage/images/products/e.png',
                        'variants' => [[
                            'id' => 91,
                            'product_spec_id' => 9,
                            'sku' => 'PRODUCT-E-BLACK-M',
                            'price' => 599,
                            'stock_quantity' => 12,
                            'spec' => ['color' => '黑', 'size' => 3],
                        ]],
                    ],
                ],
                'total_row_counts' => 1,
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products');

        $response->assertOk()
            ->assertJsonPath('data.0.id', 31)
            ->assertJsonPath('data.0.name', '產品E')
            ->assertJsonPath('data.0.description', '產品E描述')
            ->assertJsonPath('data.0.view_counts', 101)
            ->assertJsonPath('data.0.image_path', '/storage/images/products/e.png')
            ->assertJsonPath('data.0.variants.0.id', 91)
            ->assertJsonPath('data.0.variants.0.product_spec_id', 9)
            ->assertJsonPath('data.0.variants.0.sku', 'PRODUCT-E-BLACK-M')
            ->assertJsonPath('data.0.variants.0.price', 599)
            ->assertJsonPath('data.0.variants.0.stock_quantity', 12)
            ->assertJsonPath('data.0.variants.0.spec.color', '黑')
            ->assertJsonPath('data.0.variants.0.spec.size', 3);
    }

    /**
     * 產品列表：查詢失敗時回傳通用 500，不偽裝成空列表或暴露內部錯誤。
     */
    public function test_index_returns_500_when_service_throws_unexpected_exception(): void
    {
        config()->set('app.debug', false);

        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getPopularProducts')
            ->once()
            ->andThrow(new \RuntimeException('unexpected error'));
        $this->app->instance(ProductService::class, $productService);

        $this->getJson('/api/products')
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'Server Error']);
    }

    /**
     * 單一產品：產品存在時應呼叫 service 並回傳資源內容。
     */
    public function test_show_returns_product_resource_when_product_exists(): void
    {
        $productSpec = ProductSpec::query()->create([
            'color' => '藍',
            'size' => 3,
        ]);

        $product = Product::query()->create([
            'name' => '產品D',
            'description' => '產品D描述',
            'view_counts' => 10,
        ]);
        $productVariant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'product_spec_id' => $productSpec->id,
            'price' => 499,
        ]);

        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getProductData')
            ->once()
            ->with(Mockery::on(fn (Product $boundProduct): bool => $boundProduct->id === $product->id))
            ->andReturn([
                'id' => $product->id,
                'name' => '產品D',
                'description' => '產品D描述',
                'view_counts' => 11,
                'image_path' => '/storage/images/products/d.png',
                'variants' => [[
                    'id' => $productVariant->id,
                    'product_spec_id' => $productSpec->id,
                    'sku' => $productVariant->sku,
                    'price' => 499,
                    'stock_quantity' => $productVariant->stock_quantity,
                    'spec' => ['color' => '藍', 'size' => 3],
                ]],
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products/'.$product->id);

        $response->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.name', '產品D')
            ->assertJsonPath('data.view_counts', 11);
    }

    /**
     * 單一產品：產品不存在時應回傳 404，且不呼叫 service。
     */
    public function test_show_returns_404_when_product_not_found(): void
    {
        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getProductData')->never();

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products/999999');

        $response->assertStatus(404);
    }

    /**
     * 單一產品：應回傳完整 ProductResource 欄位。
     */
    public function test_show_returns_full_product_resource_fields(): void
    {
        $productSpec = ProductSpec::query()->create([
            'color' => '黑',
            'size' => 2,
        ]);

        $product = Product::query()->create([
            'name' => '產品F',
            'description' => '產品F描述',
            'view_counts' => 19,
        ]);
        $productVariant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'product_spec_id' => $productSpec->id,
            'sku' => 'PRODUCT-F-BLACK-S',
            'price' => 699,
            'stock_quantity' => 7,
        ]);

        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getProductData')
            ->once()
            ->with(Mockery::on(fn (Product $boundProduct): bool => $boundProduct->id === $product->id))
            ->andReturn([
                'id' => $product->id,
                'name' => '產品F',
                'description' => '產品F描述',
                'view_counts' => 20,
                'image_path' => '/storage/images/products/f.png',
                'variants' => [[
                    'id' => $productVariant->id,
                    'product_spec_id' => $productSpec->id,
                    'sku' => 'PRODUCT-F-BLACK-S',
                    'price' => 699,
                    'stock_quantity' => 7,
                    'spec' => ['color' => '黑', 'size' => 2],
                ]],
            ]);

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products/'.$product->id);

        $response->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.name', '產品F')
            ->assertJsonPath('data.description', '產品F描述')
            ->assertJsonPath('data.view_counts', 20)
            ->assertJsonPath('data.image_path', '/storage/images/products/f.png')
            ->assertJsonPath('data.variants.0.id', $productVariant->id)
            ->assertJsonPath('data.variants.0.product_spec_id', $productSpec->id)
            ->assertJsonPath('data.variants.0.sku', 'PRODUCT-F-BLACK-S')
            ->assertJsonPath('data.variants.0.price', 699)
            ->assertJsonPath('data.variants.0.stock_quantity', 7)
            ->assertJsonPath('data.variants.0.spec.color', '黑')
            ->assertJsonPath('data.variants.0.spec.size', 2);
    }

    /**
     * 單一產品：當 service 發生未預期錯誤時應回傳 500。
     */
    public function test_show_returns_500_when_service_throws_unexpected_exception(): void
    {
        $productSpec = ProductSpec::query()->create([
            'color' => '白',
            'size' => 1,
        ]);

        $product = Product::query()->create([
            'name' => '產品G',
            'description' => '產品G描述',
            'view_counts' => 3,
        ]);

        $productService = Mockery::mock(ProductService::class);
        $productService->shouldReceive('getProductData')
            ->once()
            ->andThrow(new \RuntimeException('unexpected error'));

        $this->app->instance(ProductService::class, $productService);

        $response = $this->getJson('/api/products/'.$product->id);

        $response->assertStatus(500);
    }

    /**
     * 建立產品：目前尚未實作，應回傳空內容 200。
     */
    public function test_store_returns_empty_200_response_for_not_implemented_endpoint(): void
    {
        $response = $this->postJson('/api/products', []);

        $response->assertOk();
        $this->assertSame('', $response->getContent());
    }

    /**
     * 更新產品：目前尚未實作，應回傳空內容 200。
     */
    public function test_update_returns_empty_200_response_for_not_implemented_endpoint(): void
    {
        $response = $this->putJson('/api/products/1', []);

        $response->assertOk();
        $this->assertSame('', $response->getContent());
    }

    /**
     * 刪除產品：目前尚未實作，應回傳空內容 200。
     */
    public function test_destroy_returns_empty_200_response_for_not_implemented_endpoint(): void
    {
        $response = $this->deleteJson('/api/products/1');

        $response->assertOk();
        $this->assertSame('', $response->getContent());
    }
}
