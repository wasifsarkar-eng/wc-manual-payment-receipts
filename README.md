# WooCommerce Manual Payment Receipts

## Install

1. Copy `wc-manual-payment-receipts` to `wp-content/plugins/` and activate it.
2. Go to **WooCommerce → Manual Payment Receipts**.
3. Enable receipt uploads, choose the relevant manual gateways, and save.

## Behaviour

Configured manual gateway orders are set to Pending payment and request a receipt on the thank-you and View order pages. Downloads and billing-address editing are redirected; Addresses exposes shipping only. Files are stored outside public browsing and delivered only after ownership/capability and nonce checks.

## Test checklist

1. Place an order with a configured gateway and verify Pending payment plus the customer message.
2. Upload each allowed file type below the configured limit; verify invalid extensions and oversize files fail.
3. Verify another logged-in customer cannot open the upload/download URL for the order.
4. In the order admin screen, open the protected receipt, reject it with a reason, then upload a replacement.
5. Use Confirm Payment and check the configured status, order note, metadata, and customer order email.
6. Test `/my-account/downloads/`, `/my-account/edit-address/billing/`, and shipping-address editing.
