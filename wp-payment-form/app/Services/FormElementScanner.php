<?php

namespace WPPayForm\App\Services;

use WPPayForm\Framework\Support\Arr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Walks builder elements, including fields placed inside column containers.
 */
class FormElementScanner
{
    /**
     * Flatten builder elements so container column fields are included.
     * Container elements themselves are kept in the result.
     *
     * @param array $elements
     * @return array
     */
    public static function flatten($elements)
    {
        $flat = [];
        if (!is_array($elements)) {
            return $flat;
        }

        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            $flat[] = $element;

            if (Arr::get($element, 'type') !== 'container') {
                continue;
            }

            $columns = Arr::get($element, 'field_options.columns', []);
            if (!is_array($columns)) {
                continue;
            }
            foreach ($columns as $column) {
                $fields = Arr::get($column, 'fields', []);
                if (is_array($fields) && $fields) {
                    $flat = array_merge($flat, static::flatten($fields));
                }
            }
        }

        return $flat;
    }

    /**
     * True when any element (top-level or nested) belongs to the payment group.
     *
     * @param array $elements
     * @return bool
     */
    public static function hasPaymentItem($elements)
    {
        foreach (static::flatten($elements) as $element) {
            if (Arr::get($element, 'group') === 'payment') {
                return true;
            }
        }
        return false;
    }

    /**
     * True when any element (top-level or nested) is a recurring payment item.
     *
     * @param array $elements
     * @return bool
     */
    public static function hasRecurringItem($elements)
    {
        foreach (static::flatten($elements) as $element) {
            if (Arr::get($element, 'type') === 'recurring_payment_item') {
                return true;
            }
        }
        return false;
    }
}
