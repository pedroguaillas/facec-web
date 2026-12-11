# Ventas (`Order`) — módulo backend

Referencia técnica del módulo **Ventas**: modelo `Order`, CRUD, listado,
validación y reglas de negocio.

Para el flujo de **emisión electrónica al SRI** (máquina de estados, firma,
`InvoiceBuilder`/`CreditNoteBuilder`, `OrderTotalsCalculator`, bugs de
redondeo ya corregidos) ver
[facturacion-electronica/ventas.md](./facturacion-electronica/ventas.md) y su
[README](./facturacion-electronica/README.md). Este documento **no** duplica
esa parte, solo enlaza a ella.

> Refactor 2026-09: `voucher_type` (int) pasó a `voucher_type_id` (FK a
> `voucher_types`) y se agregaron `venta_nota_venta`/`venta_proforma`. Las
> referencias `archivo.php:línea` de §2-§4 son anteriores a ese cambio y
> pueden estar corridas unas pocas líneas — el contenido descrito sigue
> siendo válido, solo verificar el número exacto en el archivo si hace falta.

## 1. Overview

Una `Order` representa un comprobante de venta. El tipo lo define
`voucher_type_id` (FK a `voucher_types`, catálogo compartido descrito en
[facturacion-electronica/README.md §0](./facturacion-electronica/README.md#0-catálogo-de-tipos-de-comprobante-voucher_types)),
con 4 slugs válidos para el módulo `venta`:

| slug | ¿Electrónico SRI? | Notas |
|---|---|---|
| `venta_factura` | Sí | Flujo original |
| `venta_nota_credito` | Sí | Flujo original |
| `venta_nota_venta` | No | Numeración interna propia, nunca dispara `ProcessVoucherJob` |
| `venta_proforma` | No | Numeración interna propia; ver §2.5 conversión a factura |

El mismo modelo/tabla `Order` soporta los 4, más campos residuales para
guía de remisión y retención. `OrderStoreRequest` acepta cualquier slug
`module=venta` activo — no hay una request/controlador separado por tipo.

### Modelos involucrados

| Modelo | Archivo | Rol |
|---|---|---|
| `Order` | `app/Models/Order/Order.php` | Cabecera del comprobante (totales, cliente, estado SRI) |
| `OrderItem` | `app/Models/Order/OrderItem.php` | Línea de detalle (`quantity`, `price`, `discount`, `ice`, `iva`) |
| `OrderAditional` | `app/Models/Order/OrderAditional.php` | Campos adicionales (`name`/`description`) del comprobante |
| `Repayment` / `RepaymentTax` | `app/Models/Order/Repayment/` | Reembolsos (facturas de intermediación/reembolso de gastos) |
| `OrderPayment` | `app/Models/Order/OrderPayment.php` | Formas de pago de la venta (un `<pago>` del XML por fila) — ver §3.2 |
| `OrderRetentionItem` | `app/Models/Order/OrderRetentionItem.php` | Líneas de la retención recibida del cliente (§3.3) |
| `Lot` | `app/Models/Order/Lot.php` | Agrupa órdenes cargadas por lote (Excel) |

### Relaciones (`Order.php:89-107`)

- `orderitems()` → `hasMany(OrderItem)`
- `repayments()` → `hasMany(Repayment)`
- `payments()` → `hasMany(OrderPayment)`
- `orderaditionals()` → `hasMany(OrderAditional)`
- `inventories()` → `morphMany(Inventory, 'model')` — movimientos de
  stock generados si `company->inventory` está activo (ver `docs/inventario.md`).

Relaciones externas por FK (no declaradas como relación Eloquent en `Order`):
`customer_id` → `Customer`, `branch_id` → `Branch`, `point_id` (en el request)
→ `EmisionPoint`, `pay_method` → `MethodOfPayment` (código SRI), cada
`OrderItem.product_id` → `Product`.

### Campos clave del `Order`

Todos con cast `float` salvo indicación (`Order.php:70-87`).

| Campo | Propósito |
|---|---|
| `branch_id` | Sucursal emisora (se asigna server-side, no viene del request) |
| `customer_id` | Cliente |
| `date` | Fecha de emisión (`Y-m-d`) |
| `serie` | Número de comprobante `EEE-PPP-NNNNNNNNN`, generado server-side vía `VoucherSequenceService` |
| `voucher_type_id` | FK a `voucher_types` — ver tabla de slugs en §1 |
| `no_iva` | Base "No objeto de IVA" (código IVA 6) |
| `base0` / `base5` / `base8` / `base12` / `base15` | Bases imponibles por tarifa |
| `iva5` / `iva8` / `iva` / `iva15` | IVA por tarifa (`iva` = histórico 12%) |
| `ice` | Total ICE |
| `discount` | Σ de los descuentos por ítem, calculado server-side (`OrderTotalsCalculator`); solo informativo (`<totalDescuento>` / RIDE). No hay descuento adicional/global: el valor que envíe el frontend se ignora |
| `sub_total` | Σ de las bases |
| `total` | `sub_total + ice + iva_total` — `sub_total` ya es neto de los descuentos por ítem, así que `discount` **no** se vuelve a restar (antes se restaba dos veces y el SRI rechazaba: "importe total esperado … no coincide con el calculado") |
| `paid` / `pay_method` | `paid` = lo cobrado de contado (Σ líneas CONTADO de `order_payments`; en ANTICIPO lo fija la aplicación del anticipo). `pay_method` = código SRI de la **primera** forma de pago (compatibilidad: listados, ventas antiguas) |
| `state` | Estado del ciclo SRI (ver [README](./facturacion-electronica/README.md#1-máquina-de-estados-appstaticclassesvoucherstates)) |
| `authorization` / `autorized` | Clave de acceso y n° de autorización SRI. La clave se genera al guardar factura/nota de crédito (`App\Xml\AccessKey`) y se recalcula al editar (cambia con la fecha); nota de venta/proforma quedan sin clave |
| `xml` | Ruta del XML en `storage` |
| `extra_detail` | Último mensaje de rechazo/estado del SRI |
| `send_mail` (`bool`) / `expiration_days` / `description` | Correo enviado, crédito, observación |
| `guia`, `serie_retencion`, `date_order`, `serie_order`, `reason`, `lot_id` | Campos de guía de remisión, retención, nota de crédito referenciada y lote |
| `plate` | Placa del vehículo (transporte terrestre). Nullable; obligatoria solo si algún producto de la venta es de tipo servicio (`type_product = 2`) con `aux_cod` de categoría SRI `transporte` (ver `OrderStoreRequest::hasTransportService()`, §3). Emitida en el XML como `<placa>` (nombre de tag fijo del manual SRI) entre `<moneda>` y `<pagos>` (`InvoiceBuilder.php:104-105`) según manual FE §2 (Tabla 33) |

> Los campos `base12` / `iva` (tarifa 12%) siguen existiendo solo para
> **visualizar** comprobantes históricos; la tarifa 12% está descontinuada en
> el cálculo (ver [facturacion-electronica/ventas.md §3](./facturacion-electronica/ventas.md#3-errores-detectados)).

## 2. Flujo CRUD

### Crear (`OrderController::store` → `OrderStoreService::createOrder`)

`app/Services/Order/OrderStoreService.php:28`. Dentro de una transacción:

1. Resuelve el `VoucherType` desde `voucher_type_id` y el `EmisionPoint`
   desde `point_id`.
2. `prepareOrderData()`: descarta `products/send/aditionals/point_id`,
   normaliza `guia` vacío a `null`, genera la `serie` vía
   `VoucherSequenceService::generateSerie()` (reserva atómica del siguiente
   secuencial para ese punto de emisión + tipo) y **recalcula todos los
   totales server-side (desde 2026-11-20 se guardan los del frontend si llegan; ver
   `docs/facturacion-electronica/ventas.md` §3.1)** con `OrderTotalsCalculator::calculate()`, cuyos
   valores sobrescriben lo enviado por el frontend.
3. Crea la `Order` bajo la sucursal, luego `OrderItem`s (y movimientos de
   `Inventory` si aplica), crea `Repayment`s y `OrderAditional`s. (El
   incremento de secuencia ya ocurrió en el paso 2, dentro de
   `generateSerie()` — no hay un paso de "incrementar" separado.) El
   adicional obligatorio `Order::requiredAditional()` ("RUC Proveedor") solo
   se agrega si `voucherType->requires_electronic` es `true` — es un
   requisito del XML que va al SRI, no tiene sentido en nota de venta ni en
   proforma. Mismo guard en `OrderUpdateService::updateOrderAditionals()`.
4. Si `send = true` **y** el tipo tiene `requires_electronic = true`, invoca
   `OrderLifecycleService::process()` para emitir al SRI (ver doc de
   facturación electrónica). Para `venta_nota_venta`/`venta_proforma` el
   flag `send` se ignora silenciosamente: nunca disparan `ProcessVoucherJob`.

### Editar (`OrderController::update` → `OrderUpdateService::updateOrder`)

`app/Services/Order/OrderUpdateService.php:17`. En transacción: recalcula
totales igual que en store, actualiza la `Order`, **fuerza `state = SAVED`**
(`:31`, permite reemitir), y regenera ítems y adicionales con
delete + `createMany` (`:43`, `:63`). La serie no se regenera (se excluye en
`:20`).

### Anular (`OrderLifecycleController::cancel` → `OrderLifecycleService::cancel`)

`app/Http/Controllers/Order/OrderLifecycleController.php:26`. Delega en
`OrderSriService::cancel()` (SOAP de anulación). No hay `destroy`: los
comprobantes no se borran, se anulan (estado `ANULADO`).

### Convertir proforma en factura (`OrderController::convertToInvoice`)

`app/Services/Order/OrderProformaToInvoiceService.php`. Endpoint
`GET orders/{order}/convert-to-invoice`, solo válido si `{order}` es
`venta_proforma` (422 si no — el guard vive directo en
`OrderController::convertToInvoice()`, no hay FormRequest: no queda ningún
campo que validar). Sin body, sin `point_id`, sin parámetro `send` — la
conversión siempre emite al SRI (`send` fijo en `true`), es justamente para
eso que existe el flujo proforma → factura.

- **Mismo punto de emisión que la proforma**: `Order` no guarda `point_id`
  como FK, así que `EmisionPoint::forOrder()` lo
  deriva parseando el establecimiento/punto ya codificados en la propia
  `serie` de la proforma (`estab-ptoEmi-secuencial`) y buscando el
  `EmisionPoint` de esa branch con ese `point`. La factura sale del mismo
  punto, con su propio secuencial (independiente del de la proforma).
- **Clona, no muta**: crea una `Order` nueva `voucher_type = venta_factura`
  copiando `customer_id`, `description`, `discount`, `expiration_days`,
  `pay_method`, `plate`, `guia`, ítems y adicionales (salvo el adicional
  requerido "RUC Proveedor", que `OrderStoreService` ya vuelve a agregar —
  clonarlo también duplicaría la fila) de la proforma origen. Pasa todo por
  `OrderStoreService::createOrder()` normal: totales se recalculan de nuevo,
  y siempre dispara `ProcessVoucherJob` (`send` fijo en `true` dentro del
  service, no viene del request).
- **Una sola factura vigente por proforma**: la factura guarda
  `orders.proforma_id`. Si la proforma ya tiene una factura no anulada,
  responde 422 `Esta proforma ya fue convertida en la factura FAC 001-001-…`.
  Si esa factura se anuló, la proforma se puede volver a convertir. La fila
  de la proforma se bloquea (`lockForUpdate`) dentro de la transacción, así
  que un doble clic no genera dos facturas. Las conversiones anteriores a la
  columna quedan con `proforma_id` null (no hay backfill).
- `converted_invoice` (`{id, serie, state}` de la última factura no anulada,
  o null) sale en `atts` del listado `GET orders` (eager load
  `convertedInvoice.voucherType`, sin N+1) y en la raíz de `GET orders/{id}`.
- Sin `point_id`: la factura siempre sale del mismo punto de emisión que la
  proforma (ver arriba); si se necesita emitir desde otro punto, hay que
  editar la proforma antes de convertir, o crear la factura a mano con
  `POST orders`.

### Duplicar venta (`OrderController::duplicate`)

`app/Services/Order/OrderDuplicateService.php`. Endpoint
`POST orders/{order}/duplicate` (`subscription.active`), sin body. Responde
201 con la venta nueva (el frontend usa `id` para ir a `/orders/{id}`); 422
`{message}` si falla.

- **Solo crea, no envía al SRI** (`send` = `false`): el usuario revisa la
  copia y la procesa desde el detalle.
- Copia tipo de comprobante (FAC, N/V, PRO), cliente, punto de emisión
  (`EmisionPoint::forOrder`, desde la serie), ítems, adicionales (salvo
  "RUC Proveedor", que el store vuelve a agregar), reembolsos, `pay_method`,
  `description`, `discount`, `plate`, `guia` y las formas de pago
  (`order_payments`: método, tipo y monto).
- La copia queda `CREADO`, con secuencial nuevo del punto, fecha de hoy y
  clave de acceso nueva (la genera `OrderStoreService::createOrder()`, como
  cualquier venta). No hereda autorización, `extra_detail`, `send_mail`,
  retención, abonos, `proforma_id` ni movimientos de tesorería.
- Formas de pago: las líneas de contado se copian **sin caja/banco**, así que
  quedan cobradas (`paid`) sin ingreso en tesorería, igual que una venta
  creada sin origen. Las de crédito vencen a hoy + `expiration_days` de la
  original. `ANTICIPO` se copia como `CREDITO` (volver a aplicar anticipos
  sería un cobro).
- Se puede duplicar en cualquier estado, incluso `ANULADO` (anular y
  re-emitir corregida). La nota de crédito responde 422 (referencia a otra
  factura).
- Inventario y unidades: `UnitSaleService::lineErrors` como en
  `convert-to-invoice` (422 con el primer error), y el stock se mueve igual
  que en `POST orders`.
- Con IVA diferenciado, los totales se recalculan con la fecha de hoy. Si el
  total cambia y ya no cuadra con las formas de pago copiadas, responde 422.

### PDF (`OrderController::pdf` → `OrderPdfService::buildPdf`)

`OrderPdfService::generatePdfView()` rutea por `voucherType->slug` a una
plantilla Blade distinta por tipo — no hay una sola plantilla genérica:

| slug | vista | notas |
|---|---|---|
| `venta_factura` | `vouchers.invoice` | agrega `payMethod` y `repayments` (facturas de reembolso) |
| `venta_nota_credito` | `vouchers.creditnote` | sin cambios |
| `venta_nota_venta` | `vouchers.notaventa` | mismo layout de `invoice` (mismo cuerpo de tabla/totales), agrega `payMethod`, sin sección de reembolsos |
| `venta_proforma` | `vouchers.proforma` | plantilla propia, **no** extiende `vouchers.theme.voucher` — diseño distinto a propósito, ver abajo |

Las 3 primeras comparten `vouchers.theme.voucher` (+ `theme.information` +
`theme.company`), que ahora reciben `$isElectronic` (=
`voucherType->requires_electronic`) para ocultar número de
autorización/fecha de autorización/ambiente/clave de acceso cuando el
comprobante no pasa por el SRI (nota de venta) — antes de esto,
`notaventa`/`proforma` no existían y esos campos siempre se mostraban vacíos
sobre un layout de nota de crédito ajeno (bug real, corregido).

**Proforma** es intencionalmente una plantilla aparte, no una factura con
campos ocultos: es el primer documento que ve un cliente potencial, así que
tiene su propio diseño (banda de color, tabla de items con encabezado
oscuro, caja de total destacada) en vez del layout utilitario estilo SRI.
Incluye una nota de vigencia (usa `expiration_days`, ya existente en
`Order`) y un disclaimer fijo ("Documento sin valor tributario — no
constituye un comprobante de venta autorizado por el SRI") para que nunca
se confunda con un comprobante electrónico real.

### Ver / detalle (`OrderController::edit` → `OrderShowService::getOrderDetail`)

`app/Services/Order/OrderShowService.php:13`. Devuelve la orden (sin campos
`null`, `:24`), sus ítems con `percentage` de IVA resuelto por join, los
adicionales, los productos y el cliente. `OrderController::create`/`edit`
adjuntan además `emisionData()` (puntos de emisión, métodos de pago, tarifas
IVA activas, `differentiated_iva` + `holiday` — ver §3.1) para poblar el formulario. Para RIMPE Negocio
Popular (`rimpe = 2`) `ivaTaxes` trae solo el código 0, y store/update
rechazan con 422 (`products.N.iva`) cualquier otro código — ver `docs/productos.md`.

### Carga por lote (`OrderController::storeLot` → `OrderLotService::store`)

`app/Services/Order/OrderLotService.php:44`. Arquitectura de 4 piezas, single
responsibility:

- **`OrderLotStoreRequest`** (`app/Http/Requests/Order/`) — valida que venga
  el archivo `lot` (`required|file|mimes:xlsx,xls,csv`).
- **`OrderLotExcelReader`** (`app/Services/Order/`) — lee el Excel fila por
  fila con PhpSpreadsheet (sin heading row: descarta la primera fila como
  encabezado, columnas posicionales `[0]` identificación, `[2]` código,
  `[3]` cantidad, `[4]` precio).
- **`OrderLotService`** — orquesta todo el flujo (ver detalle abajo).
- **`OrderController::storeLot`** — controlador delgado: llama al service,
  atrapa `RuntimeException` para las 4 validaciones de negocio y responde
  `['msm' => ...]`.

Flujo en `OrderLotService::store()`:

1. Lee el Excel, valida que no haya celdas en blanco y que el número de filas
   no supere `OrderLotService::MAX_ROWS` (**2000**) — si no, lanza
   `RuntimeException`.
2. Resuelve clientes (`identication`) y productos (`code`) contra la
   `branch_id` de la sucursal — si falta alguno, `RuntimeException`.
3. Crea un `Lot` y, por cada fila, una `Order` con su `OrderItem` (misma
   sucursal, mismo `lot_id`). Consumidor final (`9999999999999`) usa forma de
   pago `01`; el resto usa `company->pay_method`. Todo dentro de una
   `DB::transaction`. Los secuenciales salen de **`emision_point_sequences`**
   vía `VoucherSequenceService::reserveRange()` (lock + incremento por la
   cantidad de filas), el mismo contador que usa la creación individual.
   Antes el lote usaba la columna legacy `emision_points.invoice` (congelada
   desde la migración a `emision_point_sequences`), lo que generaba series
   **repetidas** entre facturas del formulario y del lote.
4. Inserta el adicional obligatorio `Order::requiredAditional()` ("RUC
   Proveedor" + el RUC leído de `config('services.order.ruc_proveedor')`,
   env `RUC_PROVEEDOR`) por cada orden, igual que en la creación individual
   (`OrderStoreService::createOrderAditionals`) — antes del refactor esto
   **no se insertaba** en el flujo de lote. El RUC estaba hardcodeado en el
   modelo; se movió a config/env para no tener el dato en el código fuente.
5. Encola un `ProcessVoucherJob` por orden en la cola **`lots`**
   (`->onQueue('lots')`), separada de la cola `default` que usan los
   comprobantes creados uno a uno — así un lote de hasta 2000 filas no le
   quita turno a un comprobante individual que llegue mientras tanto (ver
   `compose.prod.yaml`, workers `queue`/`queue2`).

Igual que antes del refactor, **no hay un flujo de "lote" a nivel SRI**: cada
`Order` se firma/envía/autoriza individualmente vía `ProcessVoucherJob`, no
existe agrupación de envío por lote (ver §5.2).

### Facturas recurrentes (`RecurringInvoiceController` → `RecurringInvoiceService`)

Plantilla (`recurring_invoices` + `recurring_invoice_items`) que se emite sola
cada período. Solo factura.

- **Calendario** (`RecurringSchedule`): `start_at` (fecha y hora) + n períodos, a la misma hora
  (`RecurringFrequencies`: SEMANAL, MENSUAL, BIMESTRAL, TRIMESTRAL, SEMESTRAL,
  ANUAL); los meses no desbordan (31 → 28/feb → 31/mar). Al crear/reanudar,
  `next_run_at` = primera emisión desde el inicio de hoy (una hora de hoy ya
  pasada sale en el siguiente minuto; los días anteriores no se emiten).
  Fin por `end_date` o `max_occurrences` → `FINALIZADA`.
- **Corrida**: comando `invoices:recurring` cada minuto (`routes/console.php`;
  en producción el servicio `scheduler` de `compose.prod.yaml`) encola
  `EmitRecurringInvoiceJob` por plantilla `ACTIVA` con `next_run_at <= ahora`;
  las que tienen `last_error` se reintentan cada hora.
- **Emisión**: arma el payload de `orders.store` y usa `OrderStoreService`
  como el creador de la plantilla (o el usuario principal si ya no está en
  la empresa). Fecha = hoy; período = última fecha vencida (si el servidor
  estuvo caído se emite solo una, no las atrasadas). Marcadores `{mes}`,
  `{año}`, `{periodo}`, `{fecha}` en descripción e info adicional. Precio
  fijo de la plantilla. `auto_send` → se envía al SRI (el correo al cliente
  sale con el flujo normal al autorizar).
- **Historial** (`recurring_invoice_runs`): único por plantilla + período —
  nunca se factura dos veces el mismo período. Si falla (plan vencido, caja
  cerrada, NP con IVA ≠ 0) queda `ERROR` con el mensaje y se reintenta cada
  hora (mismo registro, `attempts`++).
- **Pago**: CREDITO (`due_days`, requiere plan financiero) o CONTADO; con plan
  financiero el contado cobra en `source_type` `bank_account` o
  `cash_register` (se usa su sesión abierta al emitir).
- **Emitir ahora** (`POST recurring-invoices/{id}/emit`): emite el período
  vencido o el próximo por adelantado, y avanza el calendario.
- No se puede eliminar si ya emitió: se pausa.
- **Código/descripción por período**: cada línea de la plantilla acepta
  `code`/`description` con marcadores (además `{mm}` = mes en 2 dígitos), p.
  ej. `AC{mm}{año}` → `AC102026`. Se guardan en `order_items.code` /
  `order_items.description` (null = los del producto) y los usan el XML, el
  PDF y el detalle — un solo producto en vez de uno por mes. Límites SRI: 25
  / 300 caracteres, validados con el mes más largo. Editar la factura
  conserva esos textos por producto. La venta normal no los acepta
  (`OrderStoreRequest` no los valida); una N/C hecha desde esa factura sale
  con el nombre del producto.

## 3. Validaciones y reglas de negocio

### 3.1 IVA diferenciado (8%) en feriados

`App\Services\Order\DifferentiatedIvaService` — el backend decide la tarifa,
lo que mande el front no cuenta.

- **Empresa**: `companies.base8 = true` la identifica como contribuyente que
  vende con IVA diferenciado (turismo). `tourism_from`/`tourism_to` quedaron
  sin uso: los reemplaza la tabla `holidays`.
- **Feriados**: tabla global `holidays` (`name`, `starts_at`, `ends_at`, ambos
  inclusive), CRUD admin en `admin/holidays` (`AdminHolidayController`).
- **Producto**: `products.differentiated_iva` marca qué productos/servicios
  usan el 8% (no todos). Solo se puede marcar si la empresa tiene `base8` (422
  si no).
- **Al vender** (factura y proforma — store, update, conversión proforma →
  factura y carga por lote): si la empresa tiene `base8` y la **fecha de la
  venta** cae en un feriado, los ítems marcados que vienen con la tarifa
  general (código 4, 15%) se graban con código 8; fuera de eso, un ítem que
  venga con 8 vuelve a 4. Ítems con otras tarifas (0%, 5%) no cambian. La
  nota de crédito no pasa por esto: replica el IVA de la factura.
- **Tarifa 8** en `iva_taxes`: `state = inactive` a propósito (no se ofrece al
  crear productos); el cálculo y el XML (`codigoPorcentaje` 8) la usan igual.
- `orders/create` y `orders/{id}` devuelven `differentiated_iva` (bool, feriado
  vigente hoy para la empresa) y `holiday` (`{id, name, starts_at, ends_at}` o
  `null`), y `holidays` (feriados que terminan desde hace 1 mes en adelante,
  vacío sin `base8`) para que el front decida el 8% según la fecha elegida.
  Los ítems de `orders/{id}` traen `differentiated_iva` y `products/create|edit`
  trae `base8`.
- `OrderExport` agrega columnas "Gra 8%" / "IVA 8%" si la empresa tiene `base8`.

### 3.2 Varias formas de pago (`order_payments`)

Una venta (factura o nota de venta) puede cobrarse con varias formas de
pago, p. ej. efectivo + transferencia. Cada fila de `order_payments` es un
`<pago>` del XML; deben sumar el `total` (el SRI exige Σ pagos = `importeTotal`).

- **Request** (`payments`, opcional): `[{pay_method, payment_type, amount, source_type?, source_id?, receipt_id?, receipt_number?}]`.
  - `pay_method`: código SRI Tabla 24 (`method_of_payments.code`).
  - `payment_type`: `CONTADO` o `CREDITO` (se pueden mezclar). `ANTICIPO`
    sigue siendo de toda la venta: con `payment_type=ANTICIPO` no se acepta `payments`.
  - Línea `CONTADO` con plan financiero: `source_type`/`source_id` obligatorios
    (caja/banco por línea); `receipt_*` solo con banco. Línea `CREDITO`: sin caja/banco.
  - Σ `amount` = `total` (±0.01) — si no, 422 en `payments`. Si el backend
    recalcula el total (IVA diferenciado en feriado) y deja de cuadrar, la
    venta se rechaza con 422 `message` antes de crear cobros
    (`OrderStoreService::ensurePaymentsMatchTotal`); sin `payments` la única
    línea ya toma el total recalculado. Al editar con varias líneas, igual.
  - Alguna línea `CREDITO` → `due_date` obligatorio; el `<plazo>` del XML va
    solo en las líneas a crédito.
- **Sin `payments`** (payload anterior, factura recurrente, proforma → factura):
  `OrderStoreService::resolvePaymentLines` arma una línea por el total con
  `pay_method` / `payment_type` / `source_*` de nivel venta. Un solo camino.
- **Al guardar** (`OrderStoreService::createPayments`): un `Movement`
  `COBRO_VENTA` por cada línea de contado con caja/banco (origen = la venta),
  `order_payments.movement_id` apunta a él y `orders.movement_id` al primero
  (compatibilidad). `payment_type` de la venta = `CREDITO` si alguna línea lo
  es, si no `CONTADO`. `paid` = Σ contado → la cartera carga solo `total - paid`.
- Proforma y nota de crédito no llevan formas de pago ni generan cobro.
- **XML / RIDE**: un `<pago>` y una fila de "Forma de pago" por línea. Ventas
  anteriores (sin filas en `order_payments`, p. ej. carga por lote) siguen con
  un solo pago `pay_method` por el total.
- **Detalle** (`GET orders/{id}`): `order_payments` con `source_type`/`source_id` del cobro.
- **Editar**: las formas de pago no se editan. Con una sola línea su monto
  sigue al nuevo total; con varias, `OrderUpdateRequest` rechaza cambiar el
  `total` (422 en `total`). Igual que antes, editar no ajusta los movimientos
  de tesorería ya generados.

### 3.3 Retención recibida del cliente (`OrderRetentionService`)

La retención la emite el cliente (agente de retención) sobre nuestra
factura. **No cambia el XML de la factura** (los `<pagos>` siguen sumando el
total) y **siempre se registra después de la venta**, solo sobre facturas
(`venta_factura`) no anuladas, una por factura.

- **Manual** (`POST orders/{id}/retention`): `serie` (`001-001-000000001`),
  `date` (Y-m-d, ≥ fecha de la factura), `authorization` (10–49 dígitos),
  `items[]`: `code` (1 renta / 2 IVA), `tax_code` (debe existir en `taxes`
  con el `type` que corresponde: `renta`/`iva`), `base`, `porcentage`, `value`.
- **Importando el XML** (`POST orders/{id}/retention/import`, multipart
  `xml`): `App\Xml\ReceivedRetentionParser` lee el XML autorizado
  (`<autorizacion>` con el comprobante en CDATA; exige `estado` AUTORIZADO) o
  el `<comprobanteRetencion>` suelto, versión 1.0.0 (`<impuestos>`) o 2.0.0
  (`<docsSustento>`). Valida que `identificacionSujetoRetenido` = RUC de la
  empresa y que lo haya emitido el cliente de la venta (`ruc` = su
  identificación, o su cédula + 001). En v2 toma solo las líneas cuyo
  `numDocSustento` es esta factura (una retención puede cubrir varias). Serie
  = `estab-ptoEmi-secuencial`, autorización = `numeroAutorizacion` (o
  `claveAcceso`). **El archivo no se guarda**: solo se leen los datos.
  ISD (código 6) no se soporta.
- **Qué guarda**: `order_retention_items` + en `orders`: `serie_retencion`,
  `date_retention`, `authorization_retention`, `iva_retention`, `rent_retention`.
- **Cartera**: si la factura tiene movimientos de cartera (crédito/anticipo),
  se abona un `RETENCION` (haber) y el valor no puede superar el saldo de la
  factura en cartera. Venta de contado: solo se registra el dato fiscal.
- **Saldo pendiente**: `Order::pendingBalance()` = `total - paid - retención`;
  lo usan los abonos (`AccountsReceivablePaymentService`), cartera vencida
  (`customers/overdue`, excluye las facturas saldadas por retención) y el
  dashboard.
- **Cliente que paga neto al contado**: registrar la venta con dos formas de
  pago (§3.2): CONTADO por lo recibido + CREDITO por lo que retendrá; al
  registrar la retención la factura queda saldada.
- **Eliminar** (`DELETE`): borra líneas y campos y revierte el abono con un
  `RETENCION` en el debe.
- Listado (`GET orders`): cada fila trae `atts.retained` (total retenido, 0
  si no hay) y `atts.pending` (`pendingBalance()` solo en CREDITO/ANTICIPO; 0 en
  contado, porque las ventas de contado anteriores a §3.2 tienen `paid = 0`).
- Respuesta y detalle (`GET orders/{id}` → `retention`, `null` si no hay):
  `{serie, date, authorization, iva, renta, total, pending, items[]}`.

### `OrderStoreRequest` (`app/Http/Requests/Order/OrderStoreRequest.php`)

- `authorize()` retorna `true` sin comprobar propiedad del recurso (`:11`).
- Reglas principales (`:16`): `customer_id` exists, `total` numeric,
  `voucher_type_id` debe existir en `voucher_types` con `module=venta` y
  `active=true` (acepta los 4 slugs de §1, no solo factura/nota crédito),
  `point_id` exists, `date` requerido,
  `products` present array con `product_id/quantity/price/discount/iva`
  requeridos por ítem. Todos los campos de totales (`sub_total`, `base*`,
  `iva*`, `ice`, `discount`) son `sometimes|numeric` — se aceptan pero luego
  se **descartan y recalculan** (§2). `serie` **no** es un campo del
  request — la genera el backend a partir de `point_id` (ver
  [facturacion-electronica/README.md §0](./facturacion-electronica/README.md#0-catálogo-de-tipos-de-comprobante-voucher_types)),
  cualquier valor que se mande se ignora.
- **Regla de negocio — tope consumidor final** (`after()`, `:57-71`): si el
  cliente tiene `identication === '9999999999999'` y `total > 50`, error
  `"No es posible una venta mayor a $50 a consumidor final."`
- **Regla de negocio — `plate` obligatoria en transporte** (`after()` +
  `hasTransportService()`): si algún `products[].product_id` corresponde a un
  `Product` con `type_product == Product::TYPE_SERVICE` y `aux_cod` dentro de
  los códigos de `SriCategory` tipo `transporte`, `plate` (placa del
  vehículo) es obligatoria aunque la regla base la marque `nullable`.

### `OrderUpdateRequest` (`app/Http/Requests/Order/OrderUpdateRequest.php`)

- Reglas mínimas (`:16`): `total`, `products`, `aditionals`, `plate`
  (`sometimes|nullable`, igual que en creación). No re-valida `customer_id`,
  `date`, `serie`, `point_id` ni `voucher_type` (no se editan). A diferencia
  de `OrderStoreRequest`, no repite la regla de "obligatoria si hay servicio
  de transporte" — se puede guardar sin `plate` aunque la orden tenga un
  producto de transporte.
- **Regla — estados protegidos** (`after()`, `:30-48`): bloquea la edición si
  el estado es `ENVIADO`, `RECIBIDA`, `EN_PROCESO`, `AUTORIZADO` o `ANULADO`.
  Solo se puede editar en `CREADO`, `DEVUELTA` o `NO AUTORIZADO`.

### Listado (`OrderController::index`, `:26`)

Join con `customers`, orden por `created_at` desc, paginación configurable
(`paginate`, default 15). Filtros: `search` (LIKE sobre `serie` y nombre del
cliente, con escape de `%`/`_` — `:35`), `date` (`whereDate`) y `state`
(uno o varios separados por coma, ej. `?state=DEVUELTA,NO AUTORIZADO`). Devuelve
`OrderResources` (id + `atts` + `customer`, `app/Http/Resources/OrderResources.php`).

## 4. Endpoints principales

Todas bajo el grupo autenticado de `routes/api.php:34-45`.

| Método | Ruta | Acción | Controlador |
|---|---|---|---|
| GET | `orders` | Listado paginado + filtros | `OrderController::index` |
| GET | `orders/create` | Datos para el formulario | `OrderController::create` |
| POST | `orders` | Crear venta (factura, nota crédito, nota venta o proforma) | `OrderController::store` |
| GET | `orders/{order}/convert-to-invoice` | Clonar una proforma en factura nueva | `OrderController::convertToInvoice` |
| POST | `orders/{order}/duplicate` | Copiar una venta (CREADO, sin enviar al SRI) | `OrderController::duplicate` |
| POST | `orders/lot` | Carga por lote (Excel) | `OrderController::storeLot` (`OrderLotService::store`) |
| GET | `orders/{order}` | Detalle para edición | `OrderController::edit` |
| PUT | `orders/{order}` | Actualizar venta | `OrderController::update` |
| GET | `orders/{order}/pdf` | PDF del comprobante | `OrderController::pdf` |
| GET | `orders/{order}/printf` | PDF formato ticket | `OrderController::printf` |
| GET | `orders/{order}/process` | Emitir/avanzar en el SRI | `OrderLifecycleController::process` |
| POST | `orders/{order}/cancel` | Anular | `OrderLifecycleController::cancel` |
| GET | `orders/{order}/mail` | Reenviar correo | `OrderLifecycleController::mail` |
| GET | `orders/{order}/xml` | Descargar XML | `OrderLifecycleController::download` |
| POST | `orders/{order}/retention` | Registrar a mano la retención recibida (§3.3) | `OrderRetentionController::store` |
| POST | `orders/{order}/retention/import` | Registrar la retención leyendo el XML del cliente (§3.3) | `OrderRetentionController::import` |
| DELETE | `orders/{order}/retention` | Eliminar la retención registrada (revierte cartera) | `OrderRetentionController::destroy` |

## 5. Puntos de mejora

Hallazgos concretos con evidencia. Los relativos a cálculo de totales y SOAP
ya están cubiertos en [facturacion-electronica/ventas.md](./facturacion-electronica/ventas.md);
aquí van los específicos del módulo Ventas general.

### 5.1 — `Lot::create()` descarta `date` y `voucher_type` (bug de fillable)

`OrderLotService::store` crea el lote con `date` y `voucher_type`
(`OrderLotService.php:53-60`), pero el `$fillable` de `Lot`
(`Lot.php:9-12`) solo incluye `emision_point_id, serie, authorization, state`.
Esas dos columnas existen en la tabla (migración
`2026_04_13_234605_add_date_voucher_type_to_lots_table.php`) pero **se
descartan silenciosamente** por mass-assignment: el lote queda con `date` y
`voucher_type` en `null`. Sigue sin corregirse tras el refactor a service (no
era el alcance de ese cambio).

### 5.2 — `OrderController::storeLot` no responde en el happy path

`OrderLotService::store()` no retorna nada y el controlador no construye una
respuesta de éxito → HTTP 200 con cuerpo vacío si todo sale bien. Preservado
intencionalmente en el refactor a service (no se tocó el contrato con el
frontend); si el frontend en algún momento necesita el `Lot`/las `Order`
creadas en la respuesta, hay que decidirlo explícitamente. Además, los
`response()->json(['msm' => ...])` de error dentro de `OrderLotService::store`
(vía `RuntimeException`, atrapada en `OrderController::storeLot`) usan status
200 para condiciones que son de validación.

### 5.3 — La carga por lote no usa `OrderTotalsCalculator`

`OrderLotService::buildOrderRows` calcula totales inline con la fórmula
antigua `iva = subTotal * percentage * 0.01` y `total = subTotal + iva`
(`OrderLotService.php:154-183`), sin descuento, sin ICE y sin la corrección
de doble redondeo. Es exactamente la **segunda fuente de cálculo** que el fix
documentado en facturación electrónica eliminó del flujo normal, pero que
sigue viva aquí — mismo riesgo de `ERROR EN DIFERENCIAS` del SRI. Además arma
las columnas dinámicamente (`base{$percentage}`, `iva{$percentage}`): para un
producto al 12% generaría `iva12`, columna que no existe y sería descartada.
Sigue sin corregirse tras el refactor a service.

### 5.4 — Regla de tope de $50 a consumidor final solo en creación

`OrderStoreRequest::after()` valida `total > 50` para consumidor final
(`OrderStoreRequest.php:67`), pero `OrderUpdateRequest` no replica esa regla.
Una venta a consumidor final creada bajo el tope puede **editarse** por encima
de $50 sin que la validación la bloquee.

### 5.5 — `OrderUpdateService` no reconcilia `repayments`

`OrderStoreService::createOrder` crea `repayments` (`OrderStoreService.php:38`),
pero `OrderUpdateService::updateOrder` (`OrderUpdateService.php:17-39`) solo
regenera ítems y adicionales — **nunca toca los reembolsos**. Al editar una
factura de reembolso, los `Repayment`/`RepaymentTax` originales quedan
huérfanos y desincronizados de los ítems recreados.

### 5.6 — ~~`OrderExport` está definido pero nunca se invoca~~ (resuelto)

Ya cableado: `GET orders/export/{yearMonth}` (`OrderController::export`,
`routes/api.php`) descarga el xlsx del mes vía `OrderExport`. De paso se
encontró y corrigió un bug latente: `OrderExport::query()` no declaraba tipo
de retorno, incompatible con `Maatwebsite\Excel\Concerns\FromQuery::query()`
— cualquier intento de usar la clase tiraba `Fatal error` (nunca se había
detectado porque nada la invocaba). `ShopExport` tiene el mismo problema de
tipo y **tampoco está enrutada** — si se cablea un endpoint equivalente para
Compras, aplicar el mismo fix (`query(): Builder`) antes.

### 5.7 — Typo `'succes'` en las respuestas de `OrderLifecycleController`

Todas las respuestas JSON usan la clave mal escrita `'succes'` en vez de
`'success'` (`OrderLifecycleController.php:20,23,30,34,42,45`). No es solo
cosmético: el frontend queda acoplado a la clave con typo; corregirla exige un
cambio coordinado.

### 5.8 — Reglas de `after()` no distinguen tipo de comprobante

El tope de $50 a consumidor final y la placa obligatoria en transporte
(§3) corren igual para los 4 slugs de venta, incluyendo `venta_proforma` y
`venta_nota_venta`. No estaba en el alcance del refactor a `voucher_type_id`
decidir si una proforma (que ni siquiera es un documento fiscal) debería
quedar exenta de esas reglas — queda como decisión de negocio pendiente.

### 5.9 — `authorize()` siempre `true` en los FormRequest

Tanto `OrderStoreRequest` como `OrderUpdateRequest` retornan `true` en
`authorize()` sin verificar que la `Order`/cliente pertenezcan a la empresa del
usuario autenticado. La segregación multiempresa depende enteramente de que los
servicios asignen `branch_id` desde `Auth::user()->company`; no hay defensa a
nivel de request contra manipular `{order}` de otra empresa vía route-model
binding (p.ej. en `update`, que hace binding directo de `Order`).

## 6. Ventas de unidades (motos)

Contrato completo: `docs/caracteristicas-producto.md` §14 y §15.

- La línea apunta a la **unidad**, con cantidad 1 y sin presentación.
  Factura y nota de venta no aceptan el modelo de una plantilla con campos
  por unidad. La proforma sí lo acepta, pero `convert-to-invoice` lo
  rechaza (422).
- Disponibilidad (`UnitSaleService::lineErrors`): con inventario,
  stock > 0; sin inventario, que no esté en otra venta vigente (más
  facturas/notas de venta que notas de crédito vigentes).
- **Foto**: `order_items.details` guarda las características al crear o
  editar (excepto en la nota de crédito). El XML y el PDF salen de ella,
  así un reproceso no cambia si después se edita el producto.
- El lote (`orders/lot`) rechaza productos por unidad.
