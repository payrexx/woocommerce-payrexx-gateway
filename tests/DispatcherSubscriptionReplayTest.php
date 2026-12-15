<?php

declare(strict_types=1);

/**
 * PP-23279 — a webhook carrying transaction[preAuthorizationId] routes the fetched
 * transaction to the subscription's newest order, because a charge made against a
 * pre-authorization keeps the referenceId of the order that created it. Replaying a
 * transaction that already paid an order must not pay a renewal a second time; a real
 * renewal charge (always a new transaction) must still settle the renewal.
 *
 * Drives the REAL Dispatcher + OrderService with WP/WCS/Payrexx stubs (no PHPUnit in this
 * plugin). send_response() ends with die, so every scenario runs in its own child process
 * and reports the outcome from a shutdown function.
 *
 * Run:
 *   php tests/DispatcherSubscriptionReplayTest.php
 */

use Payrexx\Models\Response\Transaction;
use PayrexxPaymentGateway\Service\OrderService;
use PayrexxPaymentGateway\Webhook\Dispatcher;

require __DIR__ . '/../vendor/autoload.php';

const PARENT_ORDER_ID = 100;
const EARLIER_RENEWAL_ID = 150;
const RENEWAL_ID = 200;
const PARENT_GATEWAY_ID = 300;

// Parent order 100 was paid by transaction 1, renewal 150 by the charge 5, renewal 200 is the newest order.
$defaultOrders = [
    PARENT_ORDER_ID => ['status' => 'processing', 'transaction_id' => 'uuid-1', 'gateway_id' => PARENT_GATEWAY_ID],
    EARLIER_RENEWAL_ID => ['status' => 'processing', 'transaction_id' => 'uuid-5', 'gateway_id' => 0],
    RENEWAL_ID => ['status' => 'pending', 'transaction_id' => '', 'gateway_id' => 0],
];

$untouched = ['status' => null, 'paid' => false];

$scenarios = [
    'replayed parent transaction does not pay the pending renewal' => [
        'transaction' => ['id' => 1, 'status' => Transaction::CONFIRMED],
        'expect' => [PARENT_ORDER_ID => $untouched, RENEWAL_ID => $untouched],
    ],
    'replayed parent transaction does not pay a failed renewal' => [
        'orders' => [RENEWAL_ID => ['status' => 'failed']],
        'transaction' => ['id' => 1, 'status' => Transaction::CONFIRMED],
        'expect' => [PARENT_ORDER_ID => $untouched, RENEWAL_ID => $untouched],
    ],
    'replayed parent transaction does not pay a renewal that copied the parent gateway id' => [
        'orders' => [RENEWAL_ID => ['gateway_id' => PARENT_GATEWAY_ID]],
        'transaction' => ['id' => 1, 'status' => Transaction::CONFIRMED],
        'expect' => [PARENT_ORDER_ID => $untouched, RENEWAL_ID => $untouched],
    ],
    'replayed charge of an earlier renewal does not pay the newest renewal' => [
        'transaction' => ['id' => 5, 'status' => Transaction::CONFIRMED],
        'expect' => [EARLIER_RENEWAL_ID => $untouched, RENEWAL_ID => $untouched],
    ],
    'replayed parent transaction without the flag leaves both orders alone' => [
        'flag' => false,
        'transaction' => ['id' => 1, 'status' => Transaction::CONFIRMED],
        'expect' => [PARENT_ORDER_ID => $untouched, RENEWAL_ID => $untouched],
    ],
    'new renewal charge pays the pending renewal' => [
        'transaction' => ['id' => 7, 'status' => Transaction::CONFIRMED],
        'expect' => [
            PARENT_ORDER_ID => $untouched,
            RENEWAL_ID => ['status' => null, 'paid' => true, 'transaction_id' => 'uuid-7'],
        ],
    ],
    'new renewal charge pays a renewal that failed before (retry)' => [
        'orders' => [RENEWAL_ID => ['status' => 'failed']],
        'transaction' => ['id' => 7, 'status' => Transaction::CONFIRMED],
        'expect' => [RENEWAL_ID => ['paid' => true, 'transaction_id' => 'uuid-7']],
    ],
    'retried renewal webhook after the renewal was paid is a no-op' => [
        'orders' => [RENEWAL_ID => ['status' => 'processing', 'transaction_id' => 'uuid-7']],
        'transaction' => ['id' => 7, 'status' => Transaction::CONFIRMED],
        'expect' => [RENEWAL_ID => $untouched],
    ],
    'refund of the parent transaction refunds the parent, not the paid renewal' => [
        'orders' => [RENEWAL_ID => ['status' => 'processing', 'transaction_id' => 'uuid-7']],
        'transaction' => ['id' => 1, 'status' => Transaction::REFUNDED],
        // StatusUtil: a refund is its own transaction on the gateway, with a negative amount.
        'gateway_transactions' => [
            ['id' => 1, 'status' => Transaction::CONFIRMED, 'amount' => 1800],
            ['id' => 9, 'status' => Transaction::REFUNDED, 'amount' => -1800],
        ],
        'expect' => [
            PARENT_ORDER_ID => ['status' => 'refunded', 'paid' => false],
            RENEWAL_ID => $untouched,
        ],
    ],
];

