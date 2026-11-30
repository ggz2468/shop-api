<?php

namespace App\Http\Controllers;

use App\Models\ProductVariant;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CartController extends Controller
{
    public function __construct(
        private CartService $cartService,
    ) {}

    /**
     * 取得購物車內容
     */
    public function show(Request $request): JsonResponse
    {
        $items = $this->cartService->getCartItems($request->user()->id);

        return response()->json([
            'data' => [
                'items' => $items,
                'total_quantity' => array_sum(array_column($items, 'quantity')),
            ],
        ]);
    }

    /**
     * 將產品加入購物車
     */
    public function storeItem(Request $request): JsonResponse
    {
        // 資料格式驗證
        $validated = $request->validate([
            'product_variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->withoutTrashed()],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $result = $this->cartService->storeCartItem($request->user()->id, $validated['product_variant_id'], $validated['quantity']);

        return response()->json([
            'message' => $result['message'],
            'data' => $result['data'] ?? [],
        ], $result['status']);
    }

    /**
     * 更新購物車中指定產品的數量
     */
    public function updateItem(Request $request, ProductVariant $productVariant): JsonResponse
    {
        // 資料格式驗證
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $result = $this->cartService->updateCartItem($request->user()->id, $productVariant->id, $validated['quantity']);

        return response()->json([
            'message' => $result['message'],
            'data' => $result['data'] ?? [],
        ], $result['status']);
    }

    /**
     * 刪除購物車中指定的產品
     */
    public function destroyItem(Request $request, string $productVariantId): JsonResponse
    {
        $productVariantId = filter_var(ltrim($productVariantId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($productVariantId === false, 404);

        $result = $this->cartService->destroyCartItem($request->user()->id, (int) $productVariantId);

        return response()->json([
            'message' => $result['message'],
            'data' => $result['data'] ?? [],
        ], $result['status']);
    }

    /**
     * 清空購物車
     */
    public function clear(Request $request): JsonResponse
    {
        $result = $this->cartService->clearCart($request->user()->id);

        return response()->json([
            'message' => $result['message'],
        ], $result['status']);
    }
}
