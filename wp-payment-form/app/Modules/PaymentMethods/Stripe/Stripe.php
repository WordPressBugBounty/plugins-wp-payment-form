<?php

namespace WPPayForm\App\Modules\PaymentMethods\Stripe;

use WPPayForm\App\Models\Submission;
use WPPayForm\App\Services\AccessControl;
use WPPayForm\Framework\Support\Arr;
use WPPayFormPro\Classes\PaymentsHelper;
use WPPayForm\App\Modules\PaymentMethods\PaymentHelper;
use WPPayForm\App\Modules\PaymentMethods\Stripe\Connect\ConnectConfig;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handle Stripe Specific Actions Here
 * @since 1.0.0
 */
class Stripe
{
    public function registerHooks()
    {
        // Register The Component
        new StripeCardElementComponent();

        // Stripe Connect OAuth callback (admin_init)
        ConnectConfig::register();

        // Register The Action and Filters
        add_filter('wppayform/parsed_entry', array($this, 'addAddressToView'), 10, 2);
        add_filter('wppayform/submission_data_formatted', array($this, 'pushAddressToInput'), 10, 3);

        add_filter('wppayform/entry_transactions_stripe', array($this, 'addTransactionUrl'), 10, 2);
        add_filter('wppayform/choose_payment_method_for_submission', array($this, 'choosePaymentMethod'), 10, 4);


        /*
         * This is required
         */
        add_action('wppayform/after_submission_data_insert_stripe', array($this, 'addPaymentMethodStyle'), 10, 3);
        add_action('wppayform/form_submission_make_payment_stripe', array($this, 'routePaymentHandler'), 10, 6);

        // ajax endpoints for admin
        add_action('wp_ajax_wpf_save_stripe_settings', array($this, 'savePaymentSettings'));
        add_action('wp_ajax_wpf_get_stripe_settings', array($this, 'getPaymentSettings'));

        add_filter('wppayform/checkout_vars', array($this, 'addLocalizeVars'));

        /*
         * Push signup fees to single payment item
         */
        add_filter('wppayform/submitted_payment_items_stripe', array($this, 'maybeSignupFeeToPaymentItems'), 10, 4);

        // fetch all subscription entry wise
        add_action('wppayform/subscription_settings_sync_stripe', array($this, 'makeSubscriptionSync'), 10, 2);

        // cancel subscription
        add_action('wppayform/subscription_settings_cancel_stripe', array($this, 'cancelSubscription'), 10, 3);

        // capture authorized amount
        add_action('wppayform/capture_authorized_amount_stripe', array($this, 'captureAuthorizedAmount'), 10, 3);
    }


    public function makeSubscriptionSync($formId, $submissionId)
    {
        return (new StripeHostedHandler())->syncSubscription($formId, $submissionId);
    }

    public function cancelSubscription($formId, $submission, $subscription)
    {
        return (new StripeHostedHandler()) ->cancelSubscription($formId, $submission, $subscription);
    }

    public function captureAuthorizedAmount($submission, $formId, $amountToCapture)
    {
        return (new StripeHostedHandler())->captureAuthorizedAmount($submission, $formId, $amountToCapture);
    }

    public function addLocalizeVars($vars)
    {
        $formId = Arr::get($vars, 'form_id');
        $paymentSettings = $this->getStripeSettings();
        $vars['stripe_checkout_title'] = $paymentSettings['company_name'];
        $vars['stripe_checkout_logo'] = $paymentSettings['checkout_logo'];
        $vars['stripe_pub_key'] = $this->getPubKey($formId);
        return $vars;
    }

    public function choosePaymentMethod($paymentMethod, $elements, $formId, $form_data)
    {
        if ($paymentMethod) {
            // Already someone choose that it's their payment method
            return $paymentMethod;
        }

        // Now We have to analyze the elements and return our payment method
        foreach ($elements as $element) {
            if (isset($element['type']) && $element['type'] == 'stripe_card_element') {
                return 'stripe';
            }
        }
        return $paymentMethod;
    }

    public function addPaymentMethodStyle($submissionId, $formId, $paymentMethodElement)
    {
        $style = $this->getStripePaymentMethodByElement($paymentMethodElement);
        $submissionModel = new Submission();
        $submissionModel->updateMeta($submissionId, 'stripe_payment_style', $style);
    }

