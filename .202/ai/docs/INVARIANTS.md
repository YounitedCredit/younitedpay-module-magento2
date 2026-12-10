# Younited Pay Magento 2 Invariants

The functional and business rules the module must keep true. Breaking one leads to a logic flaw, and
often to a vulnerability. Check them **after every change and before every commit**. Each rule says what
must stay true and, in the *Why* column, what goes wrong when it does not.

If a change breaks a rule, it is not ready to commit. When a rule cannot be respected, write the reason
in the commit message and get a second review.

Rule IDs (`SEC-xx`) are stable: reference them in code comments, tests, commit messages and reviews. The
`SEC` prefix is historical and kept so existing references stay valid. To change a rule, edit this file
in the same commit as the code that needs it.

The module runs two Younited APIs side by side: the payments API (`2025-01-01`, "v2") and the legacy
contract API, kept for orders placed before 2.0.0. Unless a rule names one of them, it applies to both.

---

## 1. Trust boundaries — public entry points

These are reachable by anyone, without an admin session: every `younited/*` frontend route
(`order/contract`, `contract/validation`, `contract/notification`, `contract/success`,
`contract/webhook`, `contract/canceled`, `contract/failed`, `ajax/maturity`), the checkout payment
data (`assignData()`), and every request parameter, header and body they read. Treat all of it as
attacker-controlled.

| ID | Rule | Why |
| --- | --- | --- |
| SEC-01 | **Act only on Younited orders in the expected state.** Before any state change or outbound API call for an order, check it with `Model/OrderGuard`: `isYounitedOrder()` always, and `canProcessPayment()` / `isAwaitingPayment()` on contract start, customer returns and invoicing. Cancellation and refund paths check the method only, because an invoiced order may legitimately be refunded. | Otherwise any order of the shop (card, bank transfer…) can be invoiced, cancelled or sent to Younited through a Younited URL. |
| SEC-02 | **A customer return is bound to its order and decides nothing on its own.** Return URLs given to Younited carry `Model/ReturnToken` (`ReturnToken::PARAM`). A return controller acts only when the token is valid (`isValid()`, constant-time) for the checkout session's order. The payment outcome is always re-read from the Younited API, never taken from the URL. A pending payment is left to the notification. | A link opened from another site, or a return URL replayed for another order, could otherwise cancel or confirm orders. |
| SEC-03 | **Money comes from the order.** The financed amount and basket are built from the Magento order (grand total, order items). Each product is counted once: through its parent, or through its children when the parent price is calculated from them (dynamic bundle). A request value (maturity…) may only *select* among the values allowed for that amount. Anything else is rejected. | A crafted request or a mis-mapped basket finances an amount that differs from the order. |
| SEC-04 | **Bound the cost of public endpoints.** A public path that calls the Younited API must rate-limit per client (`Model/RateLimiter`, 429 beyond), validate its inputs before any API call or cache key, take the store from the request scope (never from a parameter), and make no API call or cache entry for values outside the configured ranges (amount outside every maturity range → `[]`). | One anonymous loop can exhaust the merchant's API quota and fill the cache store. |
| SEC-05 | **Validate request values by type before use.** IDs are cast to `int`. Amounts pass `is_numeric()` + `is_finite()` + range check, then are rounded to the cent. Actions, event types and statuses are checked against an allowlist with strict comparison (`in_array(..., true)`, `===`). An invalid value gets a 4xx with a fixed message that never echoes the input. | Loose input reaches SDK setters and cache keys, raising exceptions (HTTP 500) or reflecting attacker text. |
| SEC-06 | **Never trust client IP headers.** The client IP comes from Magento's `RemoteAddress` only (forwarded headers are trusted only when the merchant configured them). The IP whitelist (`Model/IpWhitelist`) is a display gate for merchant testing. When it is on, it must hide everything: the widget, `Younited::isAvailable()` and the checkout config (`ConfigProvider`). | A forged `X-Forwarded-For` bypasses any decision based on it, and a gate applied in one place only still exposes the payment method. |
| SEC-07 | **A request that changes state is authenticated.** Server-to-server endpoints are authenticated by the webhook HMAC, and only those may return `true` from `validateForCsrf()`. Customer endpoints that change an order are bound by SEC-01 + SEC-02. New admin actions that write are POST (`HttpPostActionInterface`, form key) and declare `ADMIN_RESOURCE`. | A GET or CSRF-exempt route without its own authentication can be triggered from any page the victim visits. |

## 2. Webhooks

