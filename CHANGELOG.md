# Changelog

## 0.2.0

- Uses NoncePay API v2; orders created before this version keep working.
- A new invoice payment is a v2 checkout (`POST /v2/checkouts`) with the invoice id in its metadata; the invoice is
  marked paid from the signed `checkout.paid` event (`NoncePay-Signature`, timestamp checked), with the checkout id as
  transaction id, so a replayed or resent event is recorded once.
- Links created before 0.2.0 are still reused while open, and their v1 callbacks (`x-ca-signature`) are still
  verified and recorded at the same callback URL.
- The **Coins offered** setting keeps its tickers (`trc20/usdt`, `avax-c/usdc`…) and sends them as v2 assets; an
  unknown ticker is reported when you save.
- The public key is read from `/v2/public-key` (the same key as `/pubkey/`).

## 0.1.1

- WHMCS 9.0 and 9.1 supported, and PHP 8.4 (WHMCS 9.1).

## 0.1.0

First release.

- "Pay with crypto" on WHMCS invoices through a NoncePay payment link and its hosted payment page.
- One link per invoice and balance, reused on reload; a new one when the balance changes or the link expires.
- Signed callback (`x-ca-signature`, RSA-SHA256) marks the invoice paid once, with the link id as transaction id.
- Underpayment tolerance (0 to 1%), overpayments recorded as client credit, "Convert To For Processing" for
  currencies NoncePay does not price.
- English and French.
