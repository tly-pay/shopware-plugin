/** Administration client of the TLY Pay plugin actions (`/api/_action/tly-pay/*`). */
const { ApiService } = Shopware.Classes;

class TlyPayApiService extends ApiService {
    constructor(httpClient, loginService) {
        super(httpClient, loginService, '_action/tly-pay', 'application/json');
        this.name = 'tlyPayApiService';
    }

    request(method, path, body = null, params = {}) {
        const url = `${this.getApiBasePath()}/${path}`;
        const headers = this.getBasicHeaders();
        const call = method === 'get'
            ? this.httpClient.get(url, { params, headers })
            : this.httpClient.post(url, body, { headers });
        return call.then((response) => ApiService.handleResponse(response));
    }

    status(salesChannelId) {
        return this.request('get', 'connection', null, { sales_channel_id: salesChannelId });
    }

    overview() {
        return this.request('get', 'connections');
    }

    start(salesChannelId, domainId, popup) {
        return this.request('post', 'connect/start', {
            sales_channel_id: salesChannelId, domain_id: domainId, popup: popup ? '1' : '0',
        });
    }

    complete(salesChannelId, state, code) {
        return this.request('post', 'connect/complete', { sales_channel_id: salesChannelId, state, code });
    }

    retry(salesChannelId, state) {
        return this.request('post', 'connect/retry', { sales_channel_id: salesChannelId, state });
    }

    disconnect(salesChannelId, confirmed) {
        return this.request('post', 'connection/disconnect', {
            sales_channel_id: salesChannelId, confirm: confirmed ? '1' : '0',
        });
    }

    /** `icons` is the list that replaces the selection, or null to keep it. */
    saveCheckout(salesChannelId, mode, icons, coinNames) {
        return this.request('post', 'settings', {
            sales_channel_id: salesChannelId, checkout_mode: mode, checkout_icons: icons, checkout_coin_names: coinNames,
        });
    }

    syncIcons(salesChannelId) {
        return this.request('post', 'checkout-icons/sync', { sales_channel_id: salesChannelId });
    }

    saveSite(mode) {
        return this.request('post', 'site', { site_mode: mode });
    }

    orders(salesChannelId, status, page) {
        return this.request('get', 'orders', null, { sales_channel_id: salesChannelId, status, page });
    }

    order(transactionId) {
        return this.request('get', `orders/${transactionId}`);
    }

    reconcile(transactionId) {
        return this.request('post', `orders/${transactionId}/reconcile`, {});
    }
}

Shopware.Service().register('tlyPayApiService', () => new TlyPayApiService(
    Shopware.Application.getContainer('init').httpClient,
    Shopware.Service('loginService'),
));