| ID | Rule | Why |
| --- | --- | --- |
| SEC-08 | **Refuse to verify with an empty secret.** If the store's webhook secret (sandbox or production, per mode) is empty, reject before computing any HMAC. Keep the requirement visible in the admin (Module Requirements block). | An HMAC with an empty key can be computed by anyone, so every forged webhook passes. |
| SEC-09 | **Signature first, through `YounitedClient::retrieveCallbackResponse()`.** It hashes the raw body as received and compares with `hash_equals()` (never `==`, `!=`, `===`). It rejects a datetime header outside `WEBHOOK_MAX_CLOCK_SKEW` (±300 s) and rebuilds the signed URL from the store base URL and Magento's request (SSL offloader aware), not from raw `$_SERVER` values. Do not bypass, duplicate or loosen any of these. | A mutated body breaks the signature model, a non-constant-time compare leaks the expected value, no time window allows replays, and a Host-based URL can be steered. |
| SEC-10 | **Uniform rejection before the signature is valid.** Unknown order, missing secret and bad signature all return the same `rejectWebhook()` response (same status, same body). The reason is logged server-side only. Order-dependent checks (payment method, state, amounts) run only **after** the signature is valid. Order loading is wrapped in try/catch. | Different answers turn the endpoint into an oracle on existing orders and store configuration. |
| SEC-11 | **Bind the notification to the order, and don't trust its body.** The payment ID (v2 `data.paymentId`) or contract reference (legacy) of the signed payload must equal the order's stored `Payment ID`, otherwise the order is left untouched. Status, amounts and refunds are re-read from the API (`PaymentApi::getPayment()`, legacy `LoadContract`), never taken from the notification. | A validly signed notification about payment A must not change order B, and the body is not the source of truth. |
| SEC-12 | **Return codes drive retries.** Use a real HTTP status (`setHttpResponseCode()`, not only a JSON field). Answer non-2xx when the intended change did not persist or the API could not be read, so Younited retries. Answer 2xx when the event is already applied or permanently not applicable. Messages are short and fixed. | A 200 on failure leaves a financed order unpaid or uncancelled with no retry. A 500 on a permanent case retries forever. |
| SEC-13 | **v2 and legacy flows stay separate.** Branch with `PaymentApi::isV2Payment()`. Legacy routes never confirm or cancel a v2 payment, and v2 code never drives a legacy contract. Verification and invoicing logic exist once: no copied or "old" controllers kept reachable. | A legacy route acting on a v2 order skips the v2 checks, and a duplicated controller does not get the next fix. |

## 3. Payment state machine

| ID | Rule | Why |
| --- | --- | --- |
| SEC-14 | **Invoice only what was financed.** Invoice only when the API status is paid (`PaymentApi::PAID_STATUSES`, legacy: confirmed contract) **and** the amount matches the order grand total (`OrderProcessor::amountMatches()`, ±0.01). For the legacy flow, the merchant reference must also equal the increment ID. On mismatch: no invoice, no cancellation, critical log. | The order can change during the credit journey, and a loose check invoices an order that does not match the loan. |
| SEC-15 | **Invoicing is locked, re-checked and atomic.** Take the per-order lock (`LockManagerInterface`, `younitedpay_order_<id>`), re-load the order with `OrderFactory` once the lock is held (not from the repository cache), re-check `isAwaitingPayment()` and `canInvoice()`, save invoice + order in one `Transaction`, and unlock in `finally`. Lock timeout: the webhook answers 500, the customer sees the "being confirmed" notice. | The customer return and the notification arrive together: check-then-act without a lock creates two invoices. |
| SEC-16 | **Never move an order backwards.** A paid or late notification for an order that is not awaiting payment does not reopen it: `processing` → "already processed", any other state (cancelled, closed) → critical log for manual handling. A cancelled order is never invoiced. | A late or replayed callback could otherwise turn a cancelled order back into a paid one. |
| SEC-17 | **One payment per order.** Never re-initialise a payment when the order already has a `Payment ID` in progress. Redirect to the existing one (URL kept in the checkout session) or refuse with a message, **without cancelling** the order. | A second initialisation overwrites the reference of the payment the customer actually signed. |
| SEC-18 | **Handlers are idempotent.** Persist the new status (`Payment Status`) as part of the change, and return early when it is already applied ("already cancelled", "already processed"). Refund quantities are invoiced − already refunded, on parent items only. A refund made outside Magento (Younited back office) only adds an order comment. It never creates a credit memo automatically. | Webhooks are delivered more than once, so a non-idempotent handler refunds or cancels twice. |
| SEC-19 | **Outbound money calls check their result.** `PaymentApi::execute/cancel/refund()` results are checked. A status is written only after success. In the credit-memo observer, a failure throws `LocalizedException` so Magento rolls the credit memo back. Before execution, only a total cancellation is allowed (a partial credit memo is refused). Refund idempotency keys are deterministic (order + already refunded + amount), never time-based or random. | A failed refund recorded as done is never retried, and a non-deterministic key lets a double submit refund twice. |
| SEC-20 | **No remote call inside an order save transaction.** Calls triggered by order changes run in `*_save_commit_after` observers (or later), never in `*_save_before` / `*_save_after`. A failed call leaves the status unchanged so that `Cron/SynchronizeContracts` retries it. Exceptions there are logged, not rethrown. | A slow or failing API call while order rows are locked blocks checkout and admin saves, and a rethrow after commit loses the retry. |
| SEC-21 | **Read stored payment data defensively.** `additional_information` keys (`Payment ID`, `Payment Status`, `Contract Reference`…) are read with `?? null` and an early return when absent. API responses are checked (`is_array`, expected keys) before use. | An order that never reached payment initialisation, or an unexpected response, raises an `ErrorException` in an observer or webhook. |

