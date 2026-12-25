# Changelog

All notable changes to `axitrace/module-tracking` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.6.1] - 2026-12-25

### Added
- **Searches in the shop are collected completely.** The search results page prints a small JSON element (`axitrace-search-context`) with the phrase the visitor typed, the number of products Magento found (all pages, with the layered navigation filters of the page) and the products of the page in display order. The AxiTrace SDK sends the search with its result count, and clicks on results with their position. Searches and result clicks go to AxiTrace reports only, never to ad platforms. Every other event stays as it was.
  - A phrase below the shop's minimum length and a search engine that does not answer have no number; neither is reported as "nothing found".
  - The number is read from the product list the page has already loaded; the module runs no search of its own.
  - The element holds nothing about the visitor, so Magento's full page cache and Varnish can serve it to everyone.
  - Not covered: the advanced search form, a search term that leads to another page (Marketing > Search Terms, "Redirect URL"), and storefronts whose results are filled in by a search service in the browser (only the phrase is sent there).

### Fixed
- **A shopper who added to the cart right after opening the first page could find it empty.** On a page from the full page cache (built-in or Varnish) a new visitor has no session yet. With the shop-domain relay on, the SDK's request to the shop then brought a session of its own, and when its answer came last it replaced the session that held the cart. A relay request of a visitor without a session no longer starts one.

### Changed
- The Composer package names `magento/module-search`, part of every Magento installation, as a requirement.

## [0.6.0] - 2026-12-22

One package for Luma and Hyva, and a module that cannot stop the shop: every entry point catches every error of ours, logs it to `var/log/axitrace.log` and lets Magento carry on.

### Upgrade notes
- Run the full sequence from the README, `setup:di:compile` and `setup:static-content:deploy` included, inside maintenance mode.
- Hyva stores no longer need `axitrace/module-tracking-hyva`. Installed next to this version it must be 0.2.0 (`composer require axitrace/module-tracking:^0.6 axitrace/module-tracking-hyva:^0.2`), which does nothing any more; an older one left in `app/code` does no harm.
- The message queue `axitrace.order.event`, its consumer `axitrace_order_consumer` and the cron jobs `axitrace_consumer_runner` and `axitrace_retry_failed` are gone. Purchases left in `pending` by an older version within the last 7 days are sent after the update.

### Fixed
- **An error of the module could lose an order.** Placing an order wrote to `axitrace_event_log` and to Magento's message queue inside the order's own database transaction. When that write failed, for example because `setup:upgrade` had not run yet, the transaction was lost with it: the shopper saw "An error occurred on the server. Please try to place the order again." and no order existed. The purchase is now recorded after the order is committed, in a statement of its own.
- **Only `\Exception` was caught.** A `\TypeError` or any other `\Error` in an observer, block, template, route or view model reached the shopper as an error page. Every entry point now catches `\Throwable`. The classes Magento builds before a page starts (layout, Content Security Policy, routers, observers) are created lazily, so not even a failing constructor stops a page.
- **Hyva before 1.3.11 had no tracking at all**: the pixel used `$hyvaCsp`, which those versions do not provide.
- **Add to cart was never sent on Hyva, and not for AJAX carts on Luma.** The pixel now compares Magento's own cart data before and after, so any button, quick view or AJAX cart extension counts and a refused add does not.
- **Orders that go straight from `new` to `complete`** (zero total, virtual products invoiced and closed at once) were never sent.
- **Cookie consent never reached the purchase on the standard checkout.** The decision is now read in the request that places the order and kept on the order.
- **Purchases stayed `pending` for ever** when a queue message was lost. Cron now reads the table itself, and a second job finds paid orders of the last 3 days that were never recorded.
- **Test Connection and Auto-Detect Domain always reported an error.** They asked the wrong host, sent the masked `******` instead of the saved key, and treated a workspace without a tracking domain of its own as a failure.
- An order of one store view could be sent with the settings of another. The order's own store view decides now, and its **Purchase events** switch is honoured.
- A failed Magento request to AxiTrace could hold up saving a credit memo in the admin. Refunds are recorded and sent by cron like purchases.
- `begin_checkout` was also sent when a shopper edited a cart line.
- An answer that does not come from AxiTrace (a proxy's or firewall's page with HTTP 200) counted as delivered.
- **The success page no longer sends a copy of the purchase from the browser.** Without the secret key that copy arrived first and AxiTrace kept it: without the cookie consent, tax and shipping, and also for a bank transfer or cash on delivery order that was never paid. The server alone sends the purchase, when the order is paid, and the module adds nothing of its own to the order on the success page.
- **Refunds and cancellations that could not be recorded** are now found and sent like purchases, and a refund waits for a purchase that is still on its way.
- An event whose sending ended in a PHP fatal error (out of memory in another extension) was first in line again every time and held back all others.
- The status of a request was read from the first status line only, so a `100 Continue` or a proxy's answer could hide the real one.
- An order paid before the module was installed, put on hold and released again, counted as a new purchase.
- A key that cannot be decrypted (a database copied from another installation) sent an unreadable key. Nothing is sent with it now, the status says so, and what waits is sent once the key is right again.
- Magento's index triggers on `sales_order` named the module's column, so removing that column by hand stopped every order.
- A wrong secret key of one store view held back the refunds of the others.
- `app:config:dump` writes the secret key to `app/etc/env.php`, not to the shared `config.php`.
- A store without the secret key asked AxiTrace to verify its domain every 15 minutes for ever.
- An unwritable `var/log/axitrace.log` threw into Magento. The message now goes to PHP's error log.
- `window.axitrace` and the `axitrace:ready` event exist on Luma too.

