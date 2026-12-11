<?php

namespace App\Http\Controllers\Order;

use App\Exports\OrderExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\OrderLotStoreRequest;
use App\Http\Requests\Order\OrderStoreRequest;
use App\Http\Requests\Order\OrderUpdateRequest;
use App\Http\Resources\OrderResources;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Holiday;
use App\Models\MethodOfPayment;
use App\Models\Order\Order;
use App\Models\Product\IvaTax;
use App\Models\VoucherType;
use App\Services\Order\DifferentiatedIvaService;
use App\Services\Order\OrderDuplicateService;
use App\Services\Order\OrderLotService;
use App\Services\Order\OrderPdfService;
use App\Services\Order\OrderProformaToInvoiceService;
use App\Services\Order\OrderShowService;
use App\Services\Order\OrderStoreService;
use App\Services\Order\OrderUpdateService;
use App\Services\Product\UnitSaleService;
use App\StaticClasses\VoucherTypes;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OrderController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $search = $request->input('search', '');
        $paginate = (int) $request->input('paginate', 15);

        $orders = Order::join('customers AS c', 'c.id', 'orders.customer_id')
            ->select('orders.*', 'c.name', 'c.email')
            ->with(['voucherType', 'convertedInvoice.voucherType'])
            ->latest('orders.created_at')
            ->when($search, function ($query) use ($search) {
                $escaped = str_replace(['%', '_'], ['\%', '\_'], $search);

                $query->where(function ($q) use ($escaped) {
                    $q->where('orders.serie', 'LIKE', "%{$escaped}%")
                        ->orWhere('c.name', 'LIKE', "%{$escaped}%");
                });
            })
            ->when($request->filled('date'), function ($query) use ($request) {
                $query->whereDate('orders.date', $request->input('date'));
            })
            ->when($request->filled('date_from'), function ($query) use ($request) {
                $query->whereDate('orders.date', '>=', $request->input('date_from'));
            })
            ->when($request->filled('state'), function ($query) use ($request) {
                $query->whereIn('orders.state', explode(',', (string) $request->input('state')));
            })
            ->paginate($paginate)
            ->withQueryString();

        return OrderResources::collection($orders);
    }

    public function create(): JsonResponse
    {
        return response()->json([
            ...$this->emisionData(),
        ]);
    }

    public function store(OrderStoreRequest $request, OrderStoreService $service): JsonResponse
    {
        try {
            $order = $service->createOrder($request->validated());
        } catch (RuntimeException $e) {
            return response()->json(['succes' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json($order, 201);
    }

    public function convertToInvoice(Order $order, OrderProformaToInvoiceService $service, UnitSaleService $unitSales): JsonResponse
    {
        if ($order->voucherType->slug !== VoucherTypes::VENTA_PROFORMA) {
            return response()->json(['succes' => false, 'message' => 'Solo una proforma puede convertirse a factura.'], 422);
        }

        $unitErrors = $unitSales->lineErrors(
            $order->orderitems()->get(['product_id', 'presentation_id', 'quantity'])->toArray(),
            VoucherTypes::VENTA_FACTURA,
            (bool) Auth::user()->company->inventory,
        );

        if ($unitErrors !== []) {
            return response()->json(['succes' => false, 'message' => reset($unitErrors)], 422);
        }

        try {
            $invoice = $service->convert($order);
        } catch (RuntimeException $e) {
            return response()->json(['succes' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json($invoice, 201);
    }

    /**
     * Copia la venta en un comprobante nuevo en estado CREADO (no se envía al
     * SRI). Responde 201 con la venta nueva; el frontend redirige a su detalle.
     */
    public function duplicate(Order $order, OrderDuplicateService $service, UnitSaleService $unitSales): JsonResponse
    {
        $unitErrors = $unitSales->lineErrors(
            $order->orderitems()->get(['product_id', 'presentation_id', 'quantity'])->toArray(),
            $order->voucherType->slug,
            (bool) Auth::user()->company->inventory,
        );

        if ($unitErrors !== []) {
            return response()->json(['succes' => false, 'message' => reset($unitErrors)], 422);
        }

        try {
            $copy = $service->duplicate($order);
        } catch (RuntimeException $e) {
            return response()->json(['succes' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json($copy, 201);
    }

    public function storeLot(OrderLotStoreRequest $request, OrderLotService $service)
    {
        try {
            $service->store($request->file('lot'));
        } catch (RuntimeException $e) {
            return response()->json(['msm' => $e->getMessage()]);
        }
    }

    public function edit(Order $order, OrderShowService $service): JsonResponse
    {
        return response()->json([
            ...$service->getOrderDetail($order),
            // Factura vigente generada desde esta proforma (null si no la hay).
            'converted_invoice' => $order->convertedInvoiceSummary(),
            ...$this->emisionData(),
        ]);
    }

    public function update(OrderUpdateRequest $request, Order $order, OrderUpdateService $service): JsonResponse
    {
        try {
            $service->updateOrder($order, $request->validated());
        } catch (RuntimeException $e) {
            return response()->json(['succes' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json($order->fresh());
    }

    public function pdf(Order $order, OrderPdfService $service)
    {
        [$pdf] = $service->buildPdf($order->id);

        return $pdf->stream("{$order->serie}.pdf");
    }

    public function printf(Order $order, OrderPdfService $service)
    {
        return $service->buildPrintPdf($order->id)->stream("{$order->serie}.pdf");
    }

    public function export(string $yearMonth): BinaryFileResponse
    {
        [$year, $month] = explode('-', $yearMonth);
        $company = Auth::user()->company;
        $branch = $company->branches()->orderBy('created_at')->first();

        return Excel::download(
            new OrderExport($branch->id, $year, $month, (bool) $company->base5, (bool) $company->base8),
            "ventas-{$yearMonth}.xlsx"
        );
    }

    /**
     * @return array{points: Collection, voucherTypes: Collection, methodOfPayments: Collection, differentiated_iva: bool, holiday: Holiday|null, holidays: EloquentCollection<int, Holiday>, ivaTaxes: Collection}
     */
    private function emisionData(): array
    {
        $company = Auth::user()->company;
        $differentiatedIvaService = app(DifferentiatedIvaService::class);
        $holiday = $differentiatedIvaService->holidayFor($company, now());

        return [
            'points' => Branch::selectRaw("branches.id AS branch_id, LPAD(store, 3, '0') AS store, ep.id, LPAD(point, 3, '0') AS point, recognition")
                ->leftJoin('emision_points AS ep', 'branches.id', 'ep.branch_id')
                ->where('branches.company_id', $company->id)
                ->get(),
            'voucherTypes' => VoucherType::where('module', 'venta')
                ->where('active', true)
                ->get(['id', 'slug', 'name', 'abbreviation']),
            'methodOfPayments' => MethodOfPayment::query()
                ->whereNotIn('code', [15, 17, 18, 21])
                ->get(),
            // IVA diferenciado (8%) vigente hoy: el backend lo aplica solo a
            // los productos marcados `differentiated_iva` (DifferentiatedIvaService).
            'differentiated_iva' => $holiday !== null,
            'holiday' => $holiday,
            'holidays' => $differentiatedIvaService->upcomingHolidaysFor($company),
            'ivaTaxes' => IvaTax::query()
                ->where('state', 'active')
                ->when($company->isNegocioPopular(), fn ($q) => $q->whereIn('code', Company::NEGOCIO_POPULAR_IVA_CODES))
                ->get(['code', 'percentage']),
        ];
    }
}