/* ------------------------------------------------------------- Parent runner */

if (!isset($argv[1])) {
    $passed = 0;
    $failed = 0;
    foreach (array_keys($scenarios) as $name) {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($name) . ' 2>&1');
        $lines = array_filter(explode("\n", trim((string) $output)));
        $result = json_decode((string) end($lines), true);

        $errors = [];
        if (!is_array($result)) {
            $errors[] = 'no result, output: ' . trim((string) $output);
        } elseif ($result['message'] !== 'Success: Processed webhook response') {
            $errors[] = 'message: ' . var_export($result['message'], true);
        } else {
            foreach ($scenarios[$name]['expect'] as $orderId => $expectations) {
                foreach ($expectations as $key => $expected) {
                    $actual = $result['orders'][$orderId][$key] ?? null;
                    if ($actual !== $expected) {
                        $errors[] = "order $orderId $key: expected " . var_export($expected, true) . ', got ' . var_export($actual, true);
                    }
                }
            }
        }

        if ($errors) {
            $failed++;
            echo "  FAIL  $name\n        -> " . implode("\n        -> ", $errors) . "\n";
        } else {
            $passed++;
            echo "  PASS  $name\n";
        }
    }
    echo "\n$passed passed, $failed failed\n";
    exit($failed > 0 ? 1 : 0);
}

/* ------------------------------------------------------ Child: one scenario */

$scenario = $scenarios[$argv[1]];

function __($text, $domain = 'default')
{
    return $text;
}

function apply_filters($tag, $value)
{
    return $value;
}

function wp_clear_scheduled_hook($hook, $args = [])
{
}

function wp_json_encode($data)
{
    $GLOBALS['px_test_response'] = $data['message'] ?? null;
    return '';
}

function wc_get_order($orderId)
{
    return $GLOBALS['px_test_orders'][(int) $orderId] ?? false;
}

function wc_get_orders($args)
{
    $ids = [];
    foreach ($GLOBALS['px_test_orders'] as $order) {
        if ($order->get_transaction_id() !== '' && $order->get_transaction_id() === ($args['transaction_id'] ?? null)) {
            $ids[] = $order->get_id();
        }
    }
    return $ids;
}

function wc_get_order_statuses()
{
    return ['wc-pending' => 'Pending payment'];
}

function wc_get_order_notes($args)
{
    return [];
}

function wc_get_logger()
{
    return new class {
        public function warning($message, $context = [])
        {
        }
    };
}

function WC()
{
    return (object) ['cart' => new class {
        public function empty_cart()
        {
        }
    }];
}

class WC_Subscription
{
    public function get_last_order($return = 'ids', $type = 'any')
    {
        return RENEWAL_ID;
    }

    public function update_meta_data($key, $value)
    {
    }

    public function save()
    {
    }
}

function wcs_get_subscriptions_for_order($order, $args = [])
{
    return [new WC_Subscription()];
}

