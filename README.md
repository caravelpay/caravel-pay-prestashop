# Caravel Pay for PrestaShop

- Docs: <https://caravelpay.app/docs/integrations#prestashop>
- Download and checksums: <https://caravelpay.app/plugins/#prestashop>
- Status: beta. It passes our tests against a stand-in of the platform and has not yet run on a production install. Tell us if anything looks off.
- Questions: [hello@caravelpay.app](mailto:hello@caravelpay.app)

Accept card, Apple Pay and Google Pay in a PrestaShop store and get paid in USDC on Polygon (or in
the token the buyer paid with), minus the 2% Caravel fee. There is no account, dashboard or API key to copy:
paste your payout wallet, save, and the module connects the store.

| | |
|---|---|
| PrestaShop | 1.7.7 to 8.2 (module folder `caravelpay`) |
| PHP | 7.4 or later, with `curl` and `json` (the bundled Caravel Pay PHP SDK needs 7.4; PrestaShop 1.7.7 itself officially stops at PHP 7.3, so 1.7.8+ is the practical minimum) |
| Store currency | USD, and EUR, GBP, CAD, AUD, NZD, SEK, NOK, DKK, CHF, PLN, CZK, HUF, RON, HKD, SGD, MXN, BRL, ZAR, ILS, INR, THB, MYR, PHP, TRY, JPY and KRW, converted to US dollars at checkout (see *Other currencies*). Carts in any other currency don't show Caravel Pay. |
| Payout | Your own Polygon wallet. USDC for card payments; USDC.e or POL when the buyer paid in those. Never swapped. |

## Install

1. Download `caravel-pay-prestashop.zip`.
2. In the back office go to **Modules › Module Manager › Upload a module** and drop the zip.
3. Click **Configure** on Caravel Pay.
4. Paste your **Payout wallet** (a Polygon address you control, starting with `0x`) and click **Save**.
   The status panel shows **Connected** with your merchant id.
5. Under **Payment › Preferences**, make sure Caravel Pay is enabled for US dollar and for your
   carriers, groups and countries.
6. Place a test order (a cheap private product is enough) and pay it on the hosted checkout.

## Settings

| Setting | What it does |
|---|---|
| Payout wallet | Every payout goes here. Saving a new wallet connects again: new orders pay out to the new wallet, orders already started finish on the old one (the old credentials stay valid for 7 days for their webhooks). |
| Title | The payment option label at checkout. Default: *Card, Apple Pay or Google Pay*. |
| Description | Optional line under the option. |
| Who pays the fees | *Seller pays everything* (default): your buyer pays the order total and both fees come off what you receive. *Split: buyer pays the card fee*: the card provider adds its fee to your buyer's total and you pay the 2% Caravel fee. *Buyer pays everything*: the 2% Caravel fee is added to your buyer's total as well, so you receive the full order total. Buyers see a line about it with the payment method and the full amount on the checkout before they pay. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules first. |
| Reconnect | Gets new credentials for the current wallet, for example if the status says they were rejected. |

Staging only: define `CARAVELPAY_API_BASE` (an `https://` origin, or `http://127.0.0.1:…`) in
`config/defines_custom.inc.php` or the environment to talk to another API host.

## How orders update

Placing an order creates it in **Awaiting Caravel Pay payment** and sends the buyer to the hosted
checkout. The module then waits for a signed webhook, verifies its signature, re-reads the checkout
with the signed API (`GET /v1/checkouts/{id}`) and only then changes the order:

| Checkout status | PrestaShop order |
|---|---|
| `awaiting_payment`, `confirming` | Awaiting Caravel Pay payment (unchanged; a note when a payment is detected) |
| `paid` | **Payment accepted**. A payment is recorded with the payout transaction hash as its transaction id, and the private note shows the payout. |
| `underpaid` | **Caravel Pay: on hold**, private note with how much arrived |
| `review` | **Caravel Pay: on hold**, private note |
| `expired` | **Canceled** if still awaiting. An order on hold stays on hold. |