    public function routePaymentHandler($transactionId, $submissionId, $form_data, $form, $hasSubscriptions, $totalPayable = 0)
    {
        $submissionModel = new Submission();
        $handler = $submissionModel->getMeta($submissionId, 'stripe_payment_style', 'stripe_hosted');

        do_action('wppayform/form_submission_make_payment_' . $handler, $transactionId, $submissionId, $form_data, $form, $hasSubscriptions, $totalPayable);
    }

    public function maybeSignupFeeToPaymentItems($paymentItems, $formattedElements, $form_data, $subscriptionItems)
    {
        if (!$subscriptionItems) {
            return $paymentItems;
        }
        $signupFee = 0;
        foreach($paymentItems as $paymentItem) {
            if ($paymentItem['type'] == 'tax_line' && $paymentItem['signup_fee_tax'] === 'yes') {
                $signupFee = $paymentItem['signup_fee'];
                break;
            }
        }

        foreach ($subscriptionItems as $subscriptionItem) {
            if ($subscriptionItem['initial_amount']) {
                $initialAmount = absint($subscriptionItem['initial_amount']);
                $signupLabel = __('Signup Fee for', 'wp-payment-form');
                $signupLabel .= ' ' . $subscriptionItem['item_name'];
                $signupLabel = apply_filters('wppayform/signup_fee_label', $signupLabel, $subscriptionItem, $form_data);
                $paymentItems[] = array(
                    'type' => 'signup_fee',
                    'parent_holder' => $subscriptionItem['element_id'],
                    'item_name' => $signupLabel,
                    'quantity' => 1,
                    'item_price' => $initialAmount + $signupFee,
                    'line_total' => $initialAmount + $signupFee,
                    'created_at' => current_time('mysql'),
                    'updated_at' => current_time('mysql'),
                );
            }
        }
        return $paymentItems;
    }

    public function addTransactionUrl($transactions, $formId)
    {
        foreach ($transactions as $transaction) {
            if ($transaction->payment_method == 'stripe' && $transaction->charge_id) {
                if ($transaction->payment_mode == 'test') {
                    $transactionUrl = 'https://dashboard.stripe.com/test/payments/' . $transaction->charge_id;
                } else {
                    $transactionUrl = 'https://dashboard.stripe.com/payments/' . $transaction->charge_id;
                }
                $transaction->transaction_url = $transactionUrl;
            }
        }
        return $transactions;
    }

    public function pushAddressToInput($inputItems, $formData, $formId)
    {
        if (isset($formData['__stripe_billing_address_json'])) {
            $billingAddressDetails = $formData['__stripe_billing_address_json'];
            $inputItems['__checkout_billing_address_details'] = map_deep(json_decode($billingAddressDetails, true), 'sanitize_text_field');
        }

        if (isset($formData['__stripe_shipping_address_json'])) {
            $shippingAddressDetails = $formData['__stripe_shipping_address_json'];
            $inputItems['__checkout_shipping_address_details'] = map_deep(json_decode($shippingAddressDetails, true), 'sanitize_text_field');
        }

        return $inputItems;
    }

    public function addAddressToView($parsed, $submission)
    {
        $fomattedData = $submission->form_data_formatted;
        if (isset($fomattedData['__checkout_billing_address_details'])) {
            $address = $fomattedData['__checkout_billing_address_details'];
            $parsed['__checkout_billing_address_details'] = array(
                'label' => __('Billing Address', 'wp-payment-form'),
                'value' => $this->formatAddress($address),
                'type' => '__checkout_billing_address_details'
            );
        }

        if (isset($fomattedData['__checkout_shipping_address_details'])) {
            $address = $fomattedData['__checkout_shipping_address_details'];
            $parsed['__checkout_shipping_address_details'] = array(
                'label' => 'Shipping Address',
                'value' => $this->formatAddress($address),
                'type' => '__checkout_shipping_address_details'
            );
        }

        if (!empty($fomattedData['__stripe_phone'])) {
            $parsed['__stripe_phone'] = array(
                'label' => __('Phone', 'wp-payment-form'),
                'value' => esc_html($fomattedData['__stripe_phone']),
                'type' => '__stripe_phone'
            );
        }


        if (!empty($fomattedData['__stripe_name'])) {
            $parsed['__stripe_name'] = array(
                'label' => __('Name on Card', 'wp-payment-form'),
                'value' => esc_html($fomattedData['__stripe_name']),
                'type' => '__stripe_name'
            );
        }


        return $parsed;
    }

