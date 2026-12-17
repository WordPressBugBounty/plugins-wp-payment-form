<?php

namespace WPPayForm\App\Hooks\Handlers;

use WPPayForm\App\Models\Form;
use WPPayForm\App\Models\Meta;
use WPPayForm\App\Models\OrderItem;
use WPPayForm\App\Models\Submission;
use WPPayForm\App\Models\SubmissionActivity;
use WPPayForm\App\Models\Subscription;
use WPPayForm\App\Models\Transaction;
use WPPayForm\App\Modules\PaymentMethods\Stripe\Stripe;
use WPPayForm\App\Services\Browser;
use WPPayForm\App\Services\GeneralSettings;
use WPPayForm\App\Services\PlaceholderParser;
use WPPayForm\App\Services\SwitcherCurrency;
use WPPayForm\App\Services\ConfirmationHelper;
use WPPayForm\App\Services\Turnstile\Turnstile;
use WPPayForm\Framework\Support\Arr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Form Submission Handler
 *
 * @since 1.0.0
 */

class SubmissionHandler
{
    private $customerName = '';
    private $customerEmail = '';
    private $selectedPaymentMethod = '';
    private $appliedCoupons = array();
    private $formID = null;
    private $validCoupons = null;
    private $chargeCurrency = '';

    public function handleSubmission()
    {
        if (!isset($_REQUEST['form_data'])) {
            return;
        }

        if (!isset($_REQUEST['wpf_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['wpf_nonce'])), 'wpf_form_submission')) {
            wp_send_json_error(array(
                'message' => __('Security verification failed. Please refresh and try again.', 'wp-payment-form'),
            ), 403);
        }

        parse_str(wp_unslash($_REQUEST['form_data']), $form_data); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized per type in sanitizeFormData()
        // Now Validate the form please
        $formId = 0;
        if(isset($_REQUEST['form_id'])){
            $formId = absint(sanitize_text_field(wp_unslash($_REQUEST['form_id'])));
        }
        if (!$formId) {
            wp_send_json_error(array(
                'message' => __('Form ID is required.', 'wp-payment-form'),
            ), 400);
            exit;
        }
        $this->formID = $formId;

        do_action('wppayform/form_submission_activity_start', $formId);

        $form = Form::getForm($formId);

        if (!$form) {
            wp_send_json_error(array(
                'message' => __('Invalid request. Please try again', 'wp-payment-form'),
            ), 423);
        }
        $formattedElements = Form::getFormattedElements($formId);

        $numericCalculation = [];
        $submittedNumericCalculation = apply_filters('wppayform/dynamic_payment_calculation', '', $numericCalculation, $formattedElements, $form_data);
        $this->validate($form_data, $formattedElements, $form);

        $paymentMethod = apply_filters('wppayform/choose_payment_method_for_submission', '', $formattedElements['payment_method_element'], $formId, $form_data);

        $this->selectedPaymentMethod = $paymentMethod;

        $currencySetting = Form::getCurrencySettings($formId);
        $currency = sanitize_text_field($currencySetting['currency']);

        // Fixed prices are never converted by rate, so the switcher only applies
        // to donation amounts (converted on the client).
        $postedCurrency = strtoupper(sanitize_text_field(Arr::get($form_data, 'currency_switcher', '')));
        if (isset($form_data['donation_item']) && $postedCurrency !== '') {
            if (in_array($postedCurrency, SwitcherCurrency::getAvailableCodes($formattedElements), true)) {
                $currency = apply_filters('wppayform/currency_switch', $postedCurrency);
            } elseif (SwitcherCurrency::wasRendered($formId, Arr::get($form_data, SwitcherCurrency::RENDER_FIELD, ''), $postedCurrency)) {
                // The customer saw this choice, but the admin has since removed
                // or disabled it. Don't charge the converted amount in another currency.
                wp_send_json_error(array(
                    'message' => __('The selected currency is no longer available. Please reload the page and try again.', 'wp-payment-form'),
                ), 423);
                exit;
            }
            // Otherwise the form never offered it: keep the form currency.
        }
        // The donation minimum is checked against the currency actually charged.
        $this->chargeCurrency = $currency;

        // Extract Payment Items Here
        $paymentItems = array();
        $subscriptionItems = array();

        foreach ($formattedElements['payment'] as $paymentId => $payment) {
            $quantity = $this->getItemQuantity($formattedElements['item_quantity'], $paymentId, $form_data, $payment);
            if ($quantity == 0) {
                continue;
            }
            if ($payment['type'] == 'recurring_payment_item') {
                $subscription = $this->getSubscriptionLine($payment, $paymentId, $quantity, $form_data, $formId);
                if (!empty($subscription['type']) && $subscription['type'] == 'single') {
                    // We converted this as one time payment
                    $paymentItems[] = $subscription;
                } else if ($subscription) {
                    array_push($subscriptionItems, ...$subscription);
                }
            } elseif ($payment['type'] == 'coupon' && isset($form_data['__wpf_all_applied_coupons'])) {
                $this->appliedCoupons = json_decode($form_data['__wpf_all_applied_coupons']);
            } elseif ($payment['type'] == 'donation_item') {
                if (isset($form_data['donation_is_recurring']) && $form_data['donation_is_recurring'] == 'on') {
                    $subscription = $this->getSubDonationLine($payment, $paymentId, $quantity, $form_data, $formId);
                    if ($subscription) {
                        array_push($subscriptionItems, ...$subscription);
                    }
                } else {
                    $lineItems = $this->getPaymentLine($payment, $paymentId, $quantity, $form_data);
                    if ($lineItems) {
                        array_push($paymentItems, ...$lineItems);
                    }
                }
            } else {
                $lineItems = $this->getPaymentLine($payment, $paymentId, $quantity, $form_data);

                if ($lineItems) {
                    array_push($paymentItems, ...$lineItems);
                }
            }
        }

        $subscriptionItems = apply_filters('wppayform/submitted_subscription_items', $subscriptionItems, $formattedElements, $form_data);

        $discountBaseItems = apply_filters('wppayform/submitted_payment_items', $paymentItems, $formattedElements, $form_data, 0, $subscriptionItems);
        $serverCalculatedTotal = 0;
        foreach ($discountBaseItems as $paymentItem) {
            // Skip recurring_tax marker rows — subscriptions are summed explicitly below.
            if (Arr::get($paymentItem, 'recurring_tax') === 'yes') {
                continue;
            }
            if (Arr::get($paymentItem, 'type') === 'tax_line') {
                continue;
            }
            // Exclude fee recovery from discount base — coupons apply to the donation, not the fee.
            if (Arr::get($paymentItem, 'parent_holder') === 'fee_recovery_item') {
                continue;
            }
            if (isset($paymentItem['line_total'])) {
                $serverCalculatedTotal += $paymentItem['line_total'];
            }
        }
        foreach ($subscriptionItems as $subscriptionItem) {
            $recurringAmount = intval(Arr::get($subscriptionItem, 'recurring_amount', 0));
            $initialAmount   = intval(Arr::get($subscriptionItem, 'initial_amount', 0));
            $subQuantity     = intval(Arr::get($subscriptionItem, 'quantity', 1)) ?: 1;
            $serverCalculatedTotal += ($recurringAmount * $subQuantity) + $initialAmount;
        }

        $discountPercent = 0;
        if (!empty($this->appliedCoupons) && $serverCalculatedTotal > 0) {
            $amountToPay = $serverCalculatedTotal;
            $couponModel = new \WPPayFormPro\Classes\Coupons\CouponModel();
            $coupons = $couponModel->getCouponsByCodes($this->appliedCoupons, true);
            $validCouponItems = $couponModel->getValidCoupons($coupons, $this->formID, $amountToPay);
            $this->validCoupons = (new \WPPayFormPro\Classes\Coupons\CouponController())->getTotalLine($validCouponItems, $amountToPay);
            $discountPercent = ($this->validCoupons['totalDiscounts'] * 100) / $amountToPay;
        }
        $paymentItems = apply_filters('wppayform/submitted_payment_items', $paymentItems, $formattedElements, $form_data, $discountPercent, $subscriptionItems);
        /*
         * providing filter hook for payment method to push some payment data
         *  from $subscriptionItems
         * Some PaymentGateway like stripe may add signup fee as one time fee
         */
        if ($subscriptionItems) {
            $paymentItems = apply_filters('wppayform/submitted_payment_items_' . $paymentMethod, $paymentItems, $formattedElements, $form_data, $subscriptionItems);
        }

        // Extract Input Items Here
        $inputItems = array();

        foreach ($formattedElements['input'] as $inputName => $inputElement) {
            $value = Arr::get($form_data, $inputName);
            $inputItems[$inputName] = apply_filters('wppayform/submitted_value_' . $inputElement['type'], $this->sanitizeFormData($value, $inputElement['type']), $inputElement, $form_data);
            if($inputElement['type'] == 'customer_full_name' && !$this->customerName){
                $this->customerName = $inputItems[$inputName];
            }
        }

        // Calculate Payment Total Now
        $paymentTotal = 0;
        $taxTotal = 0;
        $recurringTaxTotal = [];
        if ($paymentItems) {
            foreach ($paymentItems as $paymentItem) {
                if ($paymentItem['type'] == 'tax_line' && (empty($paymentItem['recurring_tax']) || $paymentItem['recurring_tax'] !== 'yes')) {
                    $taxTotal += $paymentItem['line_total'];
                }

                $parentHolder = Arr::get($paymentItem, 'parent_holder', '');
                $recurringParent = preg_replace('/(_\d+)$/', '', $parentHolder);

                if ($paymentItem['type'] == 'tax_line' && $recurringParent === 'recurring_payment_item') {  
                    // Initialize the array key if it doesn't exist
                    if (!isset($recurringTaxTotal[$parentHolder])) {
                        $recurringTaxTotal[$parentHolder] = 0;
                    }
                    $recurringTaxTotal[$parentHolder] += $paymentItem['line_total'];  
                }  

                if (isset($paymentItem['recurring_tax']) && $paymentItem['recurring_tax'] == 'yes') {
                    continue;
                }
                $paymentTotal += $paymentItem['line_total'];
            }
        }

        if ($paymentTotal) {
            $this->paymentValidate($paymentTotal, $formId);
        }

        $currentUserId = get_current_user_id();
        if ((!$this->customerName || !$this->customerEmail) && $currentUserId) {
            $currentUser = get_user_by('ID', $currentUserId);
            if ($currentUser) {
                if (!$this->customerName) {
                    $this->customerName = $currentUser->display_name;
                }
                if (!$this->customerEmail) {
                    // WordPress stores "jane&team@" as "jane&amp;team@"; keep
                    // the plain address, as an email field would submit it.
                    $this->customerEmail = wp_specialchars_decode($currentUser->user_email, ENT_QUOTES);
                }
            }
        }
        // If 100% discount then we will not process payment method and set payment method to offline
        $hasRecurring = false;
        if ($subscriptionItems) {
            foreach ($subscriptionItems as $subscriptionItem) {
                $this->enforceStripeForTrialWithSignupFee($subscriptionItem, $paymentMethod);
                $subscriptionItem['recurring_amount'] = intval($subscriptionItem['recurring_amount']);
                if ($subscriptionItem['recurring_amount'] > 0) {
                    $hasRecurring = true;
                    break;
                }
            }
        }
        $subscriptionValue = 0;
        if ($subscriptionItems) {
            foreach ($subscriptionItems as $subscriptionItem) {
                $subscriptionItem['recurring_amount'] = intval($subscriptionItem['recurring_amount']);
                $subscriptionValue += $subscriptionItem['recurring_amount'];
            }
        }
        if ($discountPercent == 100 || ($paymentTotal <= 0 && $paymentMethod != 'offline' && !$hasRecurring) ||
            ($paymentMethod != 'offline' && $hasRecurring && $subscriptionValue <= 0)
        ) {
            $paymentMethod = 'offline';
        }

        if ($formattedElements['payment_method_element'] && !$paymentMethod && $paymentTotal) {
            wp_send_json_error(array(
                'message' => __('Validation failed, because selected payment method could not be found', 'wp-payment-form'),
            ), 423);
            exit;
        }

        if ($formattedElements['payment_method_element'] && $paymentMethod == 'stripe' && ($paymentTotal || $subscriptionItems)) {
            // do verification for stripe stripe_inline
            // We have to see if __stripe_payment_method_id has value or not
            $stripe = new Stripe();
            $methodStyle = $stripe->getStripePaymentMethodByElement($formattedElements['payment_method_element']);
            if ($methodStyle == 'stripe_inline') {
                if (empty($form_data['__stripe_payment_method_id'])) {
                    wp_send_json_error(array(
                        'message' => __('Validation failed, Please fill up card details', 'wp-payment-form'),
                    ), 423);
                    exit;
                }
            }
        }

        $inputItems = apply_filters('wppayform/submission_data_formatted', $inputItems, $form_data, $formId);
        $submission = array(
            'form_id'             => (int) $formId,
            'user_id'             => $currentUserId,
            'customer_name'       => sanitize_text_field($this->customerName),
            'customer_email'      => sanitize_text_field($this->customerEmail),
            'form_data_raw'       => maybe_serialize($form_data),
            'form_data_formatted' => maybe_serialize($inputItems),
            'currency'            => $currency,
            'payment_method'      => sanitize_text_field($paymentMethod),
            'payment_status'      => 'pending',
            'submission_hash'     => sanitize_text_field($this->getHash()),
            'payment_total'       => $paymentTotal,
            'status'              => 'new',
            'created_at'          => current_time('mysql'),
            'updated_at'          => current_time('mysql'),
        );

        $browser = new Browser();
        $ipLoggingStatus = GeneralSettings::ipLoggingStatus(true);
        if ($ipLoggingStatus != 'no') {
            $submission['ip_address'] = $browser->getIp();
        }

        $submission['browser'] = sanitize_text_field($browser->getBrowser());
        $submission['device'] = sanitize_text_field($browser->getPlatform());

        $submission = apply_filters('wppayform/create_submission_data', $submission, $formId, $form_data);

        do_action('wppayform/wpf_before_submission_data_insert_' . $paymentMethod, $submission, $form_data, $paymentItems, $subscriptionItems);
        do_action('wppayform/wpf_before_submission_data_insert', $submission, $form_data, $paymentItems, $subscriptionItems);
        do_action('wppayform/wpf_honeypot_security', $form_data, $formId);

        // Insert Submission
        $submissionModel = new Submission();

        $submissionId = $submissionModel->createSubmission($submission)->id;

        do_action('wppayform/after_submission_data_insert', $submissionId, $formId, $form_data, $formattedElements);

        /*
         * Dear Payment method developers,
         * Please don't use this hook to process the payment
         * The order items is not processed yet!
         */
        do_action('wppayform/after_submission_data_insert_' . $paymentMethod, $submissionId, $formId, $formattedElements['payment_method_element']);

        $submission = $submissionModel->getSubmission($submissionId);
        //populating order items to submission only for 'after submission' email notification
        $submission->order_items = $paymentItems;

        if ($paymentItems || $subscriptionItems) {
            // Insert Payment Items
            $itemModel = new OrderItem();
            if ($paymentItems) {
                foreach ($paymentItems as $payItem) {

                    if (isset($payItem['recurring_tax']) && $payItem['recurring_tax'] == 'yes') {
                        continue;
                    }
                    if (Arr::get($payItem, 'item_meta')) {
                        $payItem['item_meta'] = maybe_serialize($payItem['item_meta']);
                    }
                    $payItem['submission_id'] = $submissionId;
                    $payItem['form_id'] = $formId;
                    $itemModel->createOrder($payItem);
                }
            }

            // insert subscription items
            $subsTotal = 0;
            $subscription = new Subscription();
            foreach ($subscriptionItems as $subscriptionItem) {
                $quantity = isset($subscriptionItem['quantity']) ? $subscriptionItem['quantity'] : 1;
                $elementId = $subscriptionItem['element_id'];
                $itemRecurringTax = Arr::get($recurringTaxTotal, $elementId, 0);
                // Store recurring tax in its own column so display can show pre-tax price separately
                if ($itemRecurringTax && empty($subscriptionItem['recurring_tax'])) {
                    $subscriptionItem['recurring_tax'] = $itemRecurringTax;
                }
                // Keep recurring_amount tax-inclusive so Stripe plan creation charges the correct amount
                $subscriptionItem['recurring_amount'] = $subscriptionItem['recurring_amount'] + $itemRecurringTax;
                $linePrice = $subscriptionItem['recurring_amount'] * $quantity;
                $subsTotal += intval($linePrice);

                $subscriptionItem['submission_id'] = $submissionId;
                $subscription->createSubscription($subscriptionItem);
            }

            $hasSubscriptions = (bool) $subscriptionItems;
            $transactionId = false;
            $totalPayable = $paymentTotal + $subsTotal;
            if (isset($this->validCoupons)) {
                foreach ($this->validCoupons['discounts'] as $item) {
                    $item['submission_id'] = intval($submissionId);
                    $item['form_id'] = $formId;
                    $itemModel->create($item);
                }
                
                $feeRecoveryTotal = 0;
                foreach ($paymentItems as $paymentItem) {
                    if (Arr::get($paymentItem, 'parent_holder') === 'fee_recovery_item') {
                        $feeRecoveryTotal += absint(Arr::get($paymentItem, 'line_total', 0));
                    }
                }
                $newTotal = ($paymentTotal - $taxTotal - $feeRecoveryTotal);
                $newDiscount = ($newTotal * $discountPercent) / 100;
                $paymentTotal = $newTotal - $newDiscount + $taxTotal + $feeRecoveryTotal;
            }
            do_action('wppayform/after_form_submission_complete', $submission, $formId);
            if ($paymentItems) {
                // Insert Transaction Item Now
                $transaction = array(
                    'form_id'        => $formId,
                    'user_id'        => $currentUserId,
                    'submission_id'  => $submissionId,
                    'charge_id'      => '',
                    'payment_method' => $paymentMethod,
                    'payment_total'  => $paymentTotal,
                    'currency'       => $currency,
                    'status'         => 'pending',
                    'created_at'     => current_time('mysql'),
                    'updated_at'     => current_time('mysql'),
                );

                $transaction = apply_filters('wppayform/submission_transaction_data', $transaction, $formId, $form_data);
                $transactionModel = new Transaction();
                $transactionId = $transactionModel->createTransaction($transaction)->id;
                do_action('wppayform/after_transaction_data_insert', $transactionId, $transaction);
                do_action('wppayform/maybe_add_coupon_meta', $submission, $submissionId, $form_data);
            }
            SubmissionActivity::createActivity(array(
                'form_id'       => $form->ID,
                'submission_id' => $submissionId,
                'type'          => 'activity',
                'created_by'    => 'Paymattic BOT',
                'content'       => 'After payment actions processed.',
            ));

            if ($paymentMethod) {
                if (apply_filters('wppayform/validate_gateway_api_' . $paymentMethod, false, $form) === false && $paymentMethod != 'offline') {
                    wp_send_json_error(array(
                        'message' => __('Payment processing is currently unavailable. Please try again later.', 'wp-payment-form'),
                    ), 423);
                }
                if (100 <= $discountPercent) {
                    // Deprecated alias — fires callbacks registered on the old unprefixed hook.
                    // Internal handler is NOT registered here; it runs via the namespaced hook below.
                    do_action_deprecated(
                        'payment_handle_after_hundred_percent_discount',
                        array($transactionId, $submissionId, $hasSubscriptions, $formId),
                        '4.6.25',
                        'wppayform/payment_handle_after_hundred_percent_discount',
                        __('Use the wppayform/payment_handle_after_hundred_percent_discount action instead.', 'wp-payment-form')
                    );
                    do_action('wppayform/payment_handle_after_hundred_percent_discount', $transactionId, $submissionId, $hasSubscriptions, $formId);
                } else {
                    do_action('wppayform/form_submission_make_payment_' . $paymentMethod, $transactionId, $submissionId, $form_data, $form, $hasSubscriptions, $totalPayable, $paymentItems);
                }
            }
        } else {
            do_action('wppayform/after_form_submission_complete', $submission, $formId);
        }

        $this->sendSubmissionConfirmation($submission, $formId);
    }

    private function sanitizeFormData($value, $type)
    {
        if (!$value) {
            return $value;
        }

        $fieldOptionsMap = [
            'customer_email' => 'sanitize_email',
            'customer_name'  => 'sanitize_text_field',
            'textarea'       => 'sanitize_textarea_field',
            'phone'          => 'sanitize_text_field',
            'password'       => 'sanitize_text_field',
            'text'           => 'sanitize_text_field',
            'select'         => 'sanitize_text_field',
            'radio'          => 'sanitize_text_field',
            'checkbox'       => 'sanitize_text_field',
            'date'           => 'sanitize_text_field',
            'hidden_input'   => 'sanitize_text_field',
        ];

        $fieldOptionsKeys = array_keys($fieldOptionsMap);
        if (in_array($type, $fieldOptionsKeys)) {
            if (is_array($value)) {
                return map_deep($value, 'sanitize_text_field');
            }
            return call_user_func($fieldOptionsMap[$type], $value);
        }

        if (is_array($value)) {
            return map_deep($value, 'wp_kses_post');
        }

        return wp_kses_post($value);
    }

    private function getSubDonationLine($payment, $paymentId, $quantity, $form_data, $formId)
    {
        if (!defined('WPPAYFORMHASPRO')) {
            return [];
        }
        $pricings = Arr::get($payment, 'options.pricing_details');

        if ($payment['type'] != 'donation_item' || $pricings['allow_recurring'] !== 'yes') {
            return array();
        }
        $label = Arr::get($payment, 'label');
        $amountTotal = Arr::get($form_data, $paymentId . '_custom');

        if (Arr::get($pricings, 'allow_custom_amount') !== 'yes') {
            $predefinedPrices = Arr::get($pricings, 'multiple_pricing', []);
            $allowedCents = array_map(function ($price) {
                return wpPayFormConverToCents(floatval($price['value']));
            }, $predefinedPrices);
            if (!in_array(wpPayFormConverToCents(floatval($amountTotal)), $allowedCents, true)) {
                wp_send_json_error(array(
                    'message' => __('Invalid donation amount.', 'wp-payment-form'),
                ), 423);
            }
        }
        $this->enforceDonationMinimum($pricings, $amountTotal, Arr::get($form_data, $paymentId));

        $subscription = array(
            'element_id'       => $paymentId,
            'item_name'        => $label,
            'form_id'          => $formId,
            'plan_name'        =>  $label,
            'billing_interval' => Arr::get($form_data, 'donation_recurring_interval', 'year'),
            'trial_days'       => 0,
            'recurring_amount' => wpPayFormConverToCents($amountTotal),
            'bill_times'       => Arr::get($pricings, 'bill_time_max'),
            'initial_amount'   => 0,
            'status'           => 'pending',
            'original_plan'    => maybe_serialize($pricings),
            'created_at'       => current_time('mysql'),
            'updated_at'       => current_time('mysql'),
        );

        if ($quantity > 1) {
            $subscription['quantity'] = $quantity;
        }
        $allSubscriptions = [$subscription];
        return $allSubscriptions;
    }

    /**
     * Rejects a custom donation below the field's "Minimum custom amount".
     * A selected preset passes at its own price, so a preset below the minimum
     * still works. $choice is the posted radio value: a preset index or 'custom'.
     * When the donor switched currency, the minimum and presets are converted
     * with the cached rate the browser used.
     */
    private function enforceDonationMinimum($pricingDetails, $amount, $choice)
    {
        if (Arr::get($pricingDetails, 'allow_custom_amount') !== 'yes') {
            return;
        }

        $minCents = wpPayFormConverToCents(floatval(Arr::get($pricingDetails, 'min_custom_amount', 0)));
        if ($minCents <= 0) {
            return;
        }

        $rate = $this->getChargeCurrencyRate();
        if ($rate === null) {
            // Switched currency without a cached rate: the minimum can't be converted.
            wp_send_json_error(array(
                'message' => __('The selected currency is no longer available. Please reload the page and try again.', 'wp-payment-form'),
            ), 423);
        }
        $isConverted = $rate !== 1.0;
        $amountCents = wpPayFormConverToCents(floatval($amount));

        $presets = (array) Arr::get($pricingDetails, 'multiple_pricing', []);
        $choice = (string) $choice;
        if ($choice !== 'custom' && isset($presets[$choice])) {
            $presetCents = wpPayFormConverToCents(floatval(Arr::get($presets[$choice], 'value')));
            if (abs($amountCents - round($presetCents * $rate)) <= ($isConverted ? 1 : 0)) {
                return;
            }
        }

        // The browser floors converted amounts and the cached rate may refresh
        // between page load and submit, so converted amounts get some slack.
        $requiredCents = $isConverted ? $minCents * $rate * 0.95 : $minCents;
        if ($amountCents >= $requiredCents) {
            return;
        }

        // Show the minimum in the currency the donor is paying in.
        $currencySettings = Form::getCurrencyAndLocale($this->formID);
        $displayCents = $isConverted ? ceil($minCents * $rate) : $minCents;
        $chargeCurrency = strtoupper((string) $this->chargeCurrency);
        if ($chargeCurrency !== '' && $chargeCurrency !== strtoupper((string) Arr::get($currencySettings, 'currency', ''))) {
            $currencySettings['currency_sign'] = html_entity_decode(GeneralSettings::getCurrencySymbol($chargeCurrency), ENT_QUOTES, 'UTF-8');
        }

        wp_send_json_error(array(
            /* translators: %s: minimum donation amount, formatted with the currency sign */
            'message' => sprintf(__('Donation amount must be at least %s', 'wp-payment-form'), wpPayFormFormattedMoney($displayCents, $currencySettings)),
        ), 423);
    }

    /**
     * Rate from the form currency to the charged currency, read from the cache
     * the form page was rendered with. Never calls the rate API here.
     * Returns 1.0 when the currency was not switched, null when no rate is cached.
     */
    private function getChargeCurrencyRate()
    {
        $formCurrency = strtoupper((string) Arr::get(Form::getCurrencySettings($this->formID), 'currency', ''));
        $chargeCurrency = strtoupper((string) $this->chargeCurrency);
        if ($chargeCurrency === '' || $chargeCurrency === $formCurrency) {
            return 1.0;
        }

        $cached = (new Meta())->getCurrencyMeta('currency_convertion_from_' . $formCurrency);
        $rates = $cached ? wppayform_safeUnserialize($cached->meta_value) : [];
        $rate = floatval(Arr::get((array) $rates, $chargeCurrency . '.value', 0));

        return $rate > 0 ? $rate : null;
    }

    private function validate($form_data, $formattedElements, $form)
    {
        $errors = array();
        $formId = $form->ID;
        $customerName = '';
        $customerEmail = '';
        // Validate Normal Inputs
        foreach ($formattedElements['input'] as $elementId => $element) {
            // Skip hidden fields
            $error = false;
            $isConditional = Arr::get($element, 'options.conditional_logic_option.conditional_logic') !== 'no';
            if (!$isConditional || isset($form_data[$elementId])) {
                if (Arr::get($element, 'options.required') == 'yes' && empty($form_data[$elementId]) && !Arr::get($element, 'options.disable', false)) {
                    $error = $this->getErrorLabel($element, $formId);
                }
                $error = apply_filters('wppayform/validate_data_on_submission_' . $element['type'], $error, $elementId, $element, $form_data);
                if ($error) {
                    $errors[$elementId] = $error;
                }

                if ($element['type'] == 'customer_name' && !$customerName && isset($form_data[$elementId])) {
                    $customerName = $form_data[$elementId];
                } elseif ($element['type'] == 'customer_email' && !$customerEmail && isset($form_data[$elementId])) {
                    $customerEmail = $form_data[$elementId];
                }
            }
        }
        // Validate Payment Fields
        foreach ($formattedElements['payment'] as $elementId => $element) {
            $isConditional = Arr::get($element, 'options.conditional_logic_option.conditional_logic') !== 'no';
            if (!$isConditional || isset($form_data[$elementId])) {
                if (Arr::get($element, 'options.required') == 'yes' && !isset($form_data[$elementId]) && !Arr::get($element, 'options.disable', false)) {
                    $errors[$elementId] = $this->getErrorLabel($element, $formId);
                }
            }
        }
        // Validate Item Quantity Elements
        foreach ($formattedElements['item_quantity'] as $elementId => $element) {
            $error = '';
            if (isset($form_data[Arr::get($element, 'options.target_product')])) {
                if (Arr::get($element, 'options.required') == 'yes' && empty($form_data[$elementId]) && !Arr::get($element, 'options.disable', false)) {
                    $error = $this->getErrorLabel($element, $formId);
                }
            }

            $error = apply_filters('wppayform/validate_data_on_submission_' . $element['type'], $error, $elementId, $element, $form_data);
            if ($error) {
                $errors[$elementId] = $error;
            }
        }

        //Maybe validate unique email
        foreach ($formattedElements['input'] as $elementId => $element) {
            $error = '';
            if ($element['type'] == 'customer_email' && Arr::get($element, 'options.unique_email_validation') == 'yes') {
                $submissionModel = new Submission();
                $submission = $submissionModel->getSubmissionByEmail($customerEmail, $form_data['__wpf_form_id']);
               
                if (!empty($submission)) {
                    $error = Arr::get($element, 'options.unique_email_validation_message') ? Arr::get($element, 'options.unique_email_validation_message') : 'Email already exist.';
                }
            }

            if ($error) {
                $errors[$elementId] = $error;
            }

        }

        // Maybe validate recaptcha
        $formEvents = [];
        if (!$errors) {
            $recaptchaType = Form::recaptchaType($formId);
            if ($recaptchaType == 'v2_visible' || $recaptchaType == 'v3_invisible') {
                // let's validate recaptcha here
                $recaptchaSettings = GeneralSettings::getRecaptchaSettings();
                $ip_address = $this->getIp();
                $response = wp_remote_get(add_query_arg(array(
                    'secret'   => $recaptchaSettings['secret_key'],
                    'response' => isset($form_data['g-recaptcha-response']) ? $form_data['g-recaptcha-response'] : '',
                    'remoteip' => $ip_address,
                ), 'https://www.google.com/recaptcha/api/siteverify'));

                if (is_wp_error($response) || empty($response['body']) || !($json = json_decode($response['body'])) || !$json->success) {
                    $errors['g-recaptcha-response'] = __('reCAPTCHA validation failed. Please try again.', 'wp-payment-form');
                    $formEvents[] = 'refresh_recaptcha';
                }
            }
        }

        // Maybe handle turnstile
        if (!$errors) {
            $turnstile_status = Form::turnstileStatus($formId);
            if ($turnstile_status) {
                $turnstile_settings = GeneralSettings::getTurnstileSettings();
                $token = Arr::get($form_data, 'cf-turnstile-response');
                $isValid = Turnstile::validate($token, $turnstile_settings['secretKey']);
                if (!$isValid) {
                    $errors['cf-turnstile-response'] = __('Cloud flare turnstile validation failed. Please try again.', 'wp-payment-form');
                }
            }
        }

        $errors = apply_filters('wppayform/form_submission_validation_errors', $errors, $formId, $formattedElements);
        if ($errors) {
            wp_send_json_error(array(
                'message'     => __('Form Validation failed', 'wp-payment-form'),
                'errors'      => $errors,
                'form_events' => $formEvents,
            ), 423);
        }

        $this->customerName = $customerName;
        $this->customerEmail = $customerEmail;

        return;
    }

    private function paymentValidate($paymentTotal, $formId)
    {
        $errors = apply_filters('wppayform/form_submission_payment_validation_errors', array(), $paymentTotal, $formId);
        if (!empty($errors)) {
            wp_send_json_error(array(
                'message'     => __('Form Validation failed', 'wp-payment-form'),
                'errors'      => $errors,
                'form_events' => [],
            ), 423);
        }
    }

    private function getErrorLabel($element, $formId)
    {
        $label = Arr::get($element, 'options.label');
        if (!$label) {
            $label = Arr::get($element, 'options.placeholder');
            if (!$label) {
                $label = $element['id'];
            }
        }
        $label = $label . __(' is required', 'wp-payment-form');
        return apply_filters('wppayform/error_label_text', $label, $element, $formId);
    }

    private function getIp()
    {
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            return sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']));
        }
        return null;
    }

    private function getItemQuantity($quantityElements, $tragetItemId, $formData, $paymentElement = array())
    {
        $state = Arr::get($quantityElements, 'item_quantity.options.disable');

        if (!$quantityElements || $state) {
            return 1;
        }

        foreach ($quantityElements as $key => $element) {
            if (Arr::get($element, 'options.target_product') == $tragetItemId) {
                $rawValue = array_key_exists($key, $formData) ? $formData[$key] : null;
                if ($rawValue === '' || $rawValue === null || $rawValue === '0') {
                    $quantityRequired = Arr::get($element, 'options.required') === 'yes';
                    $paymentRequired  = Arr::get($paymentElement, 'options.required') === 'yes';
                    if ($quantityRequired || $paymentRequired) {
                        $itemLabel = Arr::get($paymentElement, 'options.label')
                            ?: Arr::get($element, 'options.label')
                            ?: __('this payment item', 'wp-payment-form');
                        wp_send_json_error(
                            ['message' => sprintf(
                                /* translators: %s: payment item label */
                                __('A valid positive quantity is required for "%s".', 'wp-payment-form'),
                                $itemLabel
                            )],
                            422
                        );
                        exit;
                    }
                    return 0;
                }
                $qty = filter_var($rawValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($qty === false) {
                    wp_send_json_error(['message' => __('Invalid quantity value.', 'wp-payment-form')], 422);
                    exit;
                }
                return absint($qty);
            }
        }
        return 1;
    }

    private function getSubscriptionLine($payment, $paymentId, $quantity, $formData, $formId)
    {
        if (!defined('WPPAYFORMHASPRO')) {
            return [];
        }

        if ($payment['type'] != 'recurring_payment_item') {
            return array();
        }
        if (!isset($formData[$paymentId]) || $formData[$paymentId] === '') {
            return array();
        }
        $label = Arr::get($payment, 'options.label');
        if (!$label) {
            $label = $paymentId;
        }

        $pricings = Arr::get($payment, 'options.recurring_payment_options.pricing_options');

        $paymentIndex = filter_var($formData[$paymentId], FILTER_VALIDATE_INT);

        if ($paymentIndex === false || !isset($pricings[$paymentIndex])) {
            wp_send_json_error(array(
                'message' => __('Invalid subscription plan selection.', 'wp-payment-form'),
            ), 422);
        }

        $plan = $pricings[$paymentIndex];
        if (Arr::get($plan, 'user_input') == 'yes') {
            $subscriptionAmount = filter_var(Arr::get($formData, $paymentId . '__' . $paymentIndex), FILTER_VALIDATE_FLOAT);
            if ($subscriptionAmount === false || $subscriptionAmount < 0) {
                wp_send_json_error(array(
                    'message' => __('Subscription amount must be a valid number', 'wp-payment-form'),
                ), 423);
            }
            $plan['subscription_amount'] = $subscriptionAmount;
        }

        if ($plan['bill_times'] == 1) {
            // We can convert this as one time payment
            // This plan should not have trial
            if ($plan['has_trial_days'] != 'yes') {
                $signupFee = 0;
                if ($plan['has_signup_fee'] == 'yes') {
                    $signupFee = wpPayFormConverToCents($plan['signup_fee']);
                }
                $onetimeTotal = $signupFee + wpPayFormConverToCents($plan['subscription_amount']);
                return [
                    'type'          => 'single',
                    'parent_holder' => $paymentId,
                    'item_name'     => $label,
                    'quantity'      => $quantity,
                    'item_price'    => $onetimeTotal,
                    'line_total'    => $quantity * $onetimeTotal,
                    'created_at'    => current_time('mysql'),
                    'updated_at'    => current_time('mysql'),
                ];
            }
        }

        $subscription = array(
            'element_id'       => $paymentId,
            'item_name'        => $label,
            'form_id'          => $formId,
            'plan_name'        => $plan['name'],
            'billing_interval' => $plan['billing_interval'],
            'trial_days'       => 0,
            'recurring_amount' => wpPayFormConverToCents($plan['subscription_amount']),
            'bill_times'       => $plan['bill_times'],
            'initial_amount'   => 0,
            'status'           => 'pending',
            'original_plan'    => maybe_serialize($plan),
            'created_at'       => current_time('mysql'),
            'updated_at'       => current_time('mysql'),
        );

        if (Arr::get($plan, 'has_signup_fee') == 'yes' && Arr::get($plan, 'signup_fee')) {
            $subscription['initial_amount'] = wpPayFormConverToCents($plan['signup_fee']);
        }

        if (Arr::get($plan, 'has_trial_days') == 'yes' && Arr::get($plan, 'trial_days')) {
            $subscription['trial_days'] = $plan['trial_days'];
            $dateTime = current_datetime();
            $localtime = $dateTime->getTimestamp() + $dateTime->getOffset();
            $expirationDate = gmdate('Y-m-d H:i:s', $localtime + absint($plan['trial_days']) * 86400);
            $subscription['expiration_at'] = $expirationDate;
        }

        if ($quantity > 1) {
            $subscription['quantity'] = $quantity;
        }

        $allSubscriptions = [$subscription];

        return $allSubscriptions;
    }

    private function getPaymentLine($payment, $paymentId, $quantity, $formData)
    {
        if (!isset($formData[$paymentId])) {
            return array();
        }

        $label = Arr::get($payment, 'options.label');
        if (!$label) {
            $label = $paymentId;
        }
        $payItem = array(
            'type'          => 'single',
            'parent_holder' => $paymentId,
            'item_name'     => wp_strip_all_tags($label),
            'quantity'      => $quantity,
            'created_at'    => current_time('mysql'),
            'updated_at'    => current_time('mysql'),
        );

        if ($payment['type'] == 'payment_item') {
            $priceDetailes = Arr::get($payment, 'options.pricing_details');
            $payType = Arr::get($priceDetailes, 'one_time_type');
            if ($payType == 'choose_single') {
                $pricings = $priceDetailes['multiple_pricing'];
                $submittedIndex = filter_var($formData[$paymentId], FILTER_VALIDATE_INT);
                if ($submittedIndex === false || !isset($pricings[$submittedIndex]) || !isset($pricings[$submittedIndex]['value'])) {
                    wp_send_json_error(array(
                        'message' => __('Invalid payment item selection.', 'wp-payment-form'),
                    ), 422);
                }
                $price = $pricings[$submittedIndex];
                $priceLabel = !empty($price['label']) ? $price['label'] : $payment['label'];
                $payItem['item_name'] = wp_strip_all_tags($priceLabel);
                $payItem['item_price'] = wpPayFormConverToCents($price['value']);
                $payItem['line_total'] = $payItem['item_price'] * $quantity;
            } elseif ($payType == 'choose_multiple') {
                $selctedItems = $formData[$paymentId];
                $pricings = $priceDetailes['multiple_pricing'];
                $payItems = array();
                foreach ($selctedItems as $itemIndex => $selctedItem) {
                    $intIndex = (int) $itemIndex;
                    if (!isset($pricings[$intIndex]) || !isset($pricings[$intIndex]['value'])) {
                        wp_send_json_error(array(
                            'message' => __('Invalid payment item selection.', 'wp-payment-form'),
                        ), 422);
                    }
                    $itemClone = $payItem;
                    $itemClone['item_name'] = wp_strip_all_tags($pricings[$intIndex]['label']);
                    $itemClone['item_price'] = wpPayFormConverToCents($pricings[$intIndex]['value']);
                    $itemClone['line_total'] = $itemClone['item_price'] * $quantity;
                    $payItems[] = $itemClone;
                }
                return $payItems;
            } else {
                $payItem['item_price'] = wpPayFormConverToCents(Arr::get($priceDetailes, 'payment_amount'));
                $payItem['line_total'] = $payItem['item_price'] * $quantity;
            }
        } elseif ($payment['type'] == 'custom_payment_input') {
            $rawInput = $formData[$paymentId];
            // A blank optional amount adds no line item; a blank required one is rejected.
            if (is_string($rawInput) && trim($rawInput) === '') {
                if (Arr::get($payment, 'options.required') === 'yes') {
                    wp_send_json_error(array(
                        'message' => __('Form Validation failed', 'wp-payment-form'),
                        'errors'  => array($paymentId => $this->getErrorLabel($payment, $this->formID)),
                    ), 423);
                }
                return array();
            }
            $validated = filter_var($rawInput, FILTER_VALIDATE_FLOAT);
            if ($validated === false) {
                wp_send_json_error(array(
                    'message' => __('Custom payment amount must be a valid number', 'wp-payment-form'),
                ), 423);
            }
            $rawValue = $validated;
            $minValue = floatval(Arr::get($payment, 'options.min_value', 0));
            if ($rawValue < 0) {
                wp_send_json_error(array(
                    'message' => __('Custom payment amount cannot be negative', 'wp-payment-form'),
                ), 423);
            }
            if ($minValue > 0 && $rawValue < $minValue) {
                wp_send_json_error(array(
                    /* translators: %s: minimum allowed payment amount */
                    'message' => sprintf(__('Custom amount must be at least %s', 'wp-payment-form'), $minValue),
                ), 423);
            }
            $payItem['item_price'] = wpPayFormConverToCents($rawValue);
            $payItem['line_total'] = $payItem['item_price'] * $quantity;
        } elseif ($payment['type'] == 'donation_item') {
            $validatedDonation = filter_var($formData[$paymentId . '_custom'], FILTER_VALIDATE_FLOAT);
            if ($validatedDonation === false) {
                wp_send_json_error(array(
                    'message' => __('Donation amount must be a valid number', 'wp-payment-form'),
                ), 423);
            }
            $rawValue = $validatedDonation;
            $pricingDetails = Arr::get($payment, 'options.pricing_details', []);

            if ($rawValue < 0) {
                wp_send_json_error(array(
                    'message' => __('Donation amount cannot be negative', 'wp-payment-form'),
                ), 423);
            }

            if (Arr::get($pricingDetails, 'allow_custom_amount') !== 'yes') {
                $predefinedPrices = Arr::get($pricingDetails, 'multiple_pricing', []);
                $allowedCents = array_map(function ($price) {
                    return wpPayFormConverToCents(floatval($price['value']));
                }, $predefinedPrices);
                if (!in_array(wpPayFormConverToCents($rawValue), $allowedCents, true)) {
                    wp_send_json_error(array(
                        'message' => __('Invalid donation amount.', 'wp-payment-form'),
                    ), 423);
                }
            }
            $this->enforceDonationMinimum($pricingDetails, $rawValue, Arr::get($formData, $paymentId));

            $payItem['item_price'] = wpPayFormConverToCents($rawValue);
            $payItem['line_total'] = $payItem['item_price'] * $quantity;
        } elseif($payment['type'] === 'dynamic_payment_item'){
            $rawValue = filter_var($formData[$paymentId], FILTER_VALIDATE_FLOAT);
            if ($rawValue === false) {
                wp_send_json_error(array(
                    'message' => __('Dynamic payment amount must be a valid number', 'wp-payment-form'),
                ), 423);
            }
            $itemPriceCents = wpPayFormConverToCents($rawValue);
            if ($itemPriceCents <= 0) {
                wp_send_json_error(array(
                    'message' => __('Dynamic payment amount must be greater than zero.', 'wp-payment-form'),
                ), 423);
            }
            $payItem['item_price'] = $itemPriceCents;
            $payItem['line_total'] = $itemPriceCents * $quantity;
        } else {
            return array();
        }

        return array($payItem);
    }

    private function getHash()
    {
        $localtime = current_time('timestamp');

        $prefix = 'wpf_' . $localtime;
        $uid = uniqid($prefix);
        // now let's make a unique number from 1 to 999
        $uid .= wp_rand(1, 999);
        $uid = str_replace(array("'", '/', '?', '#', '\\'), '', $uid);
        return $uid;
    }

    public function sendSubmissionConfirmation($submission, $formId)
    {
        $confirmation = ConfirmationHelper::getFormConfirmation($formId, $submission);

        wp_send_json_success(array(
            'message'       => __('Form is successfully submitted', 'wp-payment-form'),
            'submission_id' => $submission->id,
            'confirmation'  => $confirmation,
        ), 200);
    }
    public function handlePaymentAfterHundredDiscount($transactionId, $submissionId, $hasSubscriptions, $formId)
    {
        $transactionModel = new Transaction();
        $transaction = $transactionModel->getTransaction($transactionId);

        if ($transactionId) {
            $transactionModel->updateTransaction($transactionId, array(
                'payment_mode' => '',
                'status'       => 'paid',
            ));
            // Re-fetch so the hook receives the updated status (TRACE-HANDLER-009).
            $transaction = $transactionModel->getTransaction($transactionId);
        }

        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($transaction->submission_id);
        $submissionModel->updateSubmission($submissionId, array(
            'payment_mode'   => '',
            'payment_status' => 'paid',
        ));

        if ($hasSubscriptions) {
            $subscriptionModel = new Subscription();
            $subscriptionModel->updateSubscriptionBySubmissionId($submissionId, array(
                'status'                 => 'active',
                'vendor_subscriptipn_id' => $submissionId . '-100%discount',
            ));
        }

        do_action('wppayform/after_payment_status_change', $submissionId, 'paid');
        $updateData = [];
        $updateData['updated_at'] = current_time('Y-m-d H:i:s');
        do_action('wppayform/form_payment_success', $submission, $transaction, $transaction->form_id, $updateData);

        if ($transaction) {
            SubmissionActivity::createActivity(array(
                'form_id'       => $formId,
                'submission_id' => $submissionId,
                'type'          => 'info',
                'created_by'    => 'Paymattic Bot',
                'content'       => __('Payment success with 100% discount and the status updated Paid', 'wp-payment-form'),
            ));
        }

        if ($hasSubscriptions) {
            SubmissionActivity::createActivity(array(
                'form_id'       => $formId,
                'submission_id' => $submissionId,
                'type'          => 'info',
                'created_by'    => 'Paymattic Bot',
                'content'       => __('Subscription status updated to active with 100% discount', 'wp-payment-form'),
            ));
        }
    }

    private function enforceStripeForTrialWithSignupFee($subscriptionItem, $paymentMethod)
    {
        $originalPlan = wppayform_safeUnserialize(Arr::get($subscriptionItem, 'original_plan'));
        if (!is_array($originalPlan)) {
            return;
        }

        $hasSignupFee = (Arr::get($originalPlan, 'has_signup_fee') === 'yes');
        $signupFee = (float) Arr::get($originalPlan, 'signup_fee', 0);
        $hasTrialDays = (Arr::get($originalPlan, 'has_trial_days') === 'yes');
        $trialDays = (int) Arr::get($originalPlan, 'trial_days', 0);

        if (!$hasSignupFee || $signupFee <= 0 || !$hasTrialDays || $trialDays <= 0) {
            return;
        }

        if ($paymentMethod === 'stripe') {
            return;
        }

        wp_send_json_error(array(
            'message' => __('Signup fee and trial days together are only supported with Stripe payment method. Please select Stripe as your payment method or remove either signup fee or trial days.', 'wp-payment-form'),
            'error' => 'signup_fee_and_trial_days_not_supported',
        ), 423);
        exit;
    }
}
