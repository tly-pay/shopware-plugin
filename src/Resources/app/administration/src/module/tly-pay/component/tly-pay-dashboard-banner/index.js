import template from './tly-pay-dashboard-banner.html.twig';
import './tly-pay-dashboard-banner.scss';

/**
 * Dashboard onboarding banner until a Sales Channel is connected; afterwards a notice while a
 * connection needs the wallet setup or stopped working. It reads only saved states.
 */
export default {
    template,

    inject: ['tlyPayApiService'],

    data() {
        return { states: null };
    },

    computed: {
        view() {
            if (this.states === null) {
                return null;
            }
            const states = Object.values(this.states);
            if (states.length === 0) {
                return 'onboarding';
            }
            if (states.includes('warn')) {
                return 'attention';
            }
            return states.includes('pending') ? 'wallet' : null;
        },
        markSrc() {
            return Shopware.Filter.getByName('asset')('tlypay/tly-pay-mark.svg');
        },
    },

    created() {
        this.tlyPayApiService.overview().then((overview) => {
            this.states = overview.connections || {};
        }).catch(() => {
            this.states = null;
        });
    },
};
