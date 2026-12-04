<?php

namespace WPPayForm\App\Modules\PaymentMethods\Stripe\Connect;

use WPPayForm\App\Models\Subscription;
use WPPayForm\App\Modules\PaymentMethods\PaymentHelper;
use WPPayForm\App\Modules\PaymentMethods\Stripe\Account;
use WPPayForm\App\Modules\PaymentMethods\Stripe\ApiRequest;
use WPPayForm\App\Modules\PaymentMethods\Stripe\Stripe;
use WPPayForm\App\Modules\PaymentMethods\Stripe\StripeListener;
use WPPayForm\App\Services\AccessControl;
use WPPayForm\Framework\Support\Arr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stripe Connect (Standard, OAuth via the FluentCart broker).
 * The OAuth access token is stored in the existing {mode}_secret_key slot,
 * so every existing payment path keeps reading keys the same way.
 */
class ConnectConfig
{
    const OPTION = 'wppayform_stripe_payment_settings';
    const STATE_PREFIX = 'wppayform_stripe_connect_state_';
    const NONCE_ACTION = 'wpf_stripe_connect';

    // Shared Stripe Connect broker (same one FluentCart uses).
    private static $connectBase = 'https://api.fluentcart.com/connect/';

    public static function register()
    {
        add_action('admin_init', array(__CLASS__, 'maybeHandleRequest'));
    }

    /**
     * OAuth callback entry point. Runs on admin_init, outside the framework
     * request object, so $_GET is read and sanitized here.
     */
    public static function maybeHandleRequest()
    {
        if (empty($_GET['wpf_stripe_connect'])) {
            return;
        }

        $data = array(
            'intent'   => isset($_GET['intent']) ? sanitize_key(wp_unslash($_GET['intent'])) : '',
            'mode'     => isset($_GET['mode']) && $_GET['mode'] === 'live' ? 'live' : 'test',
            'code'     => isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '',
            'state'    => isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '',
            '_wpnonce' => isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '',
        );

        // The target is built server-side: the proxy (external) or our own admin page.
        // Only the proxy host is added to the safe-redirect allowlist.
        add_filter('allowed_redirect_hosts', array(__CLASS__, 'allowProxyHost'));
        wp_safe_redirect(self::handleConnect($data));
        exit;
    }

    public static function allowProxyHost($hosts)
    {
        $host = wp_parse_url(self::connectBase(), PHP_URL_HOST);
        if ($host) {
            $hosts[] = $host;
        }
        return $hosts;
    }

    /**
     * intent=connect → create a one-time hash and send the admin to the proxy.
     * intent=success → the proxy came back with code/state; exchange them server-to-server.
     *
     * @param array $data intent, mode, code, state, _wpnonce
     * @return string URL to redirect to
     */
    public static function handleConnect(array $data)
    {
        if (!AccessControl::hasEndPointPermission('set_payment_settings', 'global')) {
            return self::returnUrl('permission');
        }

        if (self::isDisabled()) {
            return self::returnUrl('disabled');
        }

        $mode = Arr::get($data, 'mode') === 'live' ? 'live' : 'test';
        $intent = Arr::get($data, 'intent');

        if ($intent === 'connect') {
            // Nonce on the admin-initiated step. The proxy rebuilds the return URL
            // from url_base and drops our extra params, so intent=success cannot carry
            // a nonce; it is bound instead by the user-scoped, single-use state below.
            if (!wp_verify_nonce(Arr::get($data, '_wpnonce', ''), self::NONCE_ACTION)) {
                return self::returnUrl('expired');
            }

            $hash = md5('stripe_connect_' . $mode . '_' . wp_generate_uuid4());

            // User-bound, single-use, short-lived state.
            set_transient(self::STATE_PREFIX . get_current_user_id(), array(
                'hash' => $hash,
                'mode' => $mode,
            ), 15 * MINUTE_IN_SECONDS);

            return add_query_arg(array(
                'mode'     => $mode,
                'hash'     => $hash,
                'url_base' => rawurlencode(self::proxyReturnBase()),
            ), self::connectBase());
        }

        if ($intent !== 'success') {
            return self::returnUrl('');
        }

        $stateKey = self::STATE_PREFIX . get_current_user_id();
        $state = get_transient($stateKey);
        delete_transient($stateKey); // single use regardless of outcome

        $code = Arr::get($data, 'code', '');
        if (!is_array($state) || !$code || Arr::get($state, 'mode') !== $mode) {
            return self::returnUrl('expired');
        }

        $response = wp_safe_remote_post(self::connectBase() . 'stripe_tokens', array(
            'timeout'   => 45,
            'sslverify' => true,
            'body'      => array(
                'hash'        => Arr::get($state, 'hash'),
                'state'       => Arr::get($data, 'state', ''),
                'mode'        => $mode,
                'code'        => $code,
                'set_webhook' => StripeListener::webhookUrl(),
            ),
        ));

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return self::returnUrl('proxy_failed');
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $tokens = is_array($body) ? Arr::get($body, 'tokens', array()) : array();
        if (!is_array($tokens)) {
            $tokens = array();
        }

        $accountId = (string) Arr::get($tokens, 'stripe_user_id', '');
        $token = (string) Arr::get($tokens, 'access_token', '');
        $pubKey = (string) Arr::get($tokens, 'stripe_publishable_key', '');

        if (!$accountId || !$token || !$pubKey) {
            return self::returnUrl('invalid_response');
        }

        // Mode integrity: the URL mode alone is not trusted.
        $prefix = $mode . '_';
        $tokenPrefixOk = strpos($token, 'sk_' . $prefix) === 0 || strpos($token, 'rk_' . $prefix) === 0;
        if ((bool) Arr::get($tokens, 'livemode') !== ($mode === 'live')
            || !$tokenPrefixOk
            || strpos($pubKey, 'pk_' . $prefix) !== 0) {
            return self::returnUrl('mode_mismatch');
        }

        $accountId = sanitize_text_field($accountId);
        $replaced = self::storeTokens($mode, $accountId, $token, sanitize_text_field($pubKey));

        // The webhook is the broker's job (set_webhook above). An OAuth access token
        // cannot manage webhook endpoints on the connected account (Stripe answers
        // oauth_not_supported), so the site never tries; the settings screen always
        // shows the manual webhook steps instead.
        return self::returnUrl(self::connectedStatus(
            $accountId,
            $replaced,
            (bool) Arr::get($body, 'webhook_created')
        ));
    }

