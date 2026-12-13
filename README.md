# TLY Pay for Shopware

Accept crypto payments in Shopware 6.7. The plugin adds the payment method **Crypto payment**: customers pay with stablecoins and coins through TLY Pay, and each payment goes to the merchant's own wallet. Version 1.0.1, technical name `TlyPay`, Composer package `tly-pay/tly-pay`, MIT license. Release notes are in [English](CHANGELOG.md) and [German](CHANGELOG_de-DE.md). More information: https://tlypay.com/integrations/shopware

Merchants install the ZIP from the TLY Pay merchant app. This repository contains exactly the files of each released ZIP, including the built Administration bundle, so you can review what you install.

## Requirements

- Shopware 6.7 (`>=6.7.0 <6.8.0`) with Administration and Storefront.
- PHP 8.2 or later.
- A running message queue worker and scheduled task runner (`bin/console messenger:consume` and `bin/console scheduled-task:run`), or the admin worker. Connection checks, notification processing, order cancellation and recovery run there.
- A Storefront sales channel with a public `https://` domain on port 443 whose currency is the currency of your TLY Pay store. Any HTTPS domain works; the website registered on the TLY Pay store does not restrict it.

## Install and connect

1. Download the ZIP from the TLY Pay merchant app and verify its SHA-256 (for example with `sha256sum`) against the value published with the download.
2. In **Extensions > My extensions**, upload the ZIP, then install and activate the plugin. You can also unpack it into `custom/plugins/TlyPay`. Installation registers **Crypto payment** inactive; activating the plugin enables the method and deactivating it disables it. The name and description of the method are normal Shopware fields in **Settings > Payment methods**; the plugin sets the name "Crypto payment" once at installation and never writes these fields again.
3. Assign Crypto payment to the sales channel in **Sales Channels > (your sales channel) > Payment and shipping**. Checkout lists it only while that sales channel is connected and ready.
4. Open **Settings > Extensions > TLY Pay**. The dashboard shows a banner linking there until a sales channel is connected. On the **Settings** tab, choose the sales channel and its Storefront domain, then click **Connect TLY Pay**. The TLY Pay connection page opens in a popup; if the browser blocks it, the same flow continues in the current tab. Sign in, check the website and currency, and approve payment creation, payment reads and payment notifications. Nothing is chosen or created on that page.
5. Check the status in the page header. **Connected** means checkout can offer Crypto payment. **Wallet setup needed** means the connection is valid but the wallet in TLY Pay is not ready yet; finish it in TLY Pay and the next check picks it up without reconnecting.

Connect each sales channel separately. No keys are copied by hand: the connection page returns the credentials and registers the notification address of the sales channel. A connection attempt lasts 15 minutes, and starting again replaces the previous attempt. Only the Administration user who started it can complete it. If a validation step fails for a reason that can pass on retry (a lost response, an outage, or a store setting you can fix in TLY Pay), the page offers **Retry connection validation** with the same approval. Reconnecting keeps the same notification endpoint and store binding; approving a different TLY Pay store for an already bound sales channel is refused with `store_identity_mismatch`.

Saved connections are encrypted with a key derived from Shopware's `APP_SECRET`. If you change `APP_SECRET`, saved connections become unreadable and each sales channel must be connected again. Keep `APP_SECRET` together with your database backups.

**Disconnect** is in the **Advanced** panel of the Settings tab and needs a confirmation checkbox. It deletes the connection and any pending connection attempt of the sales channel. Payment history, notification records, the checkout mode and appearance and the installation identity stay. Payments of the earlier connection update again once the same store is connected.

### Connection checks and availability

A scheduled task runs every minute and checks each connection that is due: hourly after a successful check, and also when the Settings tab is opened. A check reads the store from TLY Pay (store, currency, website, wallet readiness, accepted coins), verifies the signing secrets and keeps them synchronized.

- A temporary failure (timeout, network error, rate limit, server error) keeps checkout available, shows "could not be verified just now" and checks again after the delay TLY Pay announces, between 30 seconds and one hour.
- A definitive rejection (invalid credentials, inactive store, currency mismatch, missing or disabled notification endpoint, another store, a changed Storefront domain) hides Crypto payment without deleting anything. A later successful check shows it again.
- If TLY Pay confirms that the saved notification endpoint is disabled, the plugin requests a new signing secret for the same address. A different endpoint requires reconnecting.
- If the wallet is not ready, the connection stays valid with the status **Wallet setup needed** and Crypto payment stays hidden until a check reads the store as ready.

