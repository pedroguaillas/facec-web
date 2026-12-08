<?php

namespace App\Xml;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Shop\Shop;
use App\Services\Ats\AtsPeriod;
use App\StaticClasses\SriVoucherCode;
use App\StaticClasses\VoucherStates;
use App\StaticClasses\VoucherTypes;
use DOMDocument;
use DOMNode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * XML del Anexo Transaccional Simplificado (ATS) de un mes o semestre, en el orden de
 * elementos del esquema `at.xsd` del SRI. Recibe los datos ya consultados
 * (ver `AtsService`): no hace queries.
 */
class AtsBuilder
{
    /**
     * Retención de IVA en compras: `shop_retention_items.tax_code` (code = 2)
     * → elemento del ATS donde se acumula su valor.
     *
     * @var array<int, string>
     */
    private const IVA_RETENTION_ELEMENTS = [
        9 => 'valRetBien10',
        10 => 'valRetServ20',
        1 => 'valorRetBienes',
        11 => 'valRetServ50',
        2 => 'valorRetServicios',
        3 => 'valRetServ100',
    ];

    /** `shop_retention_items.code`: 1 = renta, 2 = IVA. */
    private const RETENTION_RENT = 1;

    private const RETENTION_IVA = 2;

    /** Pagos desde este monto deben usar el sistema financiero (formaPago 20). */
    private const FINANCIAL_SYSTEM_THRESHOLD = 500;

    private DOMDocument $dom;

    /**
     * @param  Collection<int, \stdClass>  $sales  Ventas autorizadas agrupadas por cliente y tipo de comprobante
     * @param  Collection<int, Shop>  $shops  Compras del periodo con `provider`, `voucherType` y `shopretentionitems` cargados
     * @param  int  $establishments  Establecimientos (sucursales) de la empresa, para `numEstabRuc`
     */
    public function __construct(
        private Company $company,
        private Branch $branch,
        private AtsPeriod $period,
        private Collection $sales,
        private Collection $shops,
        private int $establishments = 1,
    ) {}

    public function build(): string
    {
        $this->dom = new DOMDocument('1.0', 'ISO-8859-1');
        $root = $this->dom->appendChild($this->dom->createElement('iva'));

        $total = $this->totalSales();

        $this->add($root, 'TipoIDInformante', 'R');
        $this->add($root, 'IdInformante', $this->company->ruc);
        $this->add($root, 'razonSocial', self::denomination($this->company->company));
        $this->add($root, 'Anio', (string) $this->period->year);
        $this->add($root, 'Mes', str_pad((string) $this->period->reportMonth, 2, '0', STR_PAD_LEFT));

        if ($this->period->semiannual) {
            $this->add($root, 'regimenMicroempresa', 'SI');
        }

        $this->add($root, 'numEstabRuc', str_pad((string) max(1, $this->establishments), 3, '0', STR_PAD_LEFT));
        $this->add($root, 'totalVentas', $this->money($total));
        $this->add($root, 'codigoOperativo', 'IVA');

        if ($this->shops->isNotEmpty()) {
            $this->renderPurchases($root);
        }

        if ($this->sales->isNotEmpty()) {
            $this->renderSales($root);

            $establishmentSales = $root->appendChild($this->dom->createElement('ventasEstablecimiento'));
            $sale = $establishmentSales->appendChild($this->dom->createElement('ventaEst'));
            $this->add($sale, 'codEstab', $this->establishmentCode());
            $this->add($sale, 'ventasEstab', $this->money($total));
            $this->add($sale, 'ivaComp', '0.00');
        }

        // Sin saltos de línea: saveXML() agrega uno tras la declaración y al
        // final. Los valores ya vienen en una sola línea (ver add()).
        return str_replace(["\r", "\n"], '', (string) $this->dom->saveXML());
    }