    private function formatAddress($address)
    {
        $addressSerials = [
            'line1',
            'line2',
            'city',
            'state',
            'postal_code',
            'country'
        ];
        $formattedAddress = [];
        $address = (array)$address;

        foreach ($addressSerials as $addressSerial) {
            if (!empty($address[$addressSerial])) {
                $formattedAddress[] = $address[$addressSerial];
            }
        }

        if ($formattedAddress) {
            return implode(', ', $formattedAddress);
        }

        return implode(', ', array_filter($address));
    }

    public function savePaymentSettings($request)
    {
        // HIGH-02: The wp_ajax_ endpoint has no REST nonce protection — verify a dedicated nonce.
        if (wp_doing_ajax()) {
            check_ajax_referer('wpf_stripe_settings_nonce', 'nonce');
        }
        AccessControl::checkAndPresponseError('set_payment_settings', 'global');
        $defaults = array(
            'provider' => '',
            'payment_mode' => 'test',
            'live_pub_key' => '',
            'live_secret_key' => '',
            'test_pub_key' => '',
            'test_secret_key' => '',
            'company_name' => get_bloginfo('name'),
            'checkout_logo' => '',
            'send_meta_data' => 'no',
            'disable_subscription_proration' => 'no',
            'is_encrypted' => 'no'
        );
        $settings = $this->mapper($defaults, $request, false);

        $data = $this->storePaymentSettings($settings);

        if (is_wp_error($data)) {
            wp_send_json_error(array(
                'message' => $data->get_error_message()
            ), 423);
        }

        do_action('wppayform/after_save_stripe_settings', $data);

        return array(
            'message' => __('Settings successfully updated', 'wp-payment-form')
        );
    }

