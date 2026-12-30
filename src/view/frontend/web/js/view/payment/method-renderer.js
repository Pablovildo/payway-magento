define([
    'ko',
    'Magento_Checkout/js/view/payment/default',
    'Csfm_Payway/js/card-form',
    'Magento_Checkout/js/action/set-payment-information-extended',
    'Magento_Checkout/js/action/get-totals',
    'Magento_Checkout/js/model/full-screen-loader',
    'Magento_Checkout/js/model/payment/additional-validators',
    'Magento_Checkout/js/model/quote',
    'Magento_Checkout/js/model/totals',
    'Magento_Customer/js/model/customer'
], function (ko, Component, CardForm, setPaymentInformation, getTotals, loader, validators, quote, totals, customer) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Csfm_Payway/payment'
        },

        initialize: function () {
            this._super();
            this.config = window.checkoutConfig.payment[this.getCode()];
            this.isPaying = ko.observable(false);
            this.card = null;
            // Plan que la tienda ya sumó al total.
            this.applied = this.feeAmount() > 0 ? null : '';
            this.isSending = false;
            quote.paymentMethod.subscribe(this.syncPlan, this);
            quote.totals.subscribe(function () {
                if (this.form) {
                    this.form.showPlans();
                }
            }, this);

            return this;
        },

        mountForm: function (element) {
            this.form = new CardForm(this.config, this.baseTotal.bind(this), this.syncPlan.bind(this));
            element.appendChild(this.form.node);
            this.syncPlan();
        },

        feeAmount: function () {
            var segment = totals.totals() ? totals.getSegment(this.config.feeCode) : null;

            return segment ? +segment.value : 0;
        },

        /** Total sin el recargo que ya esté sumado. */
        baseTotal: function () {
            var current = quote.totals();
            // El total que se cobra viene aparte porque grand_total puede no incluir impuestos.
            var segment = current ? totals.getSegment('grand_total') : null;

            return (segment ? +segment.value : 0) - this.feeAmount();
        },

        isSelected: function () {
            return !!quote.paymentMethod() && quote.paymentMethod().method === this.getCode();
        },

        /** Tarjeta y plan con recargo que eligió el cliente, o vacío. */
        wantedPlan: function () {
            var choice = this.form ? this.form.choice() : null;

            return choice && choice.rate > 1 ? choice.card + '/' + choice.plan : '';
        },

        /** Magento no guarda el pago sin dirección ni sin el email de un invitado. */
        canSend: function () {
            return !!quote.billingAddress() && (customer.isLoggedIn() || !!quote.guestEmail);
        },

        /** Dice si el total que ve el cliente corresponde al plan que eligió. */
        isPlanShown: function () {
            var wanted = this.wantedPlan();

            return this.applied === wanted && !!wanted === this.feeAmount() > 0;
        },

        /**
         * Guarda el plan en el carrito para que el total incluya su recargo.
         *
         * Con otro medio de pago no hace falta: Magento guarda el cambio y el recargo desaparece.
         */
        syncPlan: function () {
            var self = this;
            var wanted = this.wantedPlan();
            var parts = wanted.split('/');

            if (this.isSending || this.isPaying() || !this.isSelected() || !this.canSend()) {
                return;
            }
            if (this.applied === wanted && (wanted || !this.feeAmount())) {
                return;
            }
            this.isSending = true;
            setPaymentInformation(this.messageContainer, {
                method: this.getCode(),
                additional_data: {card: parts[0] || '0', plan: parts[1] || '0'}
            }, true).then(function () {
                self.applied = wanted;

                return getTotals([]);
            }).always(function () {
                self.isSending = false;
                // Si falló, se intenta de nuevo al pagar; si el cliente cambió de plan mientras tanto, ahora.
                if (self.wantedPlan() !== wanted) {
                    self.syncPlan();
                }
            });
        },

        getData: function () {
            var choice = this.form ? this.form.choice() : null;
            var data = {card: choice ? String(choice.card) : '0', plan: choice ? String(choice.plan) : '0'};

            Object.assign(data, this.card || {});

            return {method: this.getCode(), additional_data: data};
        },

        placeOrder: function (data, event) {
            var self = this;
            var parent = this._super;

            if (event) {
                event.preventDefault();
            }
            if (this.isPaying() || !this.form || !this.isPlaceOrderActionAllowed() || !validators.validate()) {
                return false;
            }
            if (this.form.check() && !this.isPlanShown()) {
                // El cliente tiene que ver el total con recargo antes de pagar.
                this.applied = null;
                this.syncPlan();
                this.form.fail(this.config.text['e_total']);
                return false;
            }
            this.isPaying(true);
            loader.startLoader();
            this.form.tokenize().then(function (card) {
                self.card = card;
                parent.call(self, data);
            }).catch(function () {
                // El formulario ya muestra el motivo.
            }).then(function () {
                // El token sirve para un solo intento.
                self.card = null;
                self.isPaying(false);
                loader.stopLoader();
            });

            return true;
        }
    });
});
