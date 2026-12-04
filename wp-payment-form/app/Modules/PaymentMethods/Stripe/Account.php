<?php

namespace WPPayForm\App\Modules\PaymentMethods\Stripe;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stripe Account API. Set the key first via ApiRequest::set_secret_key().
 */
class Account
{
    /**
     * @param string $accountId
     * @return object|\WP_Error
     */
    public static function retrieve($accountId)
    {
        return ApiRequest::retrieve('accounts/' . rawurlencode($accountId));
    }

    /**
     * The account that owns the current secret key.
     *
     * @return object|\WP_Error
     */
    public static function current()
    {
        return ApiRequest::retrieve('account');
    }
}
