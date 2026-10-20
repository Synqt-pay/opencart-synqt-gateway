# SYNQT Payments for OpenCart

A payment method for OpenCart 4.1 that redirects customers to the SYNQT Payment Web App to pay for their order, then brings them back to the store and keeps the order status in step with SYNQT.

API reference: https://developers.synqt.io/api/payin-webapp.html

## What it does

1. At checkout the customer selects **SYNQT** and clicks **Confirm Order**.
2. The store records the attempt and requests a short-lived auth token from SYNQT (`POST /auth-tokens`). The token only allows this one payment, for exactly the order amount and currency, so the customer cannot change the amount in the redirect URL.
3. The customer is redirected to the SYNQT Payment Web App, with their email address pre-filled.
4. The customer pays and is sent back to the store. The store fetches the payment status from SYNQT (`GET /payins/{idPayin}`) and shows the success or failure page.
5. SYNQT calls the store's callback URL whenever the payment status changes. The callback is not signed, so the store never trusts its contents and always fetches the status from the API.
6. An hourly cron job checks attempts that are still pending, in case a callback never arrived.

Each attempt gets its own ID in the form `{order_id}-{random}`, so a customer can retry a failed payment on the same order. Attempts are stored in the `oc_synqt_payin` table, which is kept on uninstall as a payment record.

### Order statuses

