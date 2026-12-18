<?php

declare(strict_types=1);

/**
 * The order number can be sent as merchant reference. PaymentHelper::assignOrderReference()
 * builds it and remembers it on the order, Dispatcher::resolve_order_id() finds the order again
 * without parsing the reference.
 *
 * Run:
 *   php tests/OrderNumberReferenceTest.php
 */

use PayrexxPaymentGateway\Helper\PaymentHelper;
use PayrexxPaymentGateway\Webhook\Dispatcher;

require __DIR__ . '/../vendor/autoload.php';

const PAYREXX_CONFIGS_PREFIX = 'payrexx_configs_';

$GLOBALS['options'] = [];
$GLOBALS['filter'] = null;
$GLOBALS['orders'] = [];

function get_option($option, $default = false)
{
    return $GLOBALS['options'][$option] ?? $default;
}

function update_option($option, $value, $autoload = null)
{
    $GLOBALS['options'][$option] = $value;
    return true;
}

function apply_filters($tag, $value, ...$args)
{
    return $GLOBALS['filter'] ? ($GLOBALS['filter'])($value, ...$args) : $value;
}

function wc_get_order($orderId)
{
    return $GLOBALS['orders'][(string) $orderId] ?? false;
}

class WC_Order
{
    public array $meta = [];
    public int $saves = 0;

    public function __construct(
        private int $id = 42,
        private string $number = '42',
        private string $type = 'shop_order'
    ) {
    }

    public function get_id()
    {
        return $this->id;
    }

    public function get_order_number()
    {
        return $this->number;
    }

