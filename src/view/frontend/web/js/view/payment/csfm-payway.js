define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, renderers) {
    'use strict';

    renderers.push({
        type: 'csfm_payway',
        component: 'Csfm_Payway/js/view/payment/method-renderer'
    });

    return Component.extend({});
});
