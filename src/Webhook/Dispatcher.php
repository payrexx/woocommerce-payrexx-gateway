<?php

namespace PayrexxPaymentGateway\Webhook;

use Exception;
use Payrexx\Models\Response\Gateway;
use Payrexx\Models\Response\Transaction;

use PayrexxPaymentGateway\Helper\PaymentHelper;
use PayrexxPaymentGateway\Service\OrderService;
use PayrexxPaymentGateway\Service\PayrexxApiService;
use PayrexxPaymentGateway\Util\AmountUtil;
use PayrexxPaymentGateway\Util\StatusUtil;
use Throwable;

class Dispatcher
{
    const BRAND_BANK_TRANSFER = 'bank-transfer';
    const PSP_NATIVE = 'Native_PSP';
    const CANCELLING_STATUSES = [Transaction::CANCELLED, Transaction::EXPIRED, Transaction::DECLINED, Transaction::ERROR];

    /**
     * @var PayrexxApiService
     */
    private $payrexx_api_service;

    /**
     * @var OrderService
     */
    private $order_service;

    /**
     * Settings prefix
     *
     * @var string
     */
    private $prefix;

    /**
     * @param $payrexx_api_service
     * @param $order_service
     * @param $prefix
     */
    public function __construct($payrexx_api_service, $order_service, $prefix)
    {
        $this->payrexx_api_service = $payrexx_api_service;
        $this->order_service = $order_service;
        $this->prefix = $prefix;
    }

