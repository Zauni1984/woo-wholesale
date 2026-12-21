<?php
/**
 * Free shipping of selected shipping classes per wholesale role.
 *
 * Items of a free shipping class are moved into a shipping package of their
 * own, which costs nothing. Everything else in the cart is charged as if the
 * free items were not there.
 *
 * @package WooWholesalePro
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shipping hooks (static).
 */
class WWPro_Shipping {

	const FLAG = 'wwpro_free_shipping';

	/**
	 * Register hooks.
	 */
	public static function init() {
		// Split before Shiptastic (priority 1000) collects the items to pack.
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'split_packages' ), 900 );
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'scope_shiptastic_data' ), 1100 );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'free_rates' ), 90, 2 );
	}

	/**
	 * Free shipping classes of the current customer for a destination country.
	 *
	 * @param string $country Two-letter country code.
	 * @return int[]
	 */
	public static function free_classes( $country ) {
		$role = WWPro_Pricing::current_role();
		if ( null === $role ) {
			return array();
		}

		$config = WWPro_Roles::get( $role );
		if ( ! $config || empty( $config['free_shipping_classes'] ) ) {
			return array();
		}

		$countries = (array) $config['free_shipping_countries'];
		if ( ! empty( $countries ) && ! in_array( strtoupper( (string) $country ), $countries, true ) ) {
			return array();
		}

		return array_map( 'absint', (array) $config['free_shipping_classes'] );
	}

	/**
	 * Move the free items into packages of their own.
	 *
	 * @param array $packages Shipping packages.
	 * @return array
	 */
	public static function split_packages( $packages ) {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}

		$free_packages = array();

		foreach ( $packages as $index => $package ) {
			if ( empty( $package['contents'] ) || ! is_array( $package['contents'] ) ) {
				continue;
			}

			$country = isset( $package['destination']['country'] ) ? $package['destination']['country'] : '';
			$classes = self::free_classes( $country );
			if ( empty( $classes ) ) {
				continue;
			}

			$free = array();
			$paid = array();
			foreach ( $package['contents'] as $key => $item ) {
				$product = isset( $item['data'] ) ? $item['data'] : null;
				if ( $product instanceof WC_Product && $product->needs_shipping() && in_array( (int) $product->get_shipping_class_id(), $classes, true ) ) {
					$free[ $key ] = $item;
				} else {
					$paid[ $key ] = $item;
				}
			}

			if ( empty( $free ) ) {
				continue;
			}

			if ( ! self::contains_shippable( $paid ) ) {
				$packages[ $index ][ self::FLAG ] = 1;
				continue;
			}

			$free_package                  = $package;
			$free_package['contents']      = $free;
			$free_package['contents_cost'] = self::contents_cost( $free );
			$free_package[ self::FLAG ]    = 1;
			$free_packages[]               = $free_package;

			$packages[ $index ]['contents']      = $paid;
			$packages[ $index ]['contents_cost'] = self::contents_cost( $paid );
		}

		return empty( $free_packages ) ? $packages : array_merge( $packages, $free_packages );
	}

	/**
	 * Shiptastic rules without a "package" prefix look at the whole cart. Leave
	 * the free items out of that data, so that they do not raise the price of
	 * the other items.
	 *
	 * @param array $packages Shipping packages.
	 * @return array
	 */
	public static function scope_shiptastic_data( $packages ) {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}

		$charged  = array();
		$has_free = false;
		foreach ( $packages as $index => $package ) {
			if ( ! empty( $package[ self::FLAG ] ) ) {
				$has_free = true;
			} elseif ( isset( $package['package_data']['shipping_package_weight'] ) ) {
				$charged[ $index ] = $package['package_data'];
			}
		}

		if ( ! $has_free || empty( $charged ) ) {
			return $packages;
		}

		$totals = array();
		foreach ( array( 'total', 'subtotal', 'weight', 'volume', 'item_count' ) as $field ) {
			$totals[ $field ] = array_sum( array_column( $charged, 'shipping_package_' . $field ) );
		}

		$totals['products']                     = array();
		$totals['shipping_classes']             = array();
		$totals['has_missing_shipping_classes'] = false;
		foreach ( $charged as $data ) {
			$totals['products']        += (array) $data['shipping_package_products'];
			$totals['shipping_classes'] = array_unique( array_merge( $totals['shipping_classes'], (array) $data['shipping_package_shipping_classes'] ) );
			if ( ! empty( $data['shipping_package_has_missing_shipping_classes'] ) ) {
				$totals['has_missing_shipping_classes'] = true;
			}
		}

		foreach ( array_keys( $charged ) as $index ) {
			$packages[ $index ]['package_data'] = array_merge( $packages[ $index ]['package_data'], $totals );
		}

		return $packages;
	}

	/**
	 * Set every rate of a free package to zero.
	 *
	 * @param WC_Shipping_Rate[] $rates   Rates.
	 * @param array              $package Package.
	 * @return WC_Shipping_Rate[]
	 */
	public static function free_rates( $rates, $package ) {
		if ( empty( $package[ self::FLAG ] ) || ! is_array( $rates ) ) {
			return $rates;
		}

		foreach ( $rates as $rate ) {
			if ( ! $rate instanceof WC_Shipping_Rate || (float) $rate->get_cost() <= 0 ) {
				continue;
			}
			$rate->set_cost( 0 );
			$rate->set_taxes( array() );
			/* translators: %s: name of the shipping method */
			$rate->set_label( sprintf( __( '%s (free shipping)', 'woo-wholesale' ), $rate->get_label() ) );
		}

		return $rates;
	}

	/**
	 * Whether at least one item has to be shipped.
	 *
	 * @param array $items Cart items.
	 * @return bool
	 */
	private static function contains_shippable( $items ) {
		foreach ( $items as $item ) {
			if ( isset( $item['data'] ) && $item['data'] instanceof WC_Product && $item['data']->needs_shipping() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sum of the line totals.
	 *
	 * @param array $items Cart items.
	 * @return float
	 */
	private static function contents_cost( $items ) {
		$cost = 0.0;
		foreach ( $items as $item ) {
			$cost += isset( $item['line_total'] ) ? (float) $item['line_total'] : 0.0;
		}
		return $cost;
	}
}
