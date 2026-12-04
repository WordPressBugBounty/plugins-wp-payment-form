<?php

namespace WPPayForm\App\Hooks\Scheduler;

if (!defined('ABSPATH')) {
    exit;
}

use WPPayForm\App\Models\Submission;
use WPPayForm\App\Models\SubmissionActivity;
use WPPayForm\App\Models\Subscription;
use WPPayForm\App\Models\Transaction;
use WPPayForm\App\Modules\PaymentMethods\Stripe\CheckoutSession;
use WPPayForm\App\Modules\PaymentMethods\Stripe\StripeHostedHandler;

class PendingPaymentExpirationHandler
{
    public function register()
    {
        add_action('wppayform/after_transaction_data_insert', [$this, 'autoFailPendingPayments'], 10, 2);
        add_action('wppayform/process_expiration', [$this, 'processExpiration'], 10, 3);
    }

    public function autoFailPendingPayments($transactionId, $transaction)
    {
        $submissionId = $transaction['submission_id'];
        $formId = $transaction['form_id'];

        $expirationSettings = get_option('wppayform_global_currency_settings');
        $expirationSettings = wppayform_safeUnserialize($expirationSettings);
        $expiration_time_enabled = !empty($expirationSettings['expiration_time_enabled']) ? (bool) $expirationSettings['expiration_time_enabled'] : false;
        $expirationTimeType = !empty($expirationSettings['expiration_time_type']) ? sanitize_text_field($expirationSettings['expiration_time_type']) : null;
        $expirationTime = !empty($expirationSettings['expiration_time']) ? absint($expirationSettings['expiration_time']) : null;
        
        if (!$expiration_time_enabled || !$expirationTimeType || !$expirationTime || ($expirationTimeType === 'minutes' && $expirationTime < 3)) {
            return false;
        }

        $submission = (new Submission())->getSubmissionWithRelations($submissionId, $formId);
        $paymentStatus = $submission ? $submission->payment_status : null;
        if (!$paymentStatus || $paymentStatus !== 'pending') {
            return false;
        }

        if ($expirationTimeType === 'minutes') {
            $expirationTime = time() + ($expirationTime * 60);
        } else {
            $expirationTime = time() + ($expirationTime * 24 * 60 * 60);
        }

        $args = [
            'submission_id' => $submissionId,
            'form_id' => $formId,
            'transaction_id' => $transactionId
        ];

        // Schedule the expiration action
        as_schedule_single_action(
            $expirationTime,
            'wppayform/process_expiration',
            $args,
            'wppayform-scheduler-task'
        );

        return true;
    }

    public function processExpiration($submission_id, $form_id, $transaction_id)
    {
        if (!$submission_id || !$form_id || !$transaction_id) {
            return false;
        }

        $submission = (new Submission())->getSubmissionWithRelations($submission_id, $form_id);

        if (!$submission) {
            return false;
        }

        $transaction = Transaction::where('id', $transaction_id)->first();
        $subscription = $submission->subscriptions->first();

        $submissionStatus = $submission->payment_status;
        $TransactionStatus = $transaction ? $transaction->status : null;
        $SubscriptionStatus = $subscription ? $subscription->status : null;

        if ($submissionStatus !== 'pending') {
            return false;
        }

        if ($TransactionStatus && !in_array($TransactionStatus, ['pending', 'intented'])) {
            return false;
        }

        if ($subscription && !in_array($SubscriptionStatus, ['pending', 'intented'])) {
            return false;
        }

        // PM-SEC-05: Before marking the submission failed, confirm Stripe has not already
        // captured the payment. IPN delivery can be delayed; if Stripe reports succeeded
        // or processing we must not overwrite the real outcome with a local timeout.
        if ($transaction && $transaction->charge_id && $transaction->payment_method === 'stripe') {
            try {
                $stripeInstance = new \WPPayForm\App\Modules\PaymentMethods\Stripe\Stripe();
                \WPPayForm\App\Modules\PaymentMethods\Stripe\ApiRequest::set_secret_key(
                    $stripeInstance->getSecretKey(absint($transaction->form_id))
                );
                $chargeId = $transaction->charge_id;
                $endpoint = (strpos($chargeId, 'pi_') === 0)
                    ? 'payment_intents/' . $chargeId
                    : 'charges/' . $chargeId;
                $remoteObj = \WPPayForm\App\Modules\PaymentMethods\Stripe\ApiRequest::request(
                    [], $endpoint, 'GET'
                );
                $remoteStatus = isset($remoteObj->status) ? $remoteObj->status : '';
                if ($remoteStatus === 'succeeded') {
                    return false;
                }
                // A debit still clearing can decline later, and no webhook fails it here.
                // Check again tomorrow so a decline still reaches the timeout below.
                if ($remoteStatus === 'processing') {
                    $this->scheduleRecheck($submission, $transaction);
                    return false;
                }
            } catch (\Exception $e) {
                // Cannot reach Stripe — proceed with local expiration decision
            }
        }

        if ($this->shouldKeepStripeCheckoutPending($submission, $transaction)) {
            return false;
        }

        $connection = Submission::resolveConnection();
        $connection->beginTransaction();

        $submissionUpdated = (new Submission())->updateSubmission($submission_id, ['payment_status' => 'failed']);
        $transactionUpdated = (new Transaction())->updateTransaction($transaction_id, ['status' => 'failed']);

        if (!$submissionUpdated || !$transactionUpdated) {
            $connection->rollBack();
            return false;
        }

        if ($subscription) {
            $subscriptionUpdated = (new Subscription())->updateSubscription($subscription->id, ['status' => 'cancelled']);

            if (!$subscriptionUpdated) {
                $connection->rollBack();
                return false;
            }
        }

        $connection->commit();

        do_action('wppayform/form_submission_activity_start', $form_id);
        do_action('wppayform/after_payment_status_change', $submission_id, 'failed');
        do_action('wppayform/form_payment_failed', $submission, $form_id, $transaction, 'timeout');

        SubmissionActivity::create([
            'submission_id' => $submission_id,
            'form_id'       => $form_id,
            'status'        => 'failed',
            'type'         => 'timeout',
            'created_by'    => 'Paymattic BOT',
            'content'       => 'Payment failed due to timeout.',
            'created_at'    => current_time('mysql'),
        ]);

        return true;
    }