    /**
     * @return void
     * @throws Exception
     */
    public function check_webhook_response(): void
    {
        try {
            $resp = $_REQUEST;

            if (empty($resp['transaction']['id'])) {
                throw new Exception('Missing transaction id');
            }

            if (!isset($resp['transaction']['status'])) {
                throw new Exception('Missing transaction status');
            }

            // This endpoint is public and unauthenticated by design - Payrexx calls it
            // directly and the notification carries no signature. Every value that decides
            // WHICH order is touched and BY HOW MUCH must therefore be read back from the
            // transaction we fetch with our own API credentials, never from $_REQUEST.
            // Taken from the request they only prove that some confirmed transaction
            // exists somewhere, which lets a replay bind a real payment to a foreign order.
            $transaction = $this->payrexx_api_service->getPayrexxTransaction((int)$resp['transaction']['id']);

            if (!$transaction) {
                throw new Exception('Fraudulent request: transaction not found');
            }

            if ($transaction->getStatus() !== $resp['transaction']['status']) {
                throw new Exception('Fraudulent transaction status');
            }

            $invoice = $transaction->getInvoice();
            $invoice = is_array($invoice) ? $invoice : [];

            // referenceId is written by this shop itself when the gateway is created
            // (PayrexxApiService::createPayrexxGateway()), so read back from the fetched
            // transaction it cannot be forged by a third party. Both positions are
            // consulted because the API exposes it at the top level while the invoice
            // object carries it as well, and which one is populated differs per
            // transaction type.
            $order_id = $transaction->getReferenceId() ?? '';
            if ($order_id === '') {
                $order_id = (string)($invoice['referenceId'] ?? '');
            }

            if (empty($order_id)) {
                $this->send_response('Webhook data incomplete');
            }

            if (!empty($this->prefix) && strpos($order_id, $this->prefix) === false) {
                $this->send_response('Prefix mismatch');
            }

            if (get_option(PAYREXX_CONFIGS_PREFIX . PaymentHelper::ORDER_NUMBER_REFERENCE_USED) === 'yes') {
                $order_id = $this->resolve_order_id($order_id, $invoice);
            } else {
                $arr = explode('_', $order_id);
                $order_id = end($arr);
            }

            // Check if subscription to handle accordingly.
            // The WooCommerce Subscriptions helpers are guarded the same way as in
            // SubscriptionBase::register_hooks() - without the plugin they raise an
            // \Error, which is not an \Exception and would escape as a bare HTTP 500.
            $subscriptions = [];
            $preAuthId = null;
            if (!empty($resp['transaction']['preAuthorizationId'])
                && function_exists('wcs_get_subscriptions_for_order')
                && class_exists('WC_Subscription')
            ) {
                $subscriptions = wcs_get_subscriptions_for_order($order_id, array('order_type' => 'any'));

                // $order_id is the subscription id in case of payment method change. In this case $subscriptions will be empty
                if (!$subscriptions) {
                    $subscription = function_exists('wcs_get_subscription') ? wcs_get_subscription($order_id) : false;
                    if (!$subscription) {
                        $this->send_response('Subscription no longer exists, nothing to process');
                    }
                    $subscriptions[] = $subscription;
                }

                // Identify the correct order_id
                // Automatic subscription payment > order_id is already valid and matches the referenceId. It must not be overwritten
                // Payment method change > $order_id is a subscriptionId and must be overwritten
                // Subscription renewal > $order_id is from an old order and must be overwritten
                $firstSubscription = reset($subscriptions);
                $order_id = $firstSubscription->get_last_order('ids', 'any');

                // The request's preAuthorizationId must not be persisted: Response\Transaction
                // has no such field, so it cannot be corroborated against Payrexx, and
                // OrderService stores it as 'payrexx_auth_transaction_id' - the id that
                // SubscriptionBase::scheduled_subscription_payment() later hands to
                // PayrexxApiService::chargeTransaction(), which charges it with our own API
                // key. The authorized transaction we just fetched is that pre-authorization,
                // so its own id is the only verifiable token.
                $preAuthId = $transaction->getId();
            }

            // PP-23279: one transaction settles one order. A replayed transaction
            // is processed on the order that already carries its uuid, not on the newest renewal.
            $transactionUuid = (string)$transaction->getUuid();
            $paidOrderId = $this->findOrderIdByTransactionUuid($transactionUuid);
            if ($paidOrderId !== null && $paidOrderId !== (int)$order_id) {
                wc_get_logger()->warning(
                    sprintf(
                        'Payrexx webhook: transaction %s already settled order %d, processing it there instead of order %s',
                        $transactionUuid,
                        $paidOrderId,
                        $order_id
                    ),
                    ['source' => 'payrexx']
                );
                $order_id = $paidOrderId;
            }

            // wc_get_order() is the HPOS-compatible factory - the plugin declares
            // custom_order_tables compatibility in woo-payrexx-gateway.php. new \WC_Order()
            // throws on an unloadable id instead of returning false, which made the
            // !$order guard below dead code and turned legitimate webhooks into HTTP 500.
            $order = wc_get_order($order_id);

            if (!$order) {
                if (in_array($transaction->getStatus(), [Transaction::CONFIRMED, Transaction::REFUNDED, Transaction::PARTIALLY_REFUNDED], true)) {
                    wc_get_logger()->warning(
                        sprintf('Payrexx webhook: order %s not found for a %s transaction', $order_id, $transaction->getStatus()),
                        ['source' => 'payrexx']
                    );
                }
                $this->send_response('Order no longer exists, nothing to process');
            }

            $orderTotal = round(floatval($order->get_total('edit')), 2);
            $newTransactionStatus = $transaction->getStatus();

            // GET /Transaction strips invoice.paymentRequestId, so the gateway is taken from the order meta the
            // shop wrote itself and only trusted if it actually contains the fetched transaction.
            $isGatewayUnreachable = false;
            $orderGateway = $this->fetchOrderGateway($order, $isGatewayUnreachable);
            $isOrderGatewayTransaction = $orderGateway !== null
                && $this->isTransactionOfGateway($orderGateway, $transaction);

            // A confirmed transaction can also be a partial payment (with bank transfer).
            // Therefore the new correct status must be determined.
            if (in_array($newTransactionStatus, [Transaction::CONFIRMED, Transaction::REFUNDED, Transaction::PARTIALLY_REFUNDED])) {
                $confirmedAmount = null;
                $refundedAmount = 0.0;
                if ($isOrderGatewayTransaction) {
                    $confirmedAmount = StatusUtil::getAmountByStatusAndGateway($orderGateway, [Transaction::CONFIRMED]);
                    $refundedAmount = StatusUtil::getAmountByStatusAndGateway($orderGateway, [Transaction::PARTIALLY_REFUNDED, Transaction::REFUNDED]);
                } elseif ($newTransactionStatus === Transaction::CONFIRMED) {
                    // A transaction charged directly against a pre-authorization carries no
                    // gateway, so getPayrexxGateway('') would throw and the renewal would never
                    // settle. The reconciliation must not be skipped either - that was the
                    // second half of the bypass - so the transaction's own amount is used.
                    // getAmount() is in cents, mirroring createPayrexxGateway()'s setAmount().
                    $confirmedAmount = round(($transaction->getAmount()) / 100, 2);
                }

                if ($confirmedAmount !== null) {
                    $newTransactionStatus = StatusUtil::determineNewOrderStatus($orderTotal, $confirmedAmount, $refundedAmount);

                    // Only for a plain payment: after a refund the amounts differ by design.
                    if ($transaction->getStatus() === Transaction::CONFIRMED && AmountUtil::toCents($refundedAmount) === 0) {
                        $this->note_amount_mismatch($order, $orderTotal, $confirmedAmount, $newTransactionStatus === Transaction::CONFIRMED);
                    }
                }
            }

            // Marking a Payrexx Pay bank transfer invoice as paid in the merchant backend cancels the open
            // waiting transaction, which would otherwise cancel an already paid order. Treat it as confirmed.
            $payment = $transaction->getPayment();
            if ($newTransactionStatus === Transaction::CANCELLED
                && is_array($payment)
                && ($payment['brand'] ?? '') === self::BRAND_BANK_TRANSFER
                && $transaction->getPsp() === self::PSP_NATIVE
                && in_array(($payment['invoicePaymentStatus'] ?? null), ['paid', 'overpaid'], true)
            ) {
                $newTransactionStatus = Transaction::CONFIRMED;
            }

            // WooCommerce reuses a pending order across checkouts, so a stale transaction may arrive after the
            // order was re-paid another way. Only statuses that would cancel or fail the order are ignored, and
            // only after the remapping above, so a late payment still settles the order.
            if (in_array($newTransactionStatus, self::CANCELLING_STATUSES, true)
                && empty($subscriptions)
                && $order->get_type() === 'shop_order'
            ) {
                if (!$this->order_service->isPayrexxOrder($order)) {
                    $this->send_response('Order is no longer paid via Payrexx, nothing to process');
                }
                // The order may still be payable with another bill, so do not cancel it unchecked.
                if ($isGatewayUnreachable) {
                    throw new Exception('Gateway of the order could not be loaded, order is not cancelled');
                }
                // Without a stored or existing gateway there is nothing to compare against.
                if ($orderGateway !== null && !$isOrderGatewayTransaction) {
                    $this->send_response('Transaction belongs to a previous gateway of this order, nothing to process');
                }
                // The payment page can be submitted more than once: the order stays payable with the other bill.
                if ($orderGateway !== null
                    && array_diff_key(StatusUtil::getOpenBillTransactions($orderGateway), [(int)$transaction->getId() => true])
                ) {
                    $this->send_response('Order has another open bill, nothing to process');
                }
            }

            $this->order_service->handleTransactionStatus($order, $subscriptions, $newTransactionStatus, $transactionUuid, $preAuthId);
            // A renewal order can carry the gateway id copied from its parent order.
            if ($orderGateway !== null
                && empty($subscriptions)
                && ($isOrderGatewayTransaction || $orderGateway->getReferenceId() === $transaction->getReferenceId())
            ) {
                $this->cancel_duplicate_bills($order, $orderGateway, $transaction, $newTransactionStatus);
            }
            $this->send_response('Success: Processed webhook response');

        } catch (Throwable $e) {
            // \Throwable, not \Exception: the SDK models declare typed properties, so an
            // API response missing uuid or id raises an \Error rather than an \Exception.
            throw new Exception('Error: ' . $e->getMessage());
        }
    }

