<?php

namespace App\Services;

use App\Repositories\ProductVariantRepository;
use App\Stores\CartStore;
use App\Support\MemberCartLock;
use Closure;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Psr\Log\LoggerInterface;
use Throwable;

class CartService
{
    public function __construct(
        private CartStore $cartStore,
        private ProductVariantRepository $productVariantRepository,
        private CacheManager $cache,
        private LoggerInterface $logger,
    ) {}

    /**
     * 取得會員購物車內容，並附上各品項的產品名稱與圖片
     *
     * @return array<int, array{product_variant_id: int, quantity: int, product_name: string|null, product_image_path: string}>
     */
    public function getCartItems(int $memberId): array
    {
        $items = $this->cartStore->getItems($memberId);

        if ($items === []) {
            return [];
        }

        $variants = $this->productVariantRepository->findManyWithProductImages(array_column($items, 'product_variant_id'));

        return array_map(function (array $item) use ($variants) {
            $product = $variants->get($item['product_variant_id'])?->product;

            $item['product_name'] = $product?->name;
            $item['product_image_path'] = $product?->images->first()?->url ?? '/images/products/default.svg';

            return $item;
        }, $items);
    }

    /**
     * 將產品加入會員購物車
     *
     * @return array{status: int, message: string, data?: array{product_variant_id: int, quantity: int}}
     */
    public function storeCartItem(int $memberId, int $productVariantId, int $quantity): array
    {
        $storedItemInfo = $this->writeWithLock($memberId, fn () => $this->cartStore->storeItem($memberId, $productVariantId, $quantity));

        if ($storedItemInfo === false) {
            return [
                'status' => 503,
                'message' => '產品加入會員購物車失敗，請稍後再試。',
            ];
        }

        return [
            'status' => 201,
            'message' => '產品已加入購物車。',
            'data' => $storedItemInfo,
        ];
    }

    /**
     * 更新會員購物車中指定產品的數量
     *
     * @return array{status: int, message: string, data?: array{product_variant_id: int, quantity: int}}
     */
    public function updateCartItem(int $memberId, int $productVariantId, int $quantity): array
    {
        $updatedItemInfo = $this->writeWithLock($memberId, fn () => $this->cartStore->updateItem($memberId, $productVariantId, $quantity));

        if ($updatedItemInfo === false) {
            return [
                'status' => 503,
                'message' => '會員購物車產品數量更新失敗，請稍後再試。',
            ];
        }

        if ($updatedItemInfo === null) {
            return [
                'status' => 404,
                'message' => '會員購物車中找不到指定產品。',
            ];
        }

        return [
            'status' => 200,
            'message' => '購物車產品數量已更新。',
            'data' => $updatedItemInfo,
        ];
    }

    /**
     * 刪除會員購物車中指定的產品
     *
     * @return array{status: int, message: string, data?: array{product_variant_id: int}}
     */
    public function destroyCartItem(int $memberId, int $productVariantId): array
    {
        $destroyedItemInfo = $this->writeWithLock($memberId, fn () => $this->cartStore->destroyItem($memberId, $productVariantId));

        if ($destroyedItemInfo === false) {
            return [
                'status' => 503,
                'message' => '會員購物車產品刪除失敗，請稍後再試。',
            ];
        }

        if ($destroyedItemInfo === null) {
            return [
                'status' => 404,
                'message' => '會員購物車中找不到指定產品。',
            ];
        }

        return [
            'status' => 200,
            'message' => '購物車產品已刪除。',
            'data' => $destroyedItemInfo,
        ];
    }

    /**
     * 清空會員購物車
     *
     * @return array{status: int, message: string}
     */
    public function clearCart(int $memberId): array
    {
        $cleared = $this->writeWithLock($memberId, function () use ($memberId): bool {
            $this->cartStore->clearCart($memberId);

            return true;
        });

        return $cleared
            ? ['status' => 200, 'message' => '購物車已清空。']
            : ['status' => 503, 'message' => '會員購物車清空失敗，請稍後再試。'];
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult|false
     */
    private function writeWithLock(int $memberId, Closure $operation): mixed
    {
        try {
            return MemberCartLock::run($this->cache, $memberId, $operation);
        } catch (LockTimeoutException) {
            $this->logger->warning('等待會員購物車寫入鎖逾時', ['member_id' => $memberId]);
        } catch (Throwable $e) {
            $this->logger->error('會員購物車寫入流程失敗', ['member_id' => $memberId, 'exception' => $e]);
        }

        return false;
    }
}
