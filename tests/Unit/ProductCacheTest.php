<?php

namespace Tests\Unit;

use App\Cache\ProductCache;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RedisException;

class ProductCacheTest extends TestCase
{
    public function test_forget_products_logs_redis_failure_and_continues_with_remaining_products(): void
    {
        $exception = new RedisException('Connection lost');
        $taggedCache = $this->createMock(Repository::class);
        $taggedCache->expects($this->exactly(2))->method('forget')->willReturnCallback(
            static function (string $key) use ($exception): bool {
                return match ($key) {
                    'product:12' => throw $exception,
                    'product:34' => true,
                };
            }
        );
        $store = $this->createMock(Repository::class);
        $store->method('supportsTags')->willReturn(true);
        $store->method('tags')->with(['products'])->willReturn($taggedCache);
        $cache = $this->createMock(CacheManager::class);
        $cache->method('store')->willReturn($store);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('商品快取失效失敗', ['product_id' => 12, 'exception' => $exception]);

        (new ProductCache($cache, $logger))->forgetProducts([12, 34]);
    }
}