    /**
     * PP-23028: Payrexx creates another bill each time the payment page is submitted. A new bill replaces
     * the older ones, and a paid order needs none of them any more.
     *
     * @param \WC_Order $order woocommerce order.
     * @param Gateway $orderGateway current gateway of the order.
     * @param Transaction $transaction fetched transaction.
     * @param string $newTransactionStatus status after the reconciliation with the order total.
     */
    private function cancel_duplicate_bills($order, Gateway $orderGateway, Transaction $transaction, string $newTransactionStatus): void
    {
        $transactionId = (int)$transaction->getId();
        if ($newTransactionStatus === Transaction::CONFIRMED) {
            $cancelled = $this->payrexx_api_service->cancelOpenBills($orderGateway);
        } elseif (isset(StatusUtil::getOpenBillTransactions($orderGateway)[$transactionId])) {
            $cancelled = $this->payrexx_api_service->cancelOpenBills($orderGateway, $transactionId);
        } else {
            return;
        }

        if (!$cancelled) {
            PaymentHelper::addCancelFailedNote($order);
        }
    }

    /**
     * Leaves a note on the order when the confirmed amount and the order total differ,
     * so the merchant sees why an order was marked paid anyway or stayed on hold (PP-20828).
     * Not logged as a warning: a partial bank transfer payment is a regular case.
     *
     * @param \WC_Order $order woocommerce order.
     * @param float $orderTotal order total.
     * @param float $paidAmount confirmed amount.
     * @param bool $paid whether the order is treated as paid.
     */
    private function note_amount_mismatch($order, float $orderTotal, float $paidAmount, bool $paid): void
    {
        $differenceCents = AmountUtil::toCents($paidAmount) - AmountUtil::toCents($orderTotal);
        if ($differenceCents === 0) {
            return;
        }

        $currency = $order->get_currency();
        $amounts = sprintf(
            '%s %s (order total %s %s, difference %+.2f)',
            $currency,
            number_format($paidAmount, 2, '.', ''),
            $currency,
            number_format($orderTotal, 2, '.', ''),
            $differenceCents / 100
        );

        $note = $paid
            ? 'Payrexx: confirmed payment of ' . $amounts . ' - order treated as paid.'
            : 'Payrexx: confirmed payment of ' . $amounts . ' does not cover the order - left on hold, please check.';

        // Retried or duplicate webhooks must not repeat the same note.
        foreach (wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'internal']) as $existing) {
            if ($existing->content === $note) {
                return;
            }
        }
        $order->add_order_note($note);
    }

    /**
     * @param string $transactionUuid payrexx transaction uuid.
     * @return int|null id of the order this transaction already paid
     */
    private function findOrderIdByTransactionUuid(string $transactionUuid): ?int
    {
        if ($transactionUuid === '') {
            return null;
        }

        $orderIds = wc_get_orders([
            'transaction_id' => $transactionUuid,
            'type' => 'shop_order',
            'status' => array_keys(wc_get_order_statuses()),
            'limit' => 1,
            'return' => 'ids',
        ]);

        return $orderIds ? (int)reset($orderIds) : null;
    }

    /**
     * Once a shop has sent a reference other than the order id, the reference can no longer be parsed
     * into an order id. The order id is taken from custom_field_1 of the fetched transaction instead
     * (a pre-authorization charge copies it) and only trusted if the order's own reference matches.
     * Without custom_field_1 the reference is only parsed if it has the form [prefix_]id.
     *
     * @param string $reference referenceId of the fetched transaction.
     * @param array $invoice invoice of the fetched transaction.
     * @return string order id, '' if no order matches.
     */
    private function resolve_order_id(string $reference, array $invoice): string
    {
        $arr = explode('_', $reference);
        $parsedOrderId = (string)end($arr);

        $candidateId = '';
        foreach ($invoice['customFields'] ?? [] as $field) {
            if (($field['type'] ?? '') === 'custom_field_1') {
                $candidateId = (string)($field['value'] ?? '');
                break;
            }
        }
        if (!ctype_digit($candidateId)) {
            // Without custom_field_1 only an id reference can be parsed: an order number like R-2026_0007
            // would otherwise resolve to order 7.
            $legacyReference = $parsedOrderId;
            if (!empty($this->prefix)) {
                $legacyReference = $this->prefix . '_' . $parsedOrderId;
            }
            if ($reference === $legacyReference) {
                return $parsedOrderId;
            }
            return '';
        }

        $order = wc_get_order($candidateId);
        if ($order) {
            $storedReference = (string)$order->get_meta(PaymentHelper::ORDER_REFERENCE_META, true);
            if ($storedReference === $reference || $parsedOrderId === $candidateId) {
                return $candidateId;
            }
        }

        // A payment method change sends the last order as custom_field_1 but the subscription id as reference.
        $subscription = wc_get_order($parsedOrderId);
        if ($subscription && $subscription->get_type() === 'shop_subscription') {
            return $parsedOrderId;
        }

        return '';
    }

    /**
     * @param \WC_Order $order woocommerce order.
     * @param bool $isUnreachable set to true if the gateway may exist but could not be loaded.
     * @return Gateway|null
     */
    private function fetchOrderGateway($order, bool &$isUnreachable): ?Gateway
    {
        $orderGatewayId = (int)$order->get_meta('payrexx_gateway_id', true);
        if ($orderGatewayId <= 0) {
            return null;
        }

        try {
            return $this->payrexx_api_service->getPayrexxGateway($orderGatewayId);
        } catch (Exception $e) {
            $isUnreachable = $e->getCode() !== 404;
            return null;
        }
    }

    /**
     * @param Gateway $gateway payrexx gateway.
     * @param Transaction $transaction fetched transaction.
     * @return bool
     */
    private function isTransactionOfGateway(Gateway $gateway, Transaction $transaction): bool
    {
        foreach ($gateway->getInvoices() ?? [] as $invoice) {
            foreach ($invoice['transactions'] ?? [] as $gatewayTransaction) {
                if ((int)($gatewayTransaction['id'] ?? 0) === (int)$transaction->getId()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns webhook response.
     *
     * @param string $message success or error message.
     * @param array $data response data.
     * @param string|int $response_code response code.
     */
    private function send_response($message, $data = [], $response_code = 200)
    {
        $response['message'] = $message;
        if (!empty($data)) {
            $response['data'] = $data;
        }
        echo wp_json_encode($response);
        http_response_code($response_code);
        die;
    }
}