    /**
     * Hosted Stripe Checkout keeps no charge_id on the transaction, so the check above
     * never runs for it. A completed session means the buyer finished checkout: either
     * it is paid or authorized and the webhook is late, which settles it here, or a delayed
     * method (SEPA Direct Debit, ACH, Bacs) is still clearing. Its webhooks settle or fail
     * it, so the timeout must not, unless Stripe already reports the debit as declined. An open session could still
     * be paid after a local failure, so it is expired in Stripe first.
     * This fails closed: if Stripe cannot be asked or does not confirm the expiry, the
     * payment stays pending until a webhook settles or fails it. A failed lookup, an open
     * session Stripe does not expire, and a debit Stripe reports as processing are
     * checked again the next day.
     */
    private function shouldKeepStripeCheckoutPending($submission, $transaction)
    {
        if ($submission->payment_method !== 'stripe') {
            return false;
        }

        $sessionId = (new Submission())->getMeta($submission->id, 'stripe_intended_session');
        if (!$sessionId) {
            return false;
        }

        $mode = $transaction && in_array($transaction->payment_mode, ['live', 'test'], true)
            ? $transaction->payment_mode
            : null;

        $session = CheckoutSession::retrive($sessionId, [
            'expand' => ['payment_intent', 'subscription.latest_invoice.payment_intent']
        ], $submission->form_id, $mode);

        if (!$session || is_wp_error($session) || !empty($session->error)) {
            // Stripe could not be asked: ask again tomorrow instead of waiting on a webhook
            // that may never come. A session Stripe reports missing will never be found.
            if (($session->error->code ?? '') !== 'resource_missing') {
                $this->scheduleRecheck($submission, $transaction);
            }
            return true;
        }

        // Unsettled sessions are rechecked daily below, so a debit that declines after the timeout still fails here.
        $status = $session->status ?? '';

        if ($status === 'open') {
            $expired = CheckoutSession::expire($sessionId, $submission->form_id, $mode);
            if (!is_wp_error($expired) && ($expired->status ?? '') === 'expired') {
                return false;
            }
            // Not closed: the buyer may have just paid, or Stripe could not be reached.
            $this->scheduleRecheck($submission, $transaction);
            return true;
        }

        if ($status !== 'complete') {
            return false;
        }

        // The checkout.session.async_payment_failed webhook may not be enabled on older
        // sites. When Stripe already reports the delayed debit as declined, fail it the
        // same way that webhook would, including cancelling a subscription in Stripe.
        $intent = $session->payment_intent ?? $session->subscription->latest_invoice->payment_intent ?? null;
        $intentStatus = is_object($intent) ? ($intent->status ?? '') : '';

        // A paid session, or a card hold waiting on capture, is settled here the same way the
        // return page and webhook settle it, in case neither reaches the site. Left pending, a
        // hold the admin never sees would lapse in Stripe and then fail below.
        if (($session->payment_status ?? '') !== 'unpaid' || $intentStatus === 'requires_capture') {
            (new StripeHostedHandler())->handleCheckoutSessionSuccess($submission, $session);
            return true;
        }

        if (in_array($intentStatus, ['requires_payment_method', 'canceled'], true)) {
            (new StripeHostedHandler())->handleCheckoutSessionFailed($submission, $session);
            return true;
        }

        // Any other unpaid payment can still decline later: a debit still processing, an ACH
        // debit waiting on microdeposit verification (requires_action), or an intent Stripe
        // has not attached yet. Check it again daily; a settled or failed submission stops
        // the checks in processExpiration().
        $this->scheduleRecheck($submission, $transaction);

        return true;
    }

    private function scheduleRecheck($submission, $transaction)
    {
        if (!$transaction) {
            return;
        }

        as_schedule_single_action(time() + DAY_IN_SECONDS, 'wppayform/process_expiration', [
            'submission_id'  => $submission->id,
            'form_id'        => $submission->form_id,
            'transaction_id' => $transaction->id,
        ], 'wppayform-scheduler-task');
    }
}
