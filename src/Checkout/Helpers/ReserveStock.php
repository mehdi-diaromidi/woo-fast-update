<?php

/**
 * Handle product stock reservation during checkout.
 */

namespace Automattic\WooCommerce\Checkout\Helpers;

use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Utilities\OrderUtil;

// Suppress linter warnings for dynamic method calls

defined('ABSPATH') || exit;

/**
 * Stock Reservation class.
 */
final class ReserveStock
{

	/**
	 * Is stock reservation enabled?
	 *
	 * @var boolean
	 */
	private $enabled = true;

	/**
	 * Constructor
	 */
	public function __construct()
	{
		// Table needed for this feature are added in 4.3.
		$this->enabled = get_option('woocommerce_schema_version', 0) >= 430;
	}

	/**
	 * Is stock reservation enabled?
	 *
	 * @return boolean
	 */
	protected function is_enabled()
	{
		return $this->enabled;
	}

	/**
	 * Query for any existing holds on stock for this item.
	 *
	 * @param \WC_Product $product Product to get reserved stock for.
	 * @param int         $exclude_order_id Optional order to exclude from the results.
	 *
	 * @return int|float Amount of stock already reserved.
	 */
	public function get_reserved_stock($product, $exclude_order_id = 0)
	{
		global $wpdb;

		// Error log: Check if system is enabled
		if (! $this->is_enabled()) {
			// error_log('[WooCommerce ReserveStock] get_reserved_stock: Stock reservation system is disabled. Product ID: ' . $product->get_id());
			return 0;
		}

		// Error log: Validate product
		if (! $product || ! $product->get_id()) {
			// error_log('[WooCommerce ReserveStock] get_reserved_stock: Invalid product provided. Product: ' . print_r($product, true));
			return 0;
		}

		$managed_by_id = $product->get_stock_managed_by_id();
		$query = $this->get_query_for_reserved_stock($managed_by_id, $exclude_order_id);

		// Error log: Query execution
		// error_log('[WooCommerce ReserveStock] get_reserved_stock: Executing query for product ID: ' . $managed_by_id . ', exclude order: ' . $exclude_order_id);
		// error_log('[WooCommerce ReserveStock] get_reserved_stock: Query: ' . $query);

		$result = $wpdb->get_var($query);

		// Error log: Query result
		if ($wpdb->last_error) {
			// error_log('[WooCommerce ReserveStock] get_reserved_stock: Database error: ' . $wpdb->last_error);
		}

		$reserved_amount = wc_stock_amount($result);
		// error_log('[WooCommerce ReserveStock] get_reserved_stock: Reserved amount: ' . $reserved_amount . ' for product ID: ' . $managed_by_id);

		return $reserved_amount;
	}

	/**
	 * Put a temporary hold on stock for an order if enough is available.
	 *
	 * @throws ReserveStockException If stock cannot be reserved.
	 *
	 * @param \WC_Order $order Order object.
	 * @param int       $minutes How long to reserve stock in minutes. Defaults to woocommerce_hold_stock_minutes.
	 */
	public function reserve_stock_for_order($order, $minutes = 0)
	{
		
	// Error log: Start of reservation process
	error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ========== START ==========');
	error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Starting stock reservation for order ID: ' . $order->get_id());

	// ⛓️ بررسی is_old flag
	$is_old = $order->get_meta('is_old');
	$update_only_mode = false; // حالت فقط UPDATE (بدون تغییر زمان‌ها)
	
	error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Checking is_old flag...');
	error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ is_old value: ' . var_export($is_old, true) . ' (type: ' . gettype($is_old) . ')');
	
	if ($is_old) {
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️⛓️⛓️ is_old=TRUE - Checking if reservation exists... ⛓️⛓️⛓️');
		
		// بررسی: آیا رزرو وجود دارد؟
		global $wpdb;
		$existing_reservation_count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d",
				$order->get_id()
			)
		);
		
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Existing reservations for order: ' . $existing_reservation_count);
		
