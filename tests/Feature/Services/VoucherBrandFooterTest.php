<?php

use App\Models\Order\Order;
use App\StaticClasses\VoucherTypes;
use Illuminate\Support\Facades\View;

require_once __DIR__.'/../Inventory/InventoryTestHelpers.php';

const BRAND_FOOTER_TEXT = 'Documento generado por FACEC · www.facec.ec';

test('el pie de marca se repite en cada página (fixed) por defecto', function () {
    $html = view('vouchers.theme.brand-footer')->render();

    expect($html)->toContain(BRAND_FOOTER_TEXT)->toContain('position: fixed');
});

test('el pie de marca del ticket va al final, sin fixed', function () {
    $html = view('vouchers.theme.brand-footer', ['fixed' => false])->render();

    expect($html)->toContain(BRAND_FOOTER_TEXT)->not->toContain('position: fixed');
});

test('los PDF de factura, proforma e impresión incluyen el pie de marca', function (string $voucherSlug, string $routeName, bool $expectedFixed) {
    [$branch] = voucherInventoryCompany();
    $order = orderWithItems($branch, $voucherSlug, stockProduct($branch), 1);
    Order::whereKey($order->id)->update(['serie' => '001-001-000000001']);

    $renderedFixedFlags = [];
    View::composer('vouchers.theme.brand-footer', function ($view) use (&$renderedFixedFlags) {
        $renderedFixedFlags[] = $view->getData()['fixed'] ?? true;
    });

    $this->get(route($routeName, $order->id))->assertOk();

    expect($renderedFixedFlags)->toBe([$expectedFixed]);
})->with([
    'factura' => [VoucherTypes::VENTA_FACTURA, 'orders.pdf', true],
    'proforma' => [VoucherTypes::VENTA_PROFORMA, 'orders.pdf', true],
    'ticket' => [VoucherTypes::VENTA_FACTURA, 'orders.printf', false],
]);
