<?php

declare(strict_types=1);

/**
 * PP-23029 — A payment page that was replaced by a newer one redirects to its cancel url when the customer
 * still submits it. Only the current page of an order may cancel the order.
 *
 * Drives the REAL process_redirect() and handleError() with WP/Payrexx stubs (no PHPUnit in this plugin).
 *
 * Run:
 *   php tests/ReplacedPaymentPageTest.php
 */

use PayrexxPaymentGateway\Helper\PaymentHelper;

const ABSPATH = __DIR__;
const AUTH_SALT = 'salt';
const PAYREXX_CONFIGS_PREFIX = 'payrexx_configs_';

function get_option($option, $default = false)
{
    return $default;
}

function apply_filters($tag, $value)
{
    return $value;
}

function __($text, $domain = 'default')
{
    return $text;
}

function add_query_arg($args, $url)
{
    return $url . '?' . http_build_query($args);
}

function wp_next_scheduled($hook, $args = [])
{
    return false;
}

function wp_schedule_single_event($timestamp, $hook, $args = [])
{
    $GLOBALS['px_test_api']->events[] = 'schedule';
}

class WC_Payment_Gateway
{
}

class WC_Order
{
    public static array $meta = [];
    public static string $status = 'pending';
    public static string $paymentMethod = 'payrexx_visa';

    public function __construct($order_id = 0)
    {
    }

    public function get_id()
    {
        return 42;
    }

    public function get_status()
    {
        return self::$status;
    }

    public function get_payment_method()
    {
        return self::$paymentMethod;
    }

    public function get_transaction_id()
    {
        return '';
    }

    public function get_meta($key, $single = true)
    {
        return self::$meta[$key] ?? '';
    }

    public function update_meta_data($key, $value)
    {
        self::$meta[$key] = $value;
    }

    public function save()
    {
        $GLOBALS['px_test_api']->events[] = 'save ' . self::$meta['payrexx_gateway_id'];
    }

    public function get_checkout_payment_url()
    {
        return 'https://example.test/order-pay';
    }

    public function get_date_created()
    {
        return new class {
            public function __toString(): string
            {
                return '2026-12-29 10:00:00';
            }
        };
    }

    public function update_status($status, $note = '')
    {
        self::$status = $status;
    }

    public function add_order_note($note)
    {
    }
}

class FakeApiService
{
    public array $deleted = [];
    public array $events = [];
    public bool $live = false;

    public function gatewayHasLiveTransaction($gatewayId): bool
    {
        return $this->live;
    }

    public function cancelWaitingTransactions($gatewayId): bool
    {
        return true;
    }

    public function closeReplacedGateway($gatewayId, $reference): bool
    {
        $this->events[] = 'close ' . $gatewayId;
        return true;
    }

    public function deleteGatewayById($gatewayId): bool
    {
        $this->deleted[] = $gatewayId;
        return true;
    }
}

class WC_Payrexx_Gateway
{
    public static function getOrderService()
    {
        return new \PayrexxPaymentGateway\Service\OrderService();
    }

    public static function getPayrexxApiService()
    {
        return $GLOBALS['px_test_api'];
    }
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/Service/OrderService.php';
require __DIR__ . '/../src/Helper/PaymentHelper.php';
require __DIR__ . '/../src/Model/PaymentMethod/Abstract/Base.php';

class TestPaymentMethod extends WC_Payrexx_Gateway_Base
{
    public function __construct()
    {
    }
}

/**
 * Places the order once per gateway id and returns the cancel url of each payment page.
 */
function placeOrder(int ...$gatewayIds): array
{
    WC_Order::$meta = [];
    WC_Order::$status = 'pending';
    WC_Order::$paymentMethod = 'payrexx_visa';
    $GLOBALS['px_test_api'] = new FakeApiService();

    $urls = [];
    foreach ($gatewayIds as $gatewayId) {
        $order = new WC_Order(42);
        $urls[$gatewayId] = PaymentHelper::getCancelUrl($order);
        $gateway = new \Payrexx\Models\Response\Gateway();
        $gateway->setId($gatewayId);
        $gateway->setLink('https://example.test/pay');
        (new TestPaymentMethod())->process_redirect($gateway, $order, false);
    }
    return $urls;
}

function openUrl(string $url): void
{
    parse_str((string)parse_url($url, PHP_URL_QUERY), $_GET);
    PaymentHelper::handleError();
}

$scenarios = [
    'only payment page: order cancelled' => [[100], 100, 'cancelled', [100]],
    'replaced page: order and current page kept' => [[100, 101], 100, 'pending', []],
    'current page after a replacement: order cancelled' => [[100, 101], 101, 'cancelled', [101]],
    'first of three pages: order and current page kept' => [[100, 101, 102], 100, 'pending', []],
    'second of three pages: order and current page kept' => [[100, 101, 102], 101, 'pending', []],
    'third of three pages: order cancelled' => [[100, 101, 102], 102, 'cancelled', [102]],
];

$passed = 0;
$failed = 0;
$check = static function (string $name, string $expectedStatus, array $expectedDeleted) use (&$passed, &$failed): void {
    $deleted = $GLOBALS['px_test_api']->deleted;
    if (WC_Order::$status === $expectedStatus && $deleted === $expectedDeleted) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name\n        -> status " . WC_Order::$status . ', deleted ' . json_encode($deleted) . "\n";
    }
};

foreach ($scenarios as $name => [$gatewayIds, $opened, $expectedStatus, $expectedDeleted]) {
    $urls = placeOrder(...$gatewayIds);
    openUrl($urls[$opened]);
    $check($name, $expectedStatus, $expectedDeleted);
}

// Payment pages that were already open during the plugin update do not name a replaced gateway.
$urls = placeOrder(100, 101);
openUrl((string)preg_replace('/payrexx_replaces=\d+&?/', '', $urls[101]));
$check('page opened before the update: order cancelled as before', 'cancelled', [101]);

// The order was placed again with a payment method of another plugin, its old payment page is still open.
foreach (['bacs' => 'on-hold', 'stripe' => 'pending'] as $paymentMethod => $status) {
    $urls = placeOrder(100);
    WC_Order::$paymentMethod = $paymentMethod;
    WC_Order::$status = $status;
    openUrl($urls[100]);
    $check("switched to $paymentMethod, old page aborted: order kept", $status, []);
}

$urls = placeOrder(100);
WC_Order::$status = 'on-hold';
openUrl($urls[100]);
$check('order on hold, current page aborted: order cancelled', 'cancelled', [100]);

$urls = placeOrder(100);
$GLOBALS['px_test_api']->live = true;
openUrl($urls[100]);
$check('paid or authorized on the current page: order kept', 'pending', []);

// The new gateway has to be stored first, otherwise the webhook of the closed bill cancels the order. The
// timeout is scheduled before the API is called, which can take long.
placeOrder(100, 101);
$events = array_slice($GLOBALS['px_test_api']->events, -3);
if ($events === ['save 101', 'schedule', 'close 100']) {
    $passed++;
    echo "  PASS  order saved, timeout scheduled, then the old page closed\n";
} else {
    $failed++;
    echo "  FAIL  order saved, timeout scheduled, then the old page closed\n        -> " . json_encode($events) . "\n";
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
