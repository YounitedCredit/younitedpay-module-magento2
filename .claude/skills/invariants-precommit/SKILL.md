---
name: invariants-precommit
description: Check the current change against the module's invariants (.202/ai/docs/INVARIANTS.md, rules SEC-01…SEC-35) before committing. Use after finishing a development, before any git commit in this module, or when asked to "check invariants", "check security", "pre-commit check" or "vérifier avant commit".
---

# Invariants pre-commit check

The rules live in `.202/ai/docs/INVARIANTS.md` (rules `SEC-01`…`SEC-35` plus a checklist). This
skill applies them to the pending change. Do not restate or reinvent the rules: read that file first.

## Steps

1. **Read** `.202/ai/docs/INVARIANTS.md` in full.

2. **Scope the change.** Use `git diff --cached` if something is staged, otherwise `git diff` plus
   untracked files from `git status --porcelain`. List the changed files. **Flag as blocking any staged
   or new file that describes a vulnerability** (finding, proof of concept, reproduction steps): these
   are never committed (SEC-35).

3. **Run the automated checks** (report failures with their output; do not "fix" by weakening checks):
   - `php -l` on every changed `.php` and `.phtml` file
   - `phpcs --standard=Magento2` on changed PHP / `.phtml` files, if `phpcs` with the Magento2 standard
     is available (on `PATH` or in the Magento install hosting the module); otherwise say it was not run
   - if `composer.json` changed: `composer validate --no-check-publish --no-check-lock`
   - XML well-formedness of changed `etc/**/*.xml` files (`xmllint --noout` or `php -r 'simplexml_load_file(...)'`)
   - Unit tests and `setup:di:compile` need a Magento install: this repo has none. When one is not
     reachable, say so, say whether the change needs a test run (SEC-34) and whether a test was added
     in `Test/Unit/`. Never install Magento or run `composer install` in this repo to make a check pass.

