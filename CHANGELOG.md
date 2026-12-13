# Changelog

# 1.0.1

- Customers see a loading indicator on the order button until the payment window opens.

# 1.0.0

- First public release, for Shopware 6.7. Adds the Crypto payment method: customers pay with
  stablecoins and coins, and each payment goes straight to your own wallet.
- Connect each sales channel in Settings > Extensions > TLY Pay by signing in to TLY Pay and
  approving. No keys are copied by hand.
- At checkout, Crypto payment shows the icons of the coins you choose, with a preview, and optionally
  their names. Customers pay in a window on your shop's page or on the hosted TLY Pay page, and can
  complete an unpaid order later from their account.
- An order is marked paid only after TLY Pay confirms the full payment on the blockchain. A partial
  payment marks it partially paid, and an overpayment is flagged for you to review.
- Cancelling an order in Shopware cancels its open TLY Pay payment, so it can no longer be paid.
- The TLY Pay page in the Shopware Administration lists every payment with its status and history.
  You can check an order again with Reconcile, and missed updates are caught up automatically.
- The Administration pages are available in English and German.
