<?php

namespace WPPayForm\App\Services;

use WPPayForm\App\Modules\Entry\Entry;
use WPPayForm\App\Modules\Entry\MetaData;
use WPPayForm\Framework\Support\Arr;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Placeholder Parser for a submission
 * This is replaceable with ShortcodeParser of FF
 * @since 1.0.0
 */
class PlaceholderParser
{
    /**
     * @param $string
     * @param $submission
     *
     * Possible Submission Parameters: [can be found on submission.ATRRIBUTE_NAME]
     * {submission.id}
     * {submission.submission_hash}
     * {submission.customer_name}
     * {submission.customer_email}
     * {submission.payment_total}
     * {submission.payment_status}
     *
     * Possible Input Item Parameters [can be found on submission.form_data_formatted.INPUTNAME]
     * {input.INPUTNAME}
     *
     * Possible Product Items [can be found on submission -> wpf_order_items  where submission_id = submission.id and parent_holder = INPUTNAME]
     * {payment_item.INPUTNAME}
     *
     * Possible Quantity items: [can be found on submission.form_data_raw.INPUTNAME]
     * {quantity.INPUTNAME}
     */

     protected static $cachedValues = []; 

    public static function parse($string, $submission)
    {
        $parsables = self::nestedArrayItems($string);
        if (!$parsables) {
            return $string;
        }
        if(!is_array($parsables)) {
            return $parsables;
        }
        $formattedParsables = array();
        if(!is_array($parsables)){
           return $parsables;
        }
        foreach ($parsables as $parsableKey => $parsable) {
            // Get Parsed Group
            $group = strtok($parsable, '.:');
            $itemExt = str_replace(array($group . '.', $group . ':'), '', $parsable);
            $formattedParsables[$group][$parsableKey] = $itemExt;
        }

        $entry = new Entry($submission);

        $submissionPlaceholders = Arr::only($formattedParsables, array(
            'input', 'quantity', 'payment_item', 'submission', 'pdf'
        ));

        $submissionParseItems = self::parseInpuFields($submissionPlaceholders, $entry);

        $wpPlaceholders = Arr::only($formattedParsables, array(
            'wp', 'post_meta', 'user_meta', 'querystring', 'other'
        ));

        $wpParseItems = self::parseWPFields($wpPlaceholders, $entry);

        $parseItems = array_merge($submissionParseItems, $wpParseItems);

        $parseItems = apply_filters('wppayform/submission_placeholders_parsed', $parseItems, $submission, $parsables);

        $formatedParsedItems = [];
        foreach ($parseItems as $parsedKey => $parseItem) {
            if (is_array($parseItem)) {
                $parseItem = implode(', ', $parseItem);
            }
            $formatedParsedItems[$parsedKey] = $parseItem;
        }

        $parsedItem = self::replaceValue($string, $formatedParsedItems);
        return $parsedItem;
    }

    /**
     * @param $parsedItems
     * @param $shortcodeValues
     * @return mixed
     */
    public static function replaceValue($parsedItems, $shortcodeValues)
    {
        if (is_array($parsedItems)) {
            foreach($parsedItems as $key => $value) {
                if(!is_array($value)) {
                    $parsedItems[$key] = str_replace(array_keys($shortcodeValues), array_values($shortcodeValues), $value);
                    
                } else {
                    $parsedItems[$key] = self::replaceValue($value, $shortcodeValues);
                }
            }
        } else {
            $parsedItems = str_replace(array_keys($shortcodeValues), array_values($shortcodeValues), $parsedItems);
        }

        return $parsedItems;
    }

    public static function parseArray($arrayItems, $submission)
    {
        if (is_array($arrayItems)) {
            foreach ($arrayItems as $key => $item) {
                if (!is_array($item)) {
                    $arrayItems[$key] = self::parse($item, $submission);
                }
            }
        }
        return $arrayItems;
    }

    public static function parseInpuFields($placeholders, $entry)
    {
        $parsedData = array();
        foreach ($placeholders as $groupKey => $values) {
            foreach ($values as $placeholder => $targetItem) {
                $cacheKey = $groupKey . '_' . $targetItem;
                if ($groupKey == 'input') { 
                    $parsedData[$placeholder] = self::parseInputGroup($entry, $targetItem, $placeholder);
                } elseif ($groupKey == 'quantity') {
                    $parsedData[$placeholder] = $entry->getItemQuantity($targetItem);
                } elseif ($groupKey == 'payment_item') {
                    if ($targetItem === 'payment_summary' || $targetItem === 'payment_receipt') {
                        $parsedData[$placeholder] = $entry->payment_receipt;
                    } else {
                        $paymentItems = $entry->getPaymentItems($targetItem);
                        $parsedData[$placeholder] = !empty($paymentItems) ? implode(', ', $paymentItems) : $entry->getRawInput($targetItem);
                    }
                } elseif ($groupKey == 'submission') {
                    // $parsedData[$placeholder] = $entry->{$targetItem};
                    // Cache the payment_total value per submission to avoid cross-submission leakage
                    if ($targetItem === 'payment_total') {
                        $submissionCacheKey = $cacheKey . '_' . (int) $entry->getSubmission()->id;
                        if (!isset(self::$cachedValues[$submissionCacheKey])) {
                            self::$cachedValues[$submissionCacheKey] = self::getNetPaymentTotal($entry);
                        }
                        $parsedData[$placeholder] = self::$cachedValues[$submissionCacheKey];
                    } elseif ($targetItem === 'customer_full_name') {
                        $parsedData[$placeholder] = $entry->getInput($targetItem);
                    } else {
                        $parsedData[$placeholder] = $entry->{$targetItem};
                    }
                } elseif ($groupKey == 'pdf') {
                    // {pdf.download_link} (form's first feed) or {pdf.download_link.<feedId>}
                    if ($targetItem === 'download_link' || 0 === strpos($targetItem, 'download_link.')) {
                       $parsedData[$placeholder] =  apply_filters('wppayform_shortcode_parser_callback_pdf.download_link.public', $targetItem, $entry);
                    }
                }
            }
        }
        return $parsedData;
    }

