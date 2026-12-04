<?php

namespace WPPayForm\App\Modules\PaymentMethods\Stripe;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handle Stripe Invoice
 * @since 1.2.0
 */
class Invoice
{
    public static function create($args)
    {
        $stripe = new Stripe();
        ApiRequest::set_secret_key($stripe->getSecretKey());
        $response = ApiRequest::request($args, 'invoices', 'POST');
        if (!empty($response->error)) {
            $errotType = 'general';
            if (!empty($response->error->type)) {
                $errotType = $response->error->type;
            }
            $errorCode = '';
            if (!empty($response->error->code)) {
                $errorCode = $response->error->code . ' : ';
            }
            return self::errorHandler($errotType, $errorCode . $response->error->message);
        }
        if (false !== $response) {
            return $response;
        }
        return false;
    }

    public static function retrive($invoiceId, $args = [], $formId = false)
    {
        $stripe = new Stripe();
        ApiRequest::set_secret_key($stripe->getSecretKey($formId));
        $response = ApiRequest::request($args, 'invoices/' . $invoiceId, 'POST');
        if (!empty($response->error)) {
            $errotType = 'general';
            if (!empty($response->error->type)) {
                $errotType = $response->error->type;
            }
            $errorCode = '';
            if (!empty($response->error->code)) {
                $errorCode = $response->error->code . ' : ';
            }
            return self::errorHandler($errotType, $errorCode . $response->error->message);
        }
        if (false !== $response) {
            return $response;
        }
        return false;
    }

    public static function createItem($item, $formId = false)
    {
        $stripe = new Stripe();
        ApiRequest::set_secret_key($stripe->getSecretKey($formId));
        $response = ApiRequest::request($item, 'invoiceitems', 'POST');
        if (!empty($response->error)) {
            $errotType = 'general';
            if (!empty($response->error->type)) {
                $errotType = $response->error->type;
            }
            $errorCode = '';
            if (!empty($response->error->code)) {
                $errorCode = $response->error->code . ' : ';
            }
            return self::errorHandler($errotType, $errorCode . $response->error->message);
        }
        if (false !== $response) {
            return $response;
        }
        return false;
    }

    /**
     * Dedup keys for the subscription transaction that records this invoice.
     *
     * Every path that records an invoice (webhook, upstream sync, inline creation) must
     * store and look up the same key, or maybeInsertCharge() inserts the payment twice.
     * The stored key prefers the charge (ch_...), then the payment intent (pi_...), then
     * the invoice id (in_...). The invoice id is the only key an invoice paid without a
     * charge (marked paid out of band, or paid from credit balance) has.
     *
     * @param object $invoice Stripe invoice object.
     * @return array{charge_id: string, alt_charge_ids: string[]}
     */
    public static function paymentKeys($invoice)
    {
        $chargeId = '';
        if (!empty($invoice->charge)) {
            $chargeId = is_object($invoice->charge)
                ? (isset($invoice->charge->id) ? (string) $invoice->charge->id : '')
                : (string) $invoice->charge;
        }

        $paymentIntentId = '';
        if (!empty($invoice->payment_intent)) {
            $paymentIntentId = is_object($invoice->payment_intent)
                ? (isset($invoice->payment_intent->id) ? (string) $invoice->payment_intent->id : '')
                : (string) $invoice->payment_intent;
        }

        $invoiceId = !empty($invoice->id) ? (string) $invoice->id : '';

        $keys = array_values(array_unique(array_filter([$chargeId, $paymentIntentId, $invoiceId])));

        return [
            'charge_id' => $keys ? $keys[0] : '',
            'alt_charge_ids' => array_slice($keys, 1),
        ];
    }

    private static function errorHandler($code, $message, $data = array())
    {
        return new \WP_Error($code, $message, $data);
    }
}
