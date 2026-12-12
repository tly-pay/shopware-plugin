import template from './tly-pay-orders.html.twig';
import { paymentUrl, statusKind } from '../../status';

const FILTERS = ['all', 'open', 'paid', 'attention', 'closed', 'creating'];

/** Orders of the selected Sales Channel that chose crypto payment; reads only the plugin tables. */
export default {
    template,

    inject: ['tlyPayApiService'],

    props: {
        salesChannelId: { type: String, required: true },
        consoleOrigin: { type: String, default: '' },
    },

    emits: ['open'],

    data() {
        return { filters: FILTERS, filter: 'all', page: 1, list: null, failed: false, loading: true };
    },

    computed: {
        empty() {
            return this.list !== null && this.list.counts.all === 0;
        },
    },

    created() {
        this.load();
    },

    methods: {
        async load() {
            this.loading = true;
            try {
                this.list = await this.tlyPayApiService.orders(this.salesChannelId, this.filter, this.page);
                this.page = this.list.page;
                this.failed = false;
            } catch (_) {
                this.failed = true;
            } finally {
                this.loading = false;
            }
        },
        setFilter(filter) {
            this.filter = filter;
            this.page = 1;
            this.load();
        },
        paginate({ page }) {
            this.page = page;
            this.load();
        },
        kind(status) {
            return statusKind(status);
        },
        paymentLink(paymentId) {
            return paymentUrl(this.consoleOrigin, paymentId);
        },
        time(value) {
            return value ? Shopware.Filter.getByName('date')(`${value.replace(' ', 'T')}Z`) : '';
        },
    },
};