    /**
     * @param string $accountId     the account just connected
     * @param array  $replaced      what storeTokens() replaced
     * @param bool   $brokerWebhook the broker reports it created the webhook
     * @return string
     */
    private static function connectedStatus($accountId, array $replaced, $brokerWebhook)
    {
        $previous = $replaced['previous_account_id'];
        if ($previous && $previous !== $accountId) {
            // Old payments and subscriptions live on the previous account.
            return 'connected_other_account';
        }
        if ($brokerWebhook && $replaced['had_api_keys']) {
            // A webhook added by hand for the API keys must stay: the broker's webhook does
            // not send every WEBHOOK_EVENTS entry.
            return 'connected_check_webhook';
        }
        return 'connected';
    }

    /**
     * Merge the OAuth result into the existing Stripe option. The token lands in
     * {mode}_secret_key so every payment path keeps reading keys the same way.
     * Manual API keys in that slot are replaced, not kept: switching back to API keys needs them entered again.
     *
     * @return array previous_account_id, had_api_keys
     */
    private static function storeTokens($mode, $accountId, $token, $pubKey)
    {
        $settingsBeforeLookup = self::storedSettings();

        $previousAccountId = (string) Arr::get($settingsBeforeLookup, $mode . '_account_id', '');
        $hadApiKeys = self::manualSecretSlot($settingsBeforeLookup, $mode) !== '';

        if ($hadApiKeys) {
            // Manual keys carry no account id: ask Stripe which account they belong to.
            $previousAccountId = self::accountIdForKey(self::secretKey($settingsBeforeLookup, $mode));
        }

        // Re-read after the Stripe call so a save made meanwhile (the other mode connecting,
        // a disconnect, a settings save) is merged into, not overwritten by a stale copy.
        // No lock by design: connect is a single admin's interactive OAuth redirect, and the slow
        // Stripe call is now before this read, so the read-to-write window is a few milliseconds.
        // A lock would add stale-lock and timeout handling for a race that needs two callbacks to land
        // in that window. If it is ever hit, the admin sees the mode as not connected and reconnects.
        $settings = self::freshSettings();

        // is_encrypted covers both modes: encrypt the other mode's legacy plaintext secret before flipping it.
        if (Arr::get($settings, 'is_encrypted') !== 'yes') {
            $otherMode = $mode === 'live' ? 'test' : 'live';
            if (!empty($settings[$otherMode . '_secret_key'])) {
                $settings[$otherMode . '_secret_key'] = PaymentHelper::encryptKey($settings[$otherMode . '_secret_key']);
            }
        }

        // An API-key site connecting its other mode keeps provider and mode, so its working keys stay in use.
        $keepApiKeys = Stripe::effectiveProvider($settings) === 'api_keys'
            && !empty($settings['payment_mode'])
            && $settings['payment_mode'] !== $mode;
        if (!$keepApiKeys) {
            $settings['payment_mode'] = $mode;
            $settings['provider'] = 'connect';
        }
        $settings[$mode . '_account_id'] = $accountId;
        $settings[$mode . '_pub_key'] = $pubKey;
        $settings[$mode . '_secret_key'] = PaymentHelper::encryptKey($token);
        $settings['is_encrypted'] = 'yes';

        update_option(self::OPTION, $settings, false);

        do_action('wppayform/stripe_connected', $mode, $accountId, $previousAccountId);

        return array(
            'previous_account_id' => $previousAccountId,
            'had_api_keys'        => $hadApiKeys,
        );
    }

