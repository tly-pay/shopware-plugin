/**
 * Popup handling of the TLY Pay account connection, free of Administration globals.
 *
 * The consent page is cross-origin and its pages send Cross-Origin-Opener-Policy, which severs
 * `window.opener` in the popup. The popup therefore completes the connection on this Administration
 * origin itself and relays the result to the tab that opened it through BroadcastChannel and a
 * localStorage write, then tries to close. The same policy hides the popup state from this tab
 * (`popup.closed` turns true while it is still open), so the tab only waits for the relayed result.
 * When the browser blocks the popup, the same flow runs in the current tab.
 */
export const WINDOW_NAME = 'tly-pay-connect';
export const CHANNEL = 'tly-pay-connect';
export const STORAGE_KEY = 'tly-pay-connect-result';
export const RESULT_TYPE = 'tly-pay-connect-result';
export const POPUP_FEATURES = 'popup,width=520,height=720';

const STATE = /^[A-Za-z0-9_-]{43}$/;
const UUID = /^[0-9a-f]{32}$/;
const CODE = /^[a-z0-9_]{1,64}$/;

/** Opens an empty popup synchronously from the click; null when the browser blocks it. */
export function openPopup(win) {
    try {
        return win.open('', WINDOW_NAME, POPUP_FEATURES) || null;
    } catch (_) {
        return null;
    }
}

/** Sends the popup to the consent page, or this tab when no popup is open. */
export function navigate(win, popup, url) {
    if (popup && !popup.closed) {
        popup.location.href = url;
        popup.focus();
        return 'popup';
    }
    win.location.assign(url);
    return 'page';
}

/** Reads the return of the storefront callback from the route query; null when there is none. */
export function returnParams(query) {
    const value = (key) => (typeof query[key] === 'string' ? query[key] : '');
    const channel = value('tly_channel');
    if (!UUID.test(channel)) {
        return null;
    }
    const popup = value('tly_popup') === '1';
    if (CODE.test(value('tly_result'))) {
        const state = value('tly_state');
        return { channel, popup, result: value('tly_result'), ...(STATE.test(state) ? { state } : {}) };
    }
    if (!STATE.test(value('tly_state'))) {
        return null;
    }
    return { channel, popup, state: value('tly_state'), code: value('tly_code') };
}

/** Relays a result from the popup and tries to close it; true when the window may stay open. */
export function relay(win, message) {
    const payload = { ...message, type: RESULT_TYPE };
    try {
        new win.BroadcastChannel(CHANNEL).postMessage(payload);
    } catch (_) {
        // The storage relay below still reaches the tab.
    }
    try {
        win.localStorage.setItem(STORAGE_KEY, JSON.stringify({ ...payload, at: Date.now() }));
    } catch (_) {
        // The popup shows the result itself.
    }
    try {
        win.close();
    } catch (_) {
        // The page keeps showing the result when closing is refused.
    }
    return !win.closed;
}

/** Calls `handler` with each relayed result; returns the function that stops listening. */
export function listen(win, handler) {
    const accept = (message) => {
        if (message && message.type === RESULT_TYPE && UUID.test(message.channel || '')
            && CODE.test(message.result || '')) {
            handler({
                channel: message.channel,
                attempt: STATE.test(message.attempt || '') ? message.attempt : '',
                result: message.result,
                retry: typeof message.retry === 'string' && STATE.test(message.retry) ? message.retry : '',
            });
        }
    };
    let channel = null;
    if ('BroadcastChannel' in win) {
        channel = new win.BroadcastChannel(CHANNEL);
        channel.onmessage = (event) => accept(event.data);
    }
    const onStorage = (event) => {
        if (event.key !== STORAGE_KEY || !event.newValue) {
            return;
        }
        try {
            accept(JSON.parse(event.newValue));
        } catch (_) {
            // Ignore foreign storage values.
        }
    };
    win.addEventListener('storage', onStorage);
    return () => {
        if (channel) {
            channel.close();
        }
        win.removeEventListener('storage', onStorage);
    };
}
