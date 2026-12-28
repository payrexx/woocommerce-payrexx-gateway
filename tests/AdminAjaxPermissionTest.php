<?php

declare(strict_types=1);

/**
 * PP-23510 — The admin AJAX handlers require the permission to manage the shop they run on, in
 * addition to the nonce. This test drives the REAL WC_Payrexx_Gateway_Admin with WP stubs (the
 * plugin has no PHPUnit infrastructure - same style as PaymentHelperCancelGuardTest.php).
 *
 * Run:
 *   php tests/AdminAjaxPermissionTest.php
 */

define('PAYREXX_CONFIGS_PREFIX', 'payrexx_configs_');
define('PAYREXX_ADMIN_SETTINGS_ID', 'payrexx');
define('PAYREXX_MAIN_NAME', 'woo-payrexx-gateway/woo-payrexx-gateway.php');

/** wp_send_json_*() ends the request. */
class PxJsonResponse extends \Exception
{
    public function __construct(public bool $success, public ?int $status)
    {
        parent::__construct();
    }
}

function __($text, $domain = 'default')
{
    return $text;
}

function add_action(...$args)
{
}

function add_filter(...$args)
{
}

function sanitize_text_field($value)
{
    return $value;
}

function wp_verify_nonce($nonce, $action)
{
    return $nonce === 'valid-' . $action;
}

function current_user_can($capability)
{
    return in_array($capability, $GLOBALS['px_caps'], true);
}

function update_option($name, $value)
{
    $GLOBALS['px_options'][$name] = $value;
    return true;
}

function wp_send_json_error($data = null, $status = null)
{
    throw new PxJsonResponse(false, $status);
}

function wp_send_json_success($data = null, $status = null)
{
    throw new PxJsonResponse(true, $status);
}

class WC_Payrexx_Gateway
{
    public static function getPayrexxApiService()
    {
        return new class {
            public function validate_api_credentials($instance, $apiKey, $platform)
            {
                $GLOBALS['px_validated'] = true;
                return true;
            }
        };
    }
}

require __DIR__ . '/../includes/admin/class-wc-payrexx-gateway-admin.php';

function request(string $handler, string $nonce, array $caps): array
{
    $GLOBALS['px_caps'] = $caps;
    $GLOBALS['px_options'] = [];
    $GLOBALS['px_validated'] = false;
    $_POST = ['nonce' => $nonce, 'instance' => 'shop', 'api_key' => 'key', 'platform' => 'payrexx.com'];
    try {
        (new WC_Payrexx_Gateway_Admin('plugin.php'))->$handler();
    } catch (PxJsonResponse $response) {
        return [$response->success, $response->status, $GLOBALS['px_options'], $GLOBALS['px_validated']];
    }
    throw new \RuntimeException('no response sent');
}

$passed = 0;
$failed = 0;

function test(string $name, $expected, callable $fn): void
{
    global $passed, $failed;
    $actual = $fn();
    if ($actual === $expected) {
        $passed++;
        echo "  PASS  $name\n";
        return;
    }
    $failed++;
    echo "  FAIL  $name\n        -> expected " . json_encode($expected) . ', got ' . json_encode($actual) . "\n";
}

const STORE_NONCE = 'valid-wc_payrexx_gateway_connect_button_nonce';
const VERIFY_NONCE = 'valid-wc_payrexx_gateway_verify_nonce';
const STORED = ['payrexx_configs_instance' => 'shop', 'payrexx_configs_api_key' => 'key'];

test('store: valid nonce without permission => 403, nothing stored', [false, 403, [], false], function () {
    return request('payrexx_store_connect_settings', STORE_NONCE, ['read']);
});
test('store: invalid nonce with permission => rejected, nothing stored', [false, null, [], false], function () {
    return request('payrexx_store_connect_settings', 'invalid', ['manage_woocommerce']);
});
test('store: valid nonce with permission => stored', [true, null, STORED, false], function () {
    return request('payrexx_store_connect_settings', STORE_NONCE, ['manage_woocommerce']);
});
test('validate: valid nonce without permission => 403, no API call', [false, 403, [], false], function () {
    return request('payrexx_validate_api', VERIFY_NONCE, ['read']);
});
test('validate: valid nonce with permission => validated', [true, null, [], true], function () {
    return request('payrexx_validate_api', VERIFY_NONCE, ['manage_woocommerce']);
});

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
