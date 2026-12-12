import template from './tly-pay-order-detail.html.twig';
import { paymentUrl, statusKind } from '../../status';

/**
 * One order's Payment: the local facts, the live status read once from TLY Pay (the local facts stay
 * when it cannot be reached), the notifications received and Reconcile when TLY Pay reports a status
 * this shop has not applied yet.
 */
export default {
    template,

    inject: ['tlyPayApiService'],

    props: {
        transactionId: { type: String, required: true },
        consoleOrigin: { type: String, default: '' },
    },

    emits: ['back', 'result'],

    data() {
        return { detail: null, missing: false, loading: true, reconciling: false };
    },

    computed: {
        consoleLink() {
            return paymentUrl(this.consoleOrigin, this.detail?.payment_id);
        },
    },

    created() {
        this.load();
    },

    methods: {
        async load() {
            this.loading = true;
            try {
                this.detail = await this.tlyPayApiService.order(this.transactionId);
            } catch (_) {
                this.missing = true;
            } finally {
                this.loading = false;
            }
        },
        async reconcile() {
            this.reconciling = true;
            const outcome = await this.tlyPayApiService.reconcile(this.transactionId)
                .catch(() => ({ result: 'reconcile_failed' }));
            this.reconciling = false;
            this.$emit('result', outcome.result);
            this.load();
        },
        kind(status) {
            return statusKind(status);
        },
        time(value) {
            if (!value) {
                return '';
            }
            return Shopware.Filter.getByName('date')(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`);
        },
    },
};