    /**
     * Razón social / denominación en el formato que acepta el ATS: mayúsculas
     * sin tildes, solo letras, números y espacios ('&' pasa a 'Y').
     */
    public static function denomination(?string $value): string
    {
        $ascii = Str::upper(Str::ascii(str_replace('&', ' Y ', (string) $value)));

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Z0-9 ]/', '', $ascii)));
    }

    /**
     * Total de ventas del mes: facturas menos notas de crédito.
     */
    private function totalSales(): float
    {
        return (float) $this->sales->sum(function (\stdClass $sale): float {
            $bases = (float) $sale->no_iva + (float) $sale->base0 + (float) $sale->taxed_base;

            return $sale->voucher_slug === VoucherTypes::VENTA_NOTA_CREDITO ? -$bases : $bases;
        });
    }

    private function renderPurchases(DOMNode $root): void
    {
        $purchases = $root->appendChild($this->dom->createElement('compras'));

        foreach ($this->shops as $shop) {
            $detail = $purchases->appendChild($this->dom->createElement('detalleCompras'));
            $provider = $shop->provider;
            $slug = $shop->voucherType->slug;
            $date = Carbon::parse($shop->date)->format('d/m/Y');
            $hasRetention = $shop->serie_retencion !== null && $shop->state_retencion === VoucherStates::AUTHORIZED;
            $retentionItems = $hasRetention ? $shop->shopretentionitems : collect();

            $this->add($detail, 'codSustento', $slug === VoucherTypes::COMPRA_NOTA_VENTA ? '02' : '01');
            $this->add($detail, 'tpIdProv', $this->providerIdentificationType($provider->type_identification));
            $this->add($detail, 'idProv', self::compact($provider->identication));
            $this->add($detail, 'tipoComprobante', $this->purchaseVoucherCode($slug));
            $this->add($detail, 'tipoProv', $this->isCompany($provider->type_identification, self::compact($provider->identication)) ? '02' : '01');
            $this->add($detail, 'denoProv', self::denomination($provider->name));
            $this->add($detail, 'parteRel', 'NO');
            $this->add($detail, 'fechaRegistro', $date);
            $this->addSerie($detail, (string) $shop->serie, 'establecimiento', 'puntoEmision', 'secuencial');
            $this->add($detail, 'fechaEmision', $date);
            $this->add($detail, 'autorizacion', self::compact($shop->authorization));
            $this->add($detail, 'baseNoGraIva', $this->money($shop->no_iva));
            $this->add($detail, 'baseImponible', $this->money($shop->base0));
            $this->add($detail, 'baseImpGrav', $this->money((float) $shop->base5 + (float) $shop->base12 + (float) $shop->base15));
            $this->add($detail, 'baseImpExe', '0.00');
            $this->add($detail, 'montoIce', $this->money($shop->ice));
            $this->add($detail, 'montoIva', $this->money((float) $shop->iva5 + (float) $shop->iva + (float) $shop->iva15));

            $ivaRetentions = $retentionItems->where('code', self::RETENTION_IVA);
            foreach (self::IVA_RETENTION_ELEMENTS as $taxCode => $element) {
                $this->add($detail, $element, $this->money($ivaRetentions->where('tax_code', (string) $taxCode)->sum('value')));
            }

            $this->add($detail, 'valorRetencionNc', '0.00');
            $this->add($detail, 'totbasesImpReemb', '0.00');

            $foreignPayment = $detail->appendChild($this->dom->createElement('pagoExterior'));
            $this->add($foreignPayment, 'pagoLocExt', '01');
            $this->add($foreignPayment, 'paisEfecPago', 'NA');
            $this->add($foreignPayment, 'aplicConvDobTrib', 'NA');
            $this->add($foreignPayment, 'pagExtSujRetNorLeg', 'NA');

            $paymentForms = $detail->appendChild($this->dom->createElement('formasDePago'));
            $this->add($paymentForms, 'formaPago', (float) $shop->total >= self::FINANCIAL_SYSTEM_THRESHOLD ? '20' : '01');

            $rentRetentions = $retentionItems->where('code', self::RETENTION_RENT);
            if ($rentRetentions->isNotEmpty()) {
                $air = $detail->appendChild($this->dom->createElement('air'));

                foreach ($rentRetentions as $item) {
                    $airDetail = $air->appendChild($this->dom->createElement('detalleAir'));
                    $this->add($airDetail, 'codRetAir', (string) $item->tax_code);
                    $this->add($airDetail, 'baseImpAir', $this->money($item->base));
                    $this->add($airDetail, 'porcentajeAir', $this->money($item->porcentage));
                    $this->add($airDetail, 'valRetAir', $this->money($item->value));
                }
            }

            if ($hasRetention) {
                $this->addSerie($detail, (string) $shop->serie_retencion, 'estabRetencion1', 'ptoEmiRetencion1', 'secRetencion1');
                $this->add($detail, 'autRetencion1', self::compact($shop->authorization_retention));
                $this->add($detail, 'fechaEmiRet1', Carbon::parse($shop->date_retention ?? $shop->date)->format('d/m/Y'));
            }

            // No se guarda el documento que modifica la nota de débito: se
            // reporta su propia serie/autorización (igual que el sistema anterior).
            if ($slug === VoucherTypes::COMPRA_NOTA_DEBITO) {
                $this->add($detail, 'docModificado', SriVoucherCode::FACTURA);
                $this->addSerie($detail, (string) $shop->serie, 'estabModificado', 'ptoEmiModificado', 'secModificado');
                $this->add($detail, 'autModificado', self::compact($shop->authorization));
            }
        }
    }

    private function renderSales(DOMNode $root): void
    {
        $sales = $root->appendChild($this->dom->createElement('ventas'));

        foreach ($this->sales as $sale) {
            $detail = $sales->appendChild($this->dom->createElement('detalleVentas'));
            $identificationType = $this->customerIdentificationType($sale->type_identification);
            $isCreditNote = $sale->voucher_slug === VoucherTypes::VENTA_NOTA_CREDITO;

            $this->add($detail, 'tpIdCliente', $identificationType);
            $this->add($detail, 'idCliente', self::compact($sale->identication));

            if ($identificationType !== '07') {
                $this->add($detail, 'parteRelVtas', 'NO');
            }

            if ($identificationType === '06') {
                $this->add($detail, 'tipoCliente', '01');
                $this->add($detail, 'denoCli', self::denomination($sale->name));
            }

            $this->add($detail, 'tipoComprobante', $isCreditNote ? SriVoucherCode::NOTA_CREDITO : '18');
            // 'F' aunque la venta sea electrónica: el DIMM no acepta bien 'E'.
            $this->add($detail, 'tipoEmision', 'F');
            $this->add($detail, 'numeroComprobantes', (string) $sale->vouchers);
            $this->add($detail, 'baseNoGraIva', $this->money($sale->no_iva));
            $this->add($detail, 'baseImponible', $this->money($sale->base0));
            $this->add($detail, 'baseImpGrav', $this->money($sale->taxed_base));
            $this->add($detail, 'montoIva', $this->money($sale->iva));
            $this->add($detail, 'montoIce', $this->money($sale->ice));
            $this->add($detail, 'valorRetIva', $this->money($sale->iva_retention));
            $this->add($detail, 'valorRetRenta', $this->money($sale->rent_retention));

            if (! $isCreditNote) {
                $paymentForms = $detail->appendChild($this->dom->createElement('formasDePago'));

                foreach ($sale->pay_methods ?: [1] as $payMethod) {
                    $this->add($paymentForms, 'formaPago', str_pad((string) $payMethod, 2, '0', STR_PAD_LEFT));
                }
            }
        }
    }

    /**
     * Código de establecimiento (3 dígitos) de la sucursal reportada.
     */
    private function establishmentCode(): string
    {
        return str_pad((string) $this->branch->store, 3, '0', STR_PAD_LEFT);
    }

    private function purchaseVoucherCode(string $slug): string
    {
        return match ($slug) {
            VoucherTypes::COMPRA_NOTA_VENTA => '02',
            VoucherTypes::COMPRA_LIQUIDACION_COMPRA => SriVoucherCode::LIQUIDACION_COMPRA,
            VoucherTypes::COMPRA_NOTA_DEBITO => SriVoucherCode::NOTA_DEBITO,
            default => SriVoucherCode::FACTURA,
        };
    }

    /**
     * Tabla 2 del ATS (compras): 01 RUC, 02 cédula, 03 pasaporte.
     */
    private function providerIdentificationType(string $type): string
    {
        return match ($type) {
            'ruc' => '01',
            'pasaporte' => '03',
            default => '02',
        };
    }

    /**
     * Tabla 4 del ATS (ventas): 04 RUC, 05 cédula, 06 pasaporte, 07 consumidor final.
     * Cualquier otro valor (incluidas variantes mal codificadas de "cédula") es cédula.
     */
    private function customerIdentificationType(string $type): string
    {
        return match ($type) {
            'ruc' => '04',
            'pasaporte' => '06',
            'cf' => '07',
            default => '05',
        };
    }

    /**
     * Sociedad: RUC cuyo tercer dígito es 6 (pública) o 9 (privada).
     */
    private function isCompany(string $type, string $identification): bool
    {
        return $type === 'ruc' && in_array(substr($identification, 2, 1), ['6', '9'], true);
    }

    /**
     * Identificación o autorización sin ningún espacio ni salto de línea
     * (hay datos cargados con espacios al inicio/final o en medio).
     */
    public static function compact(?string $value): string
    {
        return (string) preg_replace('/\s+/u', '', (string) $value);
    }

    /**
     * Establecimiento, punto de emisión y secuencial de una serie, aceptando
     * guiones o espacios como separador y espacios sobrantes
     * (" 005-002-000040009", "001 100 000020925"). Sin separadores, corta
     * por posición (3 + 3 + resto).
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function splitSerie(string $serie): array
    {
        preg_match_all('/\d+/', $serie, $matches);
        $groups = $matches[0];

        if (count($groups) === 3) {
            return [$groups[0], $groups[1], $groups[2]];
        }

        $digits = implode('', $groups);

        return [substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 9)];
    }

    /**
     * Separa una serie "001-002-000000123" en establecimiento, punto y secuencial.
     */
    private function addSerie(DOMNode $parent, string $serie, string $establishment, string $point, string $sequential): void
    {
        [$establishmentCode, $pointCode, $sequentialCode] = self::splitSerie($serie);

        $this->add($parent, $establishment, $establishmentCode);
        $this->add($parent, $point, $pointCode);
        $this->add($parent, $sequential, $sequentialCode);
    }

    private function money(float|int|string|null $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function add(DOMNode $parent, string $name, string $value): void
    {
        $element = $this->dom->createElement($name);
        // Ningún valor puede llevar saltos de línea, tabs ni espacios repetidos.
        $element->appendChild($this->dom->createTextNode(trim((string) preg_replace('/\s+/u', ' ', $value))));
        $parent->appendChild($element);
    }
}
