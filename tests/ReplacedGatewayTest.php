<?php

declare(strict_types=1);

/**
 * PP-23029 — Placing the order again opens a new payment page. The open bill (purchase on account) of the
 * earlier page has to be cancelled and that page closed, but nothing that is paid or may still be paid
 * may be touched.
 *
 * Drives the REAL PayrexxApiService + PaymentHelper with WP/Payrexx stubs (no PHPUnit in this plugin).
 *
 * Run:
 *   php tests/ReplacedGatewayTest.php
 */

use Payrexx\Models\Response\Gateway;
use Payrexx\Models\Response\Transaction;
use PayrexxPaymentGateway\Helper\PaymentHelper;
use PayrexxPaymentGateway\Service\PayrexxApiService;

const OLD_GATEWAY_ID = 100;

const PAYREXX_CONFIGS_PREFIX = 'payrexx_configs_';

function get_option($option, $default = false)
{
    return $option === PAYREXX_CONFIGS_PREFIX . 'prefix' ? 'shop' : $default;
}

function apply_filters($tag, $value)
{
    return $value;
}

function __($text, $domain = 'default')
{
    return $text;
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/Service/PayrexxApiService.php';
require __DIR__ . '/../src/Util/StatusUtil.php';
require __DIR__ . '/../src/Webhook/Dispatcher.php';
require __DIR__ . '/../src/Helper/PaymentHelper.php';

class WC_Order
{
    public int $notes = 0;

    public function get_id()
    {
        return 42;
    }

    public function add_order_note($note)
    {
        $this->notes++;
    }
}

class WC_Payrexx_Gateway
{
    public static function getPayrexxApiService()
    {
        return $GLOBALS['px_test_api'];
    }
}

class FakeApiService extends PayrexxApiService
{
    public array $calls = [];

    public function __construct(private array $scenario)
    {
    }

    public function getPayrexxGateway($gatewayId)
    {
        if (isset($this->scenario['fetch_error'])) {
            throw new Exception('No gateway found by ID: ' . $gatewayId, $this->scenario['fetch_error']);
        }
        $gateway = new Gateway();
        $gateway->setReferenceId($this->scenario['reference'] ?? 'shop_42');
        $gateway->setPm($this->scenario['pm'] ?? ['bank-transfer']);
        $gateway->setInvoices(array_map(static fn ($t) => ['transactions' => [$t]], $this->scenario['transactions'] ?? []));
        return $gateway;
    }

    protected function cancelTransaction(int $transactionId): bool
    {
        $this->calls[] = 'cancel ' . $transactionId;
        return empty($this->scenario['cancel_fails']);
    }

    public function deleteGatewayById($gatewayId): bool
    {
        $this->calls[] = 'delete ' . $gatewayId;
        return empty($this->scenario['delete_fails']);
    }
}

function transaction(int $id, string $status, string $billStatus = 'waiting', string $brand = 'bank-transfer', string $psp = 'Native_PSP'): array
{
    return [
        'id' => $id,
        'status' => $status,
        'psp' => $psp,
        'payment' => ['brand' => $brand, 'invoicePaymentStatus' => $billStatus],
    ];
}

$delete = 'delete ' . OLD_GATEWAY_ID;
$scenarios = [
    'first payment attempt: nothing to close' => [['gateway_id' => 0], [], 0],
    'open bill: cancelled, page closed' => [
        ['transactions' => [transaction(1, Transaction::WAITING)]], ['cancel 1', $delete], 0,
    ],
    'page submitted twice: both bills cancelled' => [
        ['transactions' => [transaction(1, Transaction::WAITING), transaction(2, Transaction::WAITING)]],
        ['cancel 1', 'cancel 2', $delete], 0,
    ],
    'gateway id copied from another order: untouched' => [
        ['reference' => 'shop_41', 'transactions' => [transaction(1, Transaction::WAITING)]], [], 0,
    ],
    'page not submitted yet: closed' => [[], [$delete], 0],
    'page with all payment methods: closed' => [['pm' => []], [$delete], 0],
    'only failed attempts: closed' => [
        ['transactions' => [transaction(1, Transaction::CANCELLED), transaction(2, Transaction::DECLINED)]], [$delete], 0,
    ],
    'page without purchase on account: untouched' => [['pm' => ['visa']], [], 0],
    'bill paid: untouched' => [['transactions' => [transaction(1, Transaction::CONFIRMED, 'paid')]], [], 0],
    'bill paid, transaction still waiting: untouched' => [
        ['transactions' => [transaction(1, Transaction::WAITING, 'paid')]], [], 0,
    ],
    'bill partially paid: untouched' => [
        ['transactions' => [transaction(1, Transaction::WAITING, 'partially-paid'), transaction(2, Transaction::CONFIRMED, 'partially-paid')]],
        [], 0,
    ],
    'open bill and a paid one: open bill cancelled, page kept' => [
        ['transactions' => [transaction(1, Transaction::WAITING), transaction(2, Transaction::CONFIRMED, 'paid')]], ['cancel 1'], 0,
    ],
    'authorized card payment: untouched' => [
        ['pm' => [], 'transactions' => [transaction(1, Transaction::AUTHORIZED, '', 'visa', 'Payrexx_Pay')]], [], 0,
    ],
    'waiting transaction of another method: untouched' => [
        ['pm' => [], 'transactions' => [transaction(1, Transaction::WAITING, '', 'crypto', 'Payrexx_Pay')]], [], 0,
    ],
    'bill cannot be cancelled: page kept, note' => [
        ['cancel_fails' => true, 'transactions' => [transaction(1, Transaction::WAITING)]], ['cancel 1'], 1,
    ],
    'page cannot be closed: note' => [
        ['delete_fails' => true, 'transactions' => [transaction(1, Transaction::WAITING)]], ['cancel 1', $delete], 1,
    ],
    'API not reachable: everything kept, note' => [['fetch_error' => 0], [], 1],
    'gateway already deleted: no note' => [['fetch_error' => 404], [], 0],
];

$passed = 0;
$failed = 0;
foreach ($scenarios as $name => [$scenario, $expectedCalls, $expectedNotes]) {
    $GLOBALS['px_test_api'] = new FakeApiService($scenario);
    $order = new WC_Order();
    PaymentHelper::closeReplacedGateway($order, $scenario['gateway_id'] ?? OLD_GATEWAY_ID);
    $calls = $GLOBALS['px_test_api']->calls;
    if ($calls === $expectedCalls && $order->notes === $expectedNotes) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name\n        -> calls " . json_encode($calls) . ", notes {$order->notes}\n";
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