    /**
     * The stored (possibly encrypted) secret of a mode that holds manual API keys, '' otherwise.
     * A mode with an account id holds a Connect token instead.
     *
     * @return string
     */
    private static function manualSecretSlot(array $settings, $mode)
    {
        if (Arr::get($settings, $mode . '_account_id') || empty($settings[$mode . '_secret_key'])) {
            return '';
        }
        return (string) $settings[$mode . '_secret_key'];
    }

    /**
     * @param string $secret plaintext key
     * @return string account id, or '' when Stripe cannot tell
     */
    private static function accountIdForKey($secret)
    {
        if (!$secret) {
            return '';
        }
        ApiRequest::set_secret_key($secret);
        $account = Account::current();
        if (is_wp_error($account) || empty($account->id)) {
            return '';
        }
        return sanitize_text_field($account->id);
    }

    /**
     * Loaded lazily by the Stripe settings page. Never contains a token.
     *
     * @return array
     */
    public static function getConnectConfig()
    {
        $settings = self::storedSettings();

        return array(
            'connect_config' => array(
                'test_redirect'   => self::callbackUrl('connect', 'test'),
                'live_redirect'   => self::callbackUrl('connect', 'live'),
                'image_url'       => WPPAYFORM_URL . 'assets/images/stripe-connect.svg',
                'disabled'        => self::isDisabled(),
                // Per mode: disconnect never switches the payment mode, so only that mode's payments stop.
                'disconnect_notes' => array(
                    'test' => __('Test mode payments will stop until you reconnect or add test API keys. The payment mode does not change: if the site is in test mode, forms stop taking payments until you reconnect or select live mode and save.', 'wp-payment-form'),
                    'live' => __('Live mode payments will stop until you reconnect or add live API keys. The payment mode does not change: if the site is in live mode, forms stop taking payments until you reconnect or select test mode and save.', 'wp-payment-form'),
                ),
                // Revoking the OAuth grant needs the platform secret, which only the broker holds.
                'revoke_note'     => __('This only disconnects this site. To revoke access fully, remove the app under Connected apps in your Stripe Dashboard settings.', 'wp-payment-form'),
            ),
            'test_account'   => self::getAccountInfo($settings, 'test'),
            'live_account'   => self::getAccountInfo($settings, 'live'),
        );
    }

    /**
     * Clear one mode's account and keys. API keys the Connect token replaced are not restored:
     * the admin reconnects or enters keys again.
     * payment_mode never changes, so a live site is never moved to test (or a test site to live) without the admin choosing it.
     * provider is left as is, so a Connect site is offered the Connect button again.
     * No lock, same reason as storeTokens(): nothing slow runs between the read and the write.
     *
     * @param string $mode
     * @return array|\WP_Error
     */
    public static function disconnect($mode)
    {
        $mode = $mode === 'live' ? 'live' : 'test';
        $settings = self::storedSettings();
        $accountId = (string) Arr::get($settings, $mode . '_account_id', '');

        if (!$accountId) {
            return new \WP_Error('not_connected', __('Selected account does not exist.', 'wp-payment-form'));
        }

        $settings[$mode . '_account_id'] = '';
        $settings[$mode . '_pub_key'] = '';
        $settings[$mode . '_secret_key'] = '';

        // payment_mode is left as is: moving a site between live and test is the admin's call.
        // Disconnecting the mode in use stops payments until it is reconnected or another mode is saved.

        update_option(self::OPTION, $settings, false);

        do_action('wppayform/stripe_disconnected', $mode, $accountId);

        return $settings;
    }

    /**
     * Which account is current, and how many active Stripe subscriptions depend on it.
     *
     * @param string $mode
     * @return array
     */
    public static function preflight($mode)
    {
        $mode = $mode === 'live' ? 'live' : 'test';
        $settings = self::storedSettings();
        $accountId = (string) Arr::get($settings, $mode . '_account_id', '');

        // API-key users have no stored account id: ask Stripe who owns the key.
        if (!$accountId && Arr::get($settings, 'provider', 'api_keys') !== 'connect') {
            $secret = self::secretKey($settings, $mode);
            if ($secret) {
                ApiRequest::set_secret_key($secret);
                $account = Account::current();
                if (!is_wp_error($account) && !empty($account->id)) {
                    $accountId = sanitize_text_field($account->id);
                }
            }
        }

        return array(
            'current_account_id'   => $accountId,
            'active_subscriptions' => self::activeSubscriptionCount(),
        );
    }

