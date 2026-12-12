/**
 * Checkout appearance of the Settings tab: the icon options with their bundled image, the selection,
 * the texts derived from it and the saved state the Save button compares with.
 */

/** Handler of the Crypto payment method; its native name is the checkout title. */
export const PAYMENT_HANDLER = 'TlyPay\\Payment\\TlyPaymentHandler';

/** One option per mark the status lists, in the order checkout shows the icons, with the URL of its bundled icon. */
export function iconOptions(status, asset) {
    return (status?.checkout_icon_options || []).map((option) => ({ ...option, src: asset(`tlypay/${option.file}`) }));
}

/** The selection after checking or unchecking one mark. */
export function toggleIcon(selected, mark, checked) {
    const rest = selected.filter((item) => item !== mark);
    return checked ? [...rest, mark] : rest;
}

/** The tiles in two groups, accepted by the Store or not; an empty group is left out. */
export function iconGroups(options) {
    return [
        { name: 'accepted', options: options.filter((option) => option.accepted) },
        { name: 'other', options: options.filter((option) => !option.accepted) },
    ].filter((group) => group.options.length > 0);
}

/** The icons checkout shows: every selected option, accepted or not, in option order. */
export function shownIcons(options, selected) {
    return options.filter((option) => selected.includes(option.mark));
}

/** Labels of the selected coins the Store does not accept, which the note names. */
export function unacceptedLabels(options, selected) {
    return shownIcons(options, selected).filter((option) => !option.accepted).map((option) => option.label);
}

/**
 * Labels the coin names sentence lists: the icons shown or, without any, the coins the Store accepts.
 * Empty when the Store accepts none either; the generic sentence is shown then.
 */
export function coinLabels(options, selected) {
    const shown = shownIcons(options, selected);
    return (shown.length > 0 ? shown : options.filter((option) => option.accepted)).map((option) => option.label);
}

/** Joins a list as the storefront template does (`join(', ', ' and ')`): "A", "A and B", "A, B and C". */
export function joinList(items, and) {
    if (items.length < 2) {
        return items.join('');
    }
    return `${items.slice(0, -1).join(', ')} ${and} ${items[items.length - 1]}`;
}

/** The text before and after a placeholder value, so the value can be rendered as its own element. */
export function splitAround(text, token) {
    const at = text.indexOf(token);
    return at < 0 ? [text, ''] : [text.slice(0, at), text.slice(at + token.length)];
}

/** The saved checkout settings of a status, as the controls compare them. */
export function savedAppearance(status) {
    return {
        mode: status?.checkout_mode || 'embedded',
        icons: [...(status?.checkout_icons || [])],
        coinNames: status?.checkout_coin_names === true,
    };
}

/**
 * Whether the controls differ from the saved state. The icon selection counts only while the panel
 * offers the tiles (`withIcons`); its order does not matter.
 */
export function isDirty(saved, current, withIcons) {
    const sameIcons = saved.icons.length === current.icons.length
        && saved.icons.every((mark) => current.icons.includes(mark));
    return saved.mode !== current.mode || saved.coinNames !== current.coinNames || (withIcons && !sameIcons);
}

/**
 * Where the title is edited: the detail page of the payment method in Settings > Payment methods, the
 * list when the method is unknown, or null when this Administration has neither route.
 */
export function titleRoute(router, paymentMethodId) {
    if (paymentMethodId && router?.hasRoute?.('sw.settings.payment.detail')) {
        return { name: 'sw.settings.payment.detail', params: { id: paymentMethodId } };
    }
    return router?.hasRoute?.('sw.settings.payment.overview') ? { name: 'sw.settings.payment.overview' } : null;
}
