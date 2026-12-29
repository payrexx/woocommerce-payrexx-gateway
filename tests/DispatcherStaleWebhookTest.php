<?php

declare(strict_types=1);

/**
 * PP-20982 — WooCommerce reuses a pending order across checkouts, so a transaction of an
 * earlier attempt can arrive after the order was re-paid another way. Such a stale webhook
 * must not cancel/fail the order, but a stale webhook in which money moved must still be
 * processed exactly as before.
 *
 * PP-23028 — Payrexx creates another purchase on account bill each time the payment page is
 * submitted: a new bill replaces the older ones, a paid order needs none of them any more, and
 * a cancelled duplicate must not cancel the order.
 *
 * Drives the REAL Dispatcher + OrderService with WP/Payrexx stubs (no PHPUnit in this
 * plugin). send_response() ends with die, so every scenario runs in its own child process
 * and reports the outcome from a shutdown function.
 *
 * Run:
 *   php tests/DispatcherStaleWebhookTest.php
 */

use Payrexx\Models\Response\Transaction;
use PayrexxPaymentGateway\Service\OrderService;
use PayrexxPaymentGateway\Webhook\Dispatcher;

require __DIR__ . '/../vendor/autoload.php';

const CURRENT_GATEWAY_ID = 200;
const CURRENT_TRANSACTION_ID = 2;
const STALE_TRANSACTION_ID = 1;

function bill(int $id, string $status = Transaction::WAITING, string $billStatus = 'waiting', array $override = []): array
{
    return $override + [
        'id' => $id,
        'status' => $status,
        'amount' => 1800,
        'psp' => 'Native_PSP',
        'payment' => ['brand' => 'bank-transfer', 'invoicePaymentStatus' => $billStatus],
    ];
}

