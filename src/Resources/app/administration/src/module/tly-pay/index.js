import TlyPayIndex from './page/tly-pay-index';
import TlyPayOrders from './component/tly-pay-orders';
import TlyPayOrderDetail from './component/tly-pay-order-detail';
import TlyPaySettings from './component/tly-pay-settings';
import TlyPayDashboardBanner from './component/tly-pay-dashboard-banner';
import dashboardTemplate from './extension/sw-dashboard-index/sw-dashboard-index.html.twig';

Shopware.Component.register('tly-pay-index', TlyPayIndex);
Shopware.Component.register('tly-pay-orders', TlyPayOrders);
Shopware.Component.register('tly-pay-order-detail', TlyPayOrderDetail);
Shopware.Component.register('tly-pay-settings', TlyPaySettings);
Shopware.Component.register('tly-pay-dashboard-banner', TlyPayDashboardBanner);
Shopware.Component.override('sw-dashboard-index', { template: dashboardTemplate });

Shopware.Module.register('tly-pay', {
    type: 'plugin',
    name: 'tly-pay',
    title: 'tly-pay.general.title',
    description: 'tly-pay.general.description',
    color: '#5989fe',
    icon: 'regular-credit-card',

    routes: {
        index: {
            component: 'tly-pay-index',
            path: 'index',
            meta: {
                parentPath: 'sw.settings.index.plugins',
            },
        },
    },

    settingsItem: {
        group: 'plugins',
        to: 'tly.pay.index',
        icon: 'regular-credit-card',
    },
});
