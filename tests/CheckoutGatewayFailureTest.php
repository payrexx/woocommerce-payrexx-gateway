<?php

declare(strict_types=1);

/**
 * Verifies that gateway creation failures are logged with WooCommerce's logger
 * (without customer PII) and surface a shopper-facing error notice and message
 * for both regular and subscription payment methods.
 *
 * Run:
 *   php tests/CheckoutGatewayFailureTest.php
 */

namespace Payrexx {
    require_once __DIR__ . '/../vendor/autoload.php';

    class Payrexx
    {
        public static ?\Throwable $nextCreateException = null;

        public function __construct($instance = '', $apiKey = '', $communicationHandler = '', $apiBaseDomain = '')
        {
        }

        public function setHttpHeaders(array $headers): void
        {
        }

        public function create($model)
        {
            if (self::$nextCreateException !== null) {
                throw self::$nextCreateException;
            }
            return new class {
                public function getId(): int
                {
                    return 999;
                }

                public function getLink(): string
                {
                    return 'https://example.test/pay/999';
                }
            };
        }
    }
}

namespace {
    use Payrexx\Payrexx;
    use Payrexx\PayrexxException;
    use PayrexxPaymentGateway\Service\PayrexxApiService;

    if (!defined('WP_PLUGIN_DIR')) {
        define('WP_PLUGIN_DIR', __DIR__ . '/../..');
    }
    if (!defined('AUTH_SALT')) {
        define('AUTH_SALT', 'unit-test-salt');
    }
    if (!defined('PAYREXX_CONFIGS_PREFIX')) {
        define('PAYREXX_CONFIGS_PREFIX', 'payrexx_');
    }
    if (!defined('PAYREXX_PM_PREFIX')) {
        define('PAYREXX_PM_PREFIX', 'payrexx_');
    }
    if (!defined('PAYREXX_ADMIN_SETTINGS_ID')) {
        define('PAYREXX_ADMIN_SETTINGS_ID', 'payrexx');
    }
    if (!defined('PAYREXX_PLUGIN_DIR')) {
        define('PAYREXX_PLUGIN_DIR', __DIR__ . '/..');
    }
    if (!defined('PAYREXX_MAIN_FILE')) {
        define('PAYREXX_MAIN_FILE', __DIR__ . '/../woo-payrexx-gateway.php');
    }
    if (!defined('LANG')) {
        define('LANG', ['en', 'de', 'fr', 'it', 'nl']);
    }

    $GLOBALS['px_notices'] = [];
    $GLOBALS['px_logs'] = [];
    $GLOBALS['px_is_subscription'] = false;

    function __($text, $domain = 'default')
    {
        return $text;
    }

    function wc_add_notice($message, $notice_type = 'success')
    {
        $GLOBALS['px_notices'][] = ['message' => $message, 'type' => $notice_type];
    }

    function wc_get_logger()
    {
        return new class {
            public function error(string $message, array $context = []): void
            {
                $GLOBALS['px_logs'][] = ['level' => 'error', 'message' => $message, 'context' => $context];
            }
        };
    }

    function get_plugin_data($file)
    {
        return ['Version' => '3.1.36'];
    }

    function get_bloginfo($show = '')
    {
        return '7.2';
    }

    function wc_format_decimal($number, $dp = false)
    {
        return number_format((float) $number, is_int($dp) ? $dp : 2, '.', '');
    }

    function wc_get_price_decimals()
    {
        return 2;
    }

    function get_woocommerce_currency()
    {
        return 'CHF';
    }

    function get_option($name, $default = false)
    {
        return $default;
    }

    function get_locale()
    {
        return 'en_US';
    }

    function get_post_type($id)
    {
        return 'shop_order';
    }

    function apply_filters($tag, $value)
    {
        return $value;
    }

    function wc_get_checkout_url()
    {
        return 'https://example.test/checkout/';
    }

    function add_query_arg($args, $url = '')
    {
        return $url . '?' . http_build_query((array) $args);
    }