| SYNQT status | Order status set |
|---|---|
| `PROCESSING` | The store's default order status, only if the order has no status yet |
| `SUCCESS` | **Paid Order Status** |
| `SUCCESS`, but the amount, currency or test flag does not match the order | **Review Order Status** (the store's fraud status until one is saved) |
| `FAILED`, `REFUSED` | **Failed Order Status**, for the customer's latest attempt only |

Safeguards:

- A paid order is never moved back to another status.
- A failure of an earlier attempt is ignored when the customer has since retried.
- If a second attempt also succeeds on a paid order, a history note asks you to check for a duplicate payment and refund it in the SYNQT Merchant Back-office.
- Callbacks, the customer's return and the cron job are processed one at a time per order, and a status is applied only once.

### Amount check

When SYNQT reports `SUCCESS`, the store compares the requested amount, the amount credited (`paymentMethodResponse.money`) and the amount the customer was asked to pay (`paymentMethodResponse.moneyRequired`) with the order total and currency. It also checks SYNQT's `DIFFERENT_AMOUNT_CONFIRMED` failure reason. In the Live environment, a payment SYNQT flags as a test also goes to review. Any mismatch sets the Review Order Status and writes the details to the error log.

### If the customer returns without a final status

- Payment failed or refused, or the customer never submitted it: failure page, and the cart is kept so they can try again.
- Still processing, or SYNQT could not be reached: success page. The order is shown as pending and the callback or cron job settles it.

## Requirements

- OpenCart 4.1.x
- PHP with the cURL and OpenSSL extensions
- A SYNQT merchant account (sandbox or live) with a Merchant ID and either an RSA key pair (recommended) or a Merchant Secret Key
- The store must be reachable from the internet over HTTPS so SYNQT can call the callback URL
- A system cron job that calls OpenCart's cron URL (see below)

## Installation

### Option 1: Extension Installer (recommended)

1. Zip the contents of this folder (`install.json`, `README.md`, `admin/`, `catalog/`) so they sit at the root of the archive, and name it `synqt.ocmod.zip`. The file name sets the extension folder name, so it must be `synqt`.
2. In admin go to **Extensions › Installer**, upload `synqt.ocmod.zip` and click the green **Install** button next to it.

The Installer refuses to install if `extension/synqt/` already exists.

### Option 2: Manual copy

1. Copy this folder to `extension/synqt/` in your OpenCart root.
2. Register the package so admin loads it. The Installer normally does this; when copying by hand, add the row yourself (adjust the `oc_` prefix if yours differs):

   ```sql
   INSERT INTO oc_extension_install
   SET extension_id = 0, extension_download_id = 0, name = 'SYNQT Payments',
       description = 'Redirects customers to the SYNQT Payment Web App to pay for their order.',
       code = 'synqt', version = '1.0', author = 'SYNQT', link = 'https://developers.synqt.io',
       status = 1, date_added = NOW();
   ```

   Without this row the payment list shows `synqt_heading_title` and the settings page will not open. A package installed this way is not tracked by the Installer, so to remove it, uninstall the payment method and delete `extension/synqt/` by hand.

### Enable the payment method

1. Go to **Extensions › Extensions** and choose **Payments** from the type list.
2. On the **SYNQT** row click the green **+** (Install). This creates the `oc_synqt_payin` table and the hourly `synqt` cron job.
3. Click the pencil (Edit) and configure it as below.

The row stays greyed out until **Status** is switched on and saved.

### Cron job

OpenCart only runs its cron jobs when its cron URL is called. Add a system cron job that calls it, for example every 15 minutes:

```
*/15 * * * * curl -s https://your-store/index.php?route=cron/cron > /dev/null
```

The URL is also shown under **Extensions › Cron Jobs**. The SYNQT job runs at most once an hour and checks attempts from the last 2 days that have no final status. Do not use OpenCart's `cron.php` from the command line: in 4.1.0.x it does not load the vendor libraries and fails before running any job.

## Configuration

| Setting | Description |
|---|---|
| Merchant ID | Your SYNQT merchant code, from the SYNQT Merchant Back-office. Required. |
| Private Key | PEM RSA private key. Token requests are signed with it (`X-Signature`, SHA256withRSA). Upload the matching public key to SYNQT. Recommended. |
| Merchant Secret Key | Deprecated by SYNQT. Only used when no private key is set. |
| Environment | **Sandbox** (default): `api.sandbox.synqt.io` and `payment.sandbox.synqt.io`. **Live**: `api.synqt.io` and `payment.synqt.io`. **Stable (development only)**: `api.stable.aopay.io` and `payment.stable.aopay.io`, see below. |
| Callback URL | Leave blank to use the store's own callback URL. Set it only when SYNQT must reach the store through another address, such as a tunnel, which must forward to the default URL. |
| Debug Logging | Logs API calls, callbacks and payment statuses to the error log. Errors are always logged. Keys, tokens and customer details are never logged. |
| Paid Order Status | Set when SYNQT reports `SUCCESS`, for example *Processing*. |
| Review Order Status | Set when a successful payment does not match the order. Choose a status your team checks before fulfilling. |
| Failed Order Status | Set when SYNQT reports `FAILED` or `REFUSED`, for example *Failed*. |
| Geo Zone | Limit the payment method to a geo zone, or leave as *All Zones*. |
| Status | Enables the payment method at checkout. |
| Sort Order | Position in the list of payment methods at checkout. |

A private key or a secret key is required. Saved keys are never shown on the settings page; leave the field blank to keep the saved value, or paste a new one to replace it. Each environment has its own credentials, so replace them when you switch environment.

The payment method is only offered at checkout once the Merchant ID and a key are saved.

### Stable environment (development only)

Stable is SYNQT's development environment, for working on this extension only. It is hidden unless both `config.php` and the admin `config.php` define:

```php
define('SYNQT_DEVELOPMENT', true);
```

If Stable is selected on a store without that constant, the extension uses Sandbox instead, so a copied database cannot point a live store at the development environment.

### URLs used by the extension

These are generated automatically and sent to SYNQT with each payment. Your firewall or hosting must allow SYNQT to reach the callback.

- Callback: `https://your-store/index.php?route=extension/synqt/payment/synqt.callback`
- Return: `https://your-store/index.php?route=extension/synqt/payment/synqt.complete`

The callback replies 200 when the status was checked, and also for payment IDs it does not know, so SYNQT stops retrying them. It replies 500 when SYNQT could not be reached, so SYNQT retries (4 times, 2 minutes apart), and 400 for a malformed request.

## Testing

In the Sandbox environment, the outcome depends on the amount: 51 or more succeeds, 3 to under 20 fails, 20 to under 30 fails with a different amount received, 30 to under 40 succeeds with a different amount received (the order should go to review), and 1 stays processing for about 2 hours and then fails.

Check before going live:

1. A successful payment: the order moves to the Paid Order Status and the customer sees the success page.
2. A failed payment: the order moves to the Failed Order Status and the customer sees the failure page.
3. A different amount received: the order moves to the Review Order Status.
4. A retry: fail a payment, return to checkout and pay again on the same order.
5. The callback: confirm the order status updates even when the customer closes the browser before returning to the store.
6. The cron job: confirm **Extensions › Cron Jobs** shows the `synqt` job running.

Turn on Debug Logging while testing. Entries appear under **System › Maintenance › Error Logs**, prefixed with `SYNQT`.

## Before going live

- On 20 October 2026 the SYNQT hosts `api.synqt.io`, `api.sandbox.synqt.io` and `payment.sandbox.synqt.io` did not resolve in public DNS. Confirm the API and Payment Web App hosts with SYNQT before go-live.
- Subscription products are not supported; the payment method is hidden when the cart contains a subscription.
- Refunds are not handled by the extension; process them in the SYNQT Merchant Back-office.
- Go-live requires sign-off from a named person after a full sandbox test run.
