<?php

namespace WPPayForm\App\Http\Controllers;

use WPPayForm\App\Models\Form;
use WPPayForm\App\Models\GlobalSettings;
use WPPayForm\App\Modules\PaymentMethods\Stripe\Stripe;
use WPPayForm\App\Modules\PaymentMethods\Stripe\Connect\ConnectConfig;
use WPPayForm\App\Modules\PaymentMethods\Offline\OfflineSettings;
use WPPayForm\App\Services\AccessControl;
use WPPayForm\App\Services\GeneralSettings;
use WPPayForm\App\Services\Turnstile\Turnstile;
use WPPayForm\Framework\Support\Arr;
use WPPayForm\App\Modules\Debug\Debug;
use WPPayForm\App\Modules\Notices\DashboardNotices;
use WPPayForm\App\Services\FormPlaceholders;

class GlobalSettingsController extends Controller
{
    public function roles(AccessControl $accessControl)
    {
        try {
            $roles = $accessControl->getAccessRoles();
            $dashboardRoles = $accessControl->getAccessRolesForDashboard();
            $selectedDashboardRoles = get_option('_wppayform_dashboard_permitted_roles', []);
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }

        return array('roles' => $roles, 'dashboardRoles' => $dashboardRoles, 'selectedDashboardRoles' => $selectedDashboardRoles);
    }