function wcs_order_contains_subscription($order, $orderType = 'parent')
{
    return true;
}

require __DIR__ . '/../src/Service/OrderService.php';
require __DIR__ . '/../src/Util/AmountUtil.php';
require __DIR__ . '/../src/Util/StatusUtil.php';
require __DIR__ . '/../src/Webhook/Dispatcher.php';

if (!class_exists('WC_Order')) {
    class WC_Order
    {
    }
}

class FakeOrder extends WC_Order
{
    public ?string $updated_status = null;
    public bool $paid = false;

    public function __construct(
        private int $id,
        private string $status,
        private int $gateway_id,
        private string $transaction_id
    ) {
    }

    public function get_id()
    {
        return $this->id;
    }

    public function get_type()
    {
        return 'shop_order';
    }

    public function get_status()
    {
        return $this->status;
    }

    public function get_payment_method()
    {
        return 'payrexx_visa';
    }

    public function get_meta($key, $single = true)
    {
        return $key === 'payrexx_gateway_id' ? $this->gateway_id : '';
    }

    public function get_transaction_id()
    {
        return $this->transaction_id;
    }

    public function get_total($context = 'view')
    {
        return '18.00';
    }

    public function get_currency()
    {
        return 'CHF';
    }

    public function add_order_note($note)
    {
    }

    public function update_status($status, $note = '')
    {
        $this->updated_status = $status;
    }

    public function payment_complete($transactionId = '')
    {
        $this->paid = true;
        $this->transaction_id = $transactionId;
    }
}

class FakeApiService
{
    public function __construct(private array $gatewayTransactions)
    {
    }

    public function getPayrexxTransaction($id)
    {
        return $GLOBALS['px_test_transaction'];
    }

    public function getPayrexxGateway($gatewayId)
    {
        // The parent order's gateway holds the first payment only; renewal charges are on no gateway.
        $gateway = new \Payrexx\Models\Response\Gateway();
        $gateway->setInvoices([
            ['transactions' => $this->gatewayTransactions],
        ]);
        return $gateway;
    }
}

$GLOBALS['px_test_orders'] = [];
foreach ($defaultOrders as $orderId => $orderData) {
    $orderData = ($scenario['orders'][$orderId] ?? []) + $orderData;
    $GLOBALS['px_test_orders'][$orderId] = new FakeOrder(
        $orderId,
        $orderData['status'],
        $orderData['gateway_id'],
        $orderData['transaction_id']
    );
}

$transactionData = $scenario['transaction'];
$transaction = new Transaction();
$transaction->setId($transactionData['id']);
$transaction->setUuid('uuid-' . $transactionData['id']);
$transaction->setStatus($transactionData['status']);
// A charge against the pre-authorization keeps the referenceId of the parent order.
$transaction->setReferenceId((string) PARENT_ORDER_ID);
$transaction->setInvoice(['referenceId' => (string) PARENT_ORDER_ID]);
$transaction->setAmount(1800);
$transaction->setPsp('Credorax');
$transaction->setPayment([]);

$_REQUEST = ['transaction' => ['id' => $transactionData['id'], 'status' => $transactionData['status']]];
if ($scenario['flag'] ?? true) {
    $_REQUEST['transaction']['preAuthorizationId'] = 1;
}

register_shutdown_function(function () {
    $orders = [];
    foreach ($GLOBALS['px_test_orders'] as $orderId => $order) {
        $orders[$orderId] = [
            'status' => $order->updated_status,
            'paid' => $order->paid,
            'transaction_id' => $order->get_transaction_id(),
        ];
    }
    echo "\n" . json_encode([
        'message' => $GLOBALS['px_test_response'] ?? null,
        'orders' => $orders,
    ]) . "\n";
});

$GLOBALS['px_test_transaction'] = $transaction;

$dispatcher = new Dispatcher(
    new FakeApiService($scenario['gateway_transactions'] ?? [
        ['id' => 1, 'status' => Transaction::CONFIRMED, 'amount' => 1800],
    ]),
    new OrderService(),
    ''
);
$dispatcher->check_webhook_response();
