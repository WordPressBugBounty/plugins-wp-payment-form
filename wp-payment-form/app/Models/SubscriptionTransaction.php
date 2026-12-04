<?php

namespace WPPayForm\App\Models;

if (!defined('ABSPATH')) {
    exit;
}

/**
 *  SubscriptionTransaction Model
 * @since 1.0.0
 */
class SubscriptionTransaction extends Model
{
    protected $table = 'wpf_order_transactions';

    protected $appends = ['refund_available'];

    public function getRefundAvailableAttribute()
    {
        $meta = Meta::where('option_id', $this->id)
            ->where('meta_key', 'refund_available')
            ->first();

        // if status is paid only then return payment_total
        if ($this->status !== 'paid') {
            return 0;
        }
        
        return $meta ? $meta->meta_value : $this->payment_total;
    }

    public function createSubsTransaction($item)
    {
        $item['transaction_type'] = 'subscription';

        // checks when an offline subscription transaction creates
        if (isset($item['created_at']) && $item['created_at'] !== null) {
            $item['created_at'] = $item['created_at'];
            $item['updated_at'] = current_time('mysql');
        }
        if (!isset($item['created_at'])) {
            $item['created_at'] = current_time('mysql');
            $item['updated_at'] = current_time('mysql');
        }
        $createSubs = $this->create($item);
        return $createSubs->id;
    }

    public function maybeInsertCharge($item)
    {
        $altChargeIds = isset($item['_alt_charge_ids']) ? (array) $item['_alt_charge_ids'] : [];
        unset($item['_alt_charge_ids']);

        $lookupIds = array_values(array_unique(array_filter(
            array_merge([$item['charge_id']], $altChargeIds)
        )));

        // invoice.paid + invoice.payment_succeeded, a webhook and a sync, or a webhook and
        // checkout can record the same invoice at the same moment. Without a lock both
        // callers miss each other's row and insert a duplicate. Serialize per subscription
        // so the second caller finds the first caller's row. If the lock is not acquired
        // (timeout, or a DB without GET_LOCK) still record the payment rather than drop it.
        global $wpdb;
        $duplicateChargeGuard = sprintf('%swpf_subs_txn_%d', $wpdb->prefix, absint($item['subscription_id']));
        $hasDuplicateChargeGuard = (bool) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $duplicateChargeGuard));

        $exists = $this->whereIn('transaction_type', ['subscription', 'one_time'])
            ->where('submission_id', $item['submission_id'])
            ->where('subscription_id', $item['subscription_id'])
            ->whereIn('charge_id', $lookupIds)
            ->where('payment_method', $item['payment_method'])
            ->first();

        if ($exists) {
            $this->updateSubsTransaction($exists->id, $item);
            $this->releaseDuplicateChargeGuard($hasDuplicateChargeGuard, $duplicateChargeGuard);
            return $exists->id;
        }
        $id = $this->createSubsTransaction($item);
        // We want to update the total amount here
        $parentSubscription = Subscription::where('id', $item['subscription_id'])
            ->first();

        // Let's count the total subscription payment
        if ($parentSubscription) {
            Subscription::where('id', $parentSubscription->id)
                ->update([
                    'bill_count' => $this->getPaymentCounts($parentSubscription->id),
                    'payment_total' => $this->getPaymentTotal($parentSubscription->id),
                    'updated_at' => current_time('mysql')
                ]);
        }

        $this->releaseDuplicateChargeGuard($hasDuplicateChargeGuard, $duplicateChargeGuard);

        return $id;
    }

    /**
     * Release the maybeInsertCharge() GET_LOCK explicitly: with persistent DB connections
     * a named lock would otherwise outlive the request.
     */
    private function releaseDuplicateChargeGuard($hasDuplicateChargeGuard, $duplicateChargeGuard)
    {
        if (!$hasDuplicateChargeGuard) {
            return;
        }
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $duplicateChargeGuard));
    }

    public function getSubscriptionTransactions($subscriptionId)
    {
        $transactions = $this->where('subscription_id', $subscriptionId)
            ->get();
        foreach ($transactions as $transaction) {
            $transaction->payment_note = wppayform_safeUnserialize($transaction->payment_note);
            $transaction->items = apply_filters('wppayform/subscription_items_' . $transaction->payment_method, [], $transaction);
        }
        return apply_filters('wppayform/subscription_transactions', $transactions, $subscriptionId);
    }

    public function getSubscriptionTransactionsBySubmissionId($subscriptionId)
    {
        $transactions = $this->where('subscription_id', $subscriptionId)
            ->get();
        return $transactions->toArray();
    }

    public function getTransactions($submissionId)
    {
        $transactions = $this->where('submission_id', $submissionId)
            ->where('transaction_type', 'subscription')
            ->get();

        return apply_filters('wppayform/entry_subscription_transactions', $transactions, $submissionId);
    }

    public function hasSubscription($submissionId)
    {
        $transactions = $this->where('submission_id', $submissionId)
            ->where('transaction_type', 'subscription')
            ->get();

        return (bool) count($transactions) > 0;
    }

    public function getTransaction($transactionId)
    {
        return $this->where('id', $transactionId)
            ->where('transaction_type', 'subscription')
            ->first();
    }

    public function getLastSubscriptionTransaction($subscriptionId)
    {
        return $this->where('subscription_id', $subscriptionId)
            ->orderBy('id', 'DESC')
            ->first();
        ;
    }

    public function updateSubsTransaction($transactionId, $data)
    {
        $data['updated_at'] = current_time('mysql');
        $data['transaction_type'] = 'subscription';
        return $this->where('id', $transactionId)->update($data);
    }

    public function getPaymentCounts($subscriptionId, $paymentMethod = false)
    {
        $query = $this->select(['id'])
            ->where('transaction_type', 'subscription')
            ->where('subscription_id', $subscriptionId);
        if ($paymentMethod) {
            $query = $query->where('payment_method', $paymentMethod);
        }

        $totalPayments = $query->get();
        return count($totalPayments);
    }

    public function getPaymentTotal($subscriptionId, $paymentMethod = false)
    {
        $query = $this->select(['id', 'payment_total'])
            ->where('transaction_type', 'subscription')
            ->where('subscription_id', $subscriptionId);
        if ($paymentMethod) {
            $query = $query->where('payment_method', $paymentMethod);
        }
        $payments = $query->get();

        $paymentTotal = 0;

        foreach ($payments as $payment) {
            $paymentTotal += $payment->payment_total;
        }
        return $paymentTotal;
    }
}