    public function setRoles()
    {
        try {
            return (new AccessControl())->setAccessRoles($this->request->all());
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }
    }
    public function getDefaultSubscriptionCancelEmailSettings()
    {
        $notifications = [
            'enable_cancel_subscription_email' => 'no',
            'customer_email_settings' => [
                'title' => 'Customer Email Settings',
                'email_to' => '',
                'reply_to' => 'admin@gmail.com',
                'email_subject' => '',
                'email_body' => '',
                'status' => 'active',
                'email_footer' => '',
                'globalShortCodes' => FormPlaceholders::getGlobalPlaceholders(),
            ],
            'admin_email_settings' => [
                'title' => 'Admin Email Settings',
                'email_to' => 'admin@gmail.com',
                'reply_to' => '',
                'email_subject' => '',
                'email_body' => '',
                'status' => 'active',
                'email_footer' => '',
                'globalShortCodes' => FormPlaceholders::getGlobalPlaceholders(),
            ],
        ];

        return $notifications;
    }
    // Customer dashboard user rule settings start
    // Api end point : get-paymattic-user-dashboard-data
    public function getPaymatticUserDashboardData()
    {
        $pages = (new Form())->getAllPages()->toArray();
        $activePage = get_option('_wppayform_user_dashboard_page', 'Paymattic Dashboard');
        $forceUserRedirect = get_option('_wppayform_paymattic_user_force_redirect', 'yes');

        $cancel_subscription_email_settings = get_option('_wppayform_global_cancel_subsription_email_settings', null);
        if ($cancel_subscription_email_settings == null) {
            $cancel_subscription_email_settings = $this->getDefaultSubscriptionCancelEmailSettings();
        } else {
            $cancel_subscription_email_settings = wp_parse_args($cancel_subscription_email_settings, $this->getDefaultSubscriptionCancelEmailSettings());
        }
        try {
            if (current_user_can('manage_options')) {
                $capability = get_option('_wppayform_enable_paymattic_user_dashboard', 'no');

                // Backfill keys added after this site last saved its permissions — the
                // settings UI renders only what is stored, so an unmerged option can never
                // expose a newly shipped capability.
                if (is_array($capability) && !empty($capability['paymatticUserPermissions'])) {
                    $defaultCaps = Arr::get($this->getPaymatticUserRoles(), 'paymatticUserPermissions.paymattic_user.capabilities', []);
                    foreach ($capability['paymatticUserPermissions'] as $roleKey => $role) {
                        $existing = isset($role['capabilities']) && is_array($role['capabilities']) ? $role['capabilities'] : [];
                        // Existing values win; only genuinely absent keys are added, off.
                        $capability['paymatticUserPermissions'][$roleKey]['capabilities'] = $existing + array_fill_keys(array_keys($defaultCaps), false);
                    }
                }

                $submissionStatusFilter = get_option('_wppayform_dashboard_submission_status_filter', 'all');
                if (!is_array($submissionStatusFilter)) {
                    $submissionStatusFilter = $submissionStatusFilter === 'all' ? 'all' : (array) $submissionStatusFilter;
                }
                return array(
                    'status' => $capability == 'no' ? false : true,
                    'data' => $capability,
                    'pages' => $pages,
                    'activePage' => $activePage,
                    'forceUserRedirect' => $forceUserRedirect,
                    'emailSettings' => $cancel_subscription_email_settings,
                    'submissionStatusFilter' => $submissionStatusFilter
                );
            } else {
                throw new \Exception(__('Sorry, You can not update permissions. Only administrators can update permissions', 'wp-payment-form'));
            }

        } catch (\Exception $e) {

            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);

        }
    }

    public function getPaymatticUserRoles()
    {

        $paymatticUserPermissions = [
            "paymattic_user" => array(
                "name" => "Paymattic User",
                "capabilities" => [
                    "read_entry" => true,
                    "read_subscription_entry" => false,
                    "can_sync_subscription_billings" => false,
                    "cancel_subscription" => false,
                    "update_subscription_card" => false,
                ]
            )
        ];

        return array(
            'paymatticUserPermissions' => $paymatticUserPermissions
        );
    }

    public function updatePaymatticUserPermission()
    {
        return $this->updateOrInsertPaymatticUserPermission($this->request->all());
    }

    public function addPaymatticCustomUser($paymatticUserPermissions)
    {
        global $wp_roles;
        if (!isset($wp_roles)) {
            $wp_roles = new \WP_Roles();
        }
        foreach ($paymatticUserPermissions as $key => $value) {
            $wp_roles->remove_role($key);$wp_roles->add_role($key, $value['name'], $value['capabilities']);
        }
    }
    //Api endpoint: enable-paymattic-user-dashboard
    public function enablePaymatticUserDashboard()
    {
        $this->createPaymatticUserDashboardPage();

        $paymatticUserRoles = $this->getPaymatticUserRoles();
        $message = __('Successfully enable customer/donor dashboard module', 'wp-payment-form');
        return $this->updateOrInsertPaymatticUserPermission($paymatticUserRoles, $message);
    }

    public function createPaymatticUserDashboardPage()
    {
        $options = get_option('wppayform_user_dashboard_page');
        if (false === $options || !array_key_exists('paymattic_dashboard_page', $options)) {
            $charge_confirmation = wp_insert_post(
                array(
                    'post_title' => __('Paymattic Dashboard', 'wp-payment-form'),
                    'post_content' => '[wppayform_dashboard]',
                    'post_status' => 'publish',
                    'post_author' => 1,
                    'post_type' => 'page',
                    'comment_status' => 'closed',
                )
            );
            $options['paymattic_dashboard_page'] = $charge_confirmation;
        }
        update_option('wppayform_user_dashboard_page', $options);
    }

    public function updateOrInsertPaymatticUserPermission($paymatticUserPermissions, $message = 'Paymattic User Permissions Updated Successfully')
    {
        try {
            $paymatticUserPermissions = $this->sanitizePaymatticUserPermissions($paymatticUserPermissions);
            if (current_user_can('manage_options')) {
                update_option('_wppayform_global_cancel_subsription_email_settings', Arr::get($paymatticUserPermissions, 'notifications', null), null);
                $this->addPaymatticCustomUser($paymatticUserPermissions['paymatticUserPermissions']);
                update_option('_wppayform_enable_paymattic_user_dashboard', $paymatticUserPermissions, 'no');
                update_option('_wppayform_user_dashboard_page', Arr::get($paymatticUserPermissions, 'activePage'));
                update_option('_wppayform_paymattic_user_force_redirect', Arr::get($paymatticUserPermissions, 'force_user_redirect', 'yes'));
                $submissionStatusFilter = Arr::get($paymatticUserPermissions, 'submission_status_filter', 'all');
                if (is_array($submissionStatusFilter)) {
                    $submissionStatusFilter = array_map('sanitize_text_field', $submissionStatusFilter);
                } else {
                    $submissionStatusFilter = $submissionStatusFilter === 'all' ? 'all' : array(sanitize_text_field($submissionStatusFilter));
                }
                update_option('_wppayform_dashboard_submission_status_filter', $submissionStatusFilter, 'no');

                return array(
                    'message' => $message
                );
            } else {
                throw new \Exception(__('Sorry, You can not update permissions. Only administrators can update permissions', 'wp-payment-form'));
            }

        } catch (\Exception $e) {

            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);

        }
    }

    public function sanitizePaymatticUserPermissions($data)
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                // Recursively sanitize nested arrays
                $data[$key] = $this->sanitizePaymatticUserPermissions($value);
            } elseif (is_string($value)) {
                // Detect type by key or pattern
                if ($key === 'email_to' || $key === 'reply_to') {
                    $data[$key] = sanitize_email($value);
                } elseif (strpos($key, 'url') !== false) {
                    $data[$key] = esc_url_raw($value);
                } elseif ($key === 'email_body' || $key === 'email_footer') {
                    // Contains HTML
                    $data[$key] = wp_kses_post($value);
                } elseif (preg_match('/^{wp:[a-z_]+}$/', $value)) {
                    // Placeholder / shortcode-like text
                    $data[$key] = sanitize_text_field($value);
                } else {
                    $data[$key] = sanitize_text_field($value);
                }
            } elseif (is_int($value)) {
                $data[$key] = absint($value);
            } elseif (is_bool($value)) {
                $data[$key] = (bool) $value;
            }
        }
        return $data;
    }
    // End of Customer dashboard user rule settings
    public function dashboardNotice(DashboardNotices $notices)
    {
        return array(
            'close' => $notices->updateNotices($this->request->args)
        );
    }

    public function getNoticeStatus(DashboardNotices $notices)
    {
        return array(
            'displayNotice' => $notices->getNoticesStatus()
        );
    }

    public function currencies()
    {
        return array(
            'currency_settings' => GeneralSettings::getGlobalCurrencySettings(),
            'currencies' => GeneralSettings::getCurrencies(),
            'locales' => GeneralSettings::getLocales(),
            'ip_logging_status' => GeneralSettings::ipLoggingStatus(),
            'honeypot_status' => GeneralSettings::honeypot_status(),
            'abandoned_time' => GeneralSettings::getAbandonedTime(),
            'business_name' => GeneralSettings::getBusinesssName(),
            'business_address' => GeneralSettings::getBusinessAddress(),
            'business_logo' => GeneralSettings::getBusinessLogo()
        );
    }


    public function saveCurrencies()
    {
        try {
            GlobalSettings::updateSettings($this->request->all());
        } catch (\Exception $e) {
            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }


        return array(
            'message' => __('Settings successfully updated', 'wp-payment-form')
        );
    }

    public function donorLeaderboardSettings()
    {
        $form_id = (int) intval(Arr::get($this->request->all(), 'form_id', 0));
        $option_key = 'wppayform_donation_leaderboard_settings';
        
        if ($form_id != 0) {
            $option_key = 'wppayform_donation_leaderboard_settings_' . $form_id;
        }

        $settings = get_option($option_key, array(
            'enable_donation_for' => 'all',
            'template_id' => 3,
            'enable_donation_for_specific' => [],
            'orderby' => 'grand_total',
        )
        );

        // If initial_raised_amount is not set or empty, set it to 0
        if (!isset($settings['initial_raised_amount']) || $settings['initial_raised_amount'] === '') {
            $settings['initial_raised_amount'] = 0;
        }

        return array(
            'settings' => $settings,
            'forms' => Form::getAllForms()
        );
    }

    public function sanitizeDonationLeaderboardSettings($settings)
    {
        foreach ($settings as $key => $setting) {
            if (is_array($setting)) {
                $settings[$key] = array_map('sanitize_text_field', $setting);
                continue;
            }
            if (gettype($setting) == 'boolean') {
                $settings[$key] = rest_sanitize_boolean($setting);
                continue;
            }
            $settings[$key] = sanitize_text_field($setting);
        }

        return $settings;
    }

    public function saveDonationLeaderboardSettings()
    {
        $donation_leaderboard_settings = $this->request->donation_leaderboard_settings;

        if (!is_array($donation_leaderboard_settings)) {
            return $this->sendError([
                'message' => __('Invalid leaderboard settings provided.', 'wp-payment-form')
            ], 422);
        }

        $donation_leaderboard_settings = $this->sanitizeDonationLeaderboardSettings($donation_leaderboard_settings);
        $option_key = 'wppayform_donation_leaderboard_settings';
        $form_id = Arr::get($donation_leaderboard_settings, 'form_id', 0);

        if ($form_id) {
            $form = Form::find($form_id);
            if (!$form) {
                return $this->sendError([
                    'message' => 'Invalid form id'
                ], 423);
            }

            $option_key = 'wppayform_donation_leaderboard_settings_' . $form_id;
        }

        update_option($option_key, $donation_leaderboard_settings, false);
        return array(
            'message' => 'Settings successfully updated'
        );
    }

    public function offlineSettings()
    {
        return (new OfflineSettings())->getPaymentSettings();
    }

    public function saveOfflineSettings()
    {
        return (new OfflineSettings())->savePaymentMethodSettings($this->request, 'offline');
    }

    public function stripe()
    {
        return (new Stripe())->getPaymentSettings();
    }

    public function saveStripe()
    {
        return (new Stripe())->savePaymentSettings($this->request->all());
    }

    public function stripeConnectInfo()
    {
        AccessControl::checkAndPresponseError('set_payment_settings', 'global');
        return ConnectConfig::getConnectConfig();
    }

    public function stripeDisconnect()
    {
        AccessControl::checkAndPresponseError('set_payment_settings', 'global');
        $mode = $this->request->get('mode') === 'live' ? 'live' : 'test';
        $result = ConnectConfig::disconnect($mode);

        if (is_wp_error($result)) {
            return $this->sendError([
                'message' => $result->get_error_message()
            ], 422);
        }

        return [
            'message' => __('Stripe account has been disconnected.', 'wp-payment-form')
        ];
    }

    public function stripeConnectPreflight()
    {
        AccessControl::checkAndPresponseError('set_payment_settings', 'global');
        $mode = $this->request->get('mode') === 'live' ? 'live' : 'test';
        return ConnectConfig::preflight($mode);
    }

    public function forms()
    {
        return array(
            'forms' => Form::getAllForms()
        );
    }

    public function getRecaptcha()
    {
        return array(
            'settings' => GeneralSettings::getRecaptchaSettings()
        );
    }

    public function saveRecaptcha()
    {
        $settings = $this->request->settings;

        if (!is_array($settings)) {
            return $this->sendError([
                'message' => __('Invalid settings provided.', 'wp-payment-form')
            ], 422);
        }

        $sanitizedSettings = [];
        foreach ($settings as $settingKey => $setting) {
            $sanitizedSettings[$settingKey] = sanitize_text_field($setting);
        }

        if ($sanitizedSettings['recaptcha_version'] != 'none') {
            if (empty($sanitizedSettings['site_key']) || empty($sanitizedSettings['secret_key'])) {
                wp_send_json_error([
                    'message' => 'Please provide site key and secret key for enable reCAPTCHA'
                ], 423);
            }
        }

        update_option('wppayform_recaptcha_settings', $sanitizedSettings);

        return array(
            'message' => 'Settings successfully updated'
        );
    }

    public function getTurnstile()
    {
        return array(
            'settings' => get_option('wppayform_turnstile_settings'),
            'status' => get_option('wppayform_turnstile_validation_status'),
        );
    }

    public function saveTurnstile()
    {
        $settings = $this->request->settings;

        if ($settings == 'clear-settings') {
            delete_option('wppayform_turnstile_settings');

            update_option('wppayform_turnstile_validation_status', false, 'no');

            wp_send_json_success([
                'message' => __('Your Turnstile settings are deleted.', 'wp-payment-form'),
                'status' => false
            ], 200);
        }

        if (!is_array($settings)) {
            return $this->sendError([
                'message' => __('Invalid settings provided.', 'wp-payment-form')
            ], 422);
        }

        $sanitizedSettings = [];

        foreach ($settings as $settingKey => $setting) {
            $sanitizedSettings[$settingKey] = sanitize_text_field($setting);
        }

        if (empty($sanitizedSettings['siteKey']) || empty($sanitizedSettings['secretKey'])) {
            wp_send_json_error([
                'message' => 'Please provide site key and secret key to enable turnstile security'
            ], 423);
        }

        $token = Arr::get($settings, 'token');
        $secretKey = Arr::get($settings, 'secretKey');

        // If token is not empty meaning user verified their captcha.
        if ($token) {
            // Validate the turnstile response.
            $status = Turnstile::validate($token, $secretKey);

            // turnstile is valid. So proceed to store.
            if ($status) {
                // Update the turnstile details with siteKey & secretKey.
                update_option('wppayform_turnstile_settings', $sanitizedSettings, 'no');

                // Update the turnstile validation status.
                update_option('wppayform_turnstile_validation_status', $status, 'no');

                // Send success response letting the user know that
                // that the turnstile is valid and saved properly.
                wp_send_json_success([
                    'message' => __('Your Turnstile is valid and saved.', 'wp-payment-form'),
                    'status' => $status
                ], 200);
            } else {
                // turnstile is not valid.
                $message = __('Sorry, Your Turnstile is not valid or token timed out. Please try again', 'wp-payment-form');

                // if already validated
                $isalreadyValied = get_option('wppayform_turnstile_settings');
                if (Arr::get($isalreadyValied, 'siteKey')) {
                    $message = __('Your Turnstile is already valid! Clear your turnstile settings to renew.', 'wp-payment-form');
                }
            }
        } else {
            // The token is empty, so the user didn't verify their turnstile.
            $message = __('Please validate your Turnstile siteKey first and then hit save.', 'wp-payment-form');

            // Get the already stored turnstile status.
            $status = get_option('wppayform_turnstile_validation_status');

            if ($status) {
                $message = __('Your Turnstile details are already valid. So no need to save again.', 'wp-payment-form');
            }
        }

        wp_send_json_error([
            'message' => $message,
            'status' => $status
        ], 400);
    }

    public function handleFileUpload()
    {
        if (!function_exists('wp_handle_upload')) {
            require_once (ABSPATH . 'wp-admin/includes/file.php');
        }
        if (isset($_FILES['file'])) {
            $uploadedfile = $_FILES['file'];
        } else {
            wp_send_json_error(['message' => __('No file uploaded.', 'wp-payment-form')], 400);
            return;
        }

        $acceptedFilles = array(
            'image/png',
            'image/jpeg'
        );

        if (!in_array($uploadedfile['type'], $acceptedFilles)) {
            wp_send_json(__('Please upload a valid image file', 'wp-payment-form'), 423);
        }

        $upload_overrides = array('test_form' => false);
        $movefile = wp_handle_upload($uploadedfile, $upload_overrides);
        if ($movefile && !isset($movefile['error'])) {
            wp_send_json_success(
                array(
                    'file' => $movefile
                ),
                200
            );
        } else {
            wp_send_json(__('Something is wrong when uploading the file', 'wp-payment-form'), 423);
        }
    }

    public function generateDebug($type)
    {
        return Debug::getDebugInfos($type);
    }
}
