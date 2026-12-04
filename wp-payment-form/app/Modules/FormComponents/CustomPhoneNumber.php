<?php

namespace WPPayForm\App\Modules\FormComponents;
use WPPayForm\App\Services\CountryNames;
use WPPayForm\Framework\Support\Arr;


if (!defined('ABSPATH')) {
    exit;
}

class CustomPhoneNumber extends BaseComponent
{
    /**
     * Times each form/field pair has been rendered in this request.
     *
     * @var array<string, int>
     */
    private static $renderCounts = [];

    public function __construct()
    {
        parent::__construct('phone', 13);
    }

    public function component()
    {
        $phone_visable_status = apply_filters('wppayform/available_phone_number_visable_status', array(
            "all"            => "All",
            "hidden_list"    => "Hide these",
            "visible_list"   => "Show all these",
            "priority_based" => "Prioritybased"
        ));

        $country_code = CountryNames::getAll();
        return array(
            'type' => 'phone',
            'quick_checkout_form' => true,
            'editor_title' => 'Phone Number',
            'is_pro' => 'no',
            'group' => 'input',
            'postion_group' => 'general',
            'conditional_hide' => true,
            'editor_elements' => array(
                'label' => array(
                    'label' => 'Field Label',
                    'type' => 'text',
                    'group' => 'general'
                ),
                'required' => array(
                    'label' => 'Required',
                    'type' => 'switch',
                    'group' => 'general'
                ),
                'default_country_code' => array(
                    'label' => 'Default Country',
                    'type' => 'select_option',
                    'options' => $country_code,
                    'group' => 'general',
                    'creatable' => 'yes',
                ),
                'active_list' => array(
                    'label' => 'Show status',
                    'type' => 'radio_button',
                    'options' => $phone_visable_status,
                    'group' => 'general',
                    'creatable' => 'yes'
                ),
                'priority_country_code' => array(
                    'label' => 'Country List',
                    'type' => 'select_multi_tags',
                    'options' => $country_code,
                    'group' => 'general',
                    'creatable' => 'yes'
                ),

                'admin_label' => array(
                    'label' => 'Admin Label',
                    'type' => 'text',
                    'group' => 'advanced'
                ),
                'wrapper_class' => array(
                    'label' => 'Field Wrapper CSS Class',
                    'type' => 'text',
                    'group' => 'advanced'
                ),
                'element_class' => array(
                    'label' => 'Input Element CSS Class',
                    'type' => 'text',
                    'group' => 'advanced'
                ),
                'conditional_render' => array(
                    'type' => 'conditional_render',
                    'group' => 'advanced',
                    'label' => 'Conditional render',
                    'selection_type' => 'Conditional logic',
                    'conditional_logic' => array(
                        'yes' => 'Yes',
                        'no' => 'No'
                    ),
                    'conditional_type' => array(
                        'any' => 'Any',
                        'all' => 'All'
                    ),
                ),
            ),
            'field_options' => array(
                'label' => 'Phone Number',
                'placeholder' => '',
                'required' => 'no',
                'active_list' => 'all',
                'conditional_logic_option' => array(
                    'conditional_logic' => 'no',
                    'conditional_type'  => 'any',
                    'options' => array(
                        array(
                            'target_field' => '',
                            'condition' => '',
                            'value' => ''
                        )
                    ),
                ),
            )
        );
    }

    public function render($element, $form, $elements)
    {
        wp_enqueue_script('wpf-intlTelInput');
        wp_enqueue_style('wpf-intlTelInput');

        $element['type'] = 'tel';
        $element['field_options']['options'] = Arr::get($element, 'editor_elements.default_country_code.options');

        // The same form can be embedded more than once on a page. DOM ids are built
        // from form ID + field ID, so later copies get a suffix to keep ids unique;
        // otherwise every copy's footer script binds to the first input only.
        // The suffix uses "__" because the builder names extra phone fields
        // phone_1, phone_2, ... and "_N" would collide with those ids.
        $renderKey = $form->ID . '_' . $element['id'];
        self::$renderCounts[$renderKey] = isset(self::$renderCounts[$renderKey]) ? self::$renderCounts[$renderKey] + 1 : 1;
        $idSuffix = self::$renderCounts[$renderKey] > 1 ? '__' . self::$renderCounts[$renderKey] : '';

        $this->renderPhoneInput($element, $form, $idSuffix);
        $this->phone_settings($element, $form, $idSuffix);
?>

    <?php

        // $this->renderPhoneInput($element, $form);
        // $this->renderSelectInput($element, $form);
    }