    function WC()
    {
        return (object) [
            'cart' => new class {
                public function get_cart(): array
                {
                    return [];
                }

                public function get_cart_contents_total(): float
                {
                    return 20.0;
                }

                public function get_shipping_total(): float
                {
                    return 0.0;
                }

                public function get_shipping_tax(): float
                {
                    return 0.0;
                }

                public function get_discount_total(): float
                {
                    return 0.0;
                }

                public function get_discount_tax(): float
                {
                    return 0.0;
                }

                public function get_fee_total(): float
                {
                    return 0.0;
                }

                public function get_fee_tax(): float
                {
                    return 0.0;
                }

                public function get_total($context = 'view'): float
                {
                    return 20.0;
                }

                public function get_total_tax(): float
                {
                    return 0.0;
                }

                public function empty_cart(): void
                {
                }
            },
        ];
    }

    class WC_Payment_Gateway
    {
        public $id = 'payrexx';
        public $supports = [];
        public $enabled = 'yes';
        public $title = 'Payrexx';
        public $description = '';

        public function get_return_url($order = null): string
        {
            return 'https://example.test/order-received/42/';
        }
    }

    class WC_Order
    {
        private int $id;

        public function __construct($order_id = 0)
        {
            $this->id = (int) $order_id;
        }

        public function get_id(): int
        {
            return $this->id;
        }

        public function get_order_number(): string
        {
            return (string) $this->id;
        }

        public function get_total($context = 'view'): string
        {
            return '20.00';
        }

        public function get_date_created()
        {
            return new class {
                public function __toString(): string
                {
                    return '2026-12-25 10:00:00';
                }
            };
        }

        public function get_billing_address_1(): string { return 'Bahnhofstrasse 1'; }
        public function get_billing_address_2(): string { return ''; }
        public function get_billing_first_name(): string { return 'Ana'; }
        public function get_billing_last_name(): string { return 'SecretBuyer'; }
        public function get_billing_company(): string { return ''; }
        public function get_billing_postcode(): string { return '8001'; }
        public function get_billing_city(): string { return 'Zurich'; }
        public function get_billing_country(): string { return 'CH'; }
        public function get_billing_phone(): string { return '+41441234567'; }
        public function get_billing_email(): string { return 'secret-buyer@example.test'; }
        public function get_meta($key, $single = true) { return ''; }
        public function update_meta_data($key, $value): void {}
        public function save(): void {}
        public function get_checkout_payment_url(): string { return 'https://example.test/order-pay/42/'; }
    }

    class WC_Subscriptions_Cart
    {
        public static function cart_contains_subscription(): bool
        {
            return (bool) $GLOBALS['px_is_subscription'];
        }
    }

    require_once __DIR__ . '/../src/Util/AmountUtil.php';
    require_once __DIR__ . '/../src/Util/BasketUtil.php';
    require_once __DIR__ . '/../src/Helper/PaymentHelper.php';
    require_once __DIR__ . '/../src/Helper/SubscriptionHelper.php';
    require_once __DIR__ . '/../src/Service/PayrexxApiService.php';
    require_once __DIR__ . '/../src/Model/PaymentMethod/Abstract/Base.php';
    require_once __DIR__ . '/../src/Model/PaymentMethod/Abstract/SubscriptionBase.php';

    class TestBaseGateway extends WC_Payrexx_Gateway_Base
    {
        public function __construct(PayrexxApiService $apiService)
        {
            $this->id = 'payrexx';
            $this->pm = '';
            $this->payrexxApiService = $apiService;
        }
    }

    class TestSubscriptionGateway extends WC_Payrexx_Gateway_SubscriptionBase
    {
        public function __construct(PayrexxApiService $apiService)
        {
            $this->id = 'payrexx_visa';
            $this->pm = 'visa';
            $this->subscriptions_enabled = 'yes';
            $this->payrexxApiService = $apiService;
        }
    }

    $passed = 0;
    $failed = 0;

    function run_test(string $name, callable $fn): void
    {
        global $passed, $failed;
        $GLOBALS['px_notices'] = [];
        $GLOBALS['px_logs'] = [];
        $GLOBALS['px_is_subscription'] = false;
        Payrexx::$nextCreateException = null;
        try {
            $fn();
            echo "  PASS  {$name}\n";
            $passed++;
        } catch (\Throwable $e) {
            echo "  FAIL  {$name}: {$e->getMessage()}\n";
            $failed++;
        }
    }