### Added
- **Tracking keeps working when a visitor's ad blocker blocks AxiTrace's hosts.** Each store view's own home URL now relays the SDK traffic as a last fallback: a storefront router (`Controller/Relay/Router`, before the URL rewrite and standard routers) answers only `/?<param>=c|s|l|k` with the shared relay core (`Model/Relay/Core`, synced from `php-relay-core`); every other request is untouched and never reads the relay credentials. The page renders the SDK 0.28 transport chain (`eventBases`, `scriptSources`: tracking domain -> API base URL -> the store's relay), and `pixel.phtml` loads the SDK from the next source when one is blocked. The relay forwards only an allow-list of headers and the `vt_vid` cookie, signs every forward with the installation's relay key (`axitrace-proxy-v1`), answers 503 after 5 ingestion failures in a minute, and re-sets `vt_vid` and the stored ad click ids from the server for their full lifetime (Safari). `c` and `l` are GET, `s` and `k` POST only, so a full-page cache or Varnish never stores an answer that sets a cookie. The relay key and the parameter (a neutral name from a fixed pool) are generated by the data patch `GenerateRelayCredentials` on install and upgrade (flag `axitrace_relay`, removed on `module:uninstall`); the key goes to AxiTrace in the store domain claim (the 15-minute cron claims once more after it was generated) and is activated when the domain proof serves its fingerprint (`relay_key_fp`). Requires the secret key. The release ZIP bundles the built SDK (`tools/bundle-sdk.sh`, `relay/sdk.min.js`); nothing is downloaded at runtime.
- The storefront Content Security Policy also allows the API base URL as a script source, the SDK's second source when the tracking domain is blocked.
- The status in Stores > Configuration > AxiTrace says when tracking is off, no key is set, a key cannot be decrypted or cron does not run.

### Changed
- A failed event is tried again for 7 days, with growing pauses of up to 6 hours, instead of 5 times.
- `bin/magento axitrace:retry-failed` sends the waiting and failed events at once and prints how many were sent.

### Removed
- The message queue, its consumer and their configuration.
- The **Log level** setting, which had no effect.

## [0.5.1] - 2026-11-23

### Fixed
- **Orders lost the Meta browser id (`_fbp`/`_fbc`) when the store runs Meta's Conversions API Parameter Builder** (for example through a Meta extension that uses it). The library appends a 5th part to both cookies (`fb.1.<ts>.<id>.AQEAAQMC`); `BrowserIdentityExtractor` accepted only 4 parts and left fbp/fbc out of the order. Both cookies are now accepted with Meta's appendix (8 base64url characters starting with `AQ`, or a legacy 2-character token) and forwarded unchanged.

