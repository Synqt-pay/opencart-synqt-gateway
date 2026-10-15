# SYNQT Payments for OpenCart

A payment method for OpenCart 4.1 that redirects customers to the SYNQT Payment Web App to pay for their order, then brings them back to the store and updates the order status.

API reference: https://developers.synqt.io/api/payin-webapp.html

## What it does

1. At checkout the customer selects **SYNQT** and clicks **Confirm Order**.
2. The store requests a short-lived auth token from SYNQT (`POST /auth-tokens`) and redirects the customer to the SYNQT Payment Web App with the order amount and currency.
3. The customer pays on the SYNQT page and is sent back to the store. The store fetches the payment status from SYNQT (`GET /payins/{idPayin}`) and shows the success or failure page.
4. SYNQT also calls the store's callback URL whenever the payment status changes. The callback is not signed, so the store never trusts its contents and always fetches the status from the API.

Each payment attempt gets its own ID in the form `{order_id}-{timestamp}`, so a customer can retry a failed payment on the same order.

### Order statuses

| SYNQT status | Order status set |
|---|---|
| `PROCESSING` | The store's default order status (System › Settings › Option) |
| `SUCCESS` | **Paid Order Status** from the extension settings |
| `FAILED`, `REFUSED` | **Failed Order Status** from the extension settings |

An order that has already reached the Paid Order Status is never moved back, for example by a late callback for an earlier failed attempt.

### Amount check

The amount is passed to the Payment Web App in the customer's browser URL, so it could be edited. When SYNQT reports `SUCCESS`, the store compares the paid amount and currency with the order total. On a mismatch the order is set to the Failed Order Status and the details are written to the OpenCart error log (System › Maintenance › Error Logs).

## Requirements

- OpenCart 4.1.x
- PHP with the cURL extension
- A SYNQT merchant account (sandbox or live) with a Merchant ID and Merchant Secret Key
- The store must be reachable from the internet over HTTPS so SYNQT can call the callback URL

## Installation

### Option 1: Extension Installer (recommended)

1. Zip the contents of this folder (`install.json`, `admin/`, `catalog/`) so they sit at the root of the archive, and name it `synqt.ocmod.zip`. The file name sets the extension folder name, so it must be `synqt`.
2. In admin go to **Extensions › Installer**, upload `synqt.ocmod.zip` and click the green **Install** button next to it.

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
2. On the **SYNQT** row click the green **+** (Install).
3. Click the pencil (Edit) and configure it as below.

The row stays greyed out until **Status** is switched on and saved.

## Configuration

| Setting | Description |
|---|---|
| Merchant ID | Your SYNQT merchant code, from the SYNQT Merchant Back-office. Required. |
| Merchant Secret Key | Your SYNQT secret key. Required. Never share it or commit it to source control. |
| Sandbox Mode | On: uses `api.sandbox.synqt.io` and `payment.sandbox.synqt.io` with sandbox credentials. Off: uses the live hosts with live credentials. |
| Paid Order Status | Order status set when SYNQT reports `SUCCESS`, for example *Processing*. |
| Failed Order Status | Order status set when SYNQT reports `FAILED` or `REFUSED`, or the amount check fails, for example *Failed*. |
| Geo Zone | Limit the payment method to a geo zone, or leave as *All Zones*. |
| Status | Enables the payment method at checkout. |
| Sort Order | Position in the list of payment methods at checkout. |

Sandbox and live credentials are different. Switch the credentials when you toggle Sandbox Mode.

### URLs used by the extension

These are generated automatically and sent to SYNQT with each payment. No setup is needed, but your firewall or hosting must allow SYNQT to reach the callback.

- Callback: `https://your-store/index.php?route=extension/synqt/payment/synqt.callback`
- Return: `https://your-store/index.php?route=extension/synqt/payment/synqt.complete`

## Testing

With Sandbox Mode on, run these checks before going live:

1. A successful payment: the order moves to the Paid Order Status and the customer sees the success page.
2. A failed or refused payment: the order moves to the Failed Order Status and the customer sees the failure page.
3. A retry: fail a payment, return to checkout and pay again on the same order.
4. The callback: confirm the order status updates even when the customer closes the browser before returning to the store.

API errors are written to the OpenCart error log, prefixed with `SYNQT`. The merchant secret is never logged.

## Before going live

- The live Payment Web App host is assumed to be `https://payment.synqt.io/`. SYNQT's documentation only names the sandbox host, so confirm the live host with SYNQT and update `catalog/controller/payment/synqt.php` if it differs.
- Subscription products are not supported; the payment method is hidden when the cart contains a subscription.
- Refunds are not handled by the extension; process them in the SYNQT Merchant Back-office.
- Go-live requires sign-off from a named person after a full sandbox test run.