		if ($existing_reservation_count > 0) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Reservation already exists - SKIP (Scenario 1: No changes) ⛓️');
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ========== END (SKIPPED) ==========');
			return;
		} else {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ No reservation found - Will UPDATE mode (Scenario 2/3: Replacement order)');
			$update_only_mode = true;
		}
	} else {
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ℹ️ is_old=FALSE or empty - Normal INSERT/UPDATE mode');
	}

		$minutes = $minutes ? $minutes : (int) get_option('woocommerce_hold_stock_minutes', 60);
		/**
		 * Filters the number of minutes an order should reserve stock for.
		 *
		 * This hook allows the number of minutes that stock in an order should be reserved for to be filtered, useful for third party developers to increase/reduce the number of minutes if the order meets certain criteria, or to exclude an order from stock reservation using a zero value.
		 *
		 * @since 8.8.0
		 *
		 * @param int       $minutes How long to reserve stock for the order in minutes. Defaults to woocommerce_hold_stock_minutes or 10 if block checkout entry.
		 * @param \WC_Order $order Order object.
		 */
		$minutes = (int) apply_filters('woocommerce_order_hold_stock_minutes', $minutes, $order);

		// Error log: Check reservation conditions
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Minutes: ' . $minutes . ', System enabled: ' . ($this->is_enabled() ? 'Yes' : 'No') . ', Update-only mode: ' . ($update_only_mode ? 'Yes' : 'No'));

		if (! $minutes || ! $this->is_enabled()) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Skipping reservation - Minutes: ' . $minutes . ', Enabled: ' . ($this->is_enabled() ? 'Yes' : 'No'));
			return;
		}

		$held_stock_notes = array();

		try {
			$items = array_filter(
				$order->get_items(),
				function ($item) {
					if (! $item->is_type('line_item') || ! method_exists($item, 'get_product')) {
						return false;
					}
					try {
						/** @var \WC_Product|null $product */
						$product = call_user_func(array($item, 'get_product'));
						return $product instanceof \WC_Product && $item->get_quantity() > 0;
					} catch (\Exception $e) {
						return false;
					}
				}
			);

			// Error log: Order items processing
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Processing ' . count($items) . ' items for order ID: ' . $order->get_id());

			$rows  = array();

			foreach ($items as $item) {
				if (! method_exists($item, 'get_product')) {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Item does not have get_product method - Item: ' . print_r($item, true));
					continue;
				}

				try {
					/** @var \WC_Product|null $product */
					$product = call_user_func(array($item, 'get_product'));
				} catch (\Exception $e) {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Error getting product from item - ' . $e->getMessage());
					continue;
				}

				// Error log: Product validation
				if ($product && $product instanceof \WC_Product) {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Processing item - Product ID: ' . $product->get_id() . ', Name: ' . $product->get_name() . ', In Stock: ' . ($product->is_in_stock() ? 'Yes' : 'No'));
				} else {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Invalid product in item - Item: ' . print_r($item, true));
					continue;
				}

				if (! $product->is_in_stock()) {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Product out of stock - ID: ' . $product->get_id() . ', Name: ' . $product->get_name());
					throw new ReserveStockException(
						'woocommerce_product_out_of_stock',
						sprintf(
							/* translators: %s: product name */
							__('&quot;%s&quot; is out of stock and cannot be purchased.', 'woocommerce'),
							$product->get_name()
						),
						403
					);
				}

				// --- Custom logic for pre-sale and variable products ---

				// --- Custom logic for pre-sale products ---
				$pre_sale_inventory = (int) get_post_meta($product->get_id(), 'md_pre_sale_inventory', true);
				$pre_sale_done      = (int) get_post_meta($product->get_id(), 'md_pre_sale_done', true);

				// If it's a pre-sale product and still has available inventory
				$is_pre_sale_active = ($pre_sale_inventory > 0 && $pre_sale_inventory > $pre_sale_done);

				// --- Default stock management condition ---
				if (! $product->managing_stock() || $product->backorders_allowed()) {

					// Allow reservation if it's an active pre-sale product
					if ($is_pre_sale_active) {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Pre-sale active product - ID: ' . $product->get_id() . ' (Inventory: ' . $pre_sale_inventory . ', Done: ' . $pre_sale_done . '). Reserving stock despite backorders.');
					} else {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Skipping product - Managing stock: ' . ($product->managing_stock() ? 'Yes' : 'No') . ', Backorders allowed: ' . ($product->backorders_allowed() ? 'Yes' : 'No'));
						continue;
					}
				}

				$managed_by_id = $product->get_stock_managed_by_id();

				/**
				 * Filter order item quantity.
				 *
				 * @param int|float             $quantity Quantity.
				 * @param WC_Order              $order    Order data.
				 * @param WC_Order_Item_Product $item Order item data.
				 */
				$item_quantity = apply_filters('woocommerce_order_item_quantity', $item->get_quantity(), $order, $item);

				$rows[$managed_by_id] = isset($rows[$managed_by_id]) ? $rows[$managed_by_id] + $item_quantity : $item_quantity;

				// Error log: Quantity calculation
				error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Calculated quantity for product ID ' . $managed_by_id . ': ' . $rows[$managed_by_id]);

				if (count($held_stock_notes) < 5) {
					// translators: %1$s is a product's formatted name, %2$d: is the quantity of said product to which the stock hold applied.
					$held_stock_notes[] = sprintf(_x('- %1$s &times; %2$d', 'held stock note', 'woocommerce'), $product->get_formatted_name(), $rows[$managed_by_id]);
				}
			}

			// Error log: Final rows to process
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Final rows to process: ' . print_r($rows, true));

		// ⛓️ اگر update_only_mode است، قبل از هر کاری Genesis Block را ذخیره کن
		if ($update_only_mode) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Saving Genesis Block BEFORE processing...');
			
			// ⛓️ ذخیره timestamp/expires قدیمی (Genesis Block)
			$genesis_reservation = $wpdb->get_row(
				"SELECT timestamp, expires FROM {$wpdb->wc_reserved_stock} ORDER BY timestamp ASC LIMIT 1"
			);
			
			if ($genesis_reservation) {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Genesis Block found - timestamp: ' . $genesis_reservation->timestamp . ', expires: ' . $genesis_reservation->expires);
				// ذخیره در متای سفارش برای استفاده بعدی
				$order->update_meta_data('_genesis_timestamp', $genesis_reservation->timestamp);
				$order->update_meta_data('_genesis_expires', $genesis_reservation->expires);
				$order->save();
				error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Saved Genesis Block to order meta');
			} else {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⚠️ No Genesis Block found in database');
			}
		}

		if (! empty($rows)) {
			foreach ($rows as $product_id => $quantity) {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Reserving ' . $quantity . ' units for product ID: ' . $product_id . ' (update_only: ' . ($update_only_mode ? 'Yes' : 'No') . ')');
				$this->reserve_stock_for_product($product_id, $quantity, $order, $minutes, $update_only_mode);
			}
		} else {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: No products to reserve stock for');
		}
		} catch (ReserveStockException $e) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Exception caught - ' . $e->getErrorCode() . ': ' . $e->getMessage());
			$this->release_stock_for_order($order);
			throw $e;
		}

		// Add order note after successfully holding the stock.
		if (! empty($held_stock_notes)) {
			$remaining_count = count($rows) - count($held_stock_notes);
			if ($remaining_count > 0) {
				$held_stock_notes[] = sprintf(
					// translators: %d is the remaining order items count.
					_nx('- ...and %d more item.', '- ... and %d more items.', $remaining_count, 'held stock note', 'woocommerce'),
					$remaining_count
				);
			}

			$order->add_order_note(
				sprintf(
					// translators: %1$s is a time in minutes, %2$s is a list of products and quantities.
					_x('Stock hold of %1$s minutes applied to: %2$s', 'held stock note', 'woocommerce'),
					$minutes,
					'<br>' . implode('<br>', $held_stock_notes)
				)
			);

		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: Successfully reserved stock and added order note');
	}
	
	// ⛓️ اگر update_only_mode بود، محصولات حذف شده را از دیتابیس پاک کن
	if ($update_only_mode) {
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Checking for removed products...');
		
		// لیست محصولات فعلی سفارش جدید
		$new_product_ids = array_keys($rows);
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ New order products: ' . implode(', ', $new_product_ids));
		
		// پیدا کردن همه رزروهای قدیمی (با order_id های قدیمی)
		$old_reservations = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id FROM {$wpdb->wc_reserved_stock} WHERE order_id != %d",
				$order->get_id()
			)
		);
		
		if ($old_reservations) {
			foreach ($old_reservations as $old_res) {
				// اگر محصول قدیمی در سفارش جدید نیست، پاکش کن
				if (!in_array($old_res->product_id, $new_product_ids)) {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ⛓️ Product ' . $old_res->product_id . ' removed from cart - Deleting reservation');
					
					$deleted = $wpdb->delete(
						$wpdb->wc_reserved_stock,
						array('product_id' => $old_res->product_id),
						array('%d')
					);
					
					if ($deleted) {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ✅ Deleted reservation for product ' . $old_res->product_id);
					} else {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ❌ Failed to delete reservation for product ' . $old_res->product_id);
					}
				}
			}
		}
		
		error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ✓ Cleanup completed');
	}
	
	error_log('[WooCommerce ReserveStock] reserve_stock_for_order: ========== END ==========');
}

	/**
	 * Release a temporary hold on stock for an order.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public function release_stock_for_order($order)
	{
		global $wpdb;

		error_log('[WooCommerce ReserveStock] release_stock_for_order: ========== START ==========');
		error_log('[WooCommerce ReserveStock] release_stock_for_order: Starting stock release for order ID: ' . $order->get_id());

		if (! $this->is_enabled()) {
			error_log('[WooCommerce ReserveStock] release_stock_for_order: Stock reservation system is disabled. Order ID: ' . $order->get_id());
			return;
		}

		// Error log: Validate order
		if (! $order || ! $order->get_id()) {
			error_log('[WooCommerce ReserveStock] release_stock_for_order: Invalid order provided. Order: ' . print_r($order, true));
			return;
		}
		
		// ⛓️ بررسی: آیا این سفارش در حال جایگزینی است؟
		$being_replaced = $order->get_meta('_lm_being_replaced');
		if ($being_replaced) {
			error_log('[WooCommerce ReserveStock] release_stock_for_order: ⛓️⛓️⛓️ Order is being REPLACED - SKIP release (keep reservation) ⛓️⛓️⛓️');
			error_log('[WooCommerce ReserveStock] release_stock_for_order: ========== END (SKIPPED) ==========');
			return;
		}

		// Error log: Check existing reservations before deletion
		$existing_reservations = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, stock_quantity FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d",
				$order->get_id()
			)
		);

		if ($existing_reservations) {
			// error_log('[WooCommerce ReserveStock] release_stock_for_order: Found ' . count($existing_reservations) . ' existing reservations for order ID: ' . $order->get_id());
			foreach ($existing_reservations as $reservation) {
				// error_log('[WooCommerce ReserveStock] release_stock_for_order: Releasing ' . $reservation->stock_quantity . ' units for product ID: ' . $reservation->product_id);
			}
		} else {
			// error_log('[WooCommerce ReserveStock] release_stock_for_order: No existing reservations found for order ID: ' . $order->get_id());
		}

		$result = $wpdb->delete(
			$wpdb->wc_reserved_stock,
			array(
				'order_id' => $order->get_id(),
			)
		);

		// Error log: Deletion result
		if ($wpdb->last_error) {
			// error_log('[WooCommerce ReserveStock] release_stock_for_order: Database error during deletion: ' . $wpdb->last_error);
		} else {
			// error_log('[WooCommerce ReserveStock] release_stock_for_order: Successfully deleted ' . $result . ' reservation records for order ID: ' . $order->get_id());
		}
	}

	/**
	 * Reserve stock for a product by inserting rows into the DB.
	 *
	 * @throws ReserveStockException If a row cannot be inserted.
	 *
	 * @param int       $product_id Product ID which is having stock reserved.
	 * @param int       $stock_quantity Stock amount to reserve.
	 * @param \WC_Order $order Order object which contains the product.
	 * @param int       $minutes How long to reserve stock in minutes.
	 * @param bool      $update_only_mode If true, only UPDATE existing reservation (keep timestamps).
	 */
	private function reserve_stock_for_product($product_id, $stock_quantity, $order, $minutes, $update_only_mode = false)
	{
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: Start - Product ID: ' . $product_id . ', Update-only mode: ' . ($update_only_mode ? 'Yes' : 'No'));
		global $wpdb;

		// error_log('[WooCommerce ReserveStock] reserve_stock_for_product: Starting reservation for product ID: ' . $product_id . ', Quantity: ' . $stock_quantity . ', Order ID: ' . $order->get_id() . ', Minutes: ' . $minutes);

		$product_data_store       = \WC_Data_Store::load('product');
		$query_for_stock          = $product_data_store->get_query_for_stock($product_id);
		$query_for_reserved_stock = $this->get_query_for_reserved_stock($product_id, $order->get_id());

		$current_stock   = (int) $wpdb->get_var($query_for_stock);
		$reserved_stock  = (int) $wpdb->get_var($query_for_reserved_stock);
		$available_stock = $current_stock - $reserved_stock;

		// error_log('[WooCommerce ReserveStock] reserve_stock_for_product: Current stock: ' . $current_stock . ', Reserved stock: ' . $reserved_stock . ', Available stock: ' . $available_stock . ', Required: ' . $stock_quantity);

		// ---- Custom Pre-Sale Logic with Reserved Stock Check ----
		$pre_sale_inventory = (int) get_post_meta($product_id, 'md_pre_sale_inventory', true);
		$pre_sale_done      = (int) get_post_meta($product_id, 'md_pre_sale_done', true);
		$backorders_quantity = max(0, $pre_sale_inventory - $pre_sale_done);
		
		// محاسبه موجودی کل (انبار + پیش‌فروش)
		$total_available_stock = $current_stock + $backorders_quantity;
		
		// محاسبه موجودی آزاد (بدون رزرو دیگران)
		$free_stock = $total_available_stock - $reserved_stock;
		
		$is_allowed_backorder = get_post_meta($product_id, '_backorders', true) === 'yes';
		$is_pre_sale_active = ($pre_sale_inventory > 0 && $pre_sale_inventory > $pre_sale_done);

	// ⛓️ اگر update_only_mode فعال است، فقط order_id و stock_quantity را UPDATE کن (زمان‌ها ثابت بمانند)
	if ($update_only_mode) {
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Update-only mode ACTIVE');
		
		// Get current user_id
		$current_user_id = get_current_user_id();
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Looking for existing reservation for product_id: ' . $product_id . ', user_id: ' . $current_user_id);
		
		// بررسی رکورد موجود - فقط برای همین کاربر
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->wc_reserved_stock} WHERE product_id = %d AND user_id = %d",
				$product_id,
				$current_user_id
			)
		);
		
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Existing reservation: ' . print_r($existing, true));
		
		if ($existing) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Found existing - Old order_id: ' . $existing->order_id . ', Old qty: ' . $existing->stock_quantity . ', timestamp: ' . $existing->timestamp . ', expires: ' . $existing->expires);
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Target - New order_id: ' . $order->get_id() . ', New qty: ' . $stock_quantity);
			
			// بررسی: آیا order_id یا quantity تغییر کرده؟
			$needs_update = ($existing->order_id != $order->get_id() || $existing->stock_quantity != $stock_quantity);
			
			if ($needs_update) {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Changes detected - Updating reservation (keeping timestamps)...');
				
				// Get user_id and prices
				$user_id = get_current_user_id();
				$prices = $this->get_product_prices_from_order($order, $product_id);
				
				// ⚠️ چون PRIMARY KEY ترکیبی از order_id و product_id است، نمی‌توانیم order_id را UPDATE کنیم
				// باید DELETE و INSERT کنیم
				if ($existing->order_id != $order->get_id()) {
					error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ order_id changed - Will DELETE old and INSERT new');
					
					// DELETE رکورد قدیمی
					$wpdb->delete(
						$wpdb->wc_reserved_stock,
						array(
							'order_id' => $existing->order_id,
							'product_id' => $product_id,
						),
						array('%d', '%d')
					);
					
					// INSERT رکورد جدید با همون timestamp/expires قدیمی
					$result = $wpdb->query(
						$wpdb->prepare(
							"INSERT INTO {$wpdb->wc_reserved_stock} (order_id, product_id, stock_quantity, timestamp, expires, user_id, prices) 
							VALUES (%d, %d, %d, %s, %s, %d, %s)",
							$order->get_id(),
							$product_id,
							$stock_quantity,
							$existing->timestamp,
							$existing->expires,
							$user_id,
							$prices
						)
					);
					
					if ($result) {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ✅ DELETE + INSERT successful - Timestamps preserved');
					} else {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ❌ INSERT error: ' . $wpdb->last_error);
					}
				} else {
					// فقط quantity تغییر کرده، می‌توانیم UPDATE کنیم
					$update_result = $wpdb->update(
						$wpdb->wc_reserved_stock,
						array(
							'stock_quantity' => $stock_quantity,
							'user_id' => $user_id,
							'prices' => $prices,
						),
						array(
							'order_id' => $order->get_id(),
							'product_id' => $product_id,
						),
						array('%d', '%d', '%s'),
						array('%d', '%d')
					);
					
					error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ UPDATE executed - Result: ' . $update_result . ' row(s) affected');
					
					if ($wpdb->last_error) {
						error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ❌ UPDATE error: ' . $wpdb->last_error);
						$result = false;
					} else {
						$result = 1; // موفق
						error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ✅ UPDATE successful - Timestamps preserved');
					}
				}
			} else {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ No changes needed - Reservation already correct (Scenario 1: redirect)');
				$result = 1; // رزرو قبلاً صحیح بود، موفق
			}
			
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Final state: order_id: ' . $order->get_id() . ', qty: ' . $stock_quantity . ', expires: ' . $existing->expires);
	} else {
		// ⛓️ محصول جدید است - باید با همون timestamp/expires قدیمی INSERT بشه
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⚠️ No existing reservation for NEW product ' . $product_id);
		
		// اول سعی کن از محصولات دیگر همین سفارش timestamp بگیری
		$other_reservation = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT timestamp, expires FROM {$wpdb->wc_reserved_stock} 
				WHERE order_id = %d AND product_id != %d 
				LIMIT 1",
				$order->get_id(),
				$product_id
			)
		);
		
		// اگر پیدا نشد، از Genesis Block متای سفارش استفاده کن
		if (!$other_reservation || !$other_reservation->timestamp) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⚠️ No reservation from other products - Checking Genesis Block from order meta');
			
			$genesis_timestamp = $order->get_meta('_genesis_timestamp');
			$genesis_expires = $order->get_meta('_genesis_expires');
			
			if ($genesis_timestamp && $genesis_expires) {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Found Genesis Block from order meta');
				$other_reservation = (object) [
					'timestamp' => $genesis_timestamp,
					'expires' => $genesis_expires
				];
			}
		}
		
		if ($other_reservation && $other_reservation->timestamp && $other_reservation->expires) {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Found Genesis timestamp/expires');
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ Will INSERT with: timestamp=' . $other_reservation->timestamp . ', expires=' . $other_reservation->expires);
			
			// Get user_id and prices
			$user_id = get_current_user_id();
			$prices = $this->get_product_prices_from_order($order, $product_id);
			
			// INSERT با همون timestamp/expires قدیمی
			$result = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->wc_reserved_stock} (order_id, product_id, stock_quantity, timestamp, expires, user_id, prices) 
					VALUES (%d, %d, %d, %s, %s, %d, %s)",
					$order->get_id(),
					$product_id,
					$stock_quantity,
					$other_reservation->timestamp,
					$other_reservation->expires,
					$user_id,
					$prices
				)
			);
			
			if ($result) {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ✅ INSERT successful with Genesis timestamps');
			} else {
				error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ❌ INSERT failed: ' . $wpdb->last_error);
			}
		} else {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⚠️ No Genesis timestamp found - Falling back to normal INSERT');
			$update_only_mode = false;
			$result = false;
		}
	}
}
	
	// اگر update_only_mode نبود یا UPDATE ناموفق بود، INSERT/UPDATE عادی انجام شود
	if (!$update_only_mode) {
		// Get user_id and prices
		$user_id = get_current_user_id();
		$prices = $this->get_product_prices_from_order($order, $product_id);
		
		// اگر پیش‌فروش فعال است و backorder مجاز است
		if ($is_pre_sale_active && $is_allowed_backorder) {

			// بررسی: آیا موجودی آزاد کافی است؟
			if ($free_stock >= $stock_quantity) {
				$result = $wpdb->query(
					$wpdb->prepare(
						"
					INSERT INTO {$wpdb->wc_reserved_stock} (order_id, product_id, stock_quantity, timestamp, expires, user_id, prices)
					VALUES (%d, %d, %d, NOW(), (NOW() + INTERVAL %d MINUTE), %d, %s)
					ON DUPLICATE KEY UPDATE expires = VALUES(expires), stock_quantity = VALUES(stock_quantity), user_id = VALUES(user_id), prices = VALUES(prices)
					",
						$order->get_id(),
						$product_id,
						$stock_quantity,
						$minutes,
						$user_id,
						$prices
					)
				);
			} else {
				// موجودی آزاد کافی نیست
				$result = false;
			}
		} else {
			// ---- Default WooCommerce Reservation ----
			$result = $wpdb->query(
				$wpdb->prepare(
					"
				INSERT INTO {$wpdb->wc_reserved_stock} (order_id, product_id, stock_quantity, timestamp, expires, user_id, prices)
				SELECT %d, %d, %d, NOW(), (NOW() + INTERVAL %d MINUTE), %d, %s FROM DUAL
				WHERE ($query_for_stock FOR UPDATE) - ($query_for_reserved_stock FOR UPDATE) >= %d
				ON DUPLICATE KEY UPDATE expires = VALUES(expires), stock_quantity = VALUES(stock_quantity), user_id = VALUES(user_id), prices = VALUES(prices)
				",
					$order->get_id(),
					$product_id,
					$stock_quantity,
					$minutes,
					$user_id,
					$prices,
					$stock_quantity
				)
			);
		}
	}

		if ($wpdb->last_error) {
			// error_log('[WooCommerce ReserveStock] reserve_stock_for_product: Database error: ' . $wpdb->last_error);
		} else {
			// error_log('[WooCommerce ReserveStock] reserve_stock_for_product: Query executed successfully. Result: ' . $result);
		}

		if (!$result) {
			$product = wc_get_product($product_id);
			// error_log('[WooCommerce ReserveStock] reserve_stock_for_product: Reservation failed - Not enough stock available. Product: ' . ($product ? $product->get_name() : '#' . $product_id) . ', Available: ' . $available_stock . ', Required: ' . $stock_quantity);

			throw new ReserveStockException(
				'woocommerce_product_not_enough_stock',
				sprintf(
					__('Not enough units of %s are available in stock to fulfil this order.', 'woocommerce'),
					$product ? $product->get_name() : '#' . $product_id
				),
				403
			);
		} else {
			error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ✅ Successfully processed reservation for product ID: ' . $product_id . ' in order ID: ' . $order->get_id());
		}
		
		// نمایش وضعیت نهایی رزرو
		$final_reservation = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->wc_reserved_stock} WHERE product_id = %d",
				$product_id
			)
		);
		error_log('[WooCommerce ReserveStock] reserve_stock_for_product: ⛓️ FINAL reservation state: ' . print_r($final_reservation, true));
	}

	/**
	 * Get reserved stock quantity for a specific user and product.
	 * 
	 * Logic:
	 * 1. Find all order IDs that have reserved stock for the given product (variation) ID
	 * 2. Get customer IDs for those orders
	 * 3. Check if the given user ID matches any of those customers
	 * 4. Sum up the quantities for matching orders and return the total
	 *
	 * @param int $product_id Product ID (can be variation ID) to check reserved stock for.
	 * @param int $user_id User ID to check reserved stock for.
	 * @return int|float Amount of stock reserved for the specific user.
	 */
	/**
	 * Get product prices from order item
	 */
	private function get_product_prices_from_order($order, $product_id)
	{
		foreach ($order->get_items() as $item) {
			if ($item->get_variation_id() == $product_id || $item->get_product_id() == $product_id) {
				$item_quantity = $item->get_quantity();
				if ($item_quantity > 0) {
					$regular_price = $item->get_subtotal() / $item_quantity;
					$price = $item->get_total() / $item_quantity;
					$sale_price = ($regular_price > $price) ? $price : 0;
					
					return json_encode(array(
						'regular_price' => $regular_price,
						'sale_price' => $sale_price,
						'price' => $price
					));
				}
			}
		}
		return json_encode(array('regular_price' => 0, 'sale_price' => 0, 'price' => 0));
	}

	public function get_user_reserved_stock_with_prices($product_id, $user_id)
	{
		global $wpdb;

		if (! $this->is_enabled()) {
			return array(0, 0, 0, 0);
		}

		if (! $product_id || ! $user_id) {
			return array(0, 0, 0, 0);
		}

		// Query directly from reserved stock table
		$reserved_data = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT stock_quantity, prices 
				FROM {$wpdb->wc_reserved_stock} 
				WHERE product_id = %d 
				AND user_id = %d 
				AND expires > NOW()
				LIMIT 1",
				$product_id,
				$user_id
			)
		);

		if (!$reserved_data) {
			return array(0, 0, 0, 0);
		}

		$reserved_amount = wc_stock_amount($reserved_data->stock_quantity);
		
		// Decode prices JSON
		$prices = json_decode($reserved_data->prices, true);
		$regular_price = isset($prices['regular_price']) ? $prices['regular_price'] : 0;
		$sale_price = isset($prices['sale_price']) ? $prices['sale_price'] : 0;
		$price = isset($prices['price']) ? $prices['price'] : 0;

		return array($reserved_amount, $regular_price, $sale_price, $price);
	}

	/**
	 * Returns query statement for getting reserved stock of a product.
	 *
	 * @param int $product_id Product ID.
	 * @param int $exclude_order_id Optional order to exclude from the results.
	 * @return string|void Query statement.
	 */
	private function get_query_for_reserved_stock($product_id, $exclude_order_id = 0)
	{
		global $wpdb;

		$join         = "$wpdb->posts posts ON stock_table.`order_id` = posts.ID";
		$where_status = "posts.post_status IN ( 'wc-checkout-draft', '" . OrderInternalStatus::PENDING . "' )";
		if (OrderUtil::custom_orders_table_usage_is_enabled()) {
			$join         = "{$wpdb->prefix}wc_orders orders ON stock_table.`order_id` = orders.id";
			$where_status = "orders.status IN ( 'wc-checkout-draft', '" . OrderInternalStatus::PENDING . "' )";
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$query = $wpdb->prepare(
			"
			SELECT COALESCE( SUM( stock_table.`stock_quantity` ), 0 ) FROM $wpdb->wc_reserved_stock stock_table
			LEFT JOIN $join
			WHERE $where_status
			AND stock_table.`expires` > NOW()
			AND stock_table.`product_id` = %d
			AND stock_table.`order_id` != %d
			",
			$product_id,
			$exclude_order_id
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		/**
		 * Filter: woocommerce_query_for_reserved_stock
		 * Allows to filter the query for getting reserved stock of a product.
		 *
		 * @since 4.5.0
		 * @param string $query            The query for getting reserved stock of a product.
		 * @param int    $product_id       Product ID.
		 * @param int    $exclude_order_id Order to exclude from the results.
		 */
		return apply_filters('woocommerce_query_for_reserved_stock', $query, $product_id, $exclude_order_id);
	}
}