## [0.5.0] - 2026-11-22

### Added
- **The store domain is verified at AxiTrace automatically.** AxiTrace accepts browser events (page views, add-to-cart, checkout) only from verified domains of the workspace; a store whose domain was never added in the AxiTrace panel lost all of them while server-side purchases still arrived. The module now asks AxiTrace (`POST https://axitrace.com/api/public/store-domains/claim`, one request per public key, with the secret key as HTTP Basic when set) to verify the base URL hosts of every active store view with tracking enabled. It does so when the AxiTrace configuration section is saved, once a day from cron (`axitrace_claim_store_domain`), on the first cron run after install or upgrade (`axitrace_claim_store_domain_first`) and from the new **Verify store domain** button.
- New storefront route `GET /axitrace/domain/proof?nonce=...` that AxiTrace fetches to verify a host. It answers with the public key of the store view Magento resolves for the request and, with a secret key, an HMAC-SHA256 signature over the nonce, the host and the public key. It needs no session or login and is sent with `Cache-Control: no-store`. A firewall, WAF or maintenance mode that blocks this URL prevents the verification.
- **Store domain verification** status in Stores > Configuration > AxiTrace > General: one plain sentence per storefront host (verified, pending, or what is wrong and how to fix it). The last answer is kept in the flag table (`axitrace_store_domain_status`).
- For a local AxiTrace only: while Magento runs in **developer mode**, the environment variable `AXITRACE_DEV_ADMIN_BASE_URL` (a bare `http(s)://host[:port]` origin) replaces `https://axitrace.com` as the claim address. Production and default mode never read it.

### Fixed
- **The checkout no longer blocks an API base URL or tracking domain with a port.** The CSP collector added only the host (`api.example.com`), which a browser reads as the default port, so with `https://api.example.com:8443` the enforced checkout policy refused the SDK's requests and no `begin_checkout` or `add_payment_info` arrived. The port is now kept (`api.example.com:8443`). The default `https://stat.axitrace.com` was never affected.

## [0.4.2] - 2026-10-09

### Fixed
- **The AxiTrace SDK is no longer blocked on checkout by Magento's Content Security Policy.** Magento 2.4.7 enforces CSP on the checkout pages, where the browser refused both the SDK script and the module's inline scripts, so no `begin_checkout` or `add_payment_info` event was ever sent. The configured tracking domain (`script-src`, `connect-src`) and API base URL (`connect-src`) are now added to the storefront policy by a CSP collector, and every inline script is rendered through Magento's `SecureHtmlRenderer`, which allows it by its hash. Inline JSON is encoded with `JSON_HEX_TAG`.
- **A secret key AxiTrace does not recognise is no longer silent.** AxiTrace accepts such a purchase but drops its product costs and answers with `X-AxiTrace-Cost-Key: unverified`. The module now logs that as critical in `var/log/axitrace.log`, notes it on the purchase's event log row, and the status indicator in Stores > Configuration > AxiTrace shows it. A key of another workspace (HTTP 401, purchase resent without costs) is noted the same way.
- **Refunds and cancellations name their workspace.** `POST /v1/refund` now carries `workspace_public_key`, so a secret key of another workspace is refused instead of booking the refund into that other workspace.
- **With the secret key, the success page no longer prepares a browser copy of the purchase.** AxiTrace keeps the first purchase per event id; a browser copy without product costs would arrive before the server-side purchase that carries them and replace it. The server alone sends the purchase while the key is configured. (In 0.4.1 and earlier the success-page script waited for `window.axitrace` and an `axitrace:ready` event that the AxiTrace SDK does not provide, so it never sent anything; this makes the rule explicit.)
- **Purchases carry the payment method** (`data.paymentInfo.method`, the Magento payment method code such as `checkmo`), so AxiTrace stores it and applies the merchant's payment fee rule for that method instead of the default fee.

## [0.4.1] - 2026-10-08

