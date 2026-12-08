<?php

namespace App\Services\Ats;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Order\Order;
use App\Models\Shop\Shop;
use App\Models\VoucherType;
use App\StaticClasses\VoucherStates;
use App\StaticClasses\VoucherTypes;
use App\Xml\AtsBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Arma el ATS (Anexo Transaccional Simplificado) de la sucursal (mensual o semestral, ver `AtsPeriod`):
 * compras (facturas, notas de venta, liquidaciones y notas de débito
 * recibidas) y ventas electrónicas autorizadas (facturas y notas de crédito).
 */
class AtsService
{
    public function generate(Company $company, Branch $branch, AtsPeriod $period): string
    {
        return (new AtsBuilder(
            $company,
            $branch,
            $period,
            $this->sales($branch, $period),
            $this->purchases($branch, $period),
            $company->branches()->count(),
        ))->build();
    }

    /**
     * Ventas autorizadas agrupadas por cliente y tipo de comprobante, como
     * pide `detalleVentas`, con las formas de pago (Tabla 24) de cada grupo.
     *
     * @return Collection<int, \stdClass>
     */
    private function sales(Branch $branch, AtsPeriod $period): Collection
    {
        $voucherSlugs = VoucherType::whereIn('slug', [VoucherTypes::VENTA_FACTURA, VoucherTypes::VENTA_NOTA_CREDITO])
            ->pluck('slug', 'id');

        $baseQuery = fn (): Builder => Order::query()
            ->join('customers AS c', 'c.id', 'orders.customer_id')
            ->where('orders.branch_id', $branch->id)
            ->whereBetween('orders.date', $period->dateRange())
            ->where('orders.state', VoucherStates::AUTHORIZED)
            ->whereIn('orders.voucher_type_id', $voucherSlugs->keys());

        $payMethods = $baseQuery()
            ->leftJoin('order_payments AS op', 'op.order_id', 'orders.id')
            ->selectRaw('TRIM(c.identication) AS identication, orders.voucher_type_id, COALESCE(op.pay_method, orders.pay_method) AS pay_method')
            ->distinct()
            ->toBase()
            ->get()
            ->groupBy(fn (object $row): string => $row->identication.'|'.$row->voucher_type_id);

        return $baseQuery()
            ->selectRaw('c.type_identification, TRIM(c.identication) AS identication, MAX(c.name) AS name, orders.voucher_type_id')
            ->selectRaw('COUNT(*) AS vouchers, SUM(orders.no_iva) AS no_iva, SUM(orders.base0) AS base0')
            ->selectRaw('SUM(orders.base5 + orders.base8 + orders.base12 + orders.base15) AS taxed_base')
            ->selectRaw('SUM(orders.iva5 + orders.iva8 + orders.iva + orders.iva15) AS iva, SUM(orders.ice) AS ice')
            ->selectRaw('SUM(orders.iva_retention) AS iva_retention, SUM(orders.rent_retention) AS rent_retention')
            ->groupByRaw('c.type_identification, TRIM(c.identication), orders.voucher_type_id')
            ->orderBy('orders.voucher_type_id')
            ->orderByRaw('TRIM(c.identication)')
            ->toBase()
            ->get()
            ->map(function (\stdClass $sale) use ($voucherSlugs, $payMethods): \stdClass {
                $sale->voucher_slug = $voucherSlugs[$sale->voucher_type_id];
                $sale->pay_methods = $payMethods->get($sale->identication.'|'.$sale->voucher_type_id, collect())
                    ->pluck('pay_method')
                    ->map(fn (mixed $code): int => (int) $code)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                return $sale;
            });
    }

    /**
     * Compras del periodo. La liquidación de compra (emitida por la empresa)
     * entra solo autorizada; el resto se reporta salvo que su retención esté
     * anulada. La retención solo se declara si está autorizada (ver builder).
     *
     * @return Collection<int, Shop>
     */
    private function purchases(Branch $branch, AtsPeriod $period): Collection
    {
        $voucherTypeIds = VoucherType::whereIn('slug', [
            VoucherTypes::COMPRA_FACTURA,
            VoucherTypes::COMPRA_NOTA_VENTA,
            VoucherTypes::COMPRA_LIQUIDACION_COMPRA,
            VoucherTypes::COMPRA_NOTA_DEBITO,
        ])->pluck('id', 'slug');

        $settlementId = $voucherTypeIds[VoucherTypes::COMPRA_LIQUIDACION_COMPRA];

        return Shop::query()
            ->with(['provider', 'voucherType', 'shopretentionitems'])
            ->where('branch_id', $branch->id)
            ->whereBetween('date', $period->dateRange())
            ->whereIn('voucher_type_id', $voucherTypeIds->values())
            ->where(function (Builder $query) use ($settlementId): void {
                $query->where(fn (Builder $settlement) => $settlement
                    ->where('voucher_type_id', $settlementId)
                    ->where('state', VoucherStates::AUTHORIZED))
                    ->orWhere(fn (Builder $received) => $received
                        ->where('voucher_type_id', '!=', $settlementId)
                        ->where(fn (Builder $retention) => $retention
                            ->whereNull('state_retencion')
                            ->orWhereNotIn('state_retencion', [VoucherStates::CANCELED, VoucherStates::PENDING_CANCELATION])));
            })
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }
}