## 4. Logs, personal data and third parties

| ID | Rule | Why |
| --- | --- | --- |
| SEC-22 | **Log only through `Model/Logger/YounitedLogger`.** `debug()` / `log()` / `info()` write only when "Debug API calls" (`younited_setup/general/api_debug`) is on. Warnings and critical lines carry identifiers only (increment ID, payment ID, HTTP status, exception). No `error_log`, `file_put_contents`, `print_r`/`var_export` dumps. | Module logs end up in support tickets and backups, so they must not become a copy of customer or payment data. |
| SEC-23 | **Never log secrets, authenticators or bodies.** No client secret, bearer token, webhook secret, expected or received signature, HMAC input, webhook payload, request or response body, or full URL with query string. No customer personal data (name, e-mail, phone, address, birth date, basket), even in debug. | A logged signature is a signing oracle, and credit applications carry full identity data. |
| SEC-24 | **No internal detail in responses.** Customer messages, webhook answers and the admin configuration page show generic phrases only. API status codes, reason phrases and exception messages go to the log. | Error text reveals internals (endpoints, configuration, stack details) to anyone who can trigger the error. |
| SEC-25 | **Talk only to Younited.** The module sends nothing (credentials, logs, customer data, server IP) to a host other than the Younited API. No outbound call while rendering an admin or storefront page that is not a Younited API call (requirements are computed locally, e.g. `curl_version()`). | A third-party call leaks data and the server's egress IP, and hangs the page behind an egress firewall. |

## 5. Secrets, admin, cache and transport

| ID | Rule | Why |
| --- | --- | --- |
| SEC-26 | **Secrets stay encrypted and hidden.** Every secret field in `system.xml` is `type="obscure"` with `Magento\Config\Model\Config\Backend\Encrypted`, and is decrypted only where it is used. Secrets are never printed in templates, the checkout config, JS or messages, and never have a non-empty default in `config.xml`. A new secret path is added to `Setup/Patch/Data/EncryptLegacySecrets::SECRET_PATHS` if older versions stored it in clear text. | Anyone with the page source, a screenshot or a DB dump of `core_config_data` gets working credentials. |
| SEC-27 | **Admin access goes through the module ACL.** The ACL lives in `etc/acl.xml` (Magento ignores `etc/adminhtml/acl.xml`), with `YounitedCredit_YounitedPay::general_settings` under `Magento_Config::config`. Every admin controller declares `ADMIN_RESOURCE`, and every config section declares its `<resource>`. | A missing or misplaced resource either opens the settings to every admin role or makes the permission impossible to grant. |
| SEC-28 | **Caches are scoped, bounded and targeted.** Cache keys include the scope (store / website) and the API mode, and are built only from validated values. Entries have a bounded lifetime and the `younitedpay` tag. Invalidation cleans the `younitedpay` type only (`cleanType`), never every cache frontend. Caches hold data, never code. | A scope-less key serves one store's offers or credentials-dependent data to another, and a full flush on config save takes down the page cache. |
| SEC-29 | **TLS is always verified.** Never disable `CURLOPT_SSL_VERIFYPEER` / `CURLOPT_SSL_VERIFYHOST` (or make them conditional) in `YounitedClient` or anywhere else. | Calls carry the bearer token and customer data. |

## 6. Output and front-end

| ID | Rule | Why |
| --- | --- | --- |
| SEC-30 | **Escape for the output context.** In `.phtml`, every dynamic value goes through the matching `$escaper` method: `escapeHtml` (with an explicit tag allowlist when HTML is intended), `escapeHtmlAttr`, `escapeUrl`, `escapeJs`. `x-magento-init` / JSON configuration is built with `json_encode(..., JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT)`. Integers are cast. Translations printed in HTML are escaped too. | `escapeHtml` in a URL or JS context, or a raw value, is stored or reflected XSS. |
| SEC-31 | **No untrusted value reaches an HTML sink in JS.** In `view/*/web/js` and Knockout templates, use `text` bindings and `textContent`, not `html` bindings, `innerHTML`, `.html()`, `.append(string)` or `$(string)` with server or URL data. | Data from the API or the URL inserted as HTML becomes DOM XSS on the product page or the checkout. |