    /**
     * Validate the mapped values, merge them with the stored settings and save.
     *
     * @param array $settings mapped request values
     * @return array|\WP_Error the stored settings, or the validation error
     */
    private function storePaymentSettings(array $settings)
    {
        $maskedPlaceholder = '••••••••';
        $existingSettings  = get_option('wppayform_stripe_payment_settings', array());
        $existingSettings  = is_array($existingSettings) ? $existingSettings : array();

        // Stripe Connect: the provider comes from an allowlist; a missing value keeps the stored one.
        $oldProvider       = self::effectiveProvider($existingSettings);
        $requestedProvider = sanitize_text_field(Arr::get($settings, 'provider'));
        if ($requestedProvider === '') {
            $provider = $oldProvider;
        } else {
            $provider = in_array($requestedProvider, array('api_keys', 'connect'), true) ? $requestedProvider : 'api_keys';
        }
        if (ConnectConfig::isDisabled()) {
            $provider = 'api_keys';
        }

        // Leaving Connect: the stored OAuth tokens must not carry over as API keys,
        // so the masked placeholder counts as empty and real keys are required.
        // Only a mode with an account id holds a token; a never-connected mode keeps its manual key.
        // Read the stored value: effectiveProvider() reports api_keys once Connect is disabled.
        $switchedFromConnect = Arr::get($existingSettings, 'provider') === 'connect' && $provider === 'api_keys';
        if ($switchedFromConnect) {
            foreach (array('test', 'live') as $keyMode) {
                if (empty(Arr::get($existingSettings, $keyMode . '_account_id'))) {
                    continue;
                }
                if (sanitize_text_field(Arr::get($settings, $keyMode . '_secret_key')) !== $maskedPlaceholder) {
                    continue;
                }
                $settings[$keyMode . '_secret_key'] = '';
                // The Connect publishable key goes with its token; an edited one is kept.
                if (sanitize_text_field(Arr::get($settings, $keyMode . '_pub_key')) === Arr::get($existingSettings, $keyMode . '_pub_key')) {
                    $settings[$keyMode . '_pub_key'] = '';
                }
            }
        }

        // Validate the data first
        $mode = Arr::get($settings, 'payment_mode');
        if ($provider === 'connect') {
            $connectMode = $mode === 'live' ? 'live' : 'test';
            if (empty(Arr::get($existingSettings, $connectMode . '_account_id'))) {
                /* translators: %s: payment mode (test or live) */
                return new \WP_Error('not_connected', sprintf(__('Stripe is not connected in %s mode.', 'wp-payment-form'), $connectMode));
            }
        } else {
            if ($mode == 'test') {
                // We require test keys
                if (empty(Arr::get($settings, 'test_pub_key')) || empty(Arr::get($settings, 'test_secret_key'))) {
                    return new \WP_Error('missing_keys', __('Please provide Test Publishable key and Test Secret Key', 'wp-payment-form'));
                }
            }

            if ($mode == 'live' && !$this->isStripeKeysDefined()) {
                if (empty(Arr::get($settings, 'live_pub_key')) || empty(Arr::get($settings, 'live_secret_key'))) {
                    return new \WP_Error('missing_keys', __('Please provide Live Publishable key and Live Secret Key', 'wp-payment-form'));
                }
            }
        }

        // CRITICAL-01: if the admin didn't change a secret key, the UI sends back
        // the masked placeholder — preserve the existing stored (encrypted) value instead.
        $submittedLiveSecret = sanitize_text_field(Arr::get($settings, 'live_secret_key'));
        $submittedTestSecret = sanitize_text_field(Arr::get($settings, 'test_secret_key'));

        // Validation Passed now let's make the data
        $data = array(
            'payment_mode' => sanitize_text_field($mode),
            'live_pub_key' => sanitize_text_field(Arr::get($settings, 'live_pub_key')),
            'live_secret_key' => ($submittedLiveSecret === $maskedPlaceholder)
                ? Arr::get($existingSettings, 'live_secret_key', '')
                : $submittedLiveSecret,
            'test_pub_key' => sanitize_text_field(Arr::get($settings, 'test_pub_key')),
            'test_secret_key' => ($submittedTestSecret === $maskedPlaceholder)
                ? Arr::get($existingSettings, 'test_secret_key', '')
                : $submittedTestSecret,
            'company_name' => wp_unslash(Arr::get($settings, 'company_name')),
            'checkout_logo' => sanitize_text_field(Arr::get($settings, 'checkout_logo')),
        );

        // If we preserved an already-encrypted key, mark it so encryptKeys() doesn't double-encrypt
        if ($submittedLiveSecret === $maskedPlaceholder || $submittedTestSecret === $maskedPlaceholder) {
            $data['is_encrypted'] = Arr::get($existingSettings, 'is_encrypted', 'no');
        }

        if (isset($settings['send_meta_data'])) {
            $data['send_meta_data'] = sanitize_text_field(Arr::get($settings, 'send_meta_data'));
        }

        if (isset($settings['disable_subscription_proration'])) {
            $data['disable_subscription_proration'] = sanitize_text_field(Arr::get($settings, 'disable_subscription_proration'));
        }

        $encryptLiveSecret = $submittedLiveSecret !== $maskedPlaceholder;
        $encryptTestSecret = $submittedTestSecret !== $maskedPlaceholder;

        // Stripe Connect fields are owned by ConnectConfig, never by the settings form.
        $data['provider'] = $provider;
        foreach (array('test_account_id', 'live_account_id') as $connectKey) {
            $data[$connectKey] = $switchedFromConnect ? '' : Arr::get($existingSettings, $connectKey, '');
        }

        if ($provider === 'connect') {
            // Keys come from the OAuth flow; keep the stored ones whatever the request carries.
            foreach (array('test', 'live') as $keyMode) {
                $data[$keyMode . '_pub_key'] = Arr::get($existingSettings, $keyMode . '_pub_key', '');
                $data[$keyMode . '_secret_key'] = Arr::get($existingSettings, $keyMode . '_secret_key', '');
            }
            $alreadyEncrypted = Arr::get($existingSettings, 'is_encrypted') === 'yes';
            $encryptLiveSecret = !$alreadyEncrypted;
            $encryptTestSecret = !$alreadyEncrypted;
        }

        do_action('wppayform/before_save_stripe_settings', $data);

        // CRITICAL-01: only encrypt keys that were actually submitted (not preserved placeholders)
        if ($encryptLiveSecret) {
            $data['live_secret_key'] = PaymentHelper::encryptKey($data['live_secret_key']);
        }
        if ($encryptTestSecret) {
            $data['test_secret_key'] = PaymentHelper::encryptKey($data['test_secret_key']);
        }
        $data['is_encrypted'] = 'yes';

        update_option('wppayform_stripe_payment_settings', $data, false);

        return $data;
    }