Checkout lists Crypto payment only while the sales channel connection is ready, the wallet is ready, the store is active and the cart currency is the store currency. The rule applies to the confirm page, the after-order payment page and headless Store API clients, and Shopware's cart validation blocks a selection that is no longer allowed. The one exception is completing payment of an existing order (see **Store currency changes**). Signed notifications are still accepted while a connection is rejected, so existing orders still settle.

## Customer experience

The payment method row shows the method name with the coin icons you choose and, if you turn it on, the coin names under the name of the selected method. Set this per sales channel in the Checkout panel of the Settings tab. **Save changes** saves the checkout mode, the icon selection and the coin names switch together and is enabled only while something has changed.

- **Icons.** The options are USDT, USDC, DAI, ETH, BTC, BNB, POL, TRX and LTC in that order, followed by any other coin your store accepts. USDT on Arbitrum One (USDT0) uses the USDT icon. Until you save a selection, checkout shows every coin your store accepts. Selected icons are shown even if your store does not accept that coin; the panel names such coins with a link **Enable in TLY Pay**. Showing an icon does not enable the coin in your wallet, and the availability of the payment method does not depend on the icons. Saving an empty selection shows no icons.
- **Name.** The plugin has no title field of its own. The row shows the payment method name that Shopware uses at checkout, on orders, in documents and in mails. Edit and translate it in **Settings > Payment methods**; the panel links there.
- **Coin names.** Off by default. When off, the plugin adds no text, and Shopware still shows the method description if you filled one in. When on, the selected method shows a sentence such as "Pay with USDT, USDC and DAI." listing the coins whose icons are shown. With no icons selected it lists the coins your store accepts.
- **Sync with TLY Pay store** runs a connection check and then saves the coins your store accepts now as the icon selection. It does not change the coin names switch or the checkout mode.
- **Preview.** The panel shows the row as Shopware's default Storefront theme draws it, labelled "Default storefront look". A custom theme can look different at checkout, and the preview uses the Administration language while checkout uses the sales channel language.

For theme work: the row template is `src/Resources/views/storefront/component/payment/payment-method.html.twig` and extends Shopware's own name block; the styles are in `src/Resources/app/storefront/src/scss/base.scss` and are compiled by Shopware's theme compiler; coin artwork is in `src/Resources/public/coins/<coin>.svg`, with `coin.svg` for coins without bundled artwork. The confirm and after-order payment pages carry a `tlyPay` page extension with `icons`, `coinNames` and `coinLabels`.

**Checkout mode** is set per sales channel: **Embedded** (default) or **Hosted**.

- **Embedded.** After the customer places the order, the TLY Pay payment window opens on the shop page. A paid payment continues to Shopware's order confirmation. Closing the window while the payment is open offers **Continue payment** for the same payment. A partial payment warns the customer not to send the remainder. Expired, cancelled and review states show their own instructions without a button to resume. If the window cannot load or open in time, checkout continues on the hosted page of the same payment. Validation errors, payment failures and login redirects are shown as Shopware returns them.
- **Hosted**, and any order placed without the checkout script: the customer goes to the hosted TLY Pay page, which shows a button back to the order confirmation page once the payment is paid.

An order keeps the mode it was created with when you change the setting later. Returning to the shop in the browser never marks an order paid by itself; the plugin reads the payment status from TLY Pay.

Customers can complete an unpaid order later through Shopware's after-order payment (the order page in their account or the link in the confirmation email). This reuses the saved payment while it can still be paid. If it expired, was cancelled or is under review, Shopware shows its payment error and the customer can choose another payment method.

## Orders and payment history

The **Orders** tab of **Settings > Extensions > TLY Pay** lists every order of the sales channel that chose Crypto payment, newest first, 20 per page, with the filters All, Open, Paid, Needs attention, Closed and Creating. Each row shows the order number (linked to the Shopware order), status, amount, checkout mode, the Payment ID (linked to the payment in the TLY Pay app) and the last update. **Details** show the local record, the Shopware payment state, the current status read from TLY Pay (the local record stays visible when TLY Pay cannot be reached) and the notifications received. When TLY Pay reports a change this shop has not applied yet, **Reconcile** applies it the same way a notification would.

