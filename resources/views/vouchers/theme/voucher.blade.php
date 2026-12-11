<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>
        @switch($voucherTypeSlug)
        @case(\App\StaticClasses\VoucherTypes::VENTA_FACTURA)
        @case(\App\StaticClasses\VoucherTypes::COMPRA_FACTURA)
        FACTURA
        @break

        @case(\App\StaticClasses\VoucherTypes::COMPRA_LIQUIDACION_COMPRA)
        LIQUIDACIÓN DE COMPRA DE BIENES Y PRESTACIÓN DE SERVICIOS
        @break

        @case(\App\StaticClasses\VoucherTypes::VENTA_NOTA_CREDITO)
        NOTA DE CRÉDITO
        @break

        @case(\App\StaticClasses\VoucherTypes::VENTA_NOTA_VENTA)
        @case(\App\StaticClasses\VoucherTypes::COMPRA_NOTA_VENTA)
        NOTA DE VENTA
        @break

        @case(\App\StaticClasses\VoucherTypes::VENTA_PROFORMA)
        PROFORMA
        @break

        @case(\App\StaticClasses\VoucherTypes::COMPRA_NOTA_DEBITO)
        NOTA DE DÉBITO
        @break

        @case(\App\StaticClasses\VoucherTypes::GUIA_REMISION)
        GUIA DE REMISIÓN
        @break

        @case(\App\StaticClasses\VoucherTypes::RETENCION)
        RETENCIÓN
        @break

        @default
        OTROS
        @endswitch
    </title>
    <style>
        * {
            box-sizing: border-box;
            padding: 0;
            margin: 0;
            color: #000;
        }

        /* dompdf no resuelve `em` en @page de forma confiable (no hay contexto
           de font-size fuera del <body>) — con unidades absolutas (cm) el
           margen sí se aplica. El viejo `html { margin: 1.5em; }` era un
           intento de compensar eso por otro lado; ya no hace falta. */
        @page {
            margin: 5em 2.5em 3em;
            font-size: 12px;
            font-family: sans-serif;
        }

        /* Este estable el margen de la hoja. Abajo es mayor para dejar
           espacio al pie de marca (vouchers.theme.brand-footer). */
        html {
            margin: 1.5em 1.5em 40px;
        }

        /* Fondo gris para encabezados de tabla reales (<thead>), sin esquinas redondeadas */
        thead th {
            background-color: #e6e6e6;
        }

        .widthboder {
            border: 2px solid #888;
            border-radius: 10px;
        }

        .relleno {
            padding: .5em;
        }

        .relleno-nc {
            padding: .2em .5em;
        }

        .m-1 {
            margin: 1em;
        }

        .m-2 {
            margin: 2em;
        }

        .mb-0 {
            margin-bottom: 0;
        }

        .table-collapse {
            border-collapse: collapse;
        }

        .table-collapse th,
        .table-collapse td {
            border: 1px solid #888;
            padding: 5px;
        }

        /* Tabla con bordes y esquinas redondeadas */
        .table-rounded {
            border-collapse: separate;
            border-spacing: 0;
            border: 1px solid #888;
            border-radius: 10px;
            width: 100%;
        }

        .table-rounded th,
        .table-rounded td {
            border-right: 1px solid #888;
            border-bottom: 1px solid #888;
            padding: 5px;
        }

        .table-rounded tr:last-child th,
        .table-rounded tr:last-child td {
            border-bottom: none;
        }

        .table-rounded th:last-child,
        .table-rounded td:last-child {
            border-right: none;
        }

        /* Tabla con bordes, esquinas redondeadas y secciones thead/tbody/tfoot */
        .table-rounded-full {
            border-collapse: separate;
            border-spacing: 0;
            border: 1px solid #888;
            border-radius: 10px;
            width: 100%;
        }

        .table-rounded-full th,
        .table-rounded-full td {
            border-right: 1px solid #888;
            border-bottom: 1px solid #888;
            padding: 5px;
        }

        /* Solo quitar bottom border en la última fila del tfoot (borde exterior lo cubre) */
        .table-rounded-full tfoot tr:last-child th,
        .table-rounded-full tfoot tr:last-child td {
            border-bottom: none;
        }

        .table-rounded-full th:last-child,
        .table-rounded-full td:last-child {
            border-right: none;
        }

        /* Cuando no hay tfoot, quitar bottom border de la última fila del tbody */
        .table-rounded-full tbody:last-child tr:last-child th,
        .table-rounded-full tbody:last-child tr:last-child td {
            border-bottom: none;
        }

        /* Tabla con solo borde exterior redondeado */
        .table-bordered {
            border-collapse: separate;
            border-spacing: 0;
            border: 1px solid #888;
            border-radius: 10px;
            width: 100%;
        }

        .parent-img {
            text-align: center;
        }
    </style>
</head>

<body>
    @include('vouchers.theme.brand-footer')
    <table style="border-collapse: collapse;">
        <tbody>
            <tr>
                <td style="width: 410px;" class="mb-0">@include('vouchers.theme.company')</td>
                <td style="width: 340px;">@include('vouchers.theme.information')</td>
            </tr>
            @yield('body')
            <tr>
                <td colspan="2">@yield('footer')</td>
            </tr>
        </tbody>
    </table>
</body>

</html>
