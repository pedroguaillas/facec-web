<?php

use App\Jobs\ProcessVoucherJob;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\EmisionPoint;
use App\Models\Order\Order;
use App\Models\Product\Product;
use App\Models\Treasury\BankAccount;
use App\Models\Treasury\Movement;
use App\Models\User;
use App\Models\UserType;
use App\Models\VoucherType;
use App\StaticClasses\MovementPartyRegistry;
use App\StaticClasses\PaymentTypes;
use App\StaticClasses\VoucherStates;
use App\StaticClasses\VoucherTypes;
use Database\Seeders\MethodOfPaymentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->seed(MethodOfPaymentSeeder::class);
});

function duplicateActingAsCompany(): Branch
{
    $userType = UserType::firstOrCreate(['type' => 'client']);
    $company = Company::factory()->create(['active_voucher' => true]);
    $branch = Branch::factory()->for($company)->create(['store' => 1]);
    $user = User::factory()->create(['user_type_id' => $userType->id]);
    CompanyUser::create(['user_id' => $user->id, 'level' => 1, 'level_id' => $company->id]);
    test()->actingAs($user);

    DB::table('iva_taxes')->insertOrIgnore([['code' => 0, 'percentage' => 0, 'state' => 'active']]);

    return $branch;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function storeOrderToDuplicate(Branch $branch, string $voucherSlug, array $overrides = []): Order
{
    $emisionPoint = EmisionPoint::firstOrCreate(['branch_id' => $branch->id, 'point' => 1], EmisionPoint::factory()->make()->only(['invoice', 'creditnote', 'retention', 'referralguide', 'settlementonpurchase', 'recognition']));
    $product = Product::factory()->create(['branch_id' => $branch->id, 'iva' => 0]);

    $id = test()->postJson(route('orders.store'), array_merge([
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id, 'type_identification' => 'ruc'])->id,
        'total' => 20,
        'voucher_type_id' => VoucherType::where('slug', $voucherSlug)->value('id'),
        'point_id' => $emisionPoint->id,
        'date' => now()->subDays(3)->format('Y-m-d'),
        'products' => [['product_id' => $product->id, 'quantity' => 2, 'price' => 10, 'discount' => 0, 'iva' => 0]],
        'aditionals' => [['name' => 'Vendedor', 'description' => 'Ana']],
    ], $overrides))->assertCreated()->json('id');

    return Order::findOrFail($id);
}

test('duplicar una factura crea una copia CREADO con secuencial nuevo, fecha de hoy y sin enviarla al SRI', function () {
    $branch = duplicateActingAsCompany();
    $original = storeOrderToDuplicate($branch, VoucherTypes::VENTA_FACTURA);
    $original->update([
        'state' => VoucherStates::AUTHORIZED,
        'autorized' => now(),
        'extra_detail' => 'detalle SRI',
        'send_mail' => true,
        'proforma_id' => storeOrderToDuplicate($branch, VoucherTypes::VENTA_PROFORMA)->id,
    ]);

    $response = $this->postJson(route('orders.duplicate', $original))->assertCreated();

    $copy = Order::findOrFail($response->json('id'));

    expect($copy->id)->not->toBe($original->id)
        ->and($copy->voucher_type_id)->toBe($original->voucher_type_id)
        ->and($copy->customer_id)->toBe($original->customer_id)
        ->and(substr($copy->serie, 0, 8))->toBe(substr($original->serie, 0, 8))
        ->and($copy->serie)->not->toBe($original->serie)
        ->and($copy->date)->toStartWith(now()->format('Y-m-d'))
        ->and($copy->state)->toBe(VoucherStates::SAVED)
        ->and($copy->authorization)->not->toBe($original->authorization)
        ->and($copy->autorized)->toBeNull()
        ->and($copy->extra_detail)->toBeNull()
        ->and((bool) $copy->send_mail)->toBeFalse()
        ->and($copy->proforma_id)->toBeNull()
        ->and((float) $copy->total)->toBe((float) $original->total)
        ->and($copy->orderitems)->toHaveCount(1)
        ->and((float) $copy->orderitems->first()->quantity)->toBe(2.0)
        ->and($copy->orderaditionals->pluck('description', 'name')->all())
        ->toBe($original->orderaditionals->pluck('description', 'name')->all());

    Queue::assertNotPushed(ProcessVoucherJob::class);
});

test('la copia conserva las formas de pago, pero no los cobros en tesorería', function () {
    $branch = duplicateActingAsCompany();
    $bank = BankAccount::factory()->create(['branch_id' => $branch->id, 'balance' => 0]);
    $original = storeOrderToDuplicate($branch, VoucherTypes::VENTA_FACTURA, [
        'due_date' => now()->addDays(27)->format('Y-m-d'),
        'payments' => [
            ['pay_method' => 1, 'payment_type' => PaymentTypes::CONTADO, 'amount' => 5, 'source_type' => MovementPartyRegistry::BANK_ACCOUNT, 'source_id' => $bank->id],
            ['pay_method' => 20, 'payment_type' => PaymentTypes::CREDITO, 'amount' => 15],
        ],
    ]);

    $copy = Order::findOrFail($this->postJson(route('orders.duplicate', $original))->assertCreated()->json('id'));

    expect($original->movement_id)->not->toBeNull()
        ->and(Movement::count())->toBe(1)
        ->and($copy->payment_type)->toBe(PaymentTypes::CREDITO)
        ->and($copy->movement_id)->toBeNull()
        ->and($copy->payments->map(fn ($line) => [$line->pay_method, $line->payment_type, (float) $line->amount])->all())
        ->toBe([[1, PaymentTypes::CONTADO, 5.0], [20, PaymentTypes::CREDITO, 15.0]]);
});

test('se puede duplicar una venta anulada', function () {
    $branch = duplicateActingAsCompany();
    $original = storeOrderToDuplicate($branch, VoucherTypes::VENTA_NOTA_VENTA);
    $original->update(['state' => VoucherStates::CANCELED]);

    $this->postJson(route('orders.duplicate', $original))->assertCreated();

    expect(Order::where('voucher_type_id', $original->voucher_type_id)->count())->toBe(2);
});

test('una nota de crédito no se puede duplicar', function () {
    $branch = duplicateActingAsCompany();
    $creditNote = storeOrderToDuplicate($branch, VoucherTypes::VENTA_FACTURA);
    $creditNote->update(['voucher_type_id' => VoucherType::where('slug', VoucherTypes::VENTA_NOTA_CREDITO)->value('id')]);

    $this->postJson(route('orders.duplicate', $creditNote))
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Una nota de crédito no se puede duplicar: referencia a otra factura.');

    expect(Order::count())->toBe(1);
});

test('no se puede duplicar la venta de otra empresa', function () {
    $foreignOrder = storeOrderToDuplicate(duplicateActingAsCompany(), VoucherTypes::VENTA_FACTURA);

    duplicateActingAsCompany();

    $this->postJson(route('orders.duplicate', $foreignOrder))->assertNotFound();
});
