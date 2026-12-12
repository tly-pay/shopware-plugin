import template from './tly-pay-index.html.twig';
import './tly-pay-index.scss';
import { listen, navigate, openPopup, relay, returnParams } from '../../connect';
import { INFO_RESULTS, SUCCESS_RESULTS, resultKey } from '../../status';
import { PAYMENT_HANDLER } from '../../icons';
import snippets from '../../snippet/en-GB.json';

const { Criteria } = Shopware.Data;
// Shopware's Defaults::SALES_CHANNEL_TYPE_STOREFRONT.
const STOREFRONT_TYPE_ID = '8a243080f92e4c719546314b577cf82b';
const isHttpsDomain = (domain) => /^https:\/\//i.test(domain?.url || '');
const KNOWN_RESULTS = Object.keys(snippets['tly-pay'].result);

/**
 * TLY Pay page: the branded header with the connection status of the selected Sales Channel, the
 * Orders tab (default) and the Settings tab with the connection, Checkout and Advanced panels.
 */
export default {
    template,

    inject: ['tlyPayApiService', 'repositoryFactory'],

    data() {
        return {
            salesChannels: [],
            salesChannelId: null,
            domainId: null,
            status: null,
            paymentMethod: null,
            loading: true,
            busy: false,
            tab: 'orders',
            result: null,
            retryState: '',
            popupState: null,
            popupAttempt: '',
            popupDone: false,
            detailId: null,
            unlisten: null,
        };
    },

    computed: {
        salesChannel() {
            return this.salesChannels.find((channel) => channel.id === this.salesChannelId) || null;
        },
        salesChannelOptions() {
            return this.salesChannels.map((channel) => ({
                value: channel.id,
                label: channel.translated?.name || channel.name,
            }));
        },
        domainOptions() {
            return Array.from(this.salesChannel?.domains || []).filter((domain) => isHttpsDomain(domain)).map((domain) => ({
                value: domain.id,
                label: `${domain.url} (${domain.currency?.isoCode || ''})`,
            }));
        },
        state() {
            return this.status?.state || 'off';
        },
        consoleOrigin() {
            return this.status?.console_origin || '';
        },
        /**
         * Until the Sales Channel is connected the header offers Connect TLY Pay (as the WooCommerce,
         * Medusa and Vendure plugins do), the same action as the Settings tab with the chosen domain;
         * once connected it opens the TLY Pay account.
         */
        canConnect() {
            return !!this.status?.release_complete && !!this.domainId && !this.busy;
        },
        markSrc() {
            return Shopware.Filter.getByName('asset')('tlypay/tly-pay-mark.svg');
        },
        resultVariant() {
            if (SUCCESS_RESULTS.includes(this.result)) {
                return 'positive';
            }
            return INFO_RESULTS.includes(this.result) ? 'info' : 'critical';
        },
        resultText() {
            return this.result ? this.$t(resultKey(this.result, KNOWN_RESULTS)) : '';
        },
    },

    created() {
        this.unlisten = listen(window, (message) => this.onRelay(message));
        this.init();
    },

    beforeUnmount() {
        if (this.unlisten) {
            this.unlisten();
        }
    },

    methods: {
        async init() {
            const criteria = new Criteria(1, 100);
            criteria.addAssociation('domains.currency');
            criteria.addSorting(Criteria.sort('name', 'ASC'));
            const channels = await this.repositoryFactory.create('sales_channel').search(criteria);
            // Only an https:// domain can carry the connection (the Headless channel's placeholder domain cannot).
            this.salesChannels = Array.from(channels)
                .filter((channel) => Array.from(channel.domains || []).some((domain) => isHttpsDomain(domain)));
            this.loadPaymentMethod();
            const params = returnParams(this.$route.query);
            if (params) {
                await this.handleReturn(params);
            }
            if (!this.salesChannel) {
                // A fresh shop lists Headless before its Storefront by name; open the Storefront first.
                const storefront = this.salesChannels.find((channel) => channel.typeId === STOREFRONT_TYPE_ID);
                this.salesChannelId = (storefront || this.salesChannels[0])?.id || null;
            }
            await this.refresh();
        },

        /**
         * Reads the Crypto payment method: its native name is the checkout title the Settings tab shows
         * and links to. Without the permission to read payment methods the default title is shown.
         */
        async loadPaymentMethod() {
            try {
                const criteria = new Criteria(1, 1);
                criteria.addFilter(Criteria.equals('handlerIdentifier', PAYMENT_HANDLER));
                const method = Array.from(await this.repositoryFactory.create('payment_method').search(criteria))[0];
                this.paymentMethod = method ? { id: method.id, name: method.translated?.name || method.name || '' } : null;
            } catch (_) {
                this.paymentMethod = null;
            }
        },

        async handleReturn(params) {
            this.salesChannelId = params.channel;
            this.tab = 'settings';
            let outcome = { result: params.result, retry: false };
            if (!params.result) {
                outcome = await this.tlyPayApiService.complete(params.channel, params.state, params.code)
                    .catch(() => ({ result: 'unavailable', retry: false }));
            }
            const retry = outcome.retry ? params.state : '';
            this.$router.replace({ name: 'tly.pay.index' });
            if (params.popup) {
                this.popupDone = relay(window, { channel: params.channel, attempt: params.state, result: outcome.result, retry });
            }
            this.showResult(outcome.result, retry);
        },

        onRelay(message) {
            if (!this.popupAttempt || this.popupAttempt !== message.attempt || this.salesChannelId !== message.channel) {
                return;
            }
            this.popupAttempt = '';
            this.popupState = null;
            this.tab = 'settings';
            this.showResult(message.result, message.retry);
            this.refresh();
        },

        async refresh() {
            if (!this.salesChannelId) {
                this.loading = false;
                return;
            }
            this.loading = true;
            try {
                this.status = await this.tlyPayApiService.status(this.salesChannelId);
            } catch (_) {
                this.status = null;
                this.showResult('unavailable');
            } finally {
                this.loading = false;
            }
            const domains = this.domainOptions.map((option) => option.value);
            if (this.status?.domain_id && domains.includes(this.status.domain_id)) {
                this.domainId = this.status.domain_id;
            } else if (!domains.includes(this.domainId)) {
                this.domainId = domains[0] || null;
            }
        },

        onSalesChannel(id) {
            this.popupAttempt = '';
            this.popupState = null;
            this.salesChannelId = id;
            this.detailId = null;
            this.result = null;
            this.retryState = '';
            this.refresh();
        },

        onTab(tab) {
            this.tab = tab;
            this.detailId = null;
            if (tab === 'settings') {
                this.refresh();
            }
        },

        /** Runs from the click so the popup opens synchronously before the start request. */
        connect() {
            const popup = openPopup(window);
            this.popupAttempt = '';
            this.popupState = popup ? 'open' : null;
            this.busy = true;
            this.tlyPayApiService.start(this.salesChannelId, this.domainId, popup !== null).then((response) => {
                if (!response.redirect_url) {
                    throw response;
                }
                if (popup) {
                    this.popupAttempt = new URL(response.redirect_url).searchParams.get('state');
                }
                navigate(window, popup, response.redirect_url);
            }).catch((response) => {
                if (popup) {
                    popup.close();
                }
                this.popupState = null;
                this.showResult(response?.result || 'unavailable');
            }).finally(() => {
                this.busy = false;
            });
        },

        async retry() {
            this.busy = true;
            const outcome = await this.tlyPayApiService.retry(this.salesChannelId, this.retryState)
                .catch(() => ({ result: 'unavailable', retry: true }));
            this.busy = false;
            this.showResult(outcome.result, outcome.retry ? this.retryState : '');
            this.refresh();
        },

        async disconnect(confirmed) {
            this.busy = true;
            const outcome = await this.tlyPayApiService.disconnect(this.salesChannelId, confirmed)
                .catch(() => ({ result: 'persistence_failed' }));
            this.busy = false;
            this.showResult(outcome.result);
            this.refresh();
        },

        /**
         * Saves the Checkout panel: the mode, the coin names switch and the icon selection, which may be
         * empty; `icons` is null while the panel offers no icons, which keeps the saved selection.
         */
        async saveCheckout({ mode, icons, coinNames }) {
            this.busy = true;
            const outcome = await this.tlyPayApiService.saveCheckout(this.salesChannelId, mode, icons, coinNames)
                .catch(() => ({ result: 'checkout_mode_invalid' }));
            this.busy = false;
            this.showResult(outcome.result);
            this.refresh();
        },

        /** Re-reads the Store and selects exactly the coins it accepts now; a failed check keeps the selection. */
        async syncIcons() {
            this.busy = true;
            const outcome = await this.tlyPayApiService.syncIcons(this.salesChannelId)
                .catch(() => ({ result: 'unavailable' }));
            this.busy = false;
            this.showResult(outcome.result);
            this.refresh();
        },

        /** The site applies to the whole installation; the saved connections are kept. */
        async saveSite(mode) {
            this.busy = true;
            const outcome = await this.tlyPayApiService.saveSite(mode)
                .catch(() => ({ result: 'site_invalid' }));
            this.busy = false;
            this.showResult(outcome.result);
            this.refresh();
        },

        resultKeyFor(code) {
            return resultKey(code, KNOWN_RESULTS);
        },

        showResult(code, retry = '') {
            this.result = code || null;
            this.retryState = retry || '';
        },
    },
};
