<?php

namespace App\Mappers;

use App\Models\Product;

final class ProductDataMapper
{
    /** @return array<string, mixed> */
    public static function fromProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'view_counts' => $product->view_counts,
            'image_path' => $product->images->first()?->url ?? '/images/products/default.svg',
            'variants' => $product->variants->map(fn ($variant) => [
                'id' => $variant->id,
                'product_spec_id' => $variant->product_spec_id,
                'sku' => $variant->sku,
                'price' => $variant->price,
                'stock_quantity' => $variant->stock_quantity,
                'spec' => [
                    'color' => $variant->productSpec->color,
                    'size' => $variant->productSpec->size,
                ],
            ])->values()->all(),
        ];
    }
}