    function assert_same($expected, $actual, string $label): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException("{$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    $api = new PayrexxApiService('testshop', 'test-key', 'payrexx.com', '');

    run_test('createPayrexxGateway logs exception message and code without customer PII', function () use ($api) {
        Payrexx::$nextCreateException = new PayrexxException('Authentication failed', 401);
        $order = new WC_Order(42);
        $res = $api->createPayrexxGateway($order, WC()->cart, 20.0, '', [
            'reference' => '42',
            'success_redirect_url' => 'https://example.test/ok',
            'cancel_redirect_url' => 'https://example.test/cancel',
            'language' => 'en',
        ], false, false);

        assert_same(null, $res, 'return value');
        assert_same(1, count($GLOBALS['px_logs']), 'log count');
        $log = $GLOBALS['px_logs'][0];
        assert_same('error', $log['level'], 'log level');
        assert_same(['source' => 'payrexx'], $log['context'], 'log context');
        if (strpos($log['message'], '42') === false || strpos($log['message'], '401') === false || strpos($log['message'], 'Authentication failed') === false) {
            throw new \RuntimeException('Missing order id, code, or message in log: ' . $log['message']);
        }
        if (strpos($log['message'], 'secret-buyer@example.test') !== false || strpos($log['message'], 'SecretBuyer') !== false) {
            throw new \RuntimeException('Customer PII leaked into log: ' . $log['message']);
        }
    });

    run_test('Base::process_payment adds error notice and returns message when gateway creation fails', function () use ($api) {
        Payrexx::$nextCreateException = new PayrexxException('Internal Server Error', 500);
        $gw = new TestBaseGateway($api);
        $res = $gw->process_payment(42);

        assert_same('failure', $res['result'] ?? null, 'result');
        assert_same('Payment failed. Please choose another method.', $res['message'] ?? null, 'message');
        assert_same(1, count($GLOBALS['px_notices']), 'notice count');
        assert_same('error', $GLOBALS['px_notices'][0]['type'], 'notice type');
        assert_same('Payment failed. Please choose another method.', $GLOBALS['px_notices'][0]['message'], 'notice text');
        assert_same(1, count($GLOBALS['px_logs']), 'log count');
    });

    run_test('SubscriptionBase::process_payment adds error notice and returns message when gateway creation fails', function () use ($api) {
        $GLOBALS['px_is_subscription'] = true;
        Payrexx::$nextCreateException = new PayrexxException('Gateway timeout', 504);
        $gw = new TestSubscriptionGateway($api);
        $res = $gw->process_payment(42);

        assert_same('failure', $res['result'] ?? null, 'result');
        assert_same('Payment failed. Please choose another method.', $res['message'] ?? null, 'message');
        assert_same(1, count($GLOBALS['px_notices']), 'notice count');
        assert_same('error', $GLOBALS['px_notices'][0]['type'], 'notice type');
        assert_same('Payment failed. Please choose another method.', $GLOBALS['px_notices'][0]['message'], 'notice text');
        assert_same(1, count($GLOBALS['px_logs']), 'log count');
    });

    run_test('createPayrexxGateway formats numeric cURL error codes and includes reason when present', function () use ($api) {
        $ex = new PayrexxException('28', 0);
        $ex->setReason('Operation timed out');
        Payrexx::$nextCreateException = $ex;
        $order = new WC_Order(43);
        $res = $api->createPayrexxGateway($order, WC()->cart, 20.0, '', [
            'reference' => '43',
            'success_redirect_url' => 'https://example.test/ok',
            'cancel_redirect_url' => 'https://example.test/cancel',
            'language' => 'en',
        ], false, false);

        assert_same(null, $res, 'return value');
        assert_same(1, count($GLOBALS['px_logs']), 'log count');
        $msg = $GLOBALS['px_logs'][0]['message'];
        if (strpos($msg, 'cURL error 28 (Operation timed out)') === false) {
            throw new \RuntimeException('Unexpected formatted cURL log: ' . $msg);
        }
    });

    echo "\n{$passed} passed, {$failed} failed\n";
    exit($failed > 0 ? 1 : 0);
}