    public function getPaymentSettings()
    {
        // CRITICAL-01: gate with the same capability as savePaymentSettings()
        AccessControl::checkAndPresponseError('set_payment_settings', 'global');

        return array(
            'settings' => $this->getDynamicStripeSettings(),
            'webhook_url' => StripeListener::webhookUrl(),
            'is_key_defined' => $this->isStripeKeysDefined()
        );
    }

    public static function encryptKeys($settings)
    {
        $settings['live_secret_key'] = PaymentHelper::encryptKey($settings['live_secret_key']);
        $settings['test_secret_key'] = PaymentHelper::encryptKey($settings['test_secret_key']);

        $settings['is_encrypted'] = 'yes';
        return $settings;
    }

    public static function maybeDecryptKeys($settings)
    {
        if (Arr::get($settings, 'is_encrypted') == 'yes') {
            if (!empty($settings['live_secret_key'])) {
                $settings['live_secret_key'] = PaymentHelper::decryptKey($settings['live_secret_key']);
            }

            if (!empty($settings['test_secret_key'])) {
                $settings['test_secret_key'] = PaymentHelper::decryptKey($settings['test_secret_key']);
            }
        } else {
            $encrypted = self::encryptKeys($settings);
            update_option('wppayform_stripe_payment_settings', $encrypted);
        }

        $settings['is_encrypted'] = 'yes';

        return $settings;
    }

    public function getMode($formId = false)
    {
        if ($formId && defined('WPPAYFORMHASPRO')) {
            $formPaymentSettings = (new PaymentsHelper())->getPaymentSettings($formId, 'admin');
            if (Arr::get($formPaymentSettings, 'stripe_account_type') == 'custom') {
                return Arr::get($formPaymentSettings, 'stripe_custom_config.payment_mode') == 'live' ? 'live' : 'test';
            }
        }

        $paymentSettings = $this->getStripeSettings();
        return ($paymentSettings['payment_mode'] == 'live') ? 'live' : 'test';
    }

    /**
     * Which connection method applies to the stored settings, which can differ from the stored provider:
     * a disabled Connect always means api_keys, and an invalid provider falls back to api_keys.
     * Existing installs (keys saved, no provider) stay on api_keys;
     * only a fresh install defaults to connect.
     */
    public static function effectiveProvider(array $stored)
    {
        if (ConnectConfig::isDisabled()) {
            return 'api_keys';
        }

        $provider = Arr::get($stored, 'provider');
        if (in_array($provider, array('api_keys', 'connect'), true)) {
            return $provider;
        }

        if ($provider === null && empty($stored)) {
            return 'connect';
        }

        return 'api_keys';
    }

    // wpfGetStripePaymentSettings
    private function getStripeSettings($decrypted = true)
    {
        $settings = get_option('wppayform_stripe_payment_settings', array());
        $settings = is_array($settings) ? $settings : array();
        $settings['provider'] = self::effectiveProvider($settings);
        $defaults = array(
            'provider' => '',
            'test_account_id' => '',
            'live_account_id' => '',
            'payment_mode' => 'test',
            'live_pub_key' => '',
            'live_secret_key' => '',
            'test_pub_key' => '',
            'test_secret_key' => '',
            'company_name' => get_bloginfo('name'),
            'checkout_logo' => '',
            'send_meta_data' => 'no',
            'disable_subscription_proration' => 'no',
            'is_encrypted' => 'no'
        );
        $settings = wp_parse_args($settings, $defaults);

        if ($decrypted) {
            $settings = self::maybeDecryptKeys($settings);
        }
        return $settings;
    }

