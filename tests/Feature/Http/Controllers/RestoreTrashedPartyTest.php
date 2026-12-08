<?php

use App\Models\Branch;
use App\Models\Carrier;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\Provider;
use App\Models\User;
use App\Models\UserType;
use Illuminate\Database\Eloquent\Model;

function restorePartyBranch(): Branch
{
    $userType = UserType::firstOrCreate(['type' => 'client']);
    $company = Company::factory()->create();
    $branch = Branch::factory()->for($company)->create();
    $user = User::factory()->create(['user_type_id' => $userType->id]);
    CompanyUser::create(['user_id' => $user->id, 'level' => 1, 'level_id' => $company->id]);
    test()->actingAs($user);

    return $branch;
}

dataset('parties', [
    'clientes' => [Customer::class, 'customers', ['address' => 'Av. Nueva 123']],
    'proveedores' => [Provider::class, 'providers', ['address' => 'Av. Nueva 123']],
    'transportistas' => [Carrier::class, 'carriers', ['license_plate' => 'ABC1234']],
]);

/**
 * @param  class-string<Model>  $model
 */
function trashedParty(string $model, Branch $branch): Model
{
    $party = new $model([
        'type_identification' => 'ruc',
        'identication' => '1790011223001',
        'name' => 'Nombre Anterior',
        'address' => 'Dirección anterior',
        'license_plate' => 'OLD0001',
    ]);
    $party->branch_id = $branch->id;
    $party->save();
    $party->delete();

    return $party;
}

test('registrar una identificacion anulada la restaura con los datos nuevos', function (string $model, string $resource, array $extra) {
    $branch = restorePartyBranch();
    $trashed = trashedParty($model, $branch);

    test()->postJson(route("{$resource}.store"), [
        'type_identification' => 'ruc',
        'identication' => '1790011223001',
        'name' => 'Nombre Nuevo',
        ...$extra,
    ])->assertSuccessful()->assertJsonPath('id', $trashed->id);

    $restored = $model::sole();
    expect($restored->id)->toBe($trashed->id)
        ->and($restored->deleted_at)->toBeNull()
        ->and($restored->name)->toBe('Nombre Nuevo');

    test()->getJson(route("{$resource}.index"))->assertOk()->assertJsonFragment(['identication' => '1790011223001']);
})->with('parties');

test('registrar una identificacion activa sigue rechazandose', function (string $model, string $resource, array $extra) {
    $branch = restorePartyBranch();
    trashedParty($model, $branch)->restore();

    test()->postJson(route("{$resource}.store"), [
        'type_identification' => 'ruc',
        'identication' => '1790011223001',
        'name' => 'Nombre Nuevo',
        ...$extra,
    ])->assertJsonValidationErrors('identication');

    expect($model::count())->toBe(1);
})->with('parties');

test('editar hacia la identificacion de un anulado sigue rechazandose', function (string $model, string $resource, array $extra) {
    $branch = restorePartyBranch();
    trashedParty($model, $branch);
    $active = $model::restoreOrCreate($branch, [
        'type_identification' => 'ruc',
        'identication' => '1790099887001',
        'name' => 'Otro',
        ...$extra,
    ]);

    test()->putJson(route("{$resource}.update", $active->id), [
        'type_identification' => 'ruc',
        'identication' => '1790011223001',
        'name' => 'Otro',
        ...$extra,
    ])->assertJsonValidationErrors('identication');
})->with('parties');
