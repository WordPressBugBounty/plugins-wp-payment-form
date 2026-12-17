<?php

namespace WPPayForm\App\Services;

use WPPayForm\Framework\Support\Arr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Currency switcher choices a form offers, plus a signed record of the
 * choices rendered to the customer. The signature lets a submission tell a
 * choice the admin removed after render (stale) from a value the form never
 * offered (unsolicited).
 */
class SwitcherCurrency
{
    const RENDER_FIELD = '__wpf_switcher_currencies';

    /**
     * Upper-case codes of the enabled currency switcher in $formattedElements
     * (Form::getFormattedElements()), or [] when the form has none.
     */
    public static function getAvailableCodes($formattedElements)
    {
        $switcher = Arr::get($formattedElements, 'currency.currency_switcher');
        if (!$switcher || Arr::get($switcher, 'type') !== 'currency_switcher') {
            return [];
        }

        // getFormattedElements() skips disabled top-level elements but not
        // disabled fields inside a container, so check the flag here.
        if (Arr::get($switcher, 'options.disable', false)) {
            return [];
        }

        $codes = [];
        foreach ((array) Arr::get($switcher, 'options.switch_options', []) as $option) {
            $code = strtoupper(sanitize_text_field((string) Arr::get($option, 'value', '')));
            if ($code !== '') {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Value for the hidden render field: "USD,EUR|<signature>".
     * Not user-bound, so it stays valid on cached pages.
     */
    public static function getRenderToken($formId, $codes)
    {
        $list = implode(',', $codes);
        return $list . '|' . self::makeSignature($formId, $list);
    }

    /**
     * True when $token is a valid render token for $formId listing $currency.
     */
    public static function wasRendered($formId, $token, $currency)
    {
        $parts = explode('|', (string) $token);
        if (count($parts) !== 2 || !hash_equals(self::makeSignature($formId, $parts[0]), $parts[1])) {
            return false;
        }

        return in_array($currency, explode(',', $parts[0]), true);
    }

    private static function makeSignature($formId, $list)
    {
        return wp_hash('wpf_switcher_currencies|' . absint($formId) . '|' . $list);
    }
}