    /**
     * @return int
     */
    private static function activeSubscriptionCount()
    {
        $activeSubscriptions = Subscription::query()
            ->whereIn('status', array('active', 'trialing', 'trialling'))
            ->whereNotNull('vendor_subscriptipn_id') // SEC-L03 typo — keep as-is
            ->where('vendor_subscriptipn_id', '!=', '')
            ->whereHas('submission', function ($query) {
                $query->where('payment_method', 'stripe');
            })
            ->count();

        return (int) $activeSubscriptions;
    }

    /**
     * @param array  $settings
     * @param string $mode
     * @return false|array
     */
    private static function getAccountInfo(array $settings, $mode)
    {
        // No provider check: an API-key site can connect its other mode (see storeTokens),
        // and that account must stay visible so it can be disconnected.
        $accountId = Arr::get($settings, $mode . '_account_id');
        if (!$accountId) {
            return false;
        }

        ApiRequest::set_secret_key(self::secretKey($settings, $mode));
        $account = Account::retrieve($accountId);

        if (is_wp_error($account) || empty($account->id)) {
            // Generic: never forward Stripe's message verbatim.
            return array('error' => __('Could not load Stripe account. Please reconnect.', 'wp-payment-form'));
        }

        $displayName = isset($account->display_name) ? $account->display_name : '';
        if (!$displayName && isset($account->settings->dashboard->display_name)) {
            $displayName = $account->settings->dashboard->display_name;
        }

        return array(
            'account_id'   => $accountId,
            'display_name' => sanitize_text_field($displayName),
            'email'        => isset($account->email) ? sanitize_email($account->email) : '',
        );
    }

    private static function storedSettings()
    {
        $settings = get_option(self::OPTION, array());
        return is_array($settings) ? $settings : array();
    }

    /**
     * storedSettings() without this request's cached copy, so writes other requests made since are seen.
     * Only cache entries are dropped; the database is not touched.
     *
     * Deleting works with every object cache backend, unlike a forced re-fetch, which depends on the
     * drop-in honouring $force.
     *
     * @return array
     */
    private static function freshSettings()
    {
        wp_cache_delete(self::OPTION, 'options');
        // alloptions holds every autoloaded option in one key, so it cannot be refreshed per option.
        // Drop it only when this option is autoloaded (old installs, or Stripe::maybeDecryptKeys writing it without an autoload flag).
        if (array_key_exists(self::OPTION, wp_load_alloptions())) {
            wp_cache_delete('alloptions', 'options');
        }
        return self::storedSettings();
    }

    private static function secretKey(array $settings, $mode)
    {
        $secret = (string) Arr::get($settings, $mode . '_secret_key', '');
        if ($secret && Arr::get($settings, 'is_encrypted') === 'yes') {
            $secret = (string) PaymentHelper::decryptKey($secret);
        }
        return $secret;
    }

    /**
     * @param string $status
     * @return string
     */
    public static function returnUrl($status)
    {
        return admin_url('admin.php?page=wppayform.php&wpf_connect_status=' . rawurlencode($status) . '#/gateways/stripe');
    }

    public static function connectBase()
    {
        return trailingslashit(apply_filters('wppayform/stripe_connect_proxy_url', self::$connectBase));
    }

    public static function isDisabled()
    {
        $defined = defined('WP_PAY_FORM_STRIPE_SECRET_KEY') && defined('WP_PAY_FORM_STRIPE_PUB_KEY');
        return (bool) apply_filters('wppayform/disable_stripe_connect', $defined);
    }

    /**
     * Return base for the proxy. Keep it to one query arg: the proxy appends
     * mode, code, state and intent=success itself and strips anything else.
     */
    private static function proxyReturnBase()
    {
        return admin_url('admin.php?wpf_stripe_connect=1');
    }

    /**
     * Admin-side start URL (intent=connect) carrying the nonce.
     */
    private static function callbackUrl($intent, $mode = '')
    {
        $args = array(
            'page'               => 'wppayform.php',
            'wpf_stripe_connect' => 1,
            'intent'             => $intent,
            '_wpnonce'           => wp_create_nonce(self::NONCE_ACTION),
        );
        if ($mode) {
            $args['mode'] = $mode;
        }
        return add_query_arg($args, admin_url('admin.php'));
    }
}
