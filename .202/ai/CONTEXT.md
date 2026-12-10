# CONTEXT.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`YounitedCredit_YounitedPay`: a Magento 2 payment module (Younited Pay instalment credit), maintained by 202 ecommerce. PSR-4 namespace `YounitedCredit\YounitedPay\` maps to the repo root. It depends on the `202ecommerce/younitedpay-sdk` composer package (pinned version in `composer.json`), which provides the request/response models (`YounitedPaySDK\...`).

This repo is the module alone, with no Magento install or `vendor/`. To run anything, the module has to sit inside a Magento instance, either in `app/code/YounitedCredit/YounitedPay` or installed via composer.

## Commands (from the Magento root)

```bash
bin/magento module:enable YounitedCredit_YounitedPay
bin/magento setup:upgrade            # also runs data patches (Setup/Patch/Data)
bin/magento setup:di:compile         # needed after constructor / di.xml changes
bin/magento cache:enable younitedpay # module's own cache type (etc/cache.xml)
bin/magento cache:flush

# Unit tests (manual install path; use vendor/younitedcredit/younitedpay-module-magento2/... for composer installs)
php ./vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/YounitedCredit/YounitedPay/Test/Unit
# Single test
php ./vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/YounitedCredit/YounitedPay/Test/Unit/Helper/MaturityTest.php
```

There's no lint config in the repo. Every PHP/XML file starts with the AFL-3.0 licence header, so keep it on new files.

## Architecture

### Two Younited APIs live side by side
Version 2.0.0 moved from the legacy **contract API** to the **payments API (`2025-01-01`)**. Orders placed before the upgrade must keep working on the legacy flow, so most order-related code branches on:

```php
PaymentApi::isV2Payment($order->getPayment()->getAdditionalInformation())
```

All Younited state for an order lives in the payment's `additional_information` array, using keys with spaces such as `'Payment ID'`, `'Payment Status'`, `'Contract Reference'` and `'API Version'`. Legacy credit statuses are the `CREDIT_STATUS_*` constants in `Helper/Config.php`. V2 statuses (`Initialized/Approved/Accepted/Executed/Cancelled/Failed`) and their groupings (`PAID_/PENDING_/REFUSED_STATUSES`) are in `Model/V2/PaymentApi.php`.

- `Controller/Order/Contract.php`: the checkout redirect. It builds a legacy `InitializeContractRequest`, then converts it to a v2 `PostPaymentsRequest` (`convertOldRequest`).
- `Model/V2/PaymentApi.php`: v2 get/execute/cancel/refund calls.
- `Model/V2/OrderProcessor.php`: applies a v2 outcome to the Magento order (invoice, cancel, offline refund). It runs under a per-order lock (`LockManagerInterface`) and re-loads the order once the lock is held. This is how the customer return and the webhook are kept from double-invoicing.
- `Helper/YounitedClient.php`: the HTTP client (extends the SDK `Client`). It handles OAuth tokens and webhook HMAC verification, including the clock-skew window and URL candidates taken from the store base URL so verification works behind a TLS proxy.

### Frontend routes (`younited/contract/*`)
- `Validation`: v2 customer return (GET). It always re-reads the payment status from the API and only acts when the `ReturnToken` matches the order in the checkout session.
- `Notification`: v2 webhook (POST, authenticated by HMAC, so CSRF is bypassed). Handles `payment.created/updated`, `refund.created` and `personal-loan.customer-withdrawal`. It never trusts the status in the payload. Refunds made outside Magento only add an order comment; they never create a credit memo.
- `Success`, `Webhook`, `Canceled`, `Failed`: the **legacy** contract return and webhooks, kept for orders from before the upgrade.
- `Controller/Ajax/Maturity.php`: public endpoint for monthly-instalment offers (product/cart widget, checkout). It's rate-limited per IP by `Model/RateLimiter.php`.

Before any webhook has verified its signature, every refusal returns the same `rejectWebhook()` response, so the endpoint doesn't reveal whether an order exists. Keep it that way.

### Order lifecycle hooks (`etc/events.xml`, `etc/crontab.xml`)
- `ValidateCredit` on `sales_order_save_commit_after`: when the order reaches a configured "credit trigger status" (shipped), it executes the payment (v2) or confirms/activates the contract (legacy). It deliberately runs after commit, so no remote call happens while order rows are locked.
- `Cron/SynchronizeContracts` (every 15 min): retries the `ValidateCredit::synchronize()` calls that failed.
- `WithdrawCredit` on `sales_order_creditmemo_save_before`: cancels the payment (before execution, full refund only) or refunds it (after execution). It throws on API failure so the credit memo is rolled back.
- `CancelPayment` on `order_cancel_after`: v2 only.

### Guards and security helpers (`Model/`)
- `OrderGuard`: checks that the order uses the `younited` method and is still awaiting payment. Call it before driving any order from a controller or webhook.
- `ReturnToken`: HMAC of the order with the Magento crypt key, appended to return URLs.
- `IpWhitelist`: optional restriction of who sees Younited Pay. Uses Magento's `RemoteAddress`, never raw `X-Forwarded-For`.
- `Setup/Patch/Data/EncryptLegacySecrets`: encrypts API secrets stored in clear text by versions before 1.2.0.

### Configuration
Config paths are constants in `Helper/Config.php`. API credentials (`younited_setup/general/*`) come in sandbox and `_production` variants and are scoped per store view. Payment-method settings (maturities, trigger statuses) live under `payment/younited/*`. Invoice mode (`automatic`/`manual`) decides whether accepting a payment creates and emails an invoice, or just moves the order to processing and sends the order confirmation. Admin config is guarded by the module's own ACL resource (`etc/acl.xml`). Saving the config clears the `younitedpay` cache (`Observer/ObserverConfig.php`).

Logging goes through `Model/Logger/YounitedLogger` to its own file in `var/log/`. Don't log customer PII, raw API responses or HMAC values.

## Invariants

`.202/ai/docs/INVARIANTS.md` lists the functional and business rules the module must keep true (`SEC-01`…`SEC-35`, prefix kept for history) and a pre-commit checklist. Follow it when writing code. The repository is public: code comments, tests and commit messages cite `SEC-xx` rules, never vulnerability details. After each change and before each commit, run the `invariants-precommit` skill (`.claude/skills/invariants-precommit/`), which applies the rules to the diff.

## Project docs (`.202/ai/docs/`)
- `INVARIANTS.md`: committed (see above).
- `upgrade/UPGRADE-2.0.0.{en,fr}.md`: merchant upgrade guide, with the expected behaviour of every payment flow. Use it as the functional spec for v2.

Commit messages follow `SEC-<ID> - <message>`.