### Added
- **Microsoft Advertising, X, Pinterest, LinkedIn and Snapchat click ids on purchases.** The AxiTrace web SDK 0.24.0 keeps these click ids in first-party cookies in the same `v2|<firstSeenMs>|<clickId>` format: `_axi_msclkid` and `_axi_twclid` (90 days), `_axi_epik` (60 days), `_axi_li_fat_id` (30 days) and `_axi_sccid` (28 days). They are now captured with the rest of the browser identity when the order is placed, stored in `sales_order.axitrace_browser_identity` and sent as `data.msclkid`, `data.twclid`, `data.epik`, `data.li_fat_id` and `data.sccid`. No `setup:upgrade` is needed: the column is the same.
- Snapchat's own URL parameter `ScCid` is read first, then `sccid`.
- When neither the URL nor the AxiTrace cookie has the click, the cookie the platform's own tag writes is read, and never changed: `_uetmsclkid` (Microsoft UET, the `_uet` prefix removed), `_twclid` (the X pixel's JSON `{"twclid": ...}` or a bare id), `_epik` (Pinterest) and `li_fat_id` (LinkedIn). Snapchat has no such cookie.

### Changed
- A click id in the URL that repeats the click the AxiTrace cookie already holds after its window has passed (or in the old unversioned format) is now treated as a bookmarked link and not sent, as the web SDK does. This applies to every click id, including `gclid`, `gbraid`, `wbraid`, `ttclid`, `rdt_cid` and `oppref`. A different click id in the URL is still a new click and wins.

## [0.4.0] - 2026-10-08

### Fixed
- **Purchases are now linked to the shopper's visitor profile.** Until now a purchase reached AxiTrace without the AxiTrace visitor and session ids (`vt_vid` / `vt_sid`), with an empty User-Agent and with no click id other than `_fbc`, so it could not be stitched to the visitor's profile and ad clicks, and AxiTrace recorded the User-Agent of the request sent by the Magento server instead of the shopper's. Purchases now carry `userId` (= `vt_vid`), `sessionId` (= `vt_sid`), the shopper's IP address and User-Agent, the browser ids `fbp`, `fbc`, `ttp`, `rdt_uuid`, `obref`, `_ga` and the click ids `gclid`, `gbraid`, `wbraid`, `ttclid`, `rdt_cid`, `oppref` under `data`. This needs no configuration.
- An order moving to `processing` in the admin (for example an invoice for a bank transfer order) no longer attaches the merchant's own `_fbp` / `_fbc` cookies to the buyer's purchase.

### Added
- A new observer on `sales_order_place_after` captures that identity in the request that places the order and stores it on the order in the new nullable column `sales_order.axitrace_browser_identity` (JSON). Run `bin/magento setup:upgrade` after updating. The purchase, the retry cron and the queue consumer read it from there, so a purchase confirmed later by an admin invoice or a payment webhook still carries the shopper's identity.
- Only the shopper's own browser request is read: the `frontend`, `webapi_rest` (the Luma checkout) and `graphql` areas, and only when the request carries cookies. Orders created in the admin, by a payment webhook or through the API by another system store nothing.
- Click ids follow the rules of the AxiTrace JavaScript SDK that wrote them and of the AxiTrace PHP SDK 1.10.0: a click id in the current URL wins; otherwise the cookie value `v2|<firstSeenMs>|<clickId>` is reduced to the bare click id, and a click older than 90 days (`gclid`, `gbraid`, `wbraid`, `ttclid`) or 28 days (`rdt_cid`, `oppref`) is not sent. Unversioned or malformed values are ignored. Browser ids are sent only when they match the format their pixel writes.

### Changed
- The `axitrace.order.placed` queue message carries the identity as a `browser` object instead of the top-level `fbp` / `fbc` keys. Messages queued by an earlier version are still read, including their `fbp` / `fbc`.

## [0.3.0] - 2026-10-02