## 7. Compatibility, dependencies, tests and public repository

| ID | Rule | Why |
| --- | --- | --- |
| SEC-32 | **Code respects the supported platform.** It stays within the PHP floor announced in `README.md` and the oldest supported Magento version (no core API newer than that, e.g. no `Magento_RateLimiter`). It passes `php -l` and `phpcs --standard=Magento2` without new errors. | A false compatibility claim installs broken code on merchant shops, and a fatal error in an observer breaks order saves. |
| SEC-33 | **Dependencies are deliberate.** The `202ecommerce/younitedpay-sdk` constraint in `composer.json` is changed on purpose and `composer validate` stays clean. `YounitedClient` overrides the SDK network methods (`sendRequest`, `createOptions`, `retrieveCallbackResponse`): an SDK upgrade re-checks that these overrides still apply SEC-09 and SEC-29. | An SDK change can silently replace the hardened signature check or transport options. |
| SEC-34 | **Security fixes ship with a test.** A unit test in `Test/Unit/` that fails before the fix, or, when the flow needs a real store, a written sandbox test (steps and expected result) referenced in the commit. | Without a test, the next refactor brings the bug back. |
| SEC-35 | **Nothing confidential enters the public repository.** No real secret, token, customer data, production host or merchant name in code, tests, fixtures or `.http` files (use placeholders and `localhost` / sandbox). Vulnerability findings, proofs of concept and reproduction steps stay out of the repository: code comments, tests and commit messages cite `SEC-xx` rules, never finding IDs or exploit details. | The repository is public, so anything committed is published for good. |

---

## Pre-commit checklist

Run this on the staged diff (`git diff --cached`). Each item maps to the rules above.

**Automated:**
- [ ] `php -l` passes on every changed PHP file (SEC-32)
- [ ] `phpcs --standard=Magento2` on changed PHP / `.phtml` files has no new error, if a Magento coding standard is available (SEC-30, SEC-32)
- [ ] `composer validate` is clean if `composer.json` changed (SEC-33)
- [ ] Unit tests (`Test/Unit/`) pass for the touched area, from a Magento install (SEC-34)
- [ ] `bin/magento setup:di:compile` passes if a constructor, `di.xml`, `events.xml` or `crontab.xml` changed (SEC-32)

**Review the diff for:**
- [ ] New request read (parameter, header, body) → typed / allowlisted, never used as an amount, store, cache key or HTML (SEC-03, SEC-04, SEC-05)
- [ ] New or changed public route → OrderGuard, return token or HMAC, bounded cost, CSRF only waived for HMAC (SEC-01, SEC-02, SEC-04, SEC-07)
- [ ] Webhook code → empty secret refused, signature first through `retrieveCallbackResponse()`, uniform rejection, payment ID bound, body not trusted, real status codes (SEC-08 to SEC-12)
- [ ] v2 / legacy branching → `isV2Payment()`, no cross-flow action, no duplicated controller (SEC-13)
- [ ] Invoice / cancel / refund → paid status + amount match, lock + re-load + transaction, no backward move, idempotent, results checked, deterministic idempotency key (SEC-14 to SEC-19)
- [ ] Observer / cron touching orders → `commit_after`, no remote call in a save transaction, defensive reads (SEC-20, SEC-21)
- [ ] New log line → `YounitedLogger`, identifiers only, no secret / signature / body / personal data (SEC-22, SEC-23)
- [ ] New message shown to a customer, webhook caller or admin → generic, no exception text (SEC-24)
- [ ] New outbound URL or host → Younited API only, TLS verified (SEC-25, SEC-29)
- [ ] Config / admin → secrets obscured and encrypted, ACL in `etc/acl.xml`, `ADMIN_RESOURCE` set, scoped cache keys, targeted invalidation (SEC-26, SEC-27, SEC-28)
- [ ] Templates and JS → context escaper, `json_encode` with `JSON_HEX_*`, no HTML sink for untrusted data (SEC-30, SEC-31)
- [ ] PHP / Magento floor respected, SDK overrides still hardened (SEC-32, SEC-33)
- [ ] No real secret, credential, customer data, production host, finding ID, proof of concept or reproduction step in the diff, including tests and `.http` files (SEC-35)

**Commit:**
- [ ] The message follows `SEC-xx - <message>` and references the rules (`SEC-xx`) the change touches
- [ ] No staged file describes a vulnerability (finding, proof of concept, reproduction steps) (SEC-35)
