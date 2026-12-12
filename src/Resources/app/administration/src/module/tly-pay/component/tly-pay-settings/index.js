import template from './tly-pay-settings.html.twig';
import {
    coinLabels, iconGroups, iconOptions, isDirty, joinList, savedAppearance, shownIcons, splitAround, titleRoute,
    toggleIcon, unacceptedLabels,
} from '../../icons';

const COINS_TOKEN = '%coins%';

/**
 * Settings tab: the connection panel, the Checkout panel (mode cards and checkout appearance, saved
 * together) and the collapsed Advanced panel (site, disconnect).
 *
 * Checkout appearance shows the payment method row before anything is saved: the preview, the note
 * about selected coins the Store does not accept, the summary of the text settings and the Save button
 * all follow the unsaved controls. The preview draws the row with the default Storefront look; the
 * title is the native name of the payment method.
 */
export default {
    template,

    props: {
        status: { type: Object, required: true },
        domainId: { type: String, default: null },
        domainOptions: { type: Array, required: true },
        busy: { type: Boolean, default: false },
        popupState: { type: String, default: null },
        paymentMethod: { type: Object, default: null },
    },

    emits: ['update:domainId', 'connect', 'refresh', 'disconnect', 'save-checkout', 'sync-icons', 'save-site'],

    data() {
        const saved = savedAppearance(this.status);
        return {
            checkoutMode: saved.mode,
            checkoutIcons: saved.icons,
            coinNames: saved.coinNames,
            syncing: false,
            siteMode: this.status.site_mode || 'standard',
            confirmed: false,
            modes: ['embedded', 'hosted'],
            sites: ['standard', 'test'],
        };
    },

    computed: {
        state() {
            return this.status.state || 'off';
        },
        canConnect() {
            return this.status.release_complete && !!this.domainId && !this.busy;
        },
        iconOptions() {
            return iconOptions(this.status, Shopware.Filter.getByName('asset'));
        },
        iconGroups() {
            return iconGroups(this.iconOptions);
        },
        /** Without a connection or an accepted coin the panel explains what to do first. */
        hasAccepted() {
            return this.iconOptions.some((option) => option.accepted);
        },
        shownIcons() {
            return shownIcons(this.iconOptions, this.checkoutIcons);
        },
        unaccepted() {
            return unacceptedLabels(this.iconOptions, this.checkoutIcons);
        },
        unacceptedText() {
            return joinList(this.unaccepted, this.$t('tly-pay.appearance.and'));
        },
        /** The note around the coin names, which are rendered in bold. */
        warnParts() {
            const key = this.unaccepted.length === 1 ? 'tly-pay.appearance.noteOne' : 'tly-pay.appearance.noteMany';
            return splitAround(this.$t(key, { coins: COINS_TOKEN }), COINS_TOKEN);
        },
        title() {
            return this.paymentMethod?.name || this.$t('tly-pay.appearance.titleDefault');
        },
        titleRoute() {
            return titleRoute(this.$router, this.paymentMethod?.id);
        },
        /** The sentence checkout adds under the title while the coin names are shown. */
        coinNamesText() {
            const labels = coinLabels(this.iconOptions, this.checkoutIcons);
            return labels.length > 0
                ? this.$t('tly-pay.appearance.payWith', { coins: joinList(labels, this.$t('tly-pay.appearance.and')) })
                : this.$t('tly-pay.appearance.payWithDefault');
        },
        dirty() {
            return isDirty(savedAppearance(this.status),
                { mode: this.checkoutMode, icons: this.checkoutIcons, coinNames: this.coinNames }, this.hasAccepted);
        },
    },

    watch: {
        'status.checkout_mode'(mode) {
            this.checkoutMode = mode || 'embedded';
        },
        'status.checkout_icons'(icons) {
            this.checkoutIcons = [...(icons || [])];
        },
        'status.checkout_coin_names'(shown) {
            this.coinNames = shown === true;
        },
        'status.site_mode'(mode) {
            this.siteMode = mode || 'standard';
        },
        busy(busy) {
            if (!busy) {
                this.syncing = false;
            }
        },
    },

    methods: {
        onIcon(mark, checked) {
            this.checkoutIcons = toggleIcon(this.checkoutIcons, mark, checked);
        },

        /** Saves the mode, the coin names switch and, while the tiles are offered, exactly the checked icons. */
        saveCheckout() {
            this.$emit('save-checkout', {
                mode: this.checkoutMode,
                icons: this.hasAccepted ? this.shownIcons.map((option) => option.mark) : null,
                coinNames: this.coinNames,
            });
        },

        syncIcons() {
            this.syncing = true;
            this.$emit('sync-icons');
        },
    },
};