A payment sent just before expiry can confirm after it: the canceled order then moves to
Payment accepted, with a note. Orders that were shipped, refunded or otherwise moved on are never
changed; you get a private note instead. The order confirmation page and the customer's order page
show the payment state and a **Pay now** button while an order is still unpaid (a new checkout is
created only after the previous one has expired).

Every checkout's `order_id` is the PrestaShop order id plus the order's random reference, for example
`1042-XKBKNABJK`; a retry after expiry ends in `-2`.

The webhook URL is `https://<your shop>/module/caravelpay/webhook` (or
`index.php?fc=module&module=caravelpay&controller=webhook` without friendly URLs). It must accept
POST requests from outside: keep maintenance mode off and don't block it in a firewall or CDN.

## Other currencies

Carts in a supported currency other than US dollars go to Caravel Pay as they are. The total is
converted to US dollars once, when the checkout is created, and that amount is fixed for the checkout:
your buyer is charged in US dollars and you are paid in USDC. Buyers read it before they leave your
store ("You'll be charged in US dollars: about $48.60"), and the checkout shows both prices before
they pay.

- The estimate uses today's rate from Caravel Pay, kept for ten minutes.
- The order is marked paid from the checkout's status, for its own total in its own currency; the note on
  the order names both figures. Amounts in different currencies are never compared.
- **Exchange-rate buffer (%)** (0 to 5, default 0) adds a margin to the converted amount, to cover
  exchange-rate movement until you convert your USDC. Leave it at 0 to charge the plain converted amount.
- When no confirmed exchange rate is available, the checkout isn't created and the buyer is asked to try
  again shortly or choose another payment method.

## Test mode

From version 1.2.3: turn on **Test mode** to create test checkouts with no real payment. The payment page shows a test panel instead of payment options (pay in full, pay part, pay after expiry, let it expire), and the same signed webhooks arrive, marked as test. A test checkout never marks an order or invoice paid: it is noted "TEST — not paid". While test mode is on, Caravel Pay is shown only to the maintenance IP addresses (Shop Parameters > General > Maintenance). Turn it off before taking real payments. See https://caravelpay.app/docs/test-mode

## Switching from PayGate

- Install Caravel Pay next to the PayGate module (`instantpayment_gateway`). Both can be enabled
  while you switch; PayGate orders keep being updated by the PayGate module.
- Copy your payout wallet from the PayGate settings into **Payout wallet**. Caravel Pay pays out
  USDC on Polygon, so use a Polygon address you control (not an exchange deposit address).
- PayGate's *Fees Tolerance* has no equivalent: the checkout amount is fixed on Caravel Pay's side,
  and a short payment becomes **underpaid** (order on hold, note) instead of being accepted.
- PayGate's *Awaiting card payment* maps to *Awaiting Caravel Pay payment*; its *Payment error*
  (below tolerance) maps to *Caravel Pay: on hold*.
- When you're happy, disable the PayGate payment option under **Payment › Preferences**.

## Troubleshooting

- **Status says Not connected**: the message says why (wallet refused, server can't reach
  `api.caravelpay.app`, too many attempts). Fix it and click **Reconnect**.
- **An order stays on Awaiting after paying**: the webhook isn't reaching the shop. Check
  **Advanced Parameters › Logs** (object type `CaravelPay`) and the points above. Webhooks are retried
  for 24 hours, so the order updates once the block is lifted.
- **Caravel Pay doesn't show at checkout**: the status must be Connected, the cart in USD, and the
  module enabled for that currency, carrier, group and country.

Support: hello@caravelpay.app with your shop URL and the order reference.

## Download

- [Latest release](https://github.com/caravelpay/caravel-pay-prestashop/releases/latest): `caravel-pay-prestashop.zip`, with `SHA256SUMS`.
- The same file is at <https://caravelpay.app/plugins/#prestashop>, and its checksum is in <https://caravelpay.app/download/SHA256SUMS>.

## Docs and support

- Guide: <https://caravelpay.app/docs/integrations#prestashop>
- API reference: <https://caravelpay.app/docs/>
- Questions and bug reports: [hello@caravelpay.app](mailto:hello@caravelpay.app), or open an issue here.

## Licence

MIT. See `LICENSE`.