    private function getDynamicStripeSettings()
    {
        $settings = $this->getStripeSettings();
        $mapped   = $this->mapSettings($settings);

        // CRITICAL-01: never expose decrypted secret keys to the client.
        // Replace the value with a masked placeholder if a key is stored,
        // so the UI can show "key is set" without revealing the actual secret.
        $maskedPlaceholder = '••••••••';
        foreach (['live_secret_key', 'test_secret_key'] as $field) {
            if (isset($mapped[$field]['value']) && !empty($mapped[$field]['value'])) {
                $mapped[$field]['value'] = $maskedPlaceholder;
            }
        }

        return $mapped;
    }

    private function mapSettings($settings) 
    {
        $defaults = array(
            'provider' => array(
                'value' => 'api_keys',
                'label' => __('Connection Method', 'wp-payment-form'),
                'type' => 'provider',
                'options' => array(
                    'connect' => __('Connect with Stripe (recommended)', 'wp-payment-form'),
                    'api_keys' => __('Manually enter API keys', 'wp-payment-form'),
                ),
                'disabled' => ConnectConfig::isDisabled(),
            ),
            'payment_mode' => array(
                'value' => 'test',
                'label' => __('Payment Mode', 'wp-payment-form'),
                'options' => array(
                    'test' => __('Test Mode', 'wp-payment-form'),
                    'live' => __('Live Mode', 'wp-payment-form')
                ),
                'type' => 'payment_mode'
            ),
            'live_pub_key' => array(
                'value' => 'live',
                'label' => __('Live public key', 'wp-payment-form'),
                'type' => 'live_pub_key',
                'placeholder' => __('Live public key', 'wp-payment-form')
            ),
            'test_pub_key' => array(
                'value' => 'test',
                'label' => __('Test public key', 'wp-payment-form'),
                'type' => 'test_pub_key',
                'placeholder' => __('Test public key', 'wp-payment-form')
            ),
            'live_secret_key' => array(
                'value' => '',
                'label' => __('Live Secret Key', 'wp-payment-form'),
                'type' => 'live_secret_key',
                'placeholder' => __('Live Secret Key', 'wp-payment-form')
            ),
            'test_secret_key' => array(
                'value' => '',
                'label' => __('Test Secret Key', 'wp-payment-form'),
                'type' => 'test_secret_key',
                'placeholder' => __('Test Secret Key', 'wp-payment-form')
            ),
            'company_name' => array(
                'value' => get_bloginfo('name'),
                'label' => __('Company Name', 'wp-payment-form'),
                'type' => 'text',
                'placeholder' => __('Company Name', 'wp-payment-form'),
            ),
            'send_meta_data' => array(
                'value' => 'no',
                'label' => __('Stripe Meta Data', 'wp-payment-form'),
                'type' => 'checkbox',
                'tooltip' => __('You can choose what will show after a successful payment<br /> or if there is any fails.', 'wp-payment-form'),
                'desc' => __('Send Form input data to stripe metadata', 'wp-payment-form'),
            ),
            // 'checkout_logo' => array(
            //     'value' => '',
            //     'label' => __('Checkout Logo', 'wp-payment-form'),
            //     'type' => 'image'
            // ),
            'disable_subscription_proration' => array(
                'value' => 'no',
                'label' => __('Subscription Proration', 'wp-payment-form'),
                'type' => 'checkbox',
                'is_pro_required' => false,
                'desc' => __('Disable prorated charges on subscription cancellation', 'wp-payment-form'),
                'tooltip' => __('When enabled, Stripe will not generate a prorated charge if a fixed-term subscription (e.g. "12-week plan") cancels mid-billing-cycle.', 'wp-payment-form'),
            ),
            // Shown for API keys and Connect alike: the broker's webhook does not cover every listener event.
            'webhook_desc' => array(
                'value' => "<h3>Stripe Webhook (For Subscription Payments and Place a hold on a payment) </h3> <p>In order for Stripe to function completely for subscription/recurring payments/Place a hold on a payment, you must configure your Stripe webhooks. Visit your <a href='https://dashboard.stripe.com/account/webhooks' target='_blank' rel='noopener'>account dashboard</a> to configure them. Please add a webhook endpoint for the URL below. </p><h4>Webhook URL: </h4><code> ". StripeListener::webhookUrl() . "</code> <p>See <a href='https://paymattic.com/docs/how-to-configure-stripe-payment-gateway-in-wordpress-with-paymattic/' target='_blank' rel='noopener'>our documentation</a> for more information.</p> <div><b>Please enable the following Webhook events for this URL:</b> <ul> <li><code>charge.succeeded</code></li> <li><code>charge.captured</code></li><li><code>invoice.payment_succeeded</code></li> <li><code>invoice.payment_failed</code></li> <li><code>charge.refunded</code></li> <li><code>customer.subscription.deleted</code></li> <li><code>checkout.session.completed</code></li> <li><code>checkout.session.async_payment_succeeded</code></li> <li><code>checkout.session.async_payment_failed</code></li> <li><code>payment_intent.succeeded</code></li> <li><code>charge.failed</code></li> </ul> </div>",
                'label' => __('Webhook URL', 'wp-payment-form'),
                'type' => 'html_attr'
            ),
            'is_pro_item' => array(
                'value' => 'no',
                'label' => __('PayPal', 'wp-payment-form'),
            ),
        );



        return $this->mapper($defaults, $settings);
    }

