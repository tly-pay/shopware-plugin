/**
 * Opens the TLY Pay Checkout Widget on the Shopware checkout confirm (and after-order payment) page.
 *
 * The Widget script is preloaded when the page opens. Submitting the order form sends the same form
 * with `fetch` and the `X-TLY-Pay-Checkout: embedded` header, so Shopware creates the order and the
 * payment handler answers with a same-origin handoff naming the Payment; the Widget then opens over
 * this page. A paid close continues to Shopware's return URL (order confirmation). Partial, expired,
 * cancelled and review states replace the resume action with instructions. If the Widget cannot open in
 * time, or the intent is a Hosted one, the customer continues on the Hosted Checkout page of the same
 * Payment. Any other answer (validation errors, payment failure, login) is shown as Shopware sent it.
 *
 * Loader invariants: the UMD Widget assigns a new window.CryptoPay on every execution. Only a v1 API
 * produced by the current attempt is adopted; a failed or stale execution restores the owned API or
 * removes the global, so a later attempt can always load again in this document.
 */
(() => {
    const holder = document.querySelector('[data-tly-pay-checkout]');
    const form = document.getElementById('confirmOrderForm');
    if (!holder || !form) return;
    let config;
    try {
        config = JSON.parse(holder.dataset.config);
    } catch (_) {
        return;
    }
    if (!config || typeof config.scriptUrl !== 'string') return;
    const timeoutMs = Number(config.timeoutMs);
    const paidStatuses = Array.isArray(config.paidStatuses) ? config.paidStatuses : [];
    const text = config.text || {};

    let widget = null;
    let pending = null;
    let openSeq = 0;
    let placed = null;

    const valid = (candidate) => !!candidate && candidate.contractVersion === 1
        && typeof candidate.open === 'function' && typeof candidate.close === 'function';

    const settleGlobal = () => {
        if (widget) window.CryptoPay = widget;
        else delete window.CryptoPay;
    };

    const load = () => {
        if (widget) return Promise.resolve(widget);
        if (pending) return pending.promise;
        if (window.CryptoPay !== undefined) return Promise.reject(new Error('Widget namespace is in use'));
        const script = document.createElement('script');
        const attempt = { script, timer: 0, promise: null };
        attempt.promise = new Promise((resolve, reject) => {
            const fail = (error) => {
                window.clearTimeout(attempt.timer);
                script.remove();
                pending = null;
                settleGlobal();
                reject(error);
            };
            attempt.timer = window.setTimeout(() => {
                if (pending === attempt) fail(new Error('Widget timeout'));
            }, timeoutMs);
            script.src = config.scriptUrl;
            script.async = true;
            script.referrerPolicy = 'no-referrer';
            script.onload = () => {
                if (pending !== attempt) {
                    settleGlobal();
                    return;
                }
                window.clearTimeout(attempt.timer);
                const candidate = window.CryptoPay;
                if (!valid(candidate)) {
                    delete window.CryptoPay;
                    script.remove();
                    pending = null;
                    reject(new Error('Widget contract is unavailable'));
                    return;
                }
                widget = candidate;
                pending = null;
                resolve(candidate);
            };
            script.onerror = () => {
                if (pending === attempt) fail(new Error('Widget load failed'));
            };
        });
        pending = attempt;
        document.head.appendChild(script);
        return attempt.promise;
    };

    /** Opens one Payment; resolves with `{ paymentStatus }` on close, rejects when it cannot open in time. */
    const open = (paymentId) => {
        const seq = ++openSeq;
        return new Promise((resolve, reject) => {
            let expired = false;
            let closed = false;
            const timer = window.setTimeout(() => {
                expired = true;
                if (seq === openSeq && widget) widget.close();
                reject(new Error('Widget open timeout'));
            }, timeoutMs);
            const onClose = (outcome) => {
                if (closed || expired) return;
                closed = true;
                window.clearTimeout(timer);
                resolve({ paymentStatus: outcome && typeof outcome.paymentStatus === 'string' ? outcome.paymentStatus : null });
            };
            load()
                .then((api) => api.open({ paymentId, onClose }))
                .then(() => {
                    if (expired) {
                        if (seq === openSeq && widget) widget.close();
                        return;
                    }
                    window.clearTimeout(timer);
                    if (!closed) finishLoading();
                }, (error) => {
                    window.clearTimeout(timer);
                    if (!expired) reject(error);
                });
        });
    };

    const submitButtons = () => Array.from(form.elements).filter((button) => button.matches('button[type="submit"]'));
    const themeLoaders = [];

    // Both Shopware form plugins listen for removeLoader. A theme without either plugin
    // gets the same indicator beside the button label.
    const startLoading = () => {
        form.setAttribute('aria-busy', 'true');
        submitButtons().forEach((button) => {
            button.setAttribute('aria-busy', 'true');
            if (button.disabled || button.querySelector('.loader')) return;
            const loader = document.createElement('span');
            loader.className = 'loader';
            loader.setAttribute('aria-hidden', 'true');
            button.prepend(loader);
            button.classList.add('is-loading-indicator-before');
            button.disabled = true;
            themeLoaders.push({ button, loader });
        });
    };

    // Only a native indicator answers removeLoader; without one Shopware logs a warning.
    const removeNativeLoader = () => {
        const native = submitButtons().some((button) => button.querySelector('.loader')
            && !themeLoaders.some((entry) => entry.button === button));
        if (native) form.dispatchEvent(new Event('removeLoader'));
    };

    const finishLoading = () => {
        if (!form.hasAttribute('aria-busy')) return;
        removeNativeLoader();
        form.removeAttribute('aria-busy');
        submitButtons().forEach((button) => button.removeAttribute('aria-busy'));
        themeLoaders.splice(0).forEach(({ button, loader }) => {
            loader.remove();
            button.classList.remove('is-loading-indicator-before');
            button.disabled = false;
        });
    };

    let stopped = false;
    const showClosed = (status) => {
        stopped = ['partially_paid', 'expired', 'cancelled', 'review_required'].includes(status);
        submitButtons().forEach((button) => { button.hidden = true; });
        let notice = form.querySelector('[data-tly-pay-closed]');
        if (!notice) {
            notice = document.createElement('div');
            notice.setAttribute('data-tly-pay-closed', '');
            notice.setAttribute('role', 'status');
            notice.className = 'alert alert-info tly-pay-closed-notice';
            const message = document.createElement('span');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-primary';
            button.textContent = text.continue || '';
            button.addEventListener('click', () => checkout());
            notice.append(message, button);
            form.appendChild(notice);
        }
        notice.children[0].textContent = stopped ? text[status] : text.closed;
        notice.children[1].hidden = stopped;
        notice.hidden = false;
    };

    const pay = (handoff) => {
        if (handoff.mode !== 'embedded') {
            window.location.assign(handoff.hosted_url);
            return;
        }
        const notice = form.querySelector('[data-tly-pay-closed]');
        if (notice) notice.hidden = true;
        return open(handoff.payment_id).then((outcome) => {
            if (paidStatuses.includes(outcome.paymentStatus)) {
                window.location.assign(handoff.return_url);
                return;
            }
            showClosed(outcome.paymentStatus);
        }, () => window.location.assign(handoff.hosted_url));
    };

    const handoffData = (data) => !!data && /^c[a-z0-9]{20}o$/.test(data.payment_id)
        && typeof data.hosted_url === 'string' && typeof data.return_url === 'string'
        && (data.mode === 'embedded' || data.mode === 'hosted');

    const sameOrigin = (value) => {
        try {
            return new URL(value, window.location.href).origin === window.location.origin;
        } catch (_) {
            return false;
        }
    };

    const place = async () => {
        let response;
        try {
            response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                redirect: 'follow',
                headers: { [config.header]: 'embedded' },
            });
        } catch (_) {
            // The outcome is unknown: reloading shows the cart again, or the order once it exists.
            window.location.assign(window.location.href);
            return;
        }
        const url = new URL(response.url, window.location.href);
        if (url.origin === window.location.origin && url.pathname.endsWith(config.handoffPath)) {
            const data = response.ok ? await response.json().catch(() => null) : null;
            if (handoffData(data)) {
                placed = data;
                return pay(data);
            }
            const back = url.searchParams.get('return');
            window.location.assign(back && sameOrigin(back) ? back : window.location.href);
            return;
        }
        if (response.redirected) {
            window.location.assign(response.url);
            return;
        }
        // Shopware forwards validation errors and payment failures in the POST answer itself.
        const html = await response.text();
        document.open();
        document.write(html);
        document.close();
    };

    let busy = false;
    const checkout = async () => {
        if (busy || stopped) {
            if (!form.hasAttribute('aria-busy')) removeNativeLoader();
            return;
        }
        busy = true;
        startLoading();
        try {
            if (placed) await pay(placed);
            else await place();
        } finally {
            finishLoading();
            busy = false;
        }
    };

    // Let Shopware validate the form and attach its native button loaders before intercepting.
    document.addEventListener('submit', (event) => {
        if (event.target !== form || event.defaultPrevented) return;
        event.preventDefault();
        checkout();
    });

    load().catch(() => {
        // Preload only; placing the order retries and falls back to Hosted Checkout.
    });
})();
