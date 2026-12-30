/** Línea "Costo de financiación" en el resumen de la compra y del carrito. */
define([
    'Magento_Checkout/js/view/summary/abstract-total',
    'Magento_Checkout/js/model/totals'
], function (Component, totals) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Csfm_Payway/fee'
        },

        segment: function () {
            return totals.totals() ? totals.getSegment('csfm_payway_fee') : null;
        },

        isVisible: function () {
            var segment = this.segment();

            return !!segment && segment.value > 0;
        },

        title: function () {
            return this.segment().title;
        },

        value: function () {
            return this.getFormattedPrice(this.segment().value);
        }
    });
});