    private function phone_settings($element, $form, $idSuffix = '')
    {
        add_action('wp_footer', function () use ($element, $form, $idSuffix) {
            $inputId = 'phone_code_wpf_input_' . $form->ID . '_' . str_replace([' ', '[', ']'], '_', $element['id']) . $idSuffix . '_input';
            $default_country_code = Arr::get($element, 'field_options.default_country_code');
            $isRequired = Arr::get($element, 'field_options.required');
            $hiddenId = 'phone_code_wpf_input_' . $form->ID . '_' . str_replace([' ', '[', ']'], '_', $element['id']) . $idSuffix . '_input_hidden';
            $priority_country = Arr::get($element, 'field_options.priority_country_code');
            $active_list = Arr::get($element, 'field_options.active_list');
            ?>
            <script>
                function getIp(callback) {
                    fetch('https://ipinfo.io/json?token=8429776b978b16', {
                            headers: {
                                'Accept': 'application/json'
                            }
                        })
                        .then((resp) => resp.json())
                        .catch(() => {
                            return {
                                country: 'us',
                            };
                        })
                        .then((resp) => callback(resp.country));
                }
                jQuery(document).ready(function($) {
                    // The input may not be in the DOM yet (e.g. inside an Elementor popup),
                    // so init runs on ready and again on wpf_reinit, which the popup fires on open.
                    function initPhoneField(scope) {
                    var input = $(scope).find("#<?php echo esc_attr($inputId); ?>")[0];
                    if (!input || input.hasAttribute('data-intl-tel-input-id')) {
                        return;
                    }
                    // jQuery set, not [0]: if the error element is missing, writes are no-ops instead of throwing.
                    var errorMsg = $(input).closest('form').find("#error_<?php echo esc_attr($inputId); ?>");
                    let show_type = "<?php echo esc_attr($active_list); ?>";
                    // error with intlTelInput return
                    var errorMap = ["Invalid!", "Invalid country code!", "Too short!", "Too long!", "Invalid number!"];
                    // convert priority countries php array to js array
                    //TODO there json_encode dosen't work
                    var priority_countries = new Array();
                    <?php
                        if(is_array($priority_country)) {
                            foreach ($priority_country as $key => $val) { ?>
                            priority_countries.push('<?php echo esc_attr($val); ?>');
                    <?php }} ?>

                    // initialise plugin
                    var iti = window.intlTelInput(input, {
                        initialCountry: "<?php echo esc_attr($default_country_code); ?>",
                        preferredCountries: show_type === 'priority_based' ? priority_countries : '',
                        onlyCountries: show_type === 'visible_list' ? priority_countries : '',
                        excludeCountries: show_type === 'hidden_list' ? priority_countries : '',
                        geoIpLookup: getIp,
                        utilsScript: "<?php echo esc_url(WPPAYFORM_URL . 'assets/libs/intl-tel-input/js/utils.js'); ?>",
                    });
                    // reset code
                    var reset = function() {
                        errorMsg.text("");
                    };

                    $(input).closest('form').find('button.wpf_submit_button, .wpf_step_button').click(() => {
                        reset();
                        const excludedField = jQuery(input).closest('.wpf_excluded');
                        var hiddenInput = $(input).closest('form').find('#<?php echo esc_attr($hiddenId); ?>');
                        // Clear first so a number cleared after an earlier valid click isn't submitted.
                        hiddenInput.val('');
                        // Field hidden by conditional logic: submit nothing and raise no error.
                        if (excludedField.length) {
                            return;
                        }
                        if (input.value.trim()) {
                            if (iti.isValidNumber()) {
                                hiddenInput.val(iti.getNumber());
                            } else {
                                var errorCode = iti.getValidationError();
                                // Codes outside errorMap (-99 before utils.js loads, 5 = INVALID_LENGTH) fall back
                                // to a generic message; .text(undefined) is a jQuery getter and would write nothing.
                                errorMsg.text(errorMap[errorCode] || errorMap[0]);
                            }
                        }
                        if ("<?php echo esc_attr($isRequired); ?>" === 'yes' && !input.value.trim()) {
                            errorMsg.text('is required');
                        }
                    })

                    input.addEventListener('change', reset);
                    input.addEventListener('keyup', reset);
                    }

                    initPhoneField(document);
                    $(document).on('wpf_reinit', function(e, form) {
                        initPhoneField(form);
                    });
                })
            </script>
            <?php
        }, 9999);
    }
}
