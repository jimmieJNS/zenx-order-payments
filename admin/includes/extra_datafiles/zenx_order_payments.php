<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_ORDER_PAYMENTS')) define('FILENAME_ZENX_ORDER_PAYMENTS', 'zenx_order_payments');
// Allow zen_mail() to include attachments (invoice PDF email).
if (!defined('EMAIL_ATTACHMENTS_ENABLED')) define('EMAIL_ATTACHMENTS_ENABLED', true);
