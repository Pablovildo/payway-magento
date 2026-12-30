# Payway para Adobe Commerce 2.4.9

**Guía completa · Complete guide · Guia completo:** [Español](docs/guia.es.md) · [English](docs/guide.en.md) · [Português](docs/guia.pt-BR.md)

Módulo para Adobe Commerce 2.4.9 (Magento) y PHP 8.5 que cobra con tarjeta en Argentina con Payway (ex Decidir). Entrega a [Antifraude ClearSale para Adobe Commerce](https://github.com/Pablovildo/clearsale-magento) todos los datos que necesita el análisis de fraude. Es un proyecto independiente, no un producto oficial de Payway, ClearSale ni Adobe.

**Estado: 0.1.2, en desarrollo.** Compila y pasa sus pruebas con PHP 8.5 y Magento Open Source 2.4.9, la base de Adobe Commerce, con Payway simulado. Falta probarlo en una tienda instalada y con las claves del comercio: no usar en producción.

## Qué hace

- Cobra con crédito, débito y prepagas, con cuotas y recargo por plan.
- Envía el número y el código de la tarjeta directo a Payway: nunca pasan por la tienda.
- Informa a ClearSale BIN, últimos 4 dígitos, titular, DNI, vencimiento, marca, cuotas, cupón e ID del pago.
- Puede autorizar primero, cobrar cuando ClearSale aprueba y anular cuando rechaza.
- Evita cobros dobles aunque se pierda la respuesta de Payway, y devuelve los que quedan sin pedido.
- Devuelve todo o una parte desde la factura.

No incluye 3D Secure, tarjetas guardadas, GraphQL ni Hyvä Checkout. Mira las [limitaciones](docs/guia.es.md#11-limitaciones).

## Instalación

Genera el ZIP con `bin/build.sh`, descomprímelo en la raíz de Magento y ejecuta:

```bash
bin/magento module:enable Csfm_Payway
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

Después abre **Stores > Configuration > Sales > Payment Methods > Payway Argentina**, carga las claves de pruebas y las cuotas de cada tarjeta.

## Pruebas

No necesitan una tienda instalada ni usan una base de datos. Solo hace falta el código de Magento con sus dependencias:

```bash
MAGENTO_PATH=/ruta/a/magento php tests/run.php
```

Usa una copia sin compilar, es decir, sin `generated/metadata`.