- The TLY Pay payment references the Shopware order number, so custom number ranges are respected.
- When the customer opens the payment, the Shopware transaction moves to **Unconfirmed**.
- An order is marked paid only after TLY Pay confirms the full payment on the blockchain, and only once. An overpayment is recorded for review, even if the order is already paid.
- A partial payment moves the Shopware transaction to **Paid (partially)** and keeps the order open. The customer is told not to send the rest to the same address and to contact the shop.
- A changed order total, a changed order currency, or funds on another attempt of the same order go to manual review.
- An expired or cancelled payment does not change the Shopware transaction, because that status alone does not prove that no funds arrived. On an open order it is marked for manual review. On an order Shopware already cancelled it is closed if no funds or earlier review were recorded. Later funds are held for review.
- **Order cancellation.** When an order with an open payment is cancelled in Shopware (Administration, customer account or flow), the plugin cancels that payment in TLY Pay through the message queue, outside Shopware's state change. If funds already arrived or the payment closed, it reconciles the current status instead. Failed cancellations are logged and retried by the scheduled task without blocking Shopware.
- The scheduled task also catches up on missed status changes, lost cancellations and delayed payment creation. It checks open, partially paid and review payments every five minutes and watches closed payments for late funds for seven days, at intervals from one hour to one day. A delay announced by TLY Pay postpones automatic checks for up to one day.
- Payment creation is saved with an idempotency key before the request is sent. If the response is lost, the plugin repeats the same request later and never sends it to a different store (`store_changed`).

### Store currency changes

TLY Pay lets a store change its pricing currency at most once per 24 hours. Every payment keeps the currency and amount it was created with, and notifications, Reconcile, after-order payment and order details check a payment against those original facts using the credentials of the same store. Payments created before a change therefore still settle. New payments stop: while the store currency differs from the sales channel currency, the connection check reports `currency_mismatch` (`fiat_required` if the store does not price in a fiat currency) and hides Crypto payment. Completing payment of an unpaid order still works if its latest transaction has a pending or open payment of the connected store in the order currency; the order must still match that payment's store, currency and amount.

## Uninstall and data

The plugin creates the tables `tly_pay_payment` and `tly_pay_event` and stores its settings under the `TlyPay.` prefix in Shopware's system configuration.

- Uninstalling and keeping user data keeps everything.
- Uninstalling without keeping user data drops both tables and deletes every `TlyPay.` setting: connections, pending connection attempts, checkout modes and appearance, and the installation identity. Orders and transactions stay.
- The Crypto payment method stays registered after uninstall because orders reference it.

The plugin does not update itself. New versions are published as ZIP downloads.

Each installation has an identity (`TlyPay.installation.clientRef`) that is created with its first payment and is independent of the connections. A copy of the shop database shares it. Before connecting a copied shop to the same TLY Pay account, delete that setting on the copy.

## Security

- **Connection.** The connection flow uses `state` and PKCE (S256). The pending attempt is kept server-side, encrypted, bound to the Administration user who started it and to the selected domain, and expires after 15 minutes.
- **Stored credentials.** The API key, endpoint ID and signing secrets are stored in Shopware's system configuration, encrypted with AES-256-GCM per sales channel under a key derived from `APP_SECRET`. No other server secret is needed.
- **Notifications.** TLY Pay sends notifications to `https://<domain>/tly-pay/webhook/<sales channel ID>/<selector>`. The plugin verifies the HMAC signature over the exact body with the active or pending signing secret, the event ID and the timestamp tolerance before storing anything; header, timestamp, signature and envelope failures answer `401`. Notifications for another installation are acknowledged and not stored. Event types this version does not know are acknowledged with `204` and ignored. Stored events are applied by the message queue against the payment status read from TLY Pay, not against the notification content. A `GET` request to the notification address answers `204` with the header `X-TLY-Webhook-Route: ready`, which helps to check that firewalls and proxies let it through.
- **Connection check.** When a connection is established, TLY Pay sends one signed `endpoint.ping`. The plugin answers with a signed body containing the event ID, the platform (`shopware`), the plugin version, the Shopware version and whether the Crypto payment method is active in **Settings > Payment methods**.
- **Settlement.** Order status changes only from the payment status read from the TLY Pay API, never from browser redirects. The paid transition uses a durable claim so it runs only once.
- **Embedded checkout** hands the payment to the page through a short-lived token bound to the sales channel, on the shop's own domain.
- **Administration API.** The plugin's actions are under `/api/_action/tly-pay/` and require the `system_config` and `order` ACL privileges.

## Support

Email connect@tlypay.com with your Shopware version, the plugin version and any result code shown on the TLY Pay page in the Administration. Website: https://tlypay.com/integrations/shopware

## License

MIT. See [LICENSE](LICENSE).
