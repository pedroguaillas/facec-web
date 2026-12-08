<?php

namespace App\Imports;

use App\Models\Product\IceCataloge;
use App\Models\Product\IvaTax;
use App\Models\Product\Product;
use App\Models\Product\ProductPresentation;
use App\Rules\RequiredAuxCodRule;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\SkipsFailures;
use Maatwebsite\Excel\Concerns\SkipsOnFailure;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithBatchInserts;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;

class ProductsImport implements SkipsOnFailure, ToModel, WithBatchInserts, WithChunkReading, WithHeadingRow, WithValidation
{
    use Importable, SkipsFailures;

    /**
     * Costo unitario por código de producto, para el "Inventario inicial".
     *
     * @var array<string, float>
     */
    protected array $unitCosts = [];

    /**
     * Códigos ya usados en la sucursal por productos y por presentaciones, en
     * minúsculas (la collation de MySQL no distingue mayúsculas). Se cargan
     * una sola vez por importación en vez de consultar la BD por fila (N+1).
     *
     * @var array<string, true>
     */
    protected array $productCodes = [];

    /** @var array<string, true> */
    protected array $presentationCodes = [];

    protected bool $codesLoaded = false;

    /**
     * Códigos válidos de los catálogos de IVA e ICE.
     *
     * @var array{iva: array<int, mixed>, ice: array<int, mixed>}|null
     */
    protected ?array $catalogCodes = null;

    public function __construct(
        protected int $branchId,
    ) {}

    public function model(array $row): Product
    {
        $isProduct = (int) $row['tipo'] === Product::TYPE_PRODUCT;

        // El producto no guarda costo: se usa solo al registrar el saldo inicial en el kardex.
        if ($isProduct && ($row['costo'] ?? null) !== null && $row['costo'] !== '') {
            $this->unitCosts[(string) $row['codigo']] = (float) $row['costo'];
        }

        // Los chunks siguientes validan contra este código sin volver a la BD.
        $this->loadTakenCodes();
        $this->productCodes[mb_strtolower((string) $row['codigo'])] = true;

        return new Product([
            'branch_id' => $this->branchId,
            'code' => $row['codigo'],
            'aux_cod' => $row['codigo_auxiliar'] ?: null,
            'type_product' => $row['tipo'],
            'name' => $this->singleLine($row['nombre']),
            'price1' => $row['precio'],
            'iva' => $row['iva'],
            'ice' => $row['ice'] ?: null,
            // Inserción en lote (sin eventos de modelo): los servicios no llevan stock.
            'stock' => $isProduct ? ($row['stock'] ?: null) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'codigo' => ['required', 'string', 'max:25', $this->availableCodeRule()],
            'codigo_auxiliar' => ['nullable', 'string', 'max:25', new RequiredAuxCodRule],
            'tipo' => ['required', 'integer', 'in:1,2'],
            'nombre' => ['required', 'string', 'max:300'],
            'precio' => ['required', 'numeric', 'min:0'],
            'iva' => ['required', 'integer', Rule::in($this->catalogCodes()['iva'])],
            'ice' => ['nullable', 'integer', Rule::in($this->catalogCodes()['ice'])],
            'stock' => ['nullable', 'numeric', 'min:0'],
            'costo' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * Mismas reglas que `UniqueBranchScoped('products', 'code')` (incluye
     * productos eliminados) y `AvailablePresentationCodeRule` (sin productos),
     * pero contra los códigos precargados.
     */
    protected function availableCodeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $code = mb_strtolower((string) $value);
            $this->loadTakenCodes();

            if (isset($this->productCodes[$code])) {
                $fail('El codigo ya existe en esta sucursal.');
            } elseif (isset($this->presentationCodes[$code])) {
                $fail('El código ya existe en esta sucursal.');
            }
        };
    }

    protected function loadTakenCodes(): void
    {
        if ($this->codesLoaded) {
            return;
        }

        $toSet = fn ($codes): array => $codes
            ->mapWithKeys(fn (mixed $code): array => [mb_strtolower((string) $code) => true])
            ->all();

        $this->productCodes = $toSet(DB::table('products')->where('branch_id', $this->branchId)->pluck('code'));
        $this->presentationCodes = $toSet(ProductPresentation::query()
            ->whereHas('product', fn ($query) => $query->where('branch_id', $this->branchId))
            ->pluck('code'));
        $this->codesLoaded = true;
    }

    /**
     * @return array{iva: array<int, mixed>, ice: array<int, mixed>}
     */
    protected function catalogCodes(): array
    {
        return $this->catalogCodes ??= [
            'iva' => IvaTax::query()->pluck('code')->all(),
            'ice' => IceCataloge::query()->pluck('code')->all(),
        ];
    }

    /**
     * El SRI valida <descripcion> con el patrón `[^\n]*`: un salto de línea
     * dentro de la celda (Alt+Enter en Excel) devuelve el comprobante como
     * "ARCHIVO NO CUMPLE ESTRUCTURA XML". Colapsa saltos de línea, tabs y
     * espacios repetidos en un solo espacio.
     */
    protected function singleLine(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }

    /**
     * @return array<string, float>
     */
    public function unitCosts(): array
    {
        return $this->unitCosts;
    }

    public function batchSize(): int
    {
        return 200;
    }

    public function chunkSize(): int
    {
        return 200;
    }
}
