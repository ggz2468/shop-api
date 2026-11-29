<?php

namespace App\Repositories;

class ShipmentStoreMapRequestRepository extends Repository
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function updateStoreSelectionIfUnselected(int $id, array $payload): int
    {
        return $this->update([
            ['id', $id],
            ['selected_store_code', null],
            ['selected_store_name', null],
            ['selected_store_address', null],
        ], [
            'response_payload' => $payload,
            'selected_store_code' => $payload['CVSStoreID'],
            'selected_store_name' => $payload['CVSStoreName'],
            'selected_store_address' => $payload['CVSAddress'],
        ]);
    }
}
