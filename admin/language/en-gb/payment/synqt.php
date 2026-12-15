<?php
// Heading
$_['heading_title']          = 'SYNQT';

// Text
$_['text_extension']         = 'Extensions';
$_['text_success']           = 'Success: You have modified SYNQT account details!';
$_['text_edit']              = 'Edit SYNQT';
$_['text_saved']             = 'Saved. Paste a new value to replace it.';
$_['text_synqt']            = '<a href="https://synqt.io" target="_blank" rel="noopener"><img src="../extension/synqt/admin/view/image/payment/synqt.svg" alt="SYNQT" height="25"/></a>';
$_['text_sandbox']           = 'Sandbox';
$_['text_live']              = 'Live';
$_['text_stable']            = 'Stable (development only)';

// Entry
$_['entry_merchant_code']    = 'Merchant ID';
$_['entry_private_key']      = 'Private Key';
$_['entry_secret']           = 'Merchant Secret Key';
$_['entry_test']             = 'Environment';
$_['entry_callback_url']     = 'Callback URL';
$_['entry_debug']            = 'Debug Logging';
$_['entry_order_status']     = 'Paid Order Status';
$_['entry_review_status']    = 'Review Order Status';
$_['entry_failed_status']    = 'Failed Order Status';
$_['entry_geo_zone']         = 'Geo Zone';
$_['entry_status']           = 'Status';
$_['entry_sort_order']       = 'Sort Order';

// Help
$_['help_private_key']       = 'PEM RSA private key whose public key is registered with SYNQT. Preferred over the secret key.';
$_['help_secret']            = 'Deprecated by SYNQT. Only used when no private key is set.';
$_['help_test']              = 'Enter the credentials SYNQT issued for the selected environment, and replace them when you switch. Stable is for developing this extension only and needs define(\'SYNQT_DEVELOPMENT\', true); in config.php and admin config.php.';
$_['help_callback_url']      = 'Where SYNQT sends payment status callbacks. Must be reachable from the internet. Leave blank to use %s. A custom URL, such as a tunnel, must forward to that address.';
$_['help_debug']             = 'Log SYNQT API calls, callbacks and payment statuses to the error log. Errors are always logged. Keys, tokens and customer details are never logged.';
$_['help_review_status']     = 'Set when SYNQT reports a successful payment whose amount, currency or test flag does not match the order. Check it in the SYNQT Merchant Back-office before fulfilling.';

// Error
$_['error_permission']       = 'Warning: You do not have permission to modify payment SYNQT!';
$_['error_merchant_code']    = 'Merchant ID required!';
$_['error_credentials']      = 'A private key or merchant secret key is required!';
$_['error_private_key']      = 'Private key is not a valid PEM RSA private key!';
$_['error_callback_url']     = 'Callback URL must be a valid URL!';
