<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\Order\Order;
use App\Models\Order\OrderPayment;
use App\Models\Provider;
use App\Models\Shop\Shop;
use App\Models\Shop\ShopRetentionItem;
use App\Models\User;
use App\Models\UserType;
use App\Models\VoucherType;
use App\StaticClasses\VoucherStates;
use App\StaticClasses\VoucherTypes;
use App\Xml\AtsBuilder;
use Database\Seeders\TaxesTableSeeder;

function atsBranch(): Branch
{
    $userType = UserType::firstOrCreate(['type' => 'client']);
    $company = Company::factory()->create(['ruc' => '1790000000001', 'company' => 'Comercial Ñandú & Hijos S.A.']);
    $branch = Branch::factory()->for($company)->create(['store' => 2]);
    $user = User::factory()->create(['user_type_id' => $userType->id]);
    CompanyUser::create(['user_id' => $user->id, 'level' => 1, 'level_id' => $company->id]);
    test()->actingAs($user);

    return $branch;
}

function atsVoucherTypeId(string $slug): int
{
    return VoucherType::where('slug', $slug)->value('id');
}

function atsXml(string $yearMonth = '2026-11'): SimpleXMLElement
{
    $response = test()->get(route('ats.download', $yearMonth))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('AT112026.xml');

    return simplexml_load_string($response->getContent());
}

test('reporta ventas autorizadas agrupadas por cliente con retenciones y formas de pago', function () {
    $branch = atsBranch();
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'ruc', 'identication' => '0990000000001']);
    $finalConsumer = Customer::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'cf', 'identication' => '9999999999999']);

    $invoice = fn (array $attributes) => Order::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'date' => '2026-11-10',
        'state' => VoucherStates::AUTHORIZED,
        'pay_method' => 20,
    ], $attributes));

    $first = $invoice(['base0' => 10, 'base15' => 100, 'iva15' => 15, 'iva_retention' => 4.5, 'rent_retention' => 1]);
    $invoice(['base8' => 50, 'iva8' => 4]);
    OrderPayment::create(['order_id' => $first->id, 'pay_method' => 1, 'payment_type' => 'CONTADO', 'amount' => 50]);
    OrderPayment::create(['order_id' => $first->id, 'pay_method' => 19, 'payment_type' => 'CONTADO', 'amount' => 75]);
    $invoice(['customer_id' => $finalConsumer->id, 'base0' => 20]);
    $invoice(['base15' => 30, 'voucher_type_id' => atsVoucherTypeId(VoucherTypes::VENTA_NOTA_CREDITO)]);

    // Fuera del reporte: no autorizada, otro mes, proforma.
    $invoice(['base0' => 999, 'state' => VoucherStates::SAVED]);
    $invoice(['base0' => 999, 'date' => '2026-10-31']);
    $invoice(['base0' => 999, 'voucher_type_id' => atsVoucherTypeId(VoucherTypes::VENTA_PROFORMA)]);

    $xml = atsXml();

    expect((string) $xml->razonSocial)->toBe('COMERCIAL NANDU Y HIJOS SA')
        ->and((string) $xml->Mes)->toBe('11')
        ->and($xml->regimenMicroempresa)->toHaveCount(0)
        ->and((string) $xml->numEstabRuc)->toBe('001')
        // 10 + 100 + 50 + 20 - 30 (nota de crédito)
        ->and((string) $xml->totalVentas)->toBe('150.00')
        ->and((string) $xml->ventasEstablecimiento->ventaEst->codEstab)->toBe('002')
        ->and((string) $xml->ventasEstablecimiento->ventaEst->ventasEstab)->toBe('150.00')
        ->and($xml->ventas->detalleVentas)->toHaveCount(3);

    $invoices = collect($xml->xpath('//detalleVentas[idCliente="0990000000001"][tipoComprobante="18"]'))->sole();
    expect((string) $invoices->tpIdCliente)->toBe('04')
        ->and((string) $invoices->tipoEmision)->toBe('F')
        ->and((string) $invoices->numeroComprobantes)->toBe('2')
        ->and((string) $invoices->baseImponible)->toBe('10.00')
        ->and((string) $invoices->baseImpGrav)->toBe('150.00')
        ->and((string) $invoices->montoIva)->toBe('19.00')
        ->and((string) $invoices->valorRetIva)->toBe('4.50')
        ->and((string) $invoices->valorRetRenta)->toBe('1.00')
        ->and(array_map('strval', $invoices->xpath('formasDePago/formaPago')))->toBe(['01', '19', '20']);

    $creditNote = collect($xml->xpath('//detalleVentas[tipoComprobante="04"]'))->sole();
    expect((string) $creditNote->baseImpGrav)->toBe('30.00')
        ->and($creditNote->formasDePago)->toHaveCount(0);

    $consumer = collect($xml->xpath('//detalleVentas[idCliente="9999999999999"]'))->sole();
    expect((string) $consumer->tpIdCliente)->toBe('07')
        ->and($consumer->parteRelVtas)->toHaveCount(0);
});

