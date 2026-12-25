# AxiTrace for Magento 2 / Adobe Commerce

Server-side tracking module for Magento 2 / Adobe Commerce stores. Forwards
order, product-view, add-to-cart, and other commerce events to AxiTrace, which
relays them to Facebook CAPI, TikTok Events API, Google Ads offline conversions,
and GA4 - server-side, with deterministic event ids that dedupe against any
client-side pixels you may also be running.

The module itself is **free** under the MIT License. AxiTrace bills the SaaS
that processes the forwarded events on
[axitrace.com](https://axitrace.com/pricing/) (Stripe). There is no module-level
licence check or API call back to AxiTrace for billing purposes.

- **Magento Open Source / Adobe Commerce** (on-prem): 2.4.6 or newer
- **PHP**: 8.1 - 8.4 (whichever your Magento version supports)
- **Themes**: Luma and Hyva, any version, with this one package. From 0.6.0 the
  separate `axitrace/module-tracking-hyva` package is not needed any more.
- **Not supported**: two orders with the same order number in one shop (custom numbering
  per store view); only the first one is reported, the log names the other.
- **Not supported**: Adobe Commerce as Cloud Service (ACCS) - uses App Builder,
  not PHP modules.

---

## Install (Composer - recommended)

Run it on the server, from the Magento root, as the user that owns the Magento files.
Try it on a staging copy first, and take a database and code backup.

```bash
bin/magento maintenance:enable
composer require --update-no-dev axitrace/module-tracking:^0.6
bin/magento module:enable AxiTrace_Tracking
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
bin/magento maintenance:disable
```

- `--update-no-dev` keeps development packages off a production server. Leave it out
  where they are installed on purpose.
- `setup:di:compile` and `setup:static-content:deploy` are for **production** mode
  (`bin/magento deploy:mode:show`). Skipping them there breaks the shop, not only this
  module. In developer mode skip both. If your deployment passes a language list to
  `setup:static-content:deploy`, pass the same one; without it Magento builds every
  language the store and its admins use.
- Behind Varnish, LiteSpeed (LiteMage), Fastly or Cloudflare purge that cache as well.
  If PHP runs with `opcache.validate_timestamps=0`, reload PHP-FPM.
- If your deployment builds the code elsewhere (CI, Adobe Commerce Cloud), commit
  `composer.json`, `composer.lock` and `app/etc/config.php` and run your normal deploy.
- Magento's system cron must be running: it sends the purchases
  (`bin/magento cron:install` sets it up).

## Install (ZIP - without Composer access)

1. Download
   [axitrace-magento-plugin-latest.zip](https://axitrace.com/downloads/axitrace-magento-plugin-latest.zip).
2. Unzip it into `app/code/AxiTrace/Tracking`, so that
   `app/code/AxiTrace/Tracking/registration.php` exists.
3. Run the same commands as above without the `composer require` line.

Use one of the two ways, never both: with the package in `vendor/` and in `app/code/`
Magento stops with "Module 'AxiTrace_Tracking' ... has been already defined".

## Update

```bash
bin/magento maintenance:enable
composer update --no-dev axitrace/module-tracking axitrace/module-tracking-hyva
bin/magento module:enable AxiTrace_Tracking
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
bin/magento maintenance:disable
```

`module:enable` changes nothing on a module that is on, but it clears the old compiled code,
so the new version never runs with it. `composer update` stays inside the version range of your `composer.json`. From 0.5 or
older run `composer require --update-no-dev axitrace/module-tracking:^0.6` instead; with
the Hyva package installed add `axitrace/module-tracking-hyva:^0.2` to the same command.
ZIP installs: replace the whole `app/code/AxiTrace/Tracking` directory, do not copy over it.

## Turn off and uninstall

Turning tracking off needs no command: set **Enable AxiTrace tracking** to **No** and
save. To take the module out:

```bash
bin/magento maintenance:enable
bin/magento module:disable AxiTrace_Tracking        # with the Hyva package: also Hyva_AxiTraceTracking
bin/magento setup:upgrade
composer remove --update-no-dev axitrace/module-tracking   # with the Hyva package: also axitrace/module-tracking-hyva
                                                           # ZIP: delete app/code/AxiTrace/Tracking
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
bin/magento maintenance:disable
```

Keep that order: `setup:upgrade` drops the module's table `axitrace_event_log` and its column
`sales_order.axitrace_browser_identity` only while the module's files are still there and the
module is off. For the same reason do not run `setup:upgrade` with the module disabled only
for a while: what waits to be sent would be gone. Orders themselves are never touched. The
settings (`axitrace/*` in `core_config_data`) stay for a later installation.

## Install (Adobe Commerce Marketplace)

The module is distributed primarily via Composer/Packagist and direct ZIP (above) -
no Marketplace account is required to install it. An Adobe Commerce Marketplace
listing may be published later for discovery; if/when it is, you will also be able
to install with the Marketplace authentication keys from
[commercemarketplace.adobe.com/customer/accessKeys/](https://commercemarketplace.adobe.com/customer/accessKeys/).

---

## Configure (under 5 minutes)

1. **Copy your workspace public key** (`pk_live_...`): sign in at
   [axitrace.com/admin](https://axitrace.com/admin), open the workspace, then
   **Workspace settings > Tracking & domains > Container Information**.
2. In the Magento admin open **Stores > Configuration > AxiTrace**.
3. Set **Enable AxiTrace tracking** to **Yes**. It is **No** after the installation, and
   until it is Yes nothing is tracked.
4. Paste the **Workspace public key**. It is encrypted at rest.
5. *(Optional)* **Auto-Detect Domain** fills in the tracking domain that is live in your
   workspace. No domain yet is fine: the default (`stat.axitrace.com`) is used.
6. **Test Connection** checks the key in the field (or the saved one) and that your
   server reaches AxiTrace.
7. **Save Config**. Nothing you typed counts before that.
8. **Place a test order.** AxiTrace gets it when the order reaches `processing` or
   `complete` (an order with an offline payment such as bank transfer or cash on
   delivery: when you invoice it), within about 2 minutes. The status in the
   configuration then says when the last event was sent.

## What it captures

| Event | Source |
|-------|--------|
| `transaction.charge` | The order reaches `processing` or `complete` (also straight from `new`: a zero total, a virtual order invoiced and closed at once). Sent once per order, by cron, never from the browser. |
| `product.view` | Storefront pixel on the product page |
| `view_category` | Storefront pixel on category page |
| `product.addToCart` | Storefront pixel: what Magento's own cart gained. It does not depend on the theme's button, so AJAX carts and quick-buy extensions count too, and a refused add does not. |
| `begin_checkout` | Storefront pixel on the checkout page, with cart value/currency/item count. |
| `add_payment_info` | Storefront pixel, best-effort, when the customer reaches the payment step. |
| `search`, `select_item` | The search results page: the phrase, the number of products Magento found and clicks on results with their position. For AxiTrace reports only, never sent to ad platforms. |
| `page.view` | Off by default (high volume) |
| `transaction.refund` (credit memo) | A saved credit memo, partial or full. Sent only when the AxiTrace secret key is set. |
| `transaction.refund` (cancellation) | A cancelled order that was already sent as a purchase, sent with `isCancellation = true`. Sent only when the AxiTrace secret key is set. |

PII (email, phone) is forwarded in **plain text** server-to-server; Facebook's
PHP SDK and TikTok's API hash internally per their requirements.

### Linking the purchase to the shopper

The purchase is sent by cron, long after the shopper's request is
gone. So when the order is placed, a `sales_order_place_after` observer stores the
shopper's browser identity on the order, in the `sales_order.axitrace_browser_identity`
column (added by `setup:upgrade`):

- the AxiTrace visitor and session ids (`vt_vid`, `vt_sid` cookies of the AxiTrace
  JavaScript SDK), sent as `userId` / `sessionId`. This is what links the purchase to
  the visitor's profile and to the ad clicks of that visitor;
- the shopper's IP address and User-Agent;
- the ad platforms' browser ids: `_fbp`, `_fbc`, `_ttp`, `_rdt_uuid`, `__obref`, `_ga`;
- every click id the AxiTrace SDK keeps in a first-party cookie: `gclid`, `gbraid`,
  `wbraid`, `ttclid`, `msclkid`, `twclid` (90 days), `epik` (60 days), `li_fat_id`
  (30 days), `rdt_cid`, `oppref` and `sccid` (28 days). A click id in the current URL
  wins over the stored one (for Snapchat its `ScCid` parameter, then `sccid`), unless
  it repeats a stored click whose window has passed (a bookmarked link); a click older
  than its window is not sent. When neither has the click, the Microsoft, X, Pinterest
  and LinkedIn click ids are read from the cookie the platform's own tag sets
  (`_uetmsclkid`, `_twclid`, `_epik`, `li_fat_id`), which is never changed.

Only a request from the shopper's own browser is read: the storefront (`frontend`),
the Luma checkout's REST call (`webapi_rest`) or GraphQL, and only when the request
carries cookies. An order created in the admin, by a payment webhook or by an ERP
through the API stores nothing, so the merchant's own cookies are never attached to a
purchase. Each value is validated and left out when absent.

## Profit tracking (optional)

AxiTrace can report profit and POAS (Profit on Ad Spend) next to revenue and ROAS.
To feed it from Magento, paste your workspace **secret key** into
**Stores > Configuration > AxiTrace > AxiTrace secret key (optional)**. In AxiTrace
it is under **Settings**, in the **Container Information** card, as **Secret Key**.
The field is encrypted at rest, never reaches the storefront and is sent only to an
https API base URL. With the key set:

- Purchase events carry each line's unit cost, taken in this order: the order item's
  cost recorded when the order was placed (for a configurable product the simple
  product that was bought, then the parent line), then the product's current
  **Cost** attribute (the bought product, then its parent). Costs are sent only when the order currency equals the store's
  base currency; otherwise AxiTrace uses the costs from your AxiTrace cost catalog.
- Credit memos and order cancellations are sent to AxiTrace, where they reduce the
  order's profit. A full cancellation reverses the whole order, a partial one only
  the canceled lines; all amounts are gross, in the order currency. Revenue and
  ROAS stay unchanged.

Every purchase also carries the order tax, the shipping charged (including its tax)
and a product identifier `magento:<product id>` (the simple product of a configurable
line), whether or not the key is set. If AxiTrace rejects the key, the purchase is
sent again without costs and the error is written to `var/log/axitrace.log`.

### Cookie consent

With Magento's **Cookie Restriction Mode** on, the module notes the shopper's decision in
the request that places the order and the purchase carries it: `granted` when the shopper
allowed cookies on this website, `denied` when not. AxiTrace stores a denied purchase for
your revenue reports, strips the advertising identifiers and forwards it to no ad
platform. With the mode off, and for orders not placed in the shopper's browser (admin,
API, ERP), the purchase carries no consent state. Magento's cookie is the only one read
here: the decision made in a third-party banner reaches the browser events, not the
purchase, unless that banner also sets Magento's cookie.

## What happens when something goes wrong

The shop comes first. Every entry point of the module (page blocks, observers, routes,
cron, admin blocks) catches every error of ours, logs it to `var/log/axitrace.log` and lets
Magento carry on. In particular:

- No request of a shopper waits for AxiTrace. Placing an order only writes one row to a
  table of ours, **after** Magento has committed the order. Cron sends it later.
- That write is not part of the order's transaction, so it can neither roll the order back
  nor lock it.
- When the row cannot be written (table missing before `setup:upgrade`, database error),
  a cron job finds the order, credit memo or cancellation in the following 3 days and
  records it. That covers orders placed since tracking is on with this version.
- When AxiTrace is down, cron tries again for 7 days, less and less often (at least
  every 6 hours). Older purchases are not sent: ad platforms refuse them.

Not supported: Adobe Commerce with a separate database for sales (split database, which Adobe has
deprecated). The shop works there, but no purchase is recorded.

What the module cannot protect against is an incomplete deployment: new code without
`setup:di:compile` in production mode stops any Magento shop. Hence the full command
sequence above, inside maintenance mode.

## Operations

### Logs

```
var/log/axitrace.log
```

If that file is not writable the messages go to PHP's error log.

### Event table

`axitrace_event_log` holds one row per purchase, credit memo and cancellation:

| column | purpose |
|--------|---------|
| `event_id_hash` | UNIQUE id of the purchase or refund: it is recorded once |
| `state_at_send` | the order state of a purchase, or `creditmemo:<id>` / `cancellation` |
| `status` | `pending`, `sent`, `failed` (will be tried again), `skipped` |
| `attempts` | how many times it was tried |
| `last_error` | the last answer, shortened |

It holds no personal data.

### Cron jobs

All in Magento's `default` group (`etc/crontab.xml`):

| name | schedule | what |
|------|----------|------|
| `axitrace_deliver` | every minute | sends waiting and due failed rows |
| `axitrace_reconcile` | every 15 minutes | records orders, refunds and cancellations whose row could not be written |
| `axitrace_claim_store_domain`, `axitrace_claim_store_domain_first` | daily, after install | store domain verification |

### Manual retry

```bash
bin/magento axitrace:retry-failed
```

Sends everything of the last 7 days that is waiting or failed now, without waiting for its
next turn.

## Troubleshooting

The status in **Stores > Configuration > AxiTrace** names the most common causes: no key,
tracking switched off, cron not running, the last error.

| Symptom | Likely cause | Fix |
|---------|--------------|-----|
| Nothing at all arrives | Enable is still **No**, or Save Config was not clicked | Set it to Yes, save, flush the cache |
| No `window.axitraceConfig` in the page source | Page cache from before the setup | `bin/magento cache:flush`, then purge Varnish / LiteMage / CDN |
| No row in `axitrace_event_log` after an order | The order is still `new` or `pending_payment` | Invoice it, or wait for the payment |
| Rows stay `pending` | Magento's system cron does not run | `bin/magento cron:install`, check with `crontab -l` |
| Rows `failed` with a network error | The hosting blocks outgoing requests | Allow `stat.axitrace.com:443` |
| Page views arrive, purchases do not (or the reverse) | They take different ways: browser and server | Check the status, then `var/log/axitrace.log` |

## Reporting issues

[github.com/axitrace/axitrace-magento-plugin/issues](https://github.com/axitrace/axitrace-magento-plugin/issues)
or email `info@axitrace.com`.

## License

MIT - see [LICENSE.md](./LICENSE.md).
