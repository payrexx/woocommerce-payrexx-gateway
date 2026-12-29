<?php

namespace PayrexxPaymentGateway\Helper;

use WC_Payrexx_Gateway;
use PayrexxPaymentGateway\Service\OrderService;
use WC_Order;

class PaymentHelper
{
	public static function handleError(): void {
		if (!isset($_GET['order_id']) || !isset($_GET['order_hash'])) {
			return;
		}
		$order_id = $_GET['order_id'];
		$requestHash = $_GET['order_hash'];

		$order = new WC_Order( $order_id );

		// Check if request valid
		if (!is_string($requestHash) || !hash_equals(self::getOrderHash($order), $requestHash)) {
			return;
		}

		$orderService = WC_Payrexx_Gateway::getOrderService();
		$payrexxApiService = WC_Payrexx_Gateway::getPayrexxApiService();
		$gatewayId = intval( $order->get_meta( 'payrexx_gateway_id', true ) );

		// A sibling attempt on the same gateway may have paid; don't cancel on redirect while
		// a live transaction exists - let the webhook settle it (PP-20477).
		// An order that was placed again with a payment method of another plugin is not ours to cancel.
		if ( $orderService->isPayrexxOrder( $order )
			&& ! self::isReplacedPaymentPage( $order )
			&& ! $payrexxApiService->gatewayHasLiveTransaction( $gatewayId )
		) {
			// Subscription orders: 'failed' keeps the WCS subscription on-hold instead of cancelling it permanently.
			$order_status = $orderService->orderContainsSubscription( $order )
				? OrderService::WC_STATUS_FAILED
				: OrderService::WC_STATUS_CANCELLED;
			// The cancel url is a plain GET whose hash never changes, so it can be replayed at
			// any time. transition_allowed() refuses for paid or already cancelled orders -
			// their transactions are none of this request's business, so the Payrexx side is
			// only cleaned up when this request really does cancel the order.
			if ( $orderService->transition_allowed( $order_status, $order ) ) {
				$orderService->transitionOrder( $order, $order_status );

				// Cancel first: a deleted gateway no longer exposes its waiting transactions.
				if ( ! $payrexxApiService->cancelWaitingTransactions( $gatewayId ) ) {
					// Silence here would recreate the exact bug this guards against, with
					// nothing left to diagnose it from.
					self::addCancelFailedNote( $order );
				}
				$payrexxApiService->deleteGatewayById( $gatewayId );
			}
		}

		if (get_option( PAYREXX_CONFIGS_PREFIX . 'new_checkout_after_cancel' ) === 'yes') {
			header( "Location:" . wc_get_checkout_url() );
			exit();
		}
	}

	/**
	 * PP-23029: close the payment page of an earlier attempt, otherwise its bill stays open and is reminded
	 * although the order is paid another way. Must run after the new gateway is stored on the order, so that
	 * the webhook of the cancelled bill is recognised as outdated.
	 *
	 * @param WC_Order $order     woocommerce order.
	 * @param int      $gatewayId replaced payrexx gateway id.
	 * @return void
	 */
	public static function closeReplacedGateway( WC_Order $order, int $gatewayId ): void {
		if ( ! $gatewayId ) {
			return;
		}
		if ( ! WC_Payrexx_Gateway::getPayrexxApiService()->closeReplacedGateway( $gatewayId, self::buildOrderReference( $order ) ) ) {
			self::addCancelFailedNote( $order );
		}
	}

	/**
	 * PP-23029: a closed payment page redirects to its cancel url as well. That must not cancel the order,
	 * which is paid on the newer page. Pages opened before this parameter existed are treated as current.
	 *
	 * @param WC_Order $order woocommerce order.
	 * @return bool
	 */
	private static function isReplacedPaymentPage( WC_Order $order ): bool {
		return isset( $_GET['payrexx_replaces'] )
			&& intval( $_GET['payrexx_replaces'] ) !== intval( $order->get_meta( self::REPLACED_GATEWAY_META, true ) );
	}

	public static function addCancelFailedNote( WC_Order $order ): void {
		$order->add_order_note(
			__(
				'Payrexx: an open transaction of this order could not be cancelled automatically. Please check the payment in the Payrexx backend.',
				'woo-payrexx-gateway'
			)
		);
	}

	const ORDER_REFERENCE_META = 'payrexx_reference';
	const REPLACED_GATEWAY_META = 'payrexx_replaced_gateway_id';
	const ORDER_NUMBER_REFERENCE_USED = 'order_number_reference_used';

	/**
	 * Builds the merchant reference sent to Payrexx and assigns it to the order: a reference other than the
	 * order id is stored on it, because the webhook can then no longer derive the order from the reference alone.
	 *
	 * @param WC_Order $order order the gateway is created for.
	 * @return string
	 */
	public static function assignOrderReference( WC_Order $order ): string {
		$reference = self::buildOrderReference( $order );
		if ( $reference === self::buildLegacyReference( $order ) ) {
			return $reference;
		}

		$order->update_meta_data( self::ORDER_REFERENCE_META, $reference );
		$order->save();
		// Switches the webhook to the lookup that does not parse the reference, for good: orders and
		// subscriptions created with such a reference must still resolve after the setting is turned off.
		if ( get_option( PAYREXX_CONFIGS_PREFIX . self::ORDER_NUMBER_REFERENCE_USED ) !== 'yes' ) {
			update_option( PAYREXX_CONFIGS_PREFIX . self::ORDER_NUMBER_REFERENCE_USED, 'yes', false );
		}

		return $reference;
	}

	private static function buildLegacyReference( WC_Order $order ): string {
		$prefix = get_option( PAYREXX_CONFIGS_PREFIX . 'prefix' );
		return $prefix ? $prefix . '_' . $order->get_id() : (string) $order->get_id();
	}

	private static function buildOrderReference( WC_Order $order ): string {
		$prefix    = get_option( PAYREXX_CONFIGS_PREFIX . 'prefix' );
		$reference = self::buildLegacyReference( $order );
		if ( get_option( PAYREXX_CONFIGS_PREFIX . 'order_number_reference' ) === 'yes' ) {
			$reference = (string) $order->get_order_number();
			if ( $prefix ) {
				$reference = $prefix . '_' . $reference;
			}
		}

		$filteredReference = (string) apply_filters( 'payrexx_order_reference', $reference, $order );
		// The webhook rejects references that do not contain the prefix.
		if ( $filteredReference !== '' && ( ! $prefix || strpos( $filteredReference, $prefix ) !== false ) ) {
			$reference = $filteredReference;
		}

		return $reference;
	}

	public static function getCancelUrl( WC_Order $order ): string  {
		return add_query_arg([
			// The id of the new gateway is not known yet, the one it replaces identifies it as well.
			'payrexx_replaces' => intval( $order->get_meta( 'payrexx_gateway_id', true ) ),
			'payrexx_error' => '1',
			'order_id'      => $order->get_id(),
			'order_hash'    => self::getOrderHash( $order )
		], $order->get_checkout_payment_url() );
	}

	private static function getOrderHash( WC_Order $order ): string {
		return hash( 'sha256', AUTH_SALT . $order->get_id() . '|' . $order->get_date_created()->__toString() );
	}
}
