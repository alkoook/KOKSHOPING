<?php

use App\Models\OrderItem;

it('uses the ordered variant snapshot and SKU in fulfillment labels', function () {
    $item = new OrderItem([
        'product_name' => 'طق حنك',
        'sku' => 'TAK-HANAK-PINK',
        'attributes_snapshot' => [
            ['attribute' => 'النسخة', 'value' => 'البنات — الزهرية'],
        ],
    ]);

    expect($item->fulfillmentLabel())->toBe('طق حنك — البنات — الزهرية [TAK-HANAK-PINK]');
});

it('keeps the original SKU for historical items without option snapshots', function () {
    $item = new OrderItem([
        'product_name' => 'طق حنك',
        'sku' => 'TAK-HANAK-BLUE',
        'attributes_snapshot' => null,
    ]);

    expect($item->fulfillmentLabel())->toBe('طق حنك [TAK-HANAK-BLUE]');
});