    public function mapper($defaults, $settings = [], $get = true) 
    {
        foreach ($defaults as $key => $value) {
            if($get) {
                if (isset($settings[$key])) {
                    $defaults[$key]['value'] = $settings[$key];
                }
            } else {
                if (isset($settings['settings'][$key])) {
                    $defaults[$key] = $settings['settings'][$key]['value'];
                }
            }
        }
        return $defaults;
    }
    
    public function getPubKey($formId = false)
    {
        if ($formId && defined('WPPAYFORMHASPRO')) {
            $formPaymentSettings = (new PaymentsHelper())->getPaymentSettings($formId, 'admin');
            if (Arr::get($formPaymentSettings, 'stripe_account_type') == 'custom') {
                if ( $this->getMode($formId) == 'test') {
                    return Arr::get($formPaymentSettings, 'stripe_custom_config.test_publishable_key');
                }
                return Arr::get($formPaymentSettings, 'stripe_custom_config.publishable_key');
            }
        }

        $paymentSettings = $this->getStripeSettings();
        if ($paymentSettings['payment_mode'] == 'live') {
            if ($this->isStripeKeysDefined()) {
                return WP_PAY_FORM_STRIPE_PUB_KEY;
            } else {
                return $paymentSettings['live_pub_key'];
            }
        }
        return $paymentSettings['test_pub_key'];
    }

    /**
     * @param int|false   $formId
     * @param string|null $mode 'live' or 'test' to pick that mode's key; null follows the configured mode.
     */
    public function getSecretKey($formId = false, $mode = null)
    {
        if ($mode !== null) {
            $mode = $mode === 'live' ? 'live' : 'test';
        }

        if ($formId && defined('WPPAYFORMHASPRO')) {
            $formPaymentSettings = (new PaymentsHelper())->getPaymentSettings($formId, 'admin');
            if (Arr::get($formPaymentSettings, 'stripe_account_type') == 'custom') {
                if (($mode ?: $this->getMode($formId)) == 'test') {
                    return Arr::get($formPaymentSettings, 'stripe_custom_config.test_secret_key');
                }
                return Arr::get($formPaymentSettings, 'stripe_custom_config.secret_key');
            }
        }

        $paymentSettings = $this->getStripeSettings();

        if (($mode ?: $paymentSettings['payment_mode']) == 'live') {
            if ($this->isStripeKeysDefined()) {
                return WP_PAY_FORM_STRIPE_SECRET_KEY;
            } else {
                return $paymentSettings['live_secret_key'];
            }
        }
        return $paymentSettings['test_secret_key'];
    }

    public function isStripeKeysDefined()
    {
        return defined('WP_PAY_FORM_STRIPE_SECRET_KEY') && defined('WP_PAY_FORM_STRIPE_PUB_KEY');
    }

    public function getStripePaymentMethodByElement($paymentMethodElement)
    {
        $method = Arr::get($paymentMethodElement, 'stripe_card_element.options.checkout_display_style.style');
        if (!$method) {
            $method = Arr::get($paymentMethodElement, 'choose_payment_method.options.method_settings.payment_settings.stripe.checkout_display_style.style');
        }
        if ($method == 'embedded_form' || $method == 'embeded_form') {
            return 'stripe_inline';
        }
        return 'stripe_hosted';
    }
}
