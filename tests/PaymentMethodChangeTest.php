<?php

declare(strict_types=1);

/**
 * PP-23029 — The order was placed again with a payment method of another plugin. The open bill of the Payrexx
 * payment page has to be cancelled and the page closed, and the Payrexx timeout must not cancel the order.
 *
 * Loads the REAL plugin file and fires the hook it registers; only the HTTP calls are stubbed.
 *
 * Run:
 *   php tests/PaymentMethodChangeTest.php
 */

use Payrexx\CommunicationAdapter\AbstractCommunication;

const ABSPATH = __DIR__;
const ORDER_ID = 42;
const GATEWAY_ID = 100;

$GLOBALS['px_hooks'] = [];
$GLOBALS['px_calls'] = [];

function get_option($option, $default = false)
{
    return $option === 'active_plugins' ? ['woocommerce/woocommerce.php'] : $default;
}

function plugin_dir_path($file)
{
    return dirname($file) . '/';
}

function plugin_basename($file)
{
    return basename($file);
}

function load_plugin_textdomain(...$args)
{
}

function is_admin()
{
    return false;
}

function add_action($hook, $callback, $priority = 10, $acceptedArgs = 1)
{
    $GLOBALS['px_hooks'][$hook][] = [$callback, $acceptedArgs];
}

function add_filter($hook, $callback, $priority = 10, $acceptedArgs = 1)
{
}

function do_action($hook, ...$args)
{
    foreach ($GLOBALS['px_hooks'][$hook] ?? [] as [$callback, $acceptedArgs]) {
        $callback(...array_slice($args, 0, $acceptedArgs));
    }
}

function apply_filters($tag, $value)
{
    return $value;
}

function __($text, $domain = 'default')
{
    return $text;
}

function is_wp_error($response)
{
    return false;
}

function wp_remote_retrieve_body($response)
{
    return $response['body'];
}

function wp_remote_request($url, $args)
{
    $GLOBALS['px_calls'][] = $args['method'] . ' ' . preg_replace('~^.*/(Transaction/\d+/cancel).*$~', '$1', $url);
    return ['body' => '{"status":"success"}'];
}

function wc_get_order($orderId)
{
    return $GLOBALS['px_order'];
}

class WC_Payment_Gateway
{
}

abstract class FakeBlockType
{
}

class WC_Order
{
    public function __construct(private string $paymentMethod, private int $gatewayId, private string $status = 'pending')
    {
    }

    public function get_status()
    {
        return $this->status;
    }

    public function is_paid()
    {
        return in_array($this->status, ['processing', 'completed'], true);
    }

    public function update_status($status, $note = '')
    {
        $this->status = $status;
    }

    public function get_id()
    {
        return ORDER_ID;
    }

    public function get_payment_method()
    {
        return $this->paymentMethod;
    }

    public function get_meta($key, $single = true)
    {
        return $key === 'payrexx_gateway_id' ? $this->gatewayId : '';
    }

    public function add_order_note($note)
    {
        $GLOBALS['px_calls'][] = 'note';
    }
}

require_once __DIR__ . '/../vendor/autoload.php';

class FakeCommunication extends AbstractCommunication
{
    public function requestApi(string $apiUrl, array $params = [], string $method = 'POST', array $httpHeader = []): array
    {
        $GLOBALS['px_calls'][] = $method . ' ' . $params['model'] . '/' . $params['id'];
        return [
            'info' => ['http_code' => 200],
            'body' => ['data' => [[
                'id' => GATEWAY_ID,
                'referenceId' => (string)ORDER_ID,
                'pm' => ['bank-transfer'],
                'invoices' => [['transactions' => [[
                    'id' => 1,
                    'status' => 'waiting',
                    'psp' => 'Native_PSP',
                    'payment' => ['brand' => 'bank-transfer', 'invoicePaymentStatus' => 'waiting'],
                ]]]],
            ]]],
        ];
    }
}

class_alias(FakeCommunication::class, 'Payrexx\CommunicationAdapter\CurlCommunication');
class_alias(FakeBlockType::class, 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType');

require __DIR__ . '/../woo-payrexx-gateway.php';
do_action('plugins_loaded');

$closed = ['GET Gateway/100', 'PATCH Transaction/1/cancel', 'DELETE Gateway/100'];
$scenarios = [
    'bank transfer: old page closed' => ['bacs', 'pending', 'on-hold', $closed],
    'cash on delivery: old page closed' => ['cod', 'pending', 'processing', $closed],
    'paid with another plugin after a failed attempt: old page closed' => ['stripe', 'failed', 'processing', $closed],
    'cancelled order paid with another plugin: old page closed' => ['bacs', 'cancelled', 'on-hold', $closed],
    'still a Payrexx order: untouched' => ['payrexx_bank-transfer', 'pending', 'on-hold', []],
    'order cancelled by the merchant: untouched' => ['bacs', 'pending', 'cancelled', []],
    'later status change: untouched' => ['bacs', 'on-hold', 'processing', []],
    'never had a Payrexx page: untouched' => ['bacs', 'pending', 'on-hold', [], 0],
];

$passed = 0;
$failed = 0;
foreach ($scenarios as $name => $scenario) {
    [$paymentMethod, $oldStatus, $newStatus, $expected] = $scenario;
    $GLOBALS['px_calls'] = [];
    $order = new WC_Order($paymentMethod, $scenario[4] ?? GATEWAY_ID);
    do_action('woocommerce_order_status_changed', ORDER_ID, $oldStatus, $newStatus, $order);
    if ($GLOBALS['px_calls'] === $expected) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name\n        -> calls " . json_encode($GLOBALS['px_calls']) . "\n";
    }
}

// The timeout is scheduled when the Payrexx page is opened and fires 16 minutes later.
$timeoutScenarios = [
    'timeout, unpaid Payrexx order: cancelled' => ['payrexx_visa', 'pending', 'cancelled'],
    'timeout, unpaid order of the generic Payrexx method: cancelled' => ['payrexx', 'pending', 'cancelled'],
    'timeout, payment still open at another plugin: order kept' => ['stripe', 'pending', 'pending'],
    'timeout, Payrexx order on hold: order kept' => ['payrexx_bank-transfer', 'on-hold', 'on-hold'],
    'timeout, Payrexx order paid: order kept' => ['payrexx_visa', 'processing', 'processing'],
];
foreach ($timeoutScenarios as $name => [$paymentMethod, $status, $expected]) {
    $GLOBALS['px_order'] = new WC_Order($paymentMethod, GATEWAY_ID, $status);
    do_action('payrexx_unpaid_order_timeout_event', ORDER_ID);
    if ($GLOBALS['px_order']->get_status() === $expected) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name\n        -> status " . $GLOBALS['px_order']->get_status() . "\n";
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