4. **Grep the added lines** (`+` lines of the diff) for these signals, then read the surrounding code
   to decide whether the rule is actually broken (a hit is a lead, not a verdict):

   | Signal in added lines | Rules |
   | --- | --- |
   | `getParam(`, `getParams(`, `getPost(`, `getContent(`, `getHeader(`, `$_GET`, `$_POST`, `$_SERVER`, `php://input` | SEC-03, 04, 05 |
   | new controller under `Controller/`, `routes.xml`, `CsrfAwareActionInterface`, `validateForCsrf`, `HttpGetActionInterface` | SEC-01, 02, 07 |
   | `orderRepository->get(`, `OrderFactory`, `loadByIncrementId`, order loaded from a request value | SEC-01, 02, 10 |
   | `OrderGuard`, `isYounitedOrder`, `canProcessPayment`, `isAwaitingPayment` removed or bypassed | SEC-01, 16 |
   | `ReturnToken`, `getLastRealOrder`, `younited/contract/` URLs built | SEC-02 |
   | `getGrandTotal`, `getAllItems`, `getAllVisibleItems`, `getParentItem`, `isChildrenCalculated`, `basketAmount`, `maturity` | SEC-03, 14 |
   | `Ajax/Maturity`, `BestPrice`, `GetOffers`, `RateLimiter`, `store` parameter, cache key from a request value | SEC-04, 28 |
   | `is_numeric`, `(float)`, `(int)`, `in_array(` without `true`, `==` / `!=` on statuses or types | SEC-05 |
   | `REMOTE_ADDR`, `X-Forwarded`, `HTTP_CLIENT_IP`, `RemoteAddress`, `IpWhitelist`, `isAvailable(` | SEC-06 |
   | `webHookSecret`, `secret_webhook`, `retrieveCallbackResponse`, `hash_hmac`, `hash_equals`, `signature`, `X-YC-DATETIME`, `WEBHOOK_MAX_CLOCK_SKEW`, `getWebhookUrlCandidates`, `HTTP_HOST` | SEC-08, 09 |
   | `rejectWebhook`, `returnResponse(`, `setHttpResponseCode`, order lookup before the signature check | SEC-10, 12 |
   | `paymentId`, `contractReference`, `Payment ID`, status or amount read from `$event` / the payload | SEC-11 |
   | `isV2Payment`, `API Version`, `Contract Reference`, new `*old` controller or copied legacy logic | SEC-13 |
   | `PAID_STATUSES`, `amountMatches`, `merchantReference`, `prepareInvoice`, `register()`, `setState(`, `setStatus(` | SEC-14, 16 |
   | `LockManagerInterface`, `lock(`, `unlock(`, `TransactionFactory`, `canInvoice` | SEC-15 |
   | `InitializeContract`, `PostPayments`, `redirectToExistingContract`, `Payment ID` overwritten | SEC-17 |
   | `Payment Status`, `CREDIT_STATUS_`, `RefundOrder`, `ItemCreation`, `getQtyRefunded`, credit memo created from a webhook | SEC-18 |
   | `PaymentApi::` / `->execute(` / `->cancel(` / `->refund(` result unchecked, `IdempotencyKey`, `time()` / `uniqid` / `random` near a key, `addErrorMessage` instead of a throw in `WithdrawCredit` | SEC-19 |
   | `events.xml` (`_save_before`, `_save_after`), `crontab.xml`, `sendRequest(` in an observer, `throw` in `ValidateCredit` | SEC-20 |
   | `getAdditionalInformation()[`, `['Payment ID']` without `??`, `json_decode(` without an `is_array` check | SEC-21 |
   | `logger->`, `debug(`, `info(`, `error_log`, `file_put_contents`, `print_r`, `var_export`, `getBody()` / `$payload` / `$customer` / `getEmail()` / `getTelephone()` in a log | SEC-22, 23 |
   | `getMessage()` in a response, `addErrorMessage(`, `__(` with `$e`, API status code shown to users | SEC-24 |
   | new host or URL literal, `curl_init`, `file_get_contents('http`, `Zend_Http`, `Laminas\Http`, outbound call in a `Block/` | SEC-25 |
   | `system.xml` secret field without `obscure` / `Encrypted`, secret in `config.xml`, `getCheckoutConfig`, `ConfigProvider`, `decrypt(` | SEC-26 |
   | `acl.xml`, `ADMIN_RESOURCE`, `<resource>` in `system.xml`, new admin controller | SEC-27 |
   | `cache->save(`, `cacheTypeList`, `cleanType`, `cacheFrontendPool`, `flush(`, `getCacheKey`, `getCacheLifetime` | SEC-28 |
   | `CURLOPT_SSL_VERIFY`, `verify_peer`, `sslverify` | SEC-29 |
   | `<?=` / `echo` in `.phtml` without `$escaper->`, `escapeHtml(` on a URL / JS / JSON value, `x-magento-init`, `json_encode(` without `JSON_HEX_` | SEC-30 |
   | `innerHTML`, `insertAdjacentHTML`, `.html(`, `.append(`, `$(` with a string, Knockout `html:` binding | SEC-31 |
   | `match(`, `enum `, `readonly`, `never`, `new` in initializers, first-class callable `(...)`, new Magento core class or module dependency | SEC-32 |
   | `composer.json`, SDK version, `YounitedClient` overrides | SEC-33 |
   | `pentest`, `PoC`, `exploit`, `reproduction`, `finding`, real-looking secret / token / e-mail / phone / IBAN, non-`localhost` non-sandbox host | SEC-35 |

5. **Walk the "Review the diff for" checklist** in the invariants and mark each item as OK, N/A, or
   VIOLATION with `file:line`.

6. **Report**, in the user's language:
   - **Blocking:** confirmed violations, each with the rule ID, `file:line`, why it breaks the rule and
     the minimal fix.
   - **To verify:** leads you could not settle from the code alone (needs runtime, config or a test).
   - **Automated checks:** pass/fail/not run (and why) per command.
   - **Commit message hint:** `refs #<redmine id> - …` plus the `SEC-xx` references the change touches.
   - Verdict: `READY TO COMMIT` or `NOT READY` (any blocking item ⇒ not ready).

## Constraints

- Read-only: do not edit code, stage, or commit unless the user asks you to fix what you found.
- Never quote finding IDs or exploit details in code, comments or commit messages you suggest:
  the repository is public. Cite `SEC-xx` rules only.
- If a rule seems wrong for the change, say so and propose an update to `.202/ai/docs/INVARIANTS.md`
  rather than silently skipping it.
