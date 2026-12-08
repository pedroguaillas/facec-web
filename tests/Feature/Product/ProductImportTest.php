<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Inventory;
use App\Models\Product\Product;
use App\Models\Product\ProductPresentation;
use App\Models\Product\Warehouse;
use App\Models\User;
use App\Models\UserType;
use App\StaticClasses\InventoryMovementTypes;
use Database\Seeders\IvaTaxSeed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * @param  list<list<mixed>>  $rows
 */
function productImportFile(array $rows): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray(source: [
        ['Código', 'Código Auxiliar', 'Tipo', 'Nombre', 'Precio', 'IVA', 'ICE', 'Stock', 'Costo'],
        ...$rows,
    ], strictNullComparison: true);

    $path = sys_get_temp_dir().'/'.uniqid('products', true).'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'productos.xlsx', null, null, true);
}

function productImportCompany(bool $inventory = true): Branch
{
    test()->seed(IvaTaxSeed::class);

    $userType = UserType::firstOrCreate(['type' => 'client']);
    $company = Company::factory()->create(['inventory' => $inventory]);
    $branch = Branch::factory()->for($company)->create();
    Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Principal']);
    $user = User::factory()->create(['user_type_id' => $userType->id]);
    CompanyUser::create(['user_id' => $user->id, 'level' => 1, 'level_id' => $company->id]);
    test()->actingAs($user);

    return $branch;
}

test('importar con inventario activo registra el saldo inicial con el costo del excel', function () {
    productImportCompany();

    test()->post(route('products.import'), ['file' => productImportFile([
        ['P1', null, 1, 'Producto con costo', 10, 0, null, 5, 2.5],
        ['P2', null, 1, 'Producto sin costo', 10, 0, null, 3, null],
        ['S1', null, 2, 'Servicio', 10, 0, null, 4, 7],
    ])])->assertOk()->assertJsonPath('success', true);

    $withCost = Product::where('code', 'P1')->first();
    $opening = Inventory::where('product_id', $withCost->id)->sole();

    expect($opening->type)->toBe(InventoryMovementTypes::OPENING_BALANCE)
        ->and((float) $opening->unit_cost)->toBe(2.5)
        ->and($opening->average_cost)->toBe(2.5)
        ->and($opening->balance_value)->toBe(12.5)
        ->and($withCost->fresh()->stock)->toBe(5.0);

    $withoutCost = Product::where('code', 'P2')->first();
    expect(Inventory::where('product_id', $withoutCost->id)->sole()->average_cost)->toBe(0.0);

    $service = Product::where('code', 'S1')->first();
    expect($service->stock)->toBeNull()
        ->and(Inventory::where('product_id', $service->id)->exists())->toBeFalse();
});

test('importar rechaza un costo negativo', function () {
    productImportCompany();

    test()->post(route('products.import'), ['file' => productImportFile([
        ['P1', null, 1, 'Producto', 10, 0, null, 5, -1],
    ])])->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('failures.0.attribute', 'costo');

    expect(Product::where('code', 'P1')->exists())->toBeFalse();
});

test('importar sin inventario activo no genera movimientos', function () {
    productImportCompany(inventory: false);

    test()->post(route('products.import'), ['file' => productImportFile([
        ['P1', null, 1, 'Producto', 10, 0, null, 5, 2.5],
    ])])->assertOk()->assertJsonPath('success', true);

    expect(Product::where('code', 'P1')->first()->stock)->toBe(5.0)
        ->and(Inventory::count())->toBe(0);
});

test('exportar conserva el IVA 0 para poder reimportar', function () {
    $branch = productImportCompany();
    Product::factory()->create(['branch_id' => $branch->id, 'code' => 'P0', 'type_product' => Product::TYPE_PRODUCT, 'iva' => 0]);

    $response = test()->get(route('products.export'))->assertOk();
    $sheet = IOFactory::load($response->getFile()->getPathname())->getActiveSheet();

    expect($sheet->getCell('A2')->getValue())->toBe('P0')
        ->and($sheet->getCell('F2')->getValue())->toBe(0);
});

test('importar colapsa los saltos de linea del nombre que el SRI rechaza', function () {
    productImportCompany(inventory: false);

    test()->post(route('products.import'), ['file' => productImportFile([
        ['P1', null, 1, "SILLAS TIFANY PARA\nAUTORIDADES", 10, 0, null, null, null],
        ['P2', null, 1, "  DIMENSIONES,\r\n14.9 CM\t MATERIAL  ", 10, 0, null, null, null],
    ])])->assertOk()->assertJsonPath('success', true);

    expect(Product::where('code', 'P1')->value('name'))->toBe('SILLAS TIFANY PARA AUTORIDADES')
        ->and(Product::where('code', 'P2')->value('name'))->toBe('DIMENSIONES, 14.9 CM MATERIAL');
});

test('importar rechaza codigos usados por un producto eliminado o una presentacion, sin distinguir mayusculas', function () {
    $branch = productImportCompany(inventory: false);
    Product::factory()->create(['branch_id' => $branch->id, 'code' => 'BORRADO'])->delete();
    $product = Product::factory()->create(['branch_id' => $branch->id, 'code' => 'BASE']);
    ProductPresentation::create(['product_id' => $product->id, 'name' => 'Caja', 'conversion_factor' => 12, 'price' => 10, 'code' => 'CAJA12']);

    $response = test()->post(route('products.import'), ['file' => productImportFile([
        ['borrado', null, 1, 'Producto', 10, 0, null, null, null],
        ['caja12', null, 1, 'Producto', 10, 0, null, null, null],
        ['NUEVO', null, 1, 'Producto', 10, 99, null, null, null],
        ['OK', null, 1, 'Producto', 10, 0, null, null, null],
    ])])->assertOk()->assertJsonPath('success', false);

    expect(collect($response->json('failures'))->map(fn (array $failure) => [$failure['row'], $failure['attribute']])->all())
        ->toBe([[2, 'codigo'], [3, 'codigo'], [4, 'iva']])
        ->and(Product::where('code', 'OK')->exists())->toBeTrue();
});

test('importar no consulta la base por cada fila', function () {
    productImportCompany(inventory: false);

    $queriesFor = function (int $rows): int {
        $file = productImportFile(array_map(fn (int $i) => ["Q{$rows}-{$i}", null, 1, "Producto {$i}", 10, 0, null, null, null], range(1, $rows)));
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->post(route('products.import'), ['file' => $file])->assertOk()->assertJsonPath('success', true);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $queriesFor(1); // calienta la caché de la primera request (usuario, empresa)

    expect($queriesFor(30))->toBe($queriesFor(3));
});
