<?php

declare(strict_types=1);

/**
 * PP-22829: a manual subscription switches to automatic renewal once a card is stored with consent.
 * Runs the real process_payment() and handleTransactionStatus() against WP/WCS stubs.
 *
 * Run: php tests/SubscriptionAutomaticRenewalTest.php
 */

use Payrexx\Models\Response\Transaction;
use PayrexxPaymentGateway\Service\OrderService;

const PAYREXX_CONFIGS_PREFIX = 'payrexx_configs_';
const SUBSCRIPTION_ID = 500;
const RENEWAL_ID = 200;

function __($text, $domain = 'default')
{
    return $text;
}

function get_option($option, $default = false)
{
    return $default;
}

function apply_filters($tag, $value)
{
    return $value;
}

function wp_clear_scheduled_hook($hook, $args = [])
{
}

function WC()
{
    return (object) ['cart' => $GLOBALS['px_cart']];
}

function wcs_is_manual_renewal_required()
{
    return $GLOBALS['px_shop_manual_only'];
}

function wcs_get_subscription($id)
{
    return new WC_Subscription($id);
}

function wcs_get_subscriptions_for_order($order, $args = [])
{
    // By default the order is a renewal, so it is not the parent order of the subscription.
    return $args['order_type'] === 'parent' ? $GLOBALS['px_parent_subscriptions'] : [new WC_Subscription(SUBSCRIPTION_ID)];
}

function wc_get_payment_gateway_by_order($order)
{
    return $GLOBALS['px_gateway_supports'] === null ? false : new class {
        public function supports($feature)
        {
            return $GLOBALS['px_gateway_supports'];
        }
    };
}

class WC_Subscriptions_Product
{
    public static function is_subscription($product)
    {
        return true;
    }
}

class WC_Order
{
    public array $meta = [];

    public function __construct(public int $id = 0)
    {
    }

    public function get_id()
    {
        return $this->id;
    }

    public function get_total($context = 'view')
    {
        return $GLOBALS['px_total'];
    }

    public function get_meta($key, $single = true)
    {
        return $this->meta[$key] ?? '';
    }

    public function update_meta_data($key, $value)
    {
        $this->meta[$key] = $value;
    }

    public function delete_meta_data($key)
    {
        unset($this->meta[$key]);
    }

    public function payment_complete()
    {
    }

    public function get_payment_method()
    {
        return $GLOBALS['px_payment_method'];
    }

    public function save()
    {
    }
}

/**
 * $GLOBALS['px_subscription'] is the stored subscription. Every other instance is a copy, and save()
 * writes all its values back, like the order tables (HPOS) do. An outdated instance overwrites newer values.
 */
class WC_Subscription extends WC_Order
{
    public bool $manual = true;
    public array $notes = [];

    public function __construct(int $id = 0)
    {
        parent::__construct($id);
        $this->copy($GLOBALS['px_subscription'] ?? $this, $this);
    }

    public function save()
    {
        $this->copy($this, $GLOBALS['px_subscription']);
    }

    private function copy(WC_Subscription $from, WC_Subscription $to): void
    {
        $to->manual = $from->manual;
        $to->meta = $from->meta;
        $to->notes = $from->notes;
    }

    public function get_requires_manual_renewal()
    {
        return $this->manual;
    }

    public function set_requires_manual_renewal($value)
    {
        $this->manual = $value;
    }

    public function add_order_note($note)
    {
        $this->notes[] = $note;
    }

    public function get_last_order()
    {
        return RENEWAL_ID;
    }

    public function get_view_order_url()
    {
        return 'https://shop.test/subscription';
    }
}

abstract class WC_Payrexx_Gateway_Base
{
    public $id = 'payrexx_visa';
    public $pm = 'visa';
    public $payrexxApiService;

    public function __construct()
    {
        $this->payrexxApiService = new class {
            public array $args = [];

            public function createPayrexxGateway(...$args)
            {
                $this->args = $args;
                return new class {
                    public function getId()
                    {
                        return 300;
                    }
                };
            }
        };
    }

    public function get_return_url($order)
    {
        return 'https://shop.test/thanks';
    }

    public function get_gateway_lang()
    {
        return 'de';
    }

    public function process_redirect($gateway, $order, $isPaymentMethodChange): array
    {
        // The real method redirects and exits here on a payment method change.
        $GLOBALS['px_exited'] = $isPaymentMethodChange;
        return ['result' => 'success'];
    }
}

eval('namespace Automattic\WooCommerce\Utilities; class OrderUtil { public static function is_order($id, $types) { return true; } }');
eval('namespace PayrexxPaymentGateway\Helper; class PaymentHelper {
    public static function assignOrderReference($order) { return (string) $order->get_id(); }
    public static function getCancelUrl($order) { return "https://shop.test/cancel"; }
}');

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Helper/SubscriptionHelper.php';
require_once __DIR__ . '/../src/Service/OrderService.php';
require_once __DIR__ . '/../src/Model/PaymentMethod/Abstract/SubscriptionBase.php';

class VisaGateway extends WC_Payrexx_Gateway_SubscriptionBase
{
}

$passed = 0;
$failed = 0;

function check(string $name, $expected, $actual): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "  PASS  $name\n";
        return;
    }
    $failed++;
    echo "  FAIL  $name\n        -> expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
}

function setUp(array $meta = []): WC_Subscription
{
    $GLOBALS['px_shop_manual_only'] = false;
    $GLOBALS['px_gateway_supports'] = true;
    $GLOBALS['px_payment_method'] = 'payrexx_visa';
    $GLOBALS['px_total'] = '18.00';
    $GLOBALS['px_parent_subscriptions'] = [];
    $GLOBALS['px_subscription'] = null;
    $subscription = new WC_Subscription(SUBSCRIPTION_ID);
    $subscription->meta = $meta;
    $GLOBALS['px_subscription'] = $subscription;
    return $subscription;
}

