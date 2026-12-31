# Guía completa del módulo

**Español** · [English](guide.en.md) · [Português](guia.pt-BR.md)

Versión documentada: 0.1.3. Última actualización: 31 de diciembre de 2026.

## 1. Resumen

Este módulo cobra con tarjeta en tiendas **Adobe Commerce 2.4.9** de Argentina a través de [Payway](https://documentacion-ventasonline.payway.com.ar) (ex Decidir). Funciona con PHP 8.5 y está pensado para trabajar junto con [Antifraude ClearSale para Adobe Commerce](https://github.com/Pablovildo/clearsale-magento): le entrega todos los datos de la tarjeta que necesita el análisis de fraude.

**Estado:** listo para que un equipo técnico lo valide en una tienda de pruebas. **Todavía no se debe usar en producción**, porque faltan las pruebas de la [sección 10](#10-qué-está-probado-y-qué-falta).

Es un proyecto independiente, escrito desde cero. No es un producto oficial de Payway, de ClearSale ni de Adobe.

## 2. Cómo funciona

1. **El cliente completa la tarjeta.** El número y el código de seguridad van directo del navegador a Payway, que devuelve un token de un solo uso.
2. **La tienda cobra.** El servidor envía a Payway el token, el importe y las cuotas con la clave privada.
3. **Payway responde.** Si aprueba, Magento crea el pedido. Si rechaza, no se crea ningún pedido y el cliente ve el motivo.
4. **ClearSale recibe el pedido** con la tarjeta completa. Payway confirma los datos de la tarjeta antes.

### Cobrar al comprar o después

| Ajuste "Cuándo cobrar" | Al comprar | Con ClearSale |
|---|---|---|
| Al comprar | Se cobra y se crea la factura | El análisis ocurre después del cobro. Si se rechaza, el comercio decide si devuelve |
| Después: autorizar y cobrar al facturar | Se reserva el importe sin cobrar | El análisis ocurre **antes** del cobro. Si se aprueba, se cobra; si se rechaza, se anula |

**Recomendación:** pide a Payway que configure el comercio en **dos pasos** y elige "Después: autorizar y cobrar al facturar". Evita cobrar y devolver compras fraudulentas. Payway da 15 días corridos para cobrar. Visa Débito no admite esta modalidad.

El ajuste y la configuración de Payway deberían coincidir. Si no coinciden, el módulo se adapta:

- **La tienda cobra al comprar y Payway trabaja en dos pasos:** el módulo cobra la autorización en el momento.
- **La tienda autoriza y Payway trabaja en un paso:** Payway cobra igual. El pedido lo avisa, y crear la factura no cobra de nuevo.

### Protección contra cobros dobles

- Cada intento lleva una referencia única. Si la respuesta de Payway se pierde, el módulo busca el pago por esa referencia en lugar de cobrar otra vez.
- Si no se sabe qué pasó, el pedido queda en "Payment Review" y se consulta cada cinco minutos durante una hora, y después una vez por hora durante tres días. Después, un comentario avisa que hay que revisarlo a mano. Si a los 20 minutos Payway no conoce el pago, el pedido se cancela.
- Si Payway cobró pero Magento no pudo guardar el pedido, el cobro se devuelve solo. Si no se puede en el momento, lo hace la tarea programada.
- Mientras un intento anterior del mismo carrito está en duda, no se cobra otro.
- Antes de devolver, el módulo compara el saldo con Payway. Si una devolución anterior ya se hizo pero Magento no la guardó, solo la registra. Si los importes no coinciden, no devuelve nada y avisa.

## 3. Requisitos

- Adobe Commerce 2.4.9 con PHP 8.5. También admite PHP 8.4 y Magento Open Source 2.4.9.
- Tienda con moneda base y moneda de compra en pesos argentinos (ARS), y HTTPS en producción.
- Clave pública y clave privada de Payway para cada ambiente. Las entrega soporte@payway.com.ar.
- El cron de Magento en funcionamiento.
- El checkout de Magento con el tema Luma o uno derivado.
- Para el análisis de fraude, el módulo de ClearSale 0.3.3 o posterior. Actualiza los dos módulos juntos.

## 4. Instalación

1. Descomprime el ZIP en la raíz de Magento. Los archivos quedan en `app/code/Csfm/Payway`.
2. Ejecuta estos comandos:

```bash
bin/magento module:enable Csfm_Payway
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

3. Abre **Stores > Configuration > Sales > Payment Methods > Payway Argentina**.
4. Deja el ambiente de pruebas y carga sus claves. Al guardar, con el medio activado, se comprueba la conexión.
5. Completa las cuotas de las tarjetas que tengas habilitadas.
6. Haz una compra de prueba.

Puede convivir con otro módulo de Payway: usa un código propio, `csfm_payway`. Para no mostrar dos veces el mismo medio, activa uno solo.

En Adobe Commerce en la nube, agrega el módulo al repositorio del proyecto y habilítalo en `app/etc/config.php`.

Para generar el ZIP desde el repositorio, ejecuta `bin/build.sh`. El archivo queda en `dist/`.

## 5. Ajustes

Todos se pueden definir por sitio web o por vista de tienda.

| Ajuste | Uso | Valor inicial |
|---|---|---|
| Activar | Muestra el medio de pago en la tienda | No |
| Título | Nombre que ve el cliente | Tarjeta de crédito o débito |
| Ambiente | Pruebas o producción. Un pago se devuelve siempre en el ambiente donde se cobró | Pruebas |
| Claves | Públicas y privadas de cada ambiente. Las privadas se guardan cifradas | Vacío |
| Cuándo cobrar | Al comprar, o autorizar y cobrar después | Al comprar |
| Cobrar o anular según ClearSale | Aplica la decisión a las autorizaciones | Sí |
| Tarjetas y cuotas | Planes de cada tarjeta | Visa y Mastercard, 1 pago |
| Nombre en el resumen | Hasta 25 caracteres, para el resumen de la tarjeta | Vacío |
| No usar Cybersource | Solo si los pagos se rechazan con `cybersource_error` | No |
| Orden | Posición entre los medios de pago | Vacío |

Las claves privadas también se pueden cargar con `bin/magento config:sensitive:set`.

### Planes de cuotas

Cada plan se escribe `cuotas=código:coeficiente`. El código y el coeficiente son opcionales.

| Texto | Qué ofrece |
|---|---|
| `1` | Un pago |
| `1, 3, 6` | 1, 3 y 6 cuotas sin recargo |
| `1, 6:1.15` | 1 pago, o 6 cuotas con 15 % de recargo |
| `3=13` | 3 cuotas, informadas a Payway con el código de plan 13 |

- El recargo aparece como "Costo de financiación" en el resumen de la compra, el pedido, la factura, la nota de crédito y los correos. Se suma sin impuestos: consulta con tu contador si corresponde agregarlos.
- Payway y ClearSale reciben el mismo total que muestra el pedido.
- Las tarjetas de débito y prepagas solo admiten 1 cuota.
- El comercio es responsable de informar el costo financiero total que exige la normativa argentina. El módulo muestra cuota y total, no el CFT.

## 6. Uso con ClearSale

1. Instala [el módulo de ClearSale](https://github.com/Pablovildo/clearsale-magento), versión 0.3.3 o posterior. Reconoce este medio de pago sin configuración adicional.
2. Desactiva su modo pasivo cuando quieras que las decisiones se apliquen. En modo pasivo, las autorizaciones se cobran o anulan a mano.

| Decisión | Pago autorizado | Pago ya cobrado |
|---|---|---|
| Aprobado | Se cobra y se crea la factura | El pedido se libera |
| Rechazado | Se anula y el pedido se cancela | El pedido queda retenido. **No se devuelve solo** |

Si el cobro o la anulación automáticos fallan, el pedido queda con un comentario. Cuando no se pudo guardar el resultado, se repite cada cinco minutos, hasta 12 veces; después, un comentario pide cobrar o anular a mano.

Si alguien libera el pedido con **Unhold** antes de la decisión, el módulo respeta ese cambio y **no cobra ni anula la autorización**. Un comentario avisa que hay que hacerlo a mano antes de enviar el pedido.

### Datos que recibe ClearSale

| Dato | Campo de ClearSale | Origen |
|---|---|---|
| Primeros 6 dígitos (BIN) | `CardBin` | Payway |
| Últimos 4 dígitos | `CardEndNumber` | Payway |
| Titular | `CardHolderName` | Payway |
| DNI del titular | `LegalDocument` | Payway |
| Vencimiento | `CardExpirationDate` | Formulario |
| Marca | `CardType` | Tarjeta elegida, validada por Payway |
| Cuotas reales | `QtyInstallments` | Plan elegido |
| Cupón | `Nsu` | Payway |
| ID del pago | `TRANSACTION_ID` | Payway |
| Importe con recargo | `Amount`, `TotalOrder` | Pedido |

"Payway" significa que el dato se consulta a Payway después del pago: no se confía en lo que envió el navegador. Si esa consulta falla, o si el pago se confirmó más tarde, se usa el del formulario.

## 7. Operación diaria

| Tarea | Cómo se hace |
|---|---|
| Cobrar una autorización | Crear la factura con "Capture Online" |
| Anular una autorización | **Cancel** o **Void** en el pedido |
| Devolver todo o una parte | Nota de crédito **desde la factura**, con el botón **Refund** |
| Averiguar un pago sin confirmar | Se hace solo; el pedido está en "Payment Review" |

- "Refund Offline" registra la devolución en Magento, pero **no devuelve el dinero**.
- Cuando ClearSale aprueba y se cobra, se crea la factura y Magento la envía por correo si ese aviso está activado.
- Si el módulo cancela un pedido, el cupón que usó vuelve a estar disponible.
- Una autorización se cobra completa: si se factura una parte con cobro, también desde la API, el módulo lo rechaza. Lo mismo ocurre si Payway ya cobró porque el comercio opera en un paso: factura el pedido entero, o lo que falta facturar. Un pedido ya cobrado y facturado en parte no se puede cancelar.
- Si Payway no confirma una devolución, revisa el pago en su panel antes de repetirla.
- Si Payway rechaza una devolución o una anulación, Magento no la registra y muestra el motivo.
- Si Payway informa un importe distinto al del pedido, queda un comentario para revisarlo.
- El bloque del pago en el pedido muestra estado, ID, cupón, cuotas y la fecha límite para cobrar.

## 8. Seguridad y privacidad

- El número completo y el código de seguridad nunca llegan a la tienda.
- El token, el titular y el DNI se usan en memoria durante la compra. Este módulo no los guarda.
- En el pedido quedan BIN, últimos 4 dígitos, vencimiento, marca, cuotas, cupón e IDs.
- El módulo de ClearSale guarda titular y DNI cifrados hasta que ClearSale lo acepta.
- El registro `var/log/payway.log` no contiene datos personales, de tarjeta ni claves.
- El servidor vuelve a calcular el recargo y no acepta planes que no estén en los ajustes.
- Antes de cobrar se borran del carrito los datos de pago que solo puede escribir este módulo: nadie puede presentar una compra como ya pagada.
- El formulario está en la página de la tienda, así que el comercio sigue teniendo obligaciones PCI DSS. Confirma con Payway qué cuestionario corresponde.
- Menciona a Payway y a ClearSale en la política de privacidad.

## 9. Problemas frecuentes

| Síntoma | Causa probable |
|---|---|
| El medio de pago no aparece | Faltan claves o tarjetas, la moneda no es ARS o producción no tiene HTTPS |
| "No pudimos conectar con Payway" en el formulario | Clave pública incorrecta, sin conexión o una política CSP propia que bloquea a Payway |
| "El número no corresponde a la tarjeta elegida" | El cliente eligió crédito con una tarjeta de débito, o al revés |
| Rechazo con `cybersource_error` | El comercio tiene Cybersource activo: usa el ajuste o pide a Payway que lo desactive |
| Pedidos detenidos en "Payment Review" | El cron de Magento no funciona o Payway no responde. Mira `var/log/payway.log` |
| "El total cambió" | Otro módulo modificó el total después de calcularse el recargo. Revisa el orden de los totales |

El módulo ya permite en la política CSP de Magento las dos direcciones de Payway.

## 10. Qué está probado y qué falta

Pruebas del 30 de diciembre de 2026 con PHP 8.5 y el código de Magento Open Source 2.4.9, la base de Adobe Commerce. El código propio de Adobe Commerce requiere una licencia y no se pudo usar.

| Área | Estado |
|---|---|
| Compilación de Magento y archivos XML | Correcta |
| Cobro, factura, recargo, autorización, anulación, devolución, respuestas perdidas y decisión de ClearSale | 100 comprobaciones con las clases de Magento y un Payway simulado, sin base de datos |
| Los dos módulos juntos: retención, decisión, cobro, anulación y fallas intermedias | 69 comprobaciones simuladas, hechas durante una auditoría. No están en el repositorio |
| Los dos módulos juntos, al azar | Unas 50.000 compras simuladas con cortes, respuestas perdidas y errores en puntos al azar. Sin cobros perdidos ni dobles con la versión final. No están en el repositorio |
| Formulario en Chromium con los archivos del checkout de Magento | Correcto, con la tienda y Payway simulados. El número y el código no llegan a la tienda |
| Cobro en el ambiente de pruebas real de Payway | **Sin probar con este módulo.** Usa las mismas operaciones que [Payway para WooCommerce](https://github.com/Pablovildo/payway-woocommerce), que sí se probó ahí |
| Tienda Adobe Commerce instalada: base de datos, checkout completo, panel y cron | **Sin probar** |
| Producción | **Sin probar** |

### Lista de validación

- [ ] Instalación en una tienda de pruebas con Adobe Commerce 2.4.9 y PHP 8.5.
- [ ] Compra manual con un navegador de computadora y uno de teléfono, como invitado y con cuenta.
- [ ] Compra con las claves de prueba del comercio: pedido, factura y totales correctos.
- [ ] Compra en cuotas con recargo: el mismo total en el resumen, el pedido, la factura, los correos y Payway.
- [ ] Autorización, cobro desde la factura y anulación.
- [ ] Devolución parcial y total desde la factura.
- [ ] Rechazo real de una tarjeta.
- [ ] Decisión de ClearSale: aprobada cobra, rechazada anula.
- [ ] Cupones, tarjetas de regalo, puntos y crédito de la tienda junto con cuotas.
- [ ] Cada tarjeta y plan que se vaya a ofrecer, incluidos los códigos de plan.
- [ ] Primera compra en producción de bajo importe, con su devolución.
- [ ] Revisión de código y de seguridad por otra persona.

## 11. Limitaciones

- **3D Secure:** no está incluido. Hacen falta claves de un comercio con 3DS habilitado para desarrollarlo.
- **Cybersource:** no se envían sus datos. El análisis lo hace ClearSale.
- **Checkout:** no funciona con Hyvä Checkout, GraphQL ni aplicaciones propias, porque necesitan su propio formulario.
- **Pedidos creados en el panel y envío a varias direcciones:** el medio de pago no se ofrece.
- **Pedidos asíncronos (`AsyncOrder`):** no se deben activar. El pago se procesaría fuera de la compra, sin el token.
- **No incluye:** tarjetas guardadas, suscripciones, pagos en efectivo, link de pago ni pagos divididos.
- **Sin avisos de Payway:** su documentación no ofrece un webhook. Una devolución hecha en el panel de Payway no se refleja en Magento.
- **Idioma:** los textos están en español. Se pueden traducir con un paquete de idioma de Magento.

## 12. Contrato para otros módulos

Los datos se leen con `$order->getPayment()->getAdditionalInformation()`.

| Clave | Contenido |
|---|---|
| `state` | `captured`, `authorized`, `voided`, `rejected` o `pending` |
| `payment_id`, `reference`, `mode` | ID de Payway, referencia de la tienda y ambiente |
| `cents`, `refunded_cents` | Importe cobrado y devuelto, en centavos |
| `payment_method_id`, `card_name` | Tarjeta |
| `bin`, `last_four_digits`, `cc_exp_month`, `cc_exp_year` | Datos permitidos de la tarjeta |
| `installments` | Cantidad real de cuotas |
| `ticket`, `authorization`, `authorized_at` | Cupón, código de autorización y fecha |

El recargo está en `csfm_payway_fee` y `base_csfm_payway_fee` del pedido, la factura y la nota de crédito.

| Evento | Uso |
|---|---|
| `csfm_payway_card_verified` | Lo emite este módulo con `quote_id` y `card`: titular y DNI confirmados por Payway |
| `csfm_clearsale_decision` | Lo escucha este módulo. Recibe `order` e `is_approved` |
| `csfm_payway_confirmed` | Lo emite este módulo con `order` cuando se confirma un pago pendiente |

Para completar el pago antes de enviarlo, usa un plugin de Magento sobre `Csfm\Payway\Model\Api::pay`.

## 13. Estructura del código

| Archivo en `src/` | Responsabilidad |
|---|---|
| `Model/Payments.php` | Cobrar, confirmar, capturar, anular y devolver |
| `Model/Attempts.php` | Cobros en curso y devolución de los que quedan sin pedido |
| `Model/Orders.php` | Pagos pendientes y decisión de ClearSale |
| `Model/Api.php` | Cliente de la API de Payway |
| `Model/Cards.php` | Tarjetas y planes |
| `Model/Fee.php`, `Model/Total/` | Recargo |
| `Model/Messages.php` | Mensajes de rechazo |
| `Gateway/Command.php`, `etc/di.xml` | Unión con el sistema de pagos de Magento |
| `Observer/`, `Cron/Run.php` | Eventos y tarea programada |
| `Block/`, `Plugin/ShowFee.php` | Panel, detalle del pago y totales |
| `view/frontend/web/js/card-form.js` | Formulario y token |
| `view/frontend/web/js/view/payment/method-renderer.js` | Unión con el checkout |

Las pruebas no necesitan una tienda instalada:

```bash
MAGENTO_PATH=/ruta/a/magento php tests/run.php
```

Usa una copia sin compilar, es decir, sin `generated/metadata`.
