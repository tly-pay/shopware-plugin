/** Badge modifier of a Payment status or creation state, shared by the Orders list and detail. */
export function statusKind(status) {
    switch (status) {
        case 'paid':
            return 'ok';
        case 'partially_paid':
        case 'overpaid':
        case 'review_required':
            return 'pending';
        case 'expired':
        case 'cancelled':
            return 'muted';
        case 'creating':
        case 'failed':
            return 'warn';
        default:
            return 'off';
    }
}

/** Feedback codes shown as success; every other code is an error unless listed as info. */
export const SUCCESS_RESULTS = ['saved', 'disconnected', 'checkout_saved', 'checkout_icons_synced', 'site_saved', 'reconcile_applied'];
export const INFO_RESULTS = ['connection_cancelled'];

/** Snippet key of a result code, falling back to the generic message for unknown codes. */
export function resultKey(code, known) {
    return known.includes(code) ? `tly-pay.result.${code}` : 'tly-pay.result.default';
}

/** The Payment detail in the merchant's TLY Pay, or '' without a configured app Origin. */
export function paymentUrl(consoleOrigin, paymentId) {
    return consoleOrigin && paymentId
        ? `${consoleOrigin}/payments/detail?resource=payments&ref=${encodeURIComponent(paymentId)}` : '';
}