    public static function parseWPFields($placeHolders, $entry)
    {
        $parsedData = array();
        $metaData = new MetaData($entry);
        foreach ($placeHolders as $groupKey => $values) {
            foreach ($values as $placeholder => $targetItem) {
                if ($groupKey == 'wp') {
                    $parsedData[$placeholder] = $metaData->getWPValues($targetItem);
                } elseif ($groupKey == 'post_meta') {
                    $parsedData[$placeholder] = $metaData->getPostMeta($targetItem);
                } elseif ($groupKey == 'user_meta') {
                    $parsedData[$placeholder] = $metaData->getuserMeta($targetItem);
                } elseif ($groupKey == 'querystring') {
                    $parsedData[$placeholder] = $metaData->getFromUrlQuery($targetItem);
                } elseif ($groupKey == 'other') {
                    $parsedData[$placeholder] = $metaData->getOtherData($targetItem);
                } 
            }
        }
        return $parsedData;
    }

    public static function nestedArrayItems($parsableItems)
    {

        if (!is_array($parsableItems)) {
            return self::parseShortcode($parsableItems);;
        }

        $parsables = [];

        // checking item has child array elements
        foreach($parsableItems as $parsable) {
            // checking if there is another child array, checking 2 levels deep
            if (is_array($parsable) && count($parsable)) {
                foreach($parsable as $parsableItem) {
                    $arrayParsed = self::parseShortcode($parsableItem);
                    $parsables = array_merge($parsables, $arrayParsed);
                }
            } else {
                $arrayParsed = self::parseShortcode($parsable);
                $parsables = array_merge($parsables, $arrayParsed);
            }
        }
        return $parsables;
    }

    public static function parseShortcode($parsableItems)
    {
        $parsables = [];
        preg_replace_callback('/{+(.*?)}/', function ($matches) use (&$parsables) {
            $parsables[$matches[0]] = $matches[1];
        }, $parsableItems);
        return $parsables;
    }

    protected static function parseInputGroup($entry, $targetItem, $placeholder)
    {
        // Handle name fields
        if (in_array($targetItem, ['first_name', 'middle_name', 'last_name'], true)) {
            return self::getNamePartValue($entry, $targetItem);
        }
        // Handle address fields
        if (preg_match('/address_input_(\d+)/', $targetItem, $matches)) {
            $addressNumber = $matches[1];
            $rawAddress = $entry->getRawInput("address_input_{$addressNumber}");
            if ($rawAddress) {
                $key = str_replace("address_input_{$addressNumber}.", '', $targetItem);
                return isset($rawAddress[$key]) ? $rawAddress[$key] : '';
            }
        }

        // Default input handling
        return $entry->getInput($targetItem);
    }

    protected static function getNamePartValue($entry, $targetItem)
    {
        $rawInput = $entry->getRawInput('customer_full_name');
        if ($rawInput && is_array($rawInput) && isset($rawInput[$targetItem])) {
            return $rawInput[$targetItem];
        }
        return '';
    }

    protected static function getNetPaymentTotal($entry)
    {
        $submission = $entry->getSubmission();
        $submissionId = (int) $submission->id;
        $formId = (int) $submission->form_id;

        $netCents = null;

        $firstPaidTxn = \WPPayForm\App\Models\Transaction::where('submission_id', $submissionId)
            ->where('status', 'paid')
            ->where('transaction_type', '!=', 'refund')
            ->orderBy('id', 'ASC')
            ->first();
        if ($firstPaidTxn && $firstPaidTxn->payment_total) {
            $netCents = (int) $firstPaidTxn->payment_total;
        }

        if ($netCents === null) {
            $base = (int) $submission->payment_total;
            $subscriptionItems = $entry->getSubscriptionItems();
            if (count($subscriptionItems)) {
                foreach ($subscriptionItems as $subscription) {
                    $base += (int) $subscription->recurring_amount;
                    if (!empty($subscription->initial_amount)) {
                        $base += (int) $subscription->initial_amount;
                    }
                }
            }

            $discountTotal = (new \WPPayForm\App\Models\OrderItem())->getDiscountTotal($submissionId);
            $netCents = max(0, $base - (int) $discountTotal);
        }

        return wpPayFormFormattedMoney(
            $netCents,
            \WPPayForm\App\Models\Form::getCurrencyAndLocale($formId)
        );
    }
}