test('reporta compras con retencion autorizada y excluye las anuladas', function () {
    test()->seed(TaxesTableSeeder::class);
    $branch = atsBranch();
    $provider = Provider::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'ruc', 'identication' => '1790011223001', 'name' => 'Proveedor S.A.']);

    $shop = fn (array $attributes) => Shop::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'provider_id' => $provider->id,
        'date' => '2026-11-05',
        'serie' => '001-002-000000123',
        'authorization' => '0511202601179001122300120010020000001231234567811',
        'state' => null,
        'base0' => 5,
        'base15' => 1000,
        'iva15' => 150,
        'total' => 1155,
    ], $attributes));

    $withRetention = $shop([
        'serie_retencion' => '001-001-000000045',
        'date_retention' => '2026-11-06',
        'state_retencion' => VoucherStates::AUTHORIZED,
        'authorization_retention' => '0611202607179000000000120010010000000451234567810',
    ]);
    ShopRetentionItem::create(['shop_id' => $withRetention->id, 'code' => 2, 'tax_code' => '1', 'base' => 150, 'porcentage' => 30, 'value' => 45]);
    ShopRetentionItem::create(['shop_id' => $withRetention->id, 'code' => 1, 'tax_code' => '312', 'base' => 1000, 'porcentage' => 1.75, 'value' => 17.5]);
    ShopRetentionItem::create(['shop_id' => $withRetention->id, 'code' => 1, 'tax_code' => '332', 'base' => 5, 'porcentage' => 0, 'value' => 0]);

    $shop(['serie' => '001-002-000000124', 'base15' => 0, 'iva15' => 0, 'total' => 5]);
    $shop(['serie' => '001-002-000000125', 'state_retencion' => VoucherStates::CANCELED]);
    $shop([
        'serie' => '001-001-000000009',
        'voucher_type_id' => atsVoucherTypeId(VoucherTypes::COMPRA_LIQUIDACION_COMPRA),
        'state' => VoucherStates::SIGNED,
    ]);

    $xml = atsXml();

    expect($xml->compras->detalleCompras)->toHaveCount(2)
        ->and($xml->ventas)->toHaveCount(0)
        ->and((string) $xml->totalVentas)->toBe('0.00');

    $purchase = $xml->compras->detalleCompras[0];
    expect((string) $purchase->tpIdProv)->toBe('01')
        ->and((string) $purchase->tipoProv)->toBe('02')
        ->and((string) $purchase->tipoComprobante)->toBe('01')
        ->and((string) $purchase->establecimiento)->toBe('001')
        ->and((string) $purchase->puntoEmision)->toBe('002')
        ->and((string) $purchase->secuencial)->toBe('000000123')
        ->and((string) $purchase->fechaEmision)->toBe('05/11/2026')
        ->and((string) $purchase->baseImpGrav)->toBe('1000.00')
        ->and((string) $purchase->montoIva)->toBe('150.00')
        ->and((string) $purchase->valorRetBienes)->toBe('45.00')
        ->and((string) $purchase->valRetServ100)->toBe('0.00')
        ->and((string) $purchase->formasDePago->formaPago)->toBe('20')
        ->and($purchase->air->detalleAir)->toHaveCount(2)
        ->and((string) $purchase->air->detalleAir[0]->codRetAir)->toBe('312')
        ->and((string) $purchase->air->detalleAir[0]->porcentajeAir)->toBe('1.75')
        ->and((string) $purchase->secRetencion1)->toBe('000000045')
        ->and((string) $purchase->fechaEmiRet1)->toBe('06/11/2026');

    $withoutRetention = $xml->compras->detalleCompras[1];
    expect((string) $withoutRetention->formasDePago->formaPago)->toBe('01')
        ->and($withoutRetention->air)->toHaveCount(0)
        ->and($withoutRetention->estabRetencion1)->toHaveCount(0);
});