$scenarios = [
    'stale confirmed, order pending' => [
        'transaction' => ['status' => Transaction::CONFIRMED],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'stale confirmed, order re-paid via BACS (on-hold)' => [
        'order' => ['status' => 'on-hold', 'payment_method' => 'bacs'],
        'transaction' => ['status' => Transaction::CONFIRMED],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'stale paid bank-transfer invoice (cancelled -> confirmed)' => [
        'transaction' => [
            'status' => Transaction::CANCELLED,
            'psp' => 'Native_PSP',
            'payment' => ['brand' => 'bank-transfer', 'invoicePaymentStatus' => 'paid'],
        ],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'stale refunded, order paid' => [
        'order' => ['status' => 'processing', 'transaction_id' => 'uuid-b'],
        'transaction' => ['status' => Transaction::REFUNDED],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'refunded'],
    ],
    'stale partially-refunded, order paid' => [
        'order' => ['status' => 'processing', 'transaction_id' => 'uuid-b'],
        'transaction' => ['status' => Transaction::PARTIALLY_REFUNDED, 'amount' => 900],
        'expect' => ['message' => 'Success: Processed webhook response'],
    ],
    'stale waiting, order pending' => [
        'transaction' => ['status' => Transaction::WAITING],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'on-hold'],
    ],
    'stale cancelled, order pending' => [
        'transaction' => ['status' => Transaction::CANCELLED],
        'expect' => ['message' => 'Transaction belongs to a previous gateway of this order, nothing to process', 'status' => null],
    ],
    'stale expired, order pending' => [
        'transaction' => ['status' => Transaction::EXPIRED],
        'expect' => ['message' => 'Transaction belongs to a previous gateway of this order, nothing to process', 'status' => null],
    ],
    'stale declined, order pending' => [
        'transaction' => ['status' => Transaction::DECLINED],
        'expect' => ['message' => 'Transaction belongs to a previous gateway of this order, nothing to process', 'status' => null],
    ],
    'stale error, order pending' => [
        'transaction' => ['status' => Transaction::ERROR],
        'expect' => ['message' => 'Transaction belongs to a previous gateway of this order, nothing to process', 'status' => null],
    ],
    'stale expired, order re-paid via BACS (on-hold)' => [
        'order' => ['status' => 'on-hold', 'payment_method' => 'bacs'],
        'transaction' => ['status' => Transaction::EXPIRED],
        'expect' => ['message' => 'Order is no longer paid via Payrexx, nothing to process', 'status' => null],
    ],
    'current gateway cancelled, order pending' => [
        'transaction' => ['status' => Transaction::CANCELLED, 'id' => CURRENT_TRANSACTION_ID],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'cancelled'],
    ],
    'bank transfer, first of two partial payments confirmed' => [
        'transaction' => ['status' => Transaction::CONFIRMED, 'id' => CURRENT_TRANSACTION_ID, 'amount' => 900],
        'gateway_transactions' => [
            ['id' => CURRENT_TRANSACTION_ID, 'status' => Transaction::CONFIRMED, 'amount' => 900],
        ],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'on-hold', 'paid' => false],
    ],
    'bank transfer, second of two partial payments confirmed' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => ['status' => Transaction::CONFIRMED, 'id' => CURRENT_TRANSACTION_ID, 'amount' => 900],
        'gateway_transactions' => [
            ['id' => 3, 'status' => Transaction::CONFIRMED, 'amount' => 900],
            ['id' => CURRENT_TRANSACTION_ID, 'status' => Transaction::CONFIRMED, 'amount' => 900],
        ],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'no gateway stored on the order, expired' => [
        'order' => ['gateway_id' => 0],
        'transaction' => ['status' => Transaction::EXPIRED],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'cancelled'],
    ],
    'stored gateway deleted, expired' => [
        'gateway_fetch_error' => 404,
        'transaction' => ['status' => Transaction::EXPIRED],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'cancelled'],
    ],
    'API not reachable, duplicate bill cancelled' => [
        'gateway_fetch_error' => 0,
        'order' => ['status' => 'on-hold'],
        'transaction' => ['status' => Transaction::CANCELLED],
        'expect' => ['message' => 'Error: Gateway of the order could not be loaded, order is not cancelled', 'status' => null],
    ],
    'API not reachable, confirmed' => [
        'gateway_fetch_error' => 500,
        'order' => ['status' => 'on-hold'],
        'transaction' => ['status' => Transaction::CONFIRMED],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'subscription renewal charged via pre-authorization, confirmed' => [
        'subscription' => true,
        'transaction' => ['status' => Transaction::CONFIRMED],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'subscription renewal charged via pre-authorization, expired' => [
        'subscription' => true,
        'transaction' => ['status' => Transaction::EXPIRED],
        'expect' => ['message' => 'Success: Processed webhook response', 'status' => 'failed'],
    ],
    'order number reference used, confirmed' => [
        'order_number_reference_used' => true,
        'reference' => 'R-2026_0007',
        'order' => ['reference' => 'R-2026_0007'],
        'transaction' => ['status' => Transaction::CONFIRMED, 'id' => CURRENT_TRANSACTION_ID],
        'gateway_transactions' => [
            ['id' => CURRENT_TRANSACTION_ID, 'status' => Transaction::CONFIRMED, 'amount' => 1800],
        ],
        'expect' => ['message' => 'Success: Processed webhook response', 'paid' => true],
    ],
    'order number reference used, reference of another order' => [
        'order_number_reference_used' => true,
        'reference' => 'R-2026_0008',
        'order' => ['reference' => 'R-2026_0007'],
        'transaction' => ['status' => Transaction::CONFIRMED, 'id' => CURRENT_TRANSACTION_ID],
        'expect' => ['message' => 'Order no longer exists, nothing to process', 'paid' => false],
    ],
    'single bill, waiting' => [
        'transaction' => bill(2),
        'gateway_transactions' => [bill(2)],
        'expect' => ['status' => 'on-hold', 'cancelled' => []],
    ],
    'single bill, paid' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(2, Transaction::CONFIRMED, 'paid'),
        'gateway_transactions' => [bill(2, Transaction::CONFIRMED, 'paid')],
        'expect' => ['paid' => true, 'cancelled' => []],
    ],
    'second bill, waiting: older bill is cancelled' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(3),
        'gateway_transactions' => [bill(2), bill(3)],
        'expect' => ['status' => null, 'cancelled' => [2]],
    ],
    'webhook of the first bill arrives after the second bill' => [
        'transaction' => bill(2),
        'gateway_transactions' => [bill(2), bill(3)],
        'expect' => ['status' => 'on-hold', 'cancelled' => []],
    ],
    'second bill paid: first bill is cancelled' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(3, Transaction::CONFIRMED, 'paid'),
        'gateway_transactions' => [bill(2), bill(3, Transaction::CONFIRMED, 'paid')],
        'expect' => ['paid' => true, 'cancelled' => [2]],
    ],
    'first bill paid: second bill is cancelled' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(2, Transaction::CONFIRMED, 'paid'),
        'gateway_transactions' => [bill(2, Transaction::CONFIRMED, 'paid'), bill(3)],
        'expect' => ['paid' => true, 'cancelled' => [3]],
    ],
    'bill of a previous gateway paid: current bill is cancelled' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(1, Transaction::CONFIRMED, 'paid'),
        'gateway_transactions' => [bill(3)],
        'expect' => ['paid' => true, 'cancelled' => [3]],
    ],
    'gateway belongs to another order: its bill is kept' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(1, Transaction::CONFIRMED, 'paid'),
        'gateway_reference' => '41',
        'gateway_transactions' => [bill(3)],
        'expect' => ['paid' => true, 'cancelled' => []],
    ],
    'partial payment: no bill is cancelled' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(4, Transaction::CONFIRMED, 'partially-paid', ['amount' => 900]),
        'gateway_transactions' => [
            bill(2, Transaction::WAITING, 'partially-paid', ['amount' => 900]),
            bill(4, Transaction::CONFIRMED, 'partially-paid', ['amount' => 900]),
            bill(3),
        ],
        'expect' => ['paid' => false, 'cancelled' => []],
    ],
    'older bill already partially paid or paid: kept' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(4),
        'gateway_transactions' => [
            bill(1, Transaction::WAITING, 'paid'),
            bill(2, Transaction::WAITING, 'partially-paid'),
            bill(3, Transaction::CONFIRMED, 'paid'),
            bill(4),
        ],
        'expect' => ['cancelled' => []],
    ],
    'waiting transaction of another payment method: kept' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(3),
        'gateway_transactions' => [
            bill(1, Transaction::WAITING, '', ['payment' => ['brand' => 'crypto']]),
            bill(2, Transaction::WAITING, 'waiting', ['psp' => 'Invoice']),
            bill(3),
        ],
        'expect' => ['cancelled' => []],
    ],
    'older bill cannot be cancelled: note on the order' => [
        'order' => ['status' => 'on-hold'],
        'cancel_fails' => true,
        'transaction' => bill(3),
        'gateway_transactions' => [bill(2), bill(3)],
        'expect' => ['cancelled' => [2], 'notes' => 1],
    ],
    'duplicate bill cancelled: order stays on hold' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(2, Transaction::CANCELLED, 'unpaid'),
        'gateway_transactions' => [bill(2, Transaction::CANCELLED, 'unpaid'), bill(3)],
        'expect' => ['message' => 'Order has another open bill, nothing to process', 'status' => null, 'cancelled' => []],
    ],
    'last open bill cancelled: order is cancelled' => [
        'order' => ['status' => 'on-hold'],
        'transaction' => bill(3, Transaction::CANCELLED, 'unpaid'),
        'gateway_transactions' => [bill(2, Transaction::CANCELLED, 'unpaid'), bill(3, Transaction::CANCELLED, 'unpaid')],
        'expect' => ['status' => 'cancelled', 'cancelled' => []],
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
        } else {
            foreach ($scenarios[$name]['expect'] as $key => $expected) {
                if (($result[$key] ?? null) !== $expected) {
                    $errors[] = $key . ': expected ' . var_export($expected, true) . ', got ' . var_export($result[$key] ?? null, true);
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
$GLOBALS['scenario'] = $scenario;

function __($text, $domain = 'default')
{
    return $text;
}

function apply_filters($tag, $value)
{
    return $value;
}

const PAYREXX_CONFIGS_PREFIX = 'payrexx_configs_';

// The order-number lookup stays off unless a scenario turns it on, so the original reference parsing is covered.
function get_option($option, $default = false)
{
    if ($option === PAYREXX_CONFIGS_PREFIX . 'order_number_reference_used') {
        return !empty($GLOBALS['scenario']['order_number_reference_used']) ? 'yes' : $default;
    }
    return $default;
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
    // Only the scenario's order exists (id 42).
    if (!empty($GLOBALS['scenario']['order_number_reference_used']) && (string) $orderId !== '42') {
        return false;
    }
    return $GLOBALS['px_test_order'];
}

function wc_get_orders($args)
{
    $order = $GLOBALS['px_test_order'];
    return $order->get_transaction_id() === ($args['transaction_id'] ?? null) ? [$order->get_id()] : [];
}

function wc_get_order_statuses()
{
    return ['wc-pending' => 'Pending payment'];
}

function wc_get_order_notes($args = [])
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

if (!empty($scenario['subscription'])) {
    // Renewals are charged against the pre-authorization, so their transaction is on none of the order's gateways.
    class WC_Subscription
    {
        public function get_last_order($return = 'ids', $type = 'any')
        {
            return 42;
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
}

require __DIR__ . '/../src/Helper/PaymentHelper.php';
require __DIR__ . '/../src/Service/OrderService.php';
require __DIR__ . '/../src/Service/PayrexxApiService.php';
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
    public int $notes = 0;

    public function __construct(
        private string $status,
        private string $payment_method,
        private int $gateway_id,
        private string $transaction_id,
        private string $reference = ''
    ) {
    }

    public function get_id()
    {
        return 42;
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
        return $this->payment_method;
    }

    public function get_meta($key, $single = true)
    {
        if ($key === 'payrexx_reference') {
            return $this->reference;
        }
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
        $this->notes++;
    }

    public function update_status($status, $note = '')
    {
        $this->updated_status = $status;
    }

    public function payment_complete($transactionId = '')
    {
        $this->paid = true;
    }
}

class FakeApiService extends \PayrexxPaymentGateway\Service\PayrexxApiService
{
    public array $cancelled = [];

    public function __construct(
        private Transaction $transaction,
        private ?int $gatewayFetchError,
        private array $gatewayTransactions
    ) {
    }

    protected function cancelTransaction(int $transactionId): bool
    {
        $this->cancelled[] = $transactionId;
        return empty($GLOBALS['scenario']['cancel_fails']);
    }

    public function getPayrexxTransaction(int $id): ?Transaction
    {
        return $this->transaction;
    }

    public function getPayrexxGateway($gatewayId)
    {
        if ($this->gatewayFetchError !== null) {
            throw new Exception('No gateway found by ID: ' . $gatewayId, $this->gatewayFetchError);
        }

        $gateway = new \Payrexx\Models\Response\Gateway();
        $gateway->setReferenceId($GLOBALS['scenario']['gateway_reference'] ?? '42');
        $gateway->setInvoices([
            ['transactions' => $this->gatewayTransactions],
        ]);
        return $gateway;
    }
}

$orderData = ($scenario['order'] ?? []) + [
    'status' => 'pending',
    'payment_method' => 'payrexx_twint',
    'gateway_id' => CURRENT_GATEWAY_ID,
    'transaction_id' => '',
    'reference' => '',
];
$GLOBALS['px_test_order'] = new FakeOrder(
    $orderData['status'],
    $orderData['payment_method'],
    $orderData['gateway_id'],
    $orderData['transaction_id'],
    $orderData['reference']
);

$transactionData = $scenario['transaction'] + [
    'id' => STALE_TRANSACTION_ID,
    'amount' => 1800,
    'psp' => 'Twint',
    'payment' => [],
];
$transaction = new Transaction();
$transaction->setId($transactionData['id']);
$transaction->setUuid('uuid-' . $transactionData['id']);
$transaction->setStatus($transactionData['status']);
$transaction->setReferenceId($scenario['reference'] ?? '42');
$transaction->setInvoice([
    'referenceId' => $scenario['reference'] ?? '42',
    'customFields' => [
        ['type' => 'custom_field_1', 'name' => 'WooCommerce Order ID', 'value' => '42'],
    ],
]);
$transaction->setAmount($transactionData['amount']);
$transaction->setPsp($transactionData['psp']);
$transaction->setPayment($transactionData['payment']);

$_REQUEST = ['transaction' => ['id' => $transactionData['id'], 'status' => $transactionData['status']]];
if (!empty($scenario['subscription'])) {
    $_REQUEST['transaction']['preAuthorizationId'] = 99;
}

register_shutdown_function(function () {
    $order = $GLOBALS['px_test_order'];
    echo "\n" . json_encode([
        'message' => $GLOBALS['px_test_response'] ?? null,
        'status' => $order->updated_status,
        'paid' => $order->paid,
        'notes' => $order->notes,
        'cancelled' => $GLOBALS['px_test_api']->cancelled,
    ]) . "\n";
});

$GLOBALS['px_test_api'] = new FakeApiService(
    $transaction,
    $scenario['gateway_fetch_error'] ?? null,
    $scenario['gateway_transactions'] ?? [
        ['id' => CURRENT_TRANSACTION_ID, 'status' => Transaction::WAITING, 'amount' => 1800],
    ]
);
$dispatcher = new Dispatcher($GLOBALS['px_test_api'], new OrderService(), '');
try {
    $dispatcher->check_webhook_response();
} catch (Exception $e) {
    $GLOBALS['px_test_response'] = $e->getMessage();
}
