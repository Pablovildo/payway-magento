# Complete module guide

[Español](guia.es.md) · **English** · [Português](guia.pt-BR.md)

Documented version: 0.1.3. Last updated: December 31, 2026.

## 1. Summary

This module takes card payments in **Adobe Commerce 2.4.9** stores in Argentina through [Payway](https://documentacion-ventasonline.payway.com.ar) (formerly Decidir). It works with PHP 8.5 and is designed to work with [ClearSale Antifraud for Adobe Commerce](https://github.com/Pablovildo/clearsale-magento): it provides all the card data that the fraud analysis needs.

**Status:** ready for a technical team to validate on a test store. **Do not use it in production yet**, because the tests in [section 10](#10-what-is-tested-and-what-is-missing) are still pending.

This is an independent project, written from scratch. It is not an official product of Payway, ClearSale or Adobe.

The admin and checkout texts are in Spanish. This guide quotes them with a translation.

## 2. How it works

1. **The customer enters the card.** The number and security code go straight from the browser to Payway, which returns a single-use token.
2. **The store charges.** The server sends Payway the token, the amount and the installments, using the private key.
3. **Payway answers.** If it approves, Magento creates the order. If it declines, no order is created and the customer sees the reason.
4. **ClearSale receives the order** with the complete card data. Payway confirms the card data first.

### Charging at purchase or later

| "Cuándo cobrar" (when to charge) setting | At purchase | With ClearSale |
|---|---|---|
| "Al comprar" (at purchase) | The card is charged and the invoice is created | The analysis happens after the charge. If it is rejected, the merchant decides whether to refund |
| "Después: autorizar y cobrar al facturar" (later: authorize, charge on invoice) | The amount is reserved but not charged | The analysis happens **before** the charge. If it is approved, the card is charged; if it is rejected, the authorization is voided |

**Recommendation:** ask Payway to set up the merchant account in **two steps** and choose the second option. It avoids charging and refunding fraudulent purchases. Payway allows 15 calendar days to charge. Visa Débito does not support this mode.

The setting and the Payway configuration should match. If they do not, the module adapts:

- **The store charges at purchase and Payway works in two steps:** the module charges the authorization right away.
- **The store authorizes and Payway works in one step:** Payway charges anyway. The order says so, and creating the invoice does not charge again.

### Protection against double charges

- Each attempt carries a unique reference. If the Payway answer is lost, the module looks the payment up by that reference instead of charging again.
- If the outcome is unknown, the order stays in "Payment Review" and is checked every five minutes for an hour, then once an hour for three days. After that, a comment says it must be checked by hand. If Payway does not know the payment after 20 minutes, the order is canceled.
- If Payway charged but Magento could not save the order, the charge is refunded automatically. If that is not possible right away, the scheduled task does it.
- While an earlier attempt from the same cart is in doubt, no new charge is made.
- Before refunding, the module compares the balance with Payway. If an earlier refund was made but Magento did not save it, the module only records it. If the amounts do not match, it refunds nothing and says so.

## 3. Requirements

- Adobe Commerce 2.4.9 with PHP 8.5. PHP 8.4 and Magento Open Source 2.4.9 are also accepted.
- A store whose base and purchase currency are Argentine pesos (ARS), with HTTPS in production.
- A Payway public key and private key for each environment. soporte@payway.com.ar provides them.
- A working Magento cron.
- The Magento checkout with the Luma theme or one derived from it.
- For fraud analysis, version 0.3.3 or later of the ClearSale module. Update both modules together.

## 4. Installation

1. Unzip the file in the Magento root. The files go into `app/code/Csfm/Payway`.
2. Run these commands:

```bash
bin/magento module:enable Csfm_Payway
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

3. Open **Stores > Configuration > Sales > Payment Methods > Payway Argentina**.
4. Keep the test environment and enter its keys. When you save with the method enabled, the connection is checked.
5. Fill in the installments for the cards enabled in your account.
6. Make a test purchase.

It can coexist with another Payway module: it uses its own code, `csfm_payway`. To avoid showing the same method twice, enable only one.

On Adobe Commerce on cloud infrastructure, add the module to the project repository and enable it in `app/etc/config.php`.

To build the ZIP from the repository, run `bin/build.sh`. The file is created in `dist/`.

## 5. Settings

All of them can be set per website or store view.

| Setting | Use | Initial value |
|---|---|---|
| Activar (enable) | Shows the payment method in the store | No |
| Título (title) | Name shown to the customer | Tarjeta de crédito o débito |
| Ambiente (environment) | Test or production. A payment is always refunded in the environment where it was charged | Test |
| Claves (keys) | Public and private keys for each environment. Private keys are stored encrypted | Empty |
| Cuándo cobrar (when to charge) | At purchase, or authorize and charge later | At purchase |
| Cobrar o anular según ClearSale (charge or void based on ClearSale) | Applies the decision to authorizations | Yes |
| Tarjetas y cuotas (cards and installments) | Plans for each card | Visa and Mastercard, 1 payment |
| Nombre en el resumen (statement name) | Up to 25 characters, for the card statement | Empty |
| No usar Cybersource (do not use Cybersource) | Only if payments are declined with `cybersource_error` | No |
| Orden (order) | Position among the payment methods | Empty |

Private keys can also be set with `bin/magento config:sensitive:set`.

### Installment plans

Each plan is written as `installments=code:rate`. The code and the rate are optional.

| Text | What it offers |
|---|---|
| `1` | One payment |
| `1, 3, 6` | 1, 3 and 6 installments with no surcharge |
| `1, 6:1.15` | 1 payment, or 6 installments with a 15% surcharge |
| `3=13` | 3 installments, reported to Payway with plan code 13 |

- The surcharge appears as "Costo de financiación" (financing cost) in the purchase summary, order, invoice, credit memo and emails. It is added without taxes: ask your accountant whether they apply.
- Payway and ClearSale receive the same total that the order shows.
- Debit and prepaid cards only accept 1 installment.
- The merchant is responsible for disclosing the total financial cost (CFT) required by Argentine regulations. The module shows the installment and the total, not the CFT.

## 6. Use with ClearSale

1. Install [the ClearSale module](https://github.com/Pablovildo/clearsale-magento), version 0.3.3 or later. It recognizes this payment method with no extra configuration.
2. Turn off its passive mode when you want decisions to be applied. In passive mode, authorizations are charged or voided by hand.

| Decision | Authorized payment | Payment already charged |
|---|---|---|
| Approved | The card is charged and the invoice is created | The order is released |
| Rejected | The authorization is voided and the order is canceled | The order stays on hold. **It is not refunded automatically** |

If the automatic charge or void fails, the order gets a comment. When the result could not be saved, it is repeated every five minutes, up to 12 times; after that, a comment asks you to charge or void by hand.

If someone releases the order with **Unhold** before the decision, the module respects that change and **does not charge or void the authorization**. A comment says it must be done by hand before shipping the order.

### Data that ClearSale receives

| Data | ClearSale field | Source |
|---|---|---|
| First 6 digits (BIN) | `CardBin` | Payway |
| Last 4 digits | `CardEndNumber` | Payway |
| Cardholder | `CardHolderName` | Payway |
| Cardholder ID document (DNI) | `LegalDocument` | Payway |
| Expiration date | `CardExpirationDate` | Form |
| Brand | `CardType` | Chosen card, validated by Payway |
| Real installments | `QtyInstallments` | Chosen plan |
| Receipt number | `Nsu` | Payway |
| Payment ID | `TRANSACTION_ID` | Payway |
| Amount with surcharge | `Amount`, `TotalOrder` | Order |

"Payway" means the value is requested from Payway after the payment: what the browser sent is not trusted. If that request fails, or the payment was confirmed later, the form value is used.

## 7. Daily operation

| Task | How to do it |
|---|---|
| Charge an authorization | Create the invoice with "Capture Online" |
| Void an authorization | **Cancel** or **Void** on the order |
| Refund all or part | Credit memo **from the invoice**, with the **Refund** button |
| Check an unconfirmed payment | Automatic; the order is in "Payment Review" |

- "Refund Offline" records the refund in Magento but **does not return the money**.
- When ClearSale approves and the card is charged, the invoice is created and Magento emails it if that email is enabled.
- If the module cancels an order, the coupon it used becomes available again.
- An authorization is charged in full: if part of the order is invoiced with a charge, including through the API, the module refuses it. The same applies if Payway already charged because the merchant works in one step: invoice the whole order, or whatever is left to invoice. An order that was charged and partly invoiced cannot be canceled.
- If Payway does not confirm a refund, check the payment in its panel before repeating it.
- If Payway rejects a refund or a void, Magento does not record it and shows the reason.
- If Payway reports an amount different from the order's, a comment asks you to review it.
- The payment block in the order shows the status, ID, receipt number, installments and the deadline to charge.

## 8. Security and privacy

- The full number and the security code never reach the store.
- The token, the cardholder and the DNI are used in memory during the purchase. This module does not store them.
- The order keeps the BIN, last 4 digits, expiration date, brand, installments, receipt number and IDs.
- The ClearSale module stores the cardholder and DNI encrypted until ClearSale accepts the order.
- The `var/log/payway.log` file contains no personal data, card data or keys.
- The server recalculates the surcharge and does not accept plans that are not in the settings.
- Before charging, payment data that only this module may write is removed from the cart: nobody can present a purchase as already paid.
- The form is on the store page, so the merchant still has PCI DSS obligations. Ask Payway which questionnaire applies.
- Mention Payway and ClearSale in the privacy policy.

## 9. Troubleshooting

| Symptom | Likely cause |
|---|---|
| The payment method does not appear | Keys or cards are missing, the currency is not ARS, or production has no HTTPS |
| "No pudimos conectar con Payway" (we could not connect to Payway) in the form | Wrong public key, no connection, or your own CSP policy blocks Payway |
| "El número no corresponde a la tarjeta elegida" (the number does not match the chosen card) | The customer chose credit with a debit card, or the other way round |
| Declined with `cybersource_error` | The merchant account has Cybersource enabled: use the setting or ask Payway to turn it off |
| Orders stuck in "Payment Review" | The Magento cron is not running or Payway does not answer. Check `var/log/payway.log` |
| "El total cambió" (the total changed) | Another module changed the total after the surcharge was calculated. Check the order of the totals |

The module already allows both Payway addresses in the Magento CSP policy.

## 10. What is tested and what is missing

Tests from December 30, 2026, with PHP 8.5 and the Magento Open Source 2.4.9 code, the base of Adobe Commerce. The code exclusive to Adobe Commerce requires a license and could not be used.

| Area | Status |
|---|---|
| Magento compilation and XML files | Correct |
| Charge, invoice, surcharge, authorization, void, refund, lost answers and ClearSale decision | 100 checks with the Magento classes and a simulated Payway, without a database |
| Both modules together: hold, decision, charge, void and failures in between | 69 simulated checks, made during an audit. They are not in the repository |
| Both modules together, at random | About 50,000 simulated purchases with interruptions, lost answers and errors at random points. No lost or double charges with the final version. They are not in the repository |
| Form in Chromium with the Magento checkout files | Correct, with a simulated store and Payway. The number and code do not reach the store |
| Charge in the real Payway test environment | **Not tested with this module.** It uses the same operations as [Payway for WooCommerce](https://github.com/Pablovildo/payway-woocommerce), which was tested there |
| Installed Adobe Commerce store: database, full checkout, admin and cron | **Not tested** |
| Production | **Not tested** |

### Validation checklist

- [ ] Installation on a test store with Adobe Commerce 2.4.9 and PHP 8.5.
- [ ] Manual purchase with a desktop browser and a phone browser, as a guest and with an account.
- [ ] Purchase with the merchant's test keys: correct order, invoice and totals.
- [ ] Installment purchase with a surcharge: the same total in the summary, order, invoice, emails and Payway.
- [ ] Authorization, charge from the invoice, and void.
- [ ] Partial and full refund from the invoice.
- [ ] Real card decline.
- [ ] ClearSale decision: approved charges, rejected voids.
- [ ] Coupons, gift cards, reward points and store credit together with installments.
- [ ] Every card and plan to be offered, including plan codes.
- [ ] First low-value purchase in production, with its refund.
- [ ] Code and security review by another person.

## 11. Limitations

- **3D Secure:** not included. Developing it requires keys from a merchant account with 3DS enabled.
- **Cybersource:** its data is not sent. ClearSale does the analysis.
- **Checkout:** it does not work with Hyvä Checkout, GraphQL or custom apps, because they need their own form.
- **Orders created in the admin and multiple shipping addresses:** the payment method is not offered.
- **Asynchronous orders (`AsyncOrder`):** must not be enabled. The payment would be processed outside the purchase, without the token.
- **Not included:** saved cards, subscriptions, cash payments, payment links or split payments.
- **No Payway notifications:** its documentation offers no webhook. A refund made in the Payway panel is not reflected in Magento.
- **Language:** the texts are in Spanish. They can be translated with a Magento language package.

## 12. Contract for other modules

The data is read with `$order->getPayment()->getAdditionalInformation()`.

| Key | Content |
|---|---|
| `state` | `captured`, `authorized`, `voided`, `rejected` or `pending` |
| `payment_id`, `reference`, `mode` | Payway ID, store reference and environment |
| `cents`, `refunded_cents` | Charged and refunded amounts, in cents |
| `payment_method_id`, `card_name` | Card |
| `bin`, `last_four_digits`, `cc_exp_month`, `cc_exp_year` | Permitted card data |
| `installments` | Real number of installments |
| `ticket`, `authorization`, `authorized_at` | Receipt number, authorization code and date |

The surcharge is in `csfm_payway_fee` and `base_csfm_payway_fee` on the order, invoice and credit memo.

| Event | Use |
|---|---|
| `csfm_payway_card_verified` | Dispatched by this module with `quote_id` and `card`: cardholder and DNI confirmed by Payway |
| `csfm_clearsale_decision` | This module listens to it. It receives `order` and `is_approved` |
| `csfm_payway_confirmed` | Dispatched by this module with `order` when a pending payment is confirmed |

To complete the payment before it is sent, use a Magento plugin on `Csfm\Payway\Model\Api::pay`.

## 13. Code structure

| File in `src/` | Responsibility |
|---|---|
| `Model/Payments.php` | Charge, confirm, capture, void and refund |
| `Model/Attempts.php` | Charges in progress, and refunds for those left without an order |
| `Model/Orders.php` | Pending payments and the ClearSale decision |
| `Model/Api.php` | Payway API client |
| `Model/Cards.php` | Cards and plans |
| `Model/Fee.php`, `Model/Total/` | Surcharge |
| `Model/Messages.php` | Decline messages |
| `Gateway/Command.php`, `etc/di.xml` | Link to the Magento payment system |
| `Observer/`, `Cron/Run.php` | Events and scheduled task |
| `Block/`, `Plugin/ShowFee.php` | Admin, payment details and totals |
| `view/frontend/web/js/card-form.js` | Form and token |
| `view/frontend/web/js/view/payment/method-renderer.js` | Link to the checkout |

The tests do not need an installed store:

```bash
MAGENTO_PATH=/path/to/magento php tests/run.php
```

Use an uncompiled copy, that is, one without `generated/metadata`.