/**
 * @param bool $otherMethod the customer switches to another payment method, e.g. from Visa to Mastercard.
 */
function pay(bool $isChange, bool $checkbox, bool $otherMethod = false): void
{
    // WooCommerce Subscriptions stores another payment method before process_payment() and
    // sets the subscription to automatic renewal there (WC_Subscription::set_payment_method()).
    if ($otherMethod) {
        $GLOBALS['px_subscription']->manual = false;
    }
    $GLOBALS['px_exited'] = false;
    $_GET = $isChange ? ['change_payment_method' => (string) SUBSCRIPTION_ID] : [];
    $_POST = $checkbox ? ['payrexx-allow-recurring-payrexx_visa' => '1'] : [];
    // The pay link of a renewal puts the subscription product into the cart.
    $GLOBALS['px_cart'] = new class ($isChange ? [] : [['data' => new stdClass()]]) {
        public function __construct(public array $cart_contents)
        {
        }

        public function empty_cart()
        {
        }
    };
    (new VisaGateway())->process_payment($isChange ? SUBSCRIPTION_ID : RENEWAL_ID);

    // When process_payment() returns, WooCommerce Subscriptions sets the subscription to automatic renewal.
    if ($isChange && !$GLOBALS['px_exited']) {
        $GLOBALS['px_subscription']->manual = false;
    }
}

function webhook(string $status, int $transactionId = 900): void
{
    (new OrderService())->handleTransactionStatus(
        new class (RENEWAL_ID) extends WC_Order {
            public function get_status()
            {
                return 'pending';
            }

            public function get_transaction_id()
            {
                return '';
            }

            public function add_order_note($note)
            {
            }

            public function update_status($status, $note = '')
            {
            }
        },
        [$GLOBALS['px_subscription']],
        $status,
        'uuid',
        $transactionId
    );
}

foreach (['change payment method' => true, 'pay link' => false] as $label => $isChange) {
    $subscription = setUp();
    pay($isChange, true);
    check("$label: still manual before the card is stored", true, $subscription->manual);
    webhook(Transaction::AUTHORIZED);
    check("$label: automatic once the card is stored", false, $subscription->manual);
    check("$label: token stored", 900, $subscription->meta['payrexx_auth_transaction_id']);
    check("$label: one note", 1, count($subscription->notes));
}

$subscription = setUp();
pay(true, false);
webhook(Transaction::AUTHORIZED);
check('change without checkbox stays manual', true, $subscription->manual);
pay(true, true);
webhook(Transaction::AUTHORIZED, 901);
check('later change with checkbox switches to automatic', false, $subscription->manual);

$subscription = setUp();
pay(true, false, true);
check('other method without checkbox: manual before the card is stored', true, $subscription->manual);
webhook(Transaction::AUTHORIZED);
check('other method without checkbox: manual once the card is stored', true, $subscription->manual);

$subscription = setUp();
pay(true, true, true);
webhook(Transaction::AUTHORIZED);
check('other method with checkbox: automatic', false, $subscription->manual);

$subscription = setUp();
$GLOBALS['px_total'] = '0.00';
pay(true, false, true);
check('last order with amount 0, change without checkbox: manual', true, $subscription->manual);

// The last order is a parent order with two subscriptions, only one of them is changed.
$subscription = setUp();
$sibling = new class (SUBSCRIPTION_ID + 1) extends WC_Subscription {
    public function save()
    {
    }
};
$sibling->manual = false;
$GLOBALS['px_parent_subscriptions'] = [new WC_Subscription(SUBSCRIPTION_ID), $sibling];
pay(true, false, true);
check('order with two subscriptions, change without checkbox: changed one is manual', true, $subscription->manual);
check('order with two subscriptions, change without checkbox: other one stays automatic', false, $sibling->manual);
check('order with two subscriptions: gateway is stored on the changed one', 300, $subscription->meta['payrexx_gateway_id']);

$subscription = setUp();
$subscription->manual = false;
$GLOBALS['px_parent_subscriptions'] = [$subscription];
pay(false, false);
check('checkout without checkbox: manual', true, $subscription->manual);

$subscription = setUp();
$subscription->manual = false;
pay(true, true);
webhook(Transaction::AUTHORIZED);
check('automatic subscription, new card with checkbox: stays automatic', false, $subscription->manual);

$subscription = setUp();
$subscription->manual = false;
pay(false, false);
check('automatic subscription, pay link without checkbox: stays automatic', false, $subscription->manual);

$subscription = setUp();
pay(true, true);
webhook(Transaction::DECLINED);
check('declined card stays manual', true, $subscription->manual);

$subscription = setUp(['payrexx_auth_transaction_id' => '900']);
webhook(Transaction::AUTHORIZED);
check('repeated webhook does not undo manual renewal', true, $subscription->manual);

$subscription = setUp();
$GLOBALS['px_shop_manual_only'] = true;
webhook(Transaction::AUTHORIZED);
check('shop without automatic payments stays manual', true, $subscription->manual);

$subscription = setUp();
$GLOBALS['px_gateway_supports'] = false;
webhook(Transaction::AUTHORIZED);
check('gateway without subscription support stays manual', true, $subscription->manual);

$subscription = setUp();
$GLOBALS['px_payment_method'] = 'stripe';
webhook(Transaction::AUTHORIZED);
check('subscription of another provider stays manual', true, $subscription->manual);

$subscription = setUp();
$subscription->manual = false;
webhook(Transaction::AUTHORIZED);
check('automatic subscription gets no note', 0, count($subscription->notes));

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