    public function get_type()
    {
        return $this->type;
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

    public function save()
    {
        $this->saves++;
    }
}

require __DIR__ . '/../src/Helper/PaymentHelper.php';
require __DIR__ . '/../src/Webhook/Dispatcher.php';

const FLAG = PAYREXX_CONFIGS_PREFIX . 'order_number_reference_used';

function reset_state(array $options = []): void
{
    $GLOBALS['options'] = $options;
    $GLOBALS['filter'] = null;
    $GLOBALS['orders'] = [];
}

function resolve(string $reference, ?string $customField1, string $prefix = 'shop'): string
{
    $invoice = [];
    if ($customField1 !== null) {
        $invoice['customFields'] = [
            ['type' => 'email', 'name' => 'Email', 'value' => 'a@b.c'],
            ['type' => 'custom_field_1', 'name' => 'WooCommerce Order ID', 'value' => $customField1],
        ];
    }
    $dispatcher = (new ReflectionClass(Dispatcher::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Dispatcher::class, 'prefix'))->setValue($dispatcher, $prefix);
    $method = new ReflectionMethod(Dispatcher::class, 'resolve_order_id');
    return $method->invoke($dispatcher, $reference, $invoice);
}

function order_with_reference(int $id, string $reference = '', string $type = 'shop_order'): WC_Order
{
    $order = new WC_Order($id, (string) $id, $type);
    if ($reference !== '') {
        $order->meta['payrexx_reference'] = $reference;
    }
    $GLOBALS['orders'][(string) $id] = $order;
    return $order;
}

$cases = [
    // assignOrderReference()
    'setting off: order id, nothing stored' => function () {
        reset_state();
        $order = new WC_Order(42, 'R-7');
        return [PaymentHelper::assignOrderReference($order), $order->meta, get_option(FLAG)]
            === ['42', [], false];
    },
    'setting off with prefix: prefix_id' => function () {
        reset_state([PAYREXX_CONFIGS_PREFIX . 'prefix' => 'shop']);
        return PaymentHelper::assignOrderReference(new WC_Order(42, 'R-7')) === 'shop_42';
    },
    'setting on: order number, stored on the order, flag set' => function () {
        reset_state([PAYREXX_CONFIGS_PREFIX . 'order_number_reference' => 'yes']);
        $order = new WC_Order(42, 'R-2026_0007');
        return [PaymentHelper::assignOrderReference($order), $order->meta['payrexx_reference'] ?? null, get_option(FLAG)]
            === ['R-2026_0007', 'R-2026_0007', 'yes'];
    },
    'setting on with prefix: prefix_number' => function () {
        reset_state([
            PAYREXX_CONFIGS_PREFIX . 'order_number_reference' => 'yes',
            PAYREXX_CONFIGS_PREFIX . 'prefix' => 'shop',
        ]);
        return PaymentHelper::assignOrderReference(new WC_Order(42, '1005')) === 'shop_1005';
    },
    'setting on, number equals id: nothing stored, flag not set' => function () {
        reset_state([PAYREXX_CONFIGS_PREFIX . 'order_number_reference' => 'yes']);
        $order = new WC_Order(42, '42');
        return [PaymentHelper::assignOrderReference($order), $order->meta, get_option(FLAG)] === ['42', [], false];
    },
    'setting turned off again: id reference, stored reference and flag kept' => function () {
        reset_state([FLAG => 'yes']);
        $order = new WC_Order(42, 'R-7');
        $order->meta['payrexx_reference'] = 'R-7';
        return [PaymentHelper::assignOrderReference($order), $order->meta['payrexx_reference'], get_option(FLAG)]
            === ['42', 'R-7', 'yes'];
    },
    'filter changes the reference: stored, flag set' => function () {
        reset_state();
        $GLOBALS['filter'] = fn($reference, $order) => 'INV-' . $order->get_id();
        $order = new WC_Order(42, '42');
        return [PaymentHelper::assignOrderReference($order), $order->meta['payrexx_reference'] ?? null, get_option(FLAG)]
            === ['INV-42', 'INV-42', 'yes'];
    },
    'filter result without the prefix: default reference kept' => function () {
        reset_state([PAYREXX_CONFIGS_PREFIX . 'prefix' => 'shop']);
        $GLOBALS['filter'] = fn($reference) => 'INV-42';
        return PaymentHelper::assignOrderReference(new WC_Order(42, '42')) === 'shop_42';
    },
    'filter returns empty: default reference kept' => function () {
        reset_state();
        $GLOBALS['filter'] = fn($reference) => '';
        return PaymentHelper::assignOrderReference(new WC_Order(42, '42')) === '42';
    },

    // resolve_order_id()
    'order number reference resolves via custom_field_1' => function () {
        reset_state();
        order_with_reference(42, 'R-2026_0007');
        return resolve('R-2026_0007', '42') === '42';
    },
    'order number equal to the id of another order does not pick that order' => function () {
        reset_state();
        order_with_reference(42, '1005');
        order_with_reference(1005);
        return resolve('1005', '42') === '42';
    },
    'reference of another order is refused' => function () {
        reset_state();
        order_with_reference(43, 'R-8');
        return resolve('R-7', '43') === '';
    },
    'old gateway paid after the setting was turned off: order number reference still resolves' => function () {
        reset_state();
        order_with_reference(42, 'R-7');
        return resolve('R-7', '42') === '42';
    },
    'id reference of an order that still stores an order number reference resolves' => function () {
        reset_state();
        order_with_reference(42, 'R-7');
        return resolve('42', '42') === '42';
    },
    'order created before the setting (id reference) still resolves' => function () {
        reset_state();
        order_with_reference(42);
        return resolve('shop_42', '42') === '42';
    },
    'id reference pointing to another order than custom_field_1 is refused' => function () {
        reset_state();
        order_with_reference(42);
        order_with_reference(43);
        return resolve('43', '42') === '';
    },
    'payment method change: subscription id in the reference, last order in custom_field_1' => function () {
        reset_state();
        order_with_reference(42, 'R-7');
        order_with_reference(50, '', 'shop_subscription');
        return resolve('shop_50', '42') === '50';
    },
    'id reference of a plain order is not taken as payment method change' => function () {
        reset_state();
        order_with_reference(42, 'R-7');
        order_with_reference(50);
        return resolve('50', '42') === '';
    },
    'custom_field_1 order deleted' => function () {
        reset_state();
        return resolve('R-7', '42') === '';
    },
    'no custom_field_1 (gateway not created by the plugin): reference parsed as before' => function () {
        reset_state();
        return resolve('shop_42', null) === '42';
    },
    'no custom_field_1 and no prefix: id reference parsed as before' => function () {
        reset_state();
        return resolve('42', null, '') === '42';
    },
    'no custom_field_1: order number reference is not parsed into another order id' => function () {
        reset_state();
        order_with_reference(7);
        return resolve('R-2026_0007', null, '') === ''
            && resolve('shop_R-2026_0007', null) === '';
    },
    'no custom_field_1: id reference with another prefix is not parsed' => function () {
        reset_state();
        return resolve('other_42', null) === '';
    },
];

$passed = 0;
$failed = 0;
foreach ($cases as $name => $case) {
    if ($case()) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        echo "  FAIL  $name\n";
    }
}
echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