test('el ATS semestral cubre enero a junio y se reporta con Mes 06', function () {
    $branch = atsBranch();
    $customer = Customer::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'ruc', 'identication' => '0990000000001']);

    foreach (['2026-01-01' => 10, '2026-03-15' => 20, '2026-06-30' => 30, '2025-12-31' => 999, '2026-07-01' => 999] as $date => $base0) {
        Order::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'date' => $date, 'state' => VoucherStates::AUTHORIZED, 'base0' => $base0]);
    }

    $response = test()->get(route('ats.download', ['yearMonth' => '2026-03', 'type' => 'semestral']))->assertOk();
    $xml = simplexml_load_string($response->getContent());

    expect($response->headers->get('Content-Disposition'))->toContain('AT062026.xml')
        ->and((string) $xml->Mes)->toBe('06')
        ->and((string) $xml->regimenMicroempresa)->toBe('SI')
        ->and((string) $xml->totalVentas)->toBe('60.00')
        ->and((string) $xml->ventas->detalleVentas->numeroComprobantes)->toBe('3');
});

test('el ATS semestral del segundo semestre se reporta con Mes 12', function () {
    atsBranch();

    $response = test()->get(route('ats.download', ['yearMonth' => '2026-08', 'type' => 'semestral']))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('AT122026.xml')
        ->and((string) simplexml_load_string($response->getContent())->Mes)->toBe('12');
});

test('rechaza un tipo de periodo invalido', function () {
    atsBranch();

    test()->getJson(route('ats.download', ['yearMonth' => '2026-11', 'type' => 'anual']))->assertJsonValidationErrors('type');
});

test('rechaza un mes invalido', function () {
    atsBranch();

    test()->get(route('ats.download', '2026-13'))->assertStatus(422);
});

test('denomination deja solo mayusculas, numeros y espacios', function () {
    expect(AtsBuilder::denomination("José  Pérez & Cía. Ltda.\n2"))->toBe('JOSE PEREZ Y CIA LTDA 2');
});

test('el XML no tiene saltos de linea aunque los datos traigan espacios o saltos', function () {
    $branch = atsBranch();
    $withSpaces = Customer::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'cédula', 'identication' => ' 0601515927']);
    $clean = Customer::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'cédula', 'identication' => '0601515927']);
    foreach ([$withSpaces, $clean] as $customer) {
        Order::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'date' => '2026-11-10', 'state' => VoucherStates::AUTHORIZED, 'base0' => 10]);
    }

    $provider = Provider::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'ruc', 'identication' => "1790011223001\n", 'name' => "Proveedor\r\nCon  Salto"]);
    foreach ([' 005-002-00004009', '001 100 000020925'] as $serie) {
        Shop::factory()->create([
            'branch_id' => $branch->id,
            'provider_id' => $provider->id,
            'date' => '2026-11-05',
            'serie' => $serie,
            'authorization' => "1711202601179001122300120050020000400912 3456780\n",
            'state' => null,
            'base0' => 5,
            'total' => 5,
        ]);
    }

    $content = test()->get(route('ats.download', '2026-11'))->assertOk()->getContent();
    $xml = simplexml_load_string($content);

    expect($content)->not->toContain("\n")
        ->and($content)->not->toContain("\r")
        ->and($content)->not->toContain("\t")
        ->and($content)->toStartWith('<?xml version="1.0" encoding="ISO-8859-1"?><iva>')
        ->and($xml->ventas->detalleVentas)->toHaveCount(1)
        ->and((string) $xml->ventas->detalleVentas->idCliente)->toBe('0601515927')
        ->and((string) $xml->ventas->detalleVentas->numeroComprobantes)->toBe('2');

    $first = $xml->compras->detalleCompras[0];
    expect((string) $first->idProv)->toBe('1790011223001')
        ->and((string) $first->denoProv)->toBe('PROVEEDOR CON SALTO')
        ->and((string) $first->autorizacion)->toBe('17112026011790011223001200500200004009123456780')
        ->and([(string) $first->establecimiento, (string) $first->puntoEmision, (string) $first->secuencial])->toBe(['005', '002', '00004009']);

    $second = $xml->compras->detalleCompras[1];
    expect([(string) $second->establecimiento, (string) $second->puntoEmision, (string) $second->secuencial])->toBe(['001', '100', '000020925']);
});

test('splitSerie acepta series sin separadores', function () {
    expect(AtsBuilder::splitSerie('001002000000123'))->toBe(['001', '002', '000000123']);
});
