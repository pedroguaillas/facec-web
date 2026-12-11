<?php

namespace App\Services\Order;

use App\Models\EmisionPoint;
use App\Models\Order\Order;
use App\Models\Order\OrderPayment;
use App\Models\Order\Repayment\Repayment;
use App\StaticClasses\PaymentTypes;
use App\StaticClasses\VoucherTypes;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OrderDuplicateService
{
    public function __construct(private OrderStoreService $storeService) {}

    /**
     * Crea una copia de la venta (mismo tipo, cliente, punto de emisión,
     * ítems, adicionales, reembolsos y formas de pago) en estado CREADO, con
     * secuencial nuevo y fecha de hoy. Pasa por el mismo `createOrder` que el
     * store normal (misma clave de acceso nueva, inventario y cartera), pero
     * sin enviar al SRI: el usuario revisa la copia y la procesa él.
     *
     * No se copian cobros registrados (tesorería, abonos), retención, ni el
     * vínculo con la proforma o la factura recurrente de origen.
     *
     * @throws RuntimeException si es una nota de crédito.
     */
    public function duplicate(Order $order): Order
    {
        if ($order->voucherType->slug === VoucherTypes::VENTA_NOTA_CREDITO) {
            throw new RuntimeException('Una nota de crédito no se puede duplicar: referencia a otra factura.');
        }

        return DB::transaction(fn () => $this->storeService->createOrder($this->buildOrderData($order)));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOrderData(Order $order): array
    {
        $today = now();
        $paymentType = $this->copyablePaymentType($order->payment_type);

        return [
            'customer_id' => $order->customer_id,
            'description' => $order->description,
            'discount' => $order->discount,
            'voucher_type_id' => $order->voucher_type_id,
            'point_id' => EmisionPoint::forOrder($order)->id,
            'date' => $today->format('Y-m-d'),
            'expiration_days' => $order->expiration_days,
            'pay_method' => $order->pay_method,
            'payment_type' => $paymentType,
            'due_date' => $paymentType === PaymentTypes::CREDITO
                ? $today->copy()->addDays((int) $order->expiration_days)->format('Y-m-d')
                : null,
            'plate' => $order->plate,
            'guia' => $order->guia,
            'send' => false,
            'payments' => $order->payments->map(fn (OrderPayment $payment) => [
                'pay_method' => $payment->pay_method,
                'payment_type' => $this->copyablePaymentType($payment->payment_type),
                'amount' => $payment->amount,
            ])->all(),
            'products' => $order->orderitems->map(fn ($item) => [
                'product_id' => $item->product_id,
                'presentation_id' => $item->presentation_id,
                'quantity' => $item->quantity,
                'price' => $item->price,
                'discount' => $item->discount,
                'ice' => $item->ice,
                'iva' => $item->iva,
            ])->all(),
            'repayments' => $order->repayments()->with('repaymenttaxes')->get()->map(fn (Repayment $repayment) => [
                'identification' => $repayment->identification,
                'sequential' => $repayment->sequential,
                'date' => $repayment->date,
                'authorization' => $repayment->authorization,
                'repaymentTaxes' => $repayment->repaymenttaxes->map(fn ($tax) => [
                    'iva_tax_code' => $tax->iva_tax_code,
                    'base' => $tax->base,
                    'iva' => $tax->iva,
                ])->all(),
            ])->all(),
            // OrderStoreService::createOrderAditionals ya agrega el aditional
            // requerido (RUC Proveedor); si lo clonamos también, queda duplicado.
            'aditionals' => $order->orderaditionals
                ->reject(fn ($aditional) => $aditional->name === Order::requiredAditional()['name'])
                ->map(fn ($aditional) => [
                    'name' => $aditional->name,
                    'description' => $aditional->description,
                ])->all(),
        ];
    }

    /**
     * ANTICIPO consumiría otra vez los anticipos del cliente (es un cobro):
     * la copia queda a CREDITO y el usuario decide cómo cobrarla.
     */
    private function copyablePaymentType(?string $paymentType): ?string
    {
        return $paymentType === PaymentTypes::ANTICIPO ? PaymentTypes::CREDITO : $paymentType;
    }
}