### Added
- Optional **AxiTrace secret key** setting (Stores > Configuration > AxiTrace > General), encrypted at rest and configurable per store view. When set, requests to AxiTrace carry `Authorization: Basic base64(<secret key>:)`, which AxiTrace requires before it accepts product costs or refunds. Find it in AxiTrace under Settings, in the Container Information card, as Secret Key. When empty, no Authorization header, no costs and no refunds are sent; purchases still change as listed below (`tax`, `shipping`, `taxesIncluded`, per-line `externalId`, and the store view's API base URL).
- Purchase events now carry `data.tax` (order tax amount), `data.shipping` (shipping charged including its tax) and `data.taxesIncluded = true` (the revenue sent is Magento's grand total, which always contains the tax), all in the order currency like `revenue`.
- Every product line carries `externalId` = `magento:<product id>`; for a configurable product this is the simple product that was actually bought.
- With the secret key set, every product line that has a cost carries `unitCost` (`{amount, currency}`): in this order, the order item's `base_cost` of the product that was bought (for a configurable product the simple child line, then the parent line), then the current `cost` attribute of that product, then of the parent product. A zero or missing cost is left out. Costs are sent only when the store's base currency (the currency of Magento product costs) equals the order currency.
- Refunds: a new observer on `sales_order_creditmemo_save_after` sends each credit memo to `POST /v1/refund` (refund id = credit memo id, amount = credit memo grand total in the order currency, one line per refunded product with sku, externalId, quantity and amount). A new observer on `order_cancel_after` sends the canceled amount (`total_canceled`, gross, in the order currency) with refund id `cancel-<order id>`: a full cancellation (nothing paid) as `isCancellation = true` with no lines, which AxiTrace reverses as the whole order; a partial cancellation as `isCancellation = true` with the canceled lines (gross, pro rata to the canceled quantity), which AxiTrace reverses line by line; a partial cancellation that cancels no product line (only uninvoiced shipping) as an amount-only refund, so it is never read as a whole-order reversal. `orderId` is the order entity id, the same `orderId` the purchase is stored under. Both are sent only with the secret key set and only for orders this module reported as a purchase. They never interrupt the credit memo or the cancellation: every failure is logged to `var/log/axitrace.log`.

### Changed
- If AxiTrace answers 401 to a purchase sent with the secret key, the purchase is sent again in the same run without the key and without costs, and the rejection is logged critical. A wrong key loses profit data, never the purchase.
- Requests now use the API base URL configured for the order's store view; before 0.3.0 they always used the default-scope value.

### Security
- The secret key is never sent over a non-https API base URL. With such a URL the key is not used: purchases go without the Authorization header and without costs, no refund is sent, and a warning is logged to `var/log/axitrace.log`.

## [0.2.0] - 2026-09-16

### Added
- Purchase events now carry the shopper's cookie consent decision as `data.consent`, read from Magento's own Cookie Restriction Mode (`Stores > Configuration > General > Web > Default Cookie Settings > Cookie Restriction Mode`). When the mode is enabled, a buyer who clicked "Allow Cookies" on this website (cookie `user_allowed_save_cookie`) is reported as `granted` and a buyer who did not is reported as `denied`. AxiTrace stores every purchase either way (revenue reporting is unaffected) and forwards a `denied` purchase to no ad platform, with the ad identifiers stripped.
- The decision is captured in `OrderStateTransitionObserver` (the only request-scoped point of the purchase dispatch flow) and travels through the `axitrace.order.placed` queue message into `OrderEventNormalizer`. The rules live in the framework-free `Model\Consent\CookieRestrictionConsentResolver`, covered branch by branch in `tests/Unit/Model/Consent`.
- Orders created outside the storefront (admin invoice, payment webhook, cron, REST API) carry no consent state at all instead of a wrong `denied`: those requests have no buyer cookies, so a missing cookie proves nothing there. Stores that run Cookie Restriction Mode off also send no consent state, exactly as before, and the AxiTrace workspace consent setting decides.
- No storefront change: the AxiTrace JavaScript SDK reads the same `user_allowed_save_cookie` on Luma and Hyva, so the browser side needs no template edit and the companion `axitrace/module-tracking-hyva` package is unchanged.

## [0.1.5] - 2026-08-14

### Fixed
- **Events now track out of the box.** Previously every event toggle defaulted to *off* (`ScopeConfig::isSetFlag` with no `etc/config.xml` defaults), so a freshly installed and enabled module forwarded nothing until the merchant turned each event on by hand. Added `etc/config.xml` defaulting the full conversion funnel to *on* - Purchase, AddToCart, ViewContent, InitiateCheckout, AddPaymentInfo. `page.view` stays off by default (high volume, opt-in) and `view_category` stays off (not a canonical event). Merchants can still disable any event under Stores → Configuration → AxiTrace → Events.

## [0.1.4] - 2026-08-13

### Added
- Storefront pixel now fires `begin_checkout` on the checkout page (`checkout_index_index`) with cart value, currency, and item count, read from the server-authoritative quote via the new `ViewModel\CheckoutContext` (mirrors `ViewModel\OrderConfirmationContext`'s defensive try/catch pattern - any failure returns an empty payload rather than interrupting the checkout render).
- Storefront pixel now fires `add_payment_info` (with the same cart value/currency/item count) when the customer reaches the payment step. Primary trigger: the checkout SPA's URL hash reaching `#payment` (`Magento_Checkout/js/model/step-navigator` syncs the active step to `location.hash`), which fires regardless of how many payment methods are configured. Fallback trigger: a delegated `change` listener on `payment[method]` radio inputs, for checkout customizations that don't use step-navigator's hash sync.
- New per-event admin toggles under Stores → Configuration → AxiTrace → Events: "Checkout started events" (`begin_checkout_enabled`) and "Add payment info events" (`add_payment_info_enabled`). Both default to disabled (opt-in), matching the existing toggle pattern.

## [0.1.3] - 2026-07-13

### Added
- Purchase events now carry the merchant's own Meta browser pixel cookies (`_fbp`/`_fbc`) when present. Captured in `OrderStateTransitionObserver` (the only request-scoped point in the purchase dispatch flow - `OrderEventConsumer` runs fully asynchronously via the MysqlMq cron consumer, with no HTTP request/cookie access), embedded in the `axitrace.order.placed` queue message, and forwarded by `OrderEventNormalizer`. Improves Facebook CAPI browser/server event matching; no behavior change when cookies are absent.

## [0.1.2] - 2026-05-23

### Fixed
- Storefront pixel (`view/frontend/templates/pixel.phtml`) now explicitly calls `window.Axitrace.init(...)` after the SDK loads and dispatches the appropriate event based on the page type. Previously the SDK was loaded but never initialized, so no client-side events (page view, product view, add-to-cart) were ever sent. Mirrors the WooCommerce frontend bridge pattern.
- Page-type → SDK event mapping: `home`/`cart`/`cms` → `page.view`; `product` → `product.view` (with `params.sku` at top level as required by ingestion); `category` → `page.view` with category metadata (no dedicated `category.view` event in current ingestion spec); add-to-cart click on Luma `button.tocart` → `product.addtocart`.

## [0.1.1] - 2026-05-23

### Fixed
- Default `api_base_url` corrected from `https://api.axitrace.com` (NXDOMAIN) to `https://stat.axitrace.com` so out-of-the-box installations can reach the AxiTrace ingestion API. Existing installations with an explicit override are unaffected.

## [0.1.0] - 2026-05-22

### Added
- Initial release of the AxiTrace Magento 2 / Adobe Commerce server-side tracking module.
- Order state transition observer (`sales_order_save_after`) captures purchase events exactly once on transition into `processing`.
- Async MessageQueue publish + consumer pattern (`axitrace.order.placed` topic, MySQL transport default).
- Idempotency table `axitrace_event_log` compensates for MysqlMq silent-drop bug (magento/magento2#18140) and prevents observer double-fires on async payments.
- Cron-based consumer runner (1-minute cadence) and retry cron (15-minute cadence) for failed events.
- Storefront pixel (Luma) injecting `velitrack-sdk.js` on `before.body.end`, with order-confirmation purchase event push and deterministic UUID v5 event_id matching the server-side id.
- Admin configuration form under Stores → Configuration → AxiTrace (workspace public key, tracking domain, event toggles, Test Connection, Auto-Detect Domain, Status Indicator).
- CLI command `axitrace:retry-failed` for manual retry of failed events.

### Compatibility
- Magento Open Source 2.4.6 / 2.4.7 / 2.4.8.
- Adobe Commerce (on-prem editions) - same versions.
- PHP 8.1 / 8.2 / 8.3 / 8.4 (per Magento version matrix).
- Luma theme out of the box. Hyva theme via the separate `axitrace/module-tracking-hyva` package.
