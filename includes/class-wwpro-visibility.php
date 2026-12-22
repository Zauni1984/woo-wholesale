<?php
/**
 * Price visibility.
 *
 * Hides prices from visitors who are not allowed to see them (guests, or
 * everybody without a wholesale role) and keeps them from ordering.
 *
 * The stored prices are never touched. Everything here works on the output:
 * price HTML, purchasability, variation data, structured data, the Store API
 * and the search and filter plugins that render prices on their own. Cron jobs,
 * payment callbacks and product syncs keep reading the real prices.
 *
 * @package WooWholesalePro
 */

defined( 'ABSPATH' ) || exit;

/**
 * Price visibility (static).
 */
class WWPro_Visibility {

	const MODE_ALL       = 'all';
	const MODE_LOGGED_IN = 'logged_in';
	const MODE_WHOLESALE = 'wholesale';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'authenticate_filter_requests' ), 1 );

		if ( self::MODE_ALL === self::mode() ) {
			return;
		}

		// Late priority: Germanized, themes and this plugin append to the price HTML.
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'filter_price_html' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'filter_purchasable' ), PHP_INT_MAX );
		add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'filter_purchasable' ), PHP_INT_MAX );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'filter_available_variation' ), PHP_INT_MAX );
		add_filter( 'woocommerce_product_is_on_sale', array( __CLASS__, 'filter_to_false' ), PHP_INT_MAX );
		add_filter( 'woocommerce_structured_data_product', array( __CLASS__, 'filter_structured_data' ), PHP_INT_MAX );

		// Sorting or filtering by price would give the prices away.
		add_action( 'init', array( __CLASS__, 'drop_price_query' ), 1 );
		add_filter( 'woocommerce_catalog_orderby', array( __CLASS__, 'filter_orderby_options' ), PHP_INT_MAX );
		add_filter( 'bsf_filter_definitions', array( __CLASS__, 'filter_bsf_definitions' ), PHP_INT_MAX );

		// Germanized: unit price, deposit, tax and shipping note next to the price.
		add_filter( 'woocommerce_gzd_hide_unit_text', array( __CLASS__, 'filter_to_true' ), PHP_INT_MAX );
		add_filter( 'woocommerce_gzd_hide_deposit_amount_text', array( __CLASS__, 'filter_to_true' ), PHP_INT_MAX );
		// Variable and grouped products do not ask woocommerce_gzd_hide_unit_text.
		add_filter( 'woocommerce_gzd_unit_price_html', array( __CLASS__, 'filter_to_empty' ), PHP_INT_MAX );
		add_filter( 'woocommerce_gzd_deposit_amount_html', array( __CLASS__, 'filter_to_empty' ), PHP_INT_MAX );
		add_filter( 'woocommerce_gzd_product_tax_info', array( __CLASS__, 'filter_to_empty' ), PHP_INT_MAX );
		add_filter( 'woocommerce_gzd_shipping_costs_text', array( __CLASS__, 'filter_to_empty' ), PHP_INT_MAX );

		// Advanced Woo Search.
		add_filter( 'aws_search_pre_filter_single_product', array( __CLASS__, 'filter_aws_result' ), PHP_INT_MAX );

		// Store API.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'filter_store_request' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'filter_store_response' ), PHP_INT_MAX, 3 );
		// WooCommerce also prints Store API responses into the page without a REST request.
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( __CLASS__, 'filter_store_response' ), PHP_INT_MAX, 3 );

		// Page output.
		add_action( 'template_redirect', array( __CLASS__, 'prepare_page' ), 5 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * Configured mode.
	 *
	 * @return string all|logged_in|wholesale
	 */
	public static function mode() {
		// Read directly: the defaults contain translated texts and this runs before init.
		$settings = get_option( WWPro_Settings::OPTION, array() );
		$mode     = is_array( $settings ) && isset( $settings['price_visibility'] ) ? $settings['price_visibility'] : self::MODE_ALL;

		return in_array( $mode, array( self::MODE_LOGGED_IN, self::MODE_WHOLESALE ), true ) ? $mode : self::MODE_ALL;
	}

	/**
	 * Whether the current request may see prices.
	 *
	 * @return bool
	 */
	public static function can_view_prices() {
		$mode = self::mode();

		if ( self::MODE_ALL === $mode ) {
			$allowed = true;
		} elseif ( ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			// Nobody is looking at the output of these requests.
			$allowed = true;
		} elseif ( ! is_user_logged_in() ) {
			$allowed = false;
		} elseif ( self::MODE_LOGGED_IN === $mode ) {
			$allowed = true;
		} else {
			$allowed = null !== WWPro_Roles::get_user_role() || current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_products' );
		}

		/**
		 * Filter whether the current request may see prices.
		 *
		 * @param bool   $allowed Whether prices are visible.
		 * @param string $mode    all|logged_in|wholesale.
		 */
		return (bool) apply_filters( 'wwpro_can_view_prices', $allowed, $mode );
	}

	/**
	 * Text shown in place of a price.
	 *
	 * @return string
	 */
	public static function price_label() {
		$label = (string) WWPro_Settings::get( 'hidden_price_label' );
		return '' !== $label ? $label : __( 'Price after login', 'woo-wholesale' );
	}

	/**
	 * Filter: price HTML.
	 *
	 * No link in here: product cards are links themselves.
	 *
	 * @param string $html Price HTML.
	 * @return string
	 */
	public static function filter_price_html( $html ) {
		if ( self::can_view_prices() ) {
			return $html;
		}
		return '<span class="wwpro-price-hidden">' . esc_html( self::price_label() ) . '</span>';
	}

	/**
	 * Filter: purchasable.
	 *
	 * @param bool $purchasable Purchasable.
	 * @return bool
	 */
	public static function filter_purchasable( $purchasable ) {
		return $purchasable && self::can_view_prices();
	}

	/**
	 * Filter: false while prices are hidden.
	 *
	 * @param bool $value Value.
	 * @return bool
	 */
	public static function filter_to_false( $value ) {
		return self::can_view_prices() ? $value : false;
	}

	/**
	 * Filter: true while prices are hidden.
	 *
	 * @param bool $value Value.
	 * @return bool
	 */
	public static function filter_to_true( $value ) {
		return self::can_view_prices() ? $value : true;
	}

	/**
	 * Filter: empty string while prices are hidden.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public static function filter_to_empty( $value ) {
		return self::can_view_prices() ? $value : '';
	}

	/**
	 * Filter: variation data for the product page script.
	 *
	 * @param array|false $data Variation data.
	 * @return array|false
	 */
	public static function filter_available_variation( $data ) {
		if ( ! is_array( $data ) || self::can_view_prices() ) {
			return $data;
		}
		$data['display_price']         = '';
		$data['display_regular_price'] = '';
		$data['price_html']            = '';
		$data['is_purchasable']        = false;
		return $data;
	}

	/**
	 * Filter: structured data.
	 *
	 * Search engines reject a product that has neither an offer nor a rating, so
	 * the markup is dropped completely unless there is a rating to show.
	 *
	 * @param array $markup Markup.
	 * @return array
	 */
	public static function filter_structured_data( $markup ) {
		if ( ! is_array( $markup ) || self::can_view_prices() ) {
			return $markup;
		}
		unset( $markup['offers'] );
		return empty( $markup['aggregateRating'] ) && empty( $markup['review'] ) ? array() : $markup;
	}

	/**
	 * Remove price sorting and price ranges from the request.
	 */
	public static function drop_price_query() {
		if ( self::can_view_prices() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- values are only removed.
		unset( $_GET['min_price'], $_GET['max_price'], $_REQUEST['min_price'], $_REQUEST['max_price'] );
		if ( isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) && 0 === strpos( $_GET['orderby'], 'price' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			unset( $_GET['orderby'], $_REQUEST['orderby'] );
		}
		// phpcs:enable
	}

	/**
	 * Filter: options of the sort dropdown.
	 *
	 * @param array $options Options.
	 * @return array
	 */
	public static function filter_orderby_options( $options ) {
		if ( is_array( $options ) && ! self::can_view_prices() ) {
			unset( $options['price'], $options['price-desc'] );
		}
		return $options;
	}

	/**
	 * Filter: remove the price range from BlockSocial Filters.
	 *
	 * @param array $definitions Filter definitions.
	 * @return array
	 */
	public static function filter_bsf_definitions( $definitions ) {
		if ( ! is_array( $definitions ) || self::can_view_prices() ) {
			return $definitions;
		}
		return array_values(
			array_filter(
				$definitions,
				static function ( $definition ) {
					return ! is_object( $definition ) || ! is_callable( array( $definition, 'source' ) ) || 'price' !== $definition->source();
				}
			)
		);
	}

	/**
	 * Filter: one result of Advanced Woo Search.
	 *
	 * @param array $result Result.
	 * @return array
	 */
	public static function filter_aws_result( $result ) {
		if ( is_array( $result ) && ! self::can_view_prices() ) {
			$result['f_price'] = '';
			$result['f_sale']  = false;
			$result['on_sale'] = false;
		}
		return $result;
	}

	/**
	 * Whether a REST request reads the catalog through the Store API.
	 *
	 * Orders and the checkout are left alone: whoever holds the order key is
	 * looking at an own order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function is_store_catalog_request( $request ) {
		return $request instanceof WP_REST_Request
			&& (bool) preg_match( '#^/wc/store(/v\d+)?/(products|cart)(/|$)#', $request->get_route() );
	}

	/**
	 * Filter: drop price sorting and price ranges from Store API requests.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function filter_store_request( $response, $handler, $request ) {
		if ( ! self::is_store_catalog_request( $request ) || self::can_view_prices() ) {
			return $response;
		}
		foreach ( array( 'min_price', 'max_price' ) as $param ) {
			unset( $request[ $param ] );
		}
		if ( 'price' === $request['orderby'] ) {
			$request['orderby'] = 'date';
		}
		return $response;
	}

	/**
	 * Filter: remove prices from Store API responses.
	 *
	 * @param mixed           $response Response.
	 * @param array           $handler  Handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function filter_store_response( $response, $handler, $request ) {
		if ( ! $response instanceof WP_REST_Response || ! self::is_store_catalog_request( $request ) || self::can_view_prices() ) {
			return $response;
		}
		$response->set_data( self::strip_prices( $response->get_data() ) );
		return $response;
	}

	/**
	 * Blank every price in Store API data.
	 *
	 * @param mixed $data Data.
	 * @return mixed
	 */
	private static function strip_prices( $data ) {
		if ( $data instanceof stdClass ) {
			$data = (object) self::strip_prices( (array) $data );
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $data as $key => $value ) {
			// WooCommerce: prices. Germanized: unit_prices and deposit_prices.
			if ( in_array( $key, array( 'prices', 'unit_prices', 'deposit_prices' ), true ) ) {
				$value = (array) $value;
				foreach ( array( 'price', 'regular_price', 'sale_price', 'amount' ) as $field ) {
					if ( isset( $value[ $field ] ) ) {
						$value[ $field ] = '';
					}
				}
				$value['price_range'] = null;
				unset( $value['raw_prices'] );
				$data[ $key ] = (object) $value;
			} elseif ( 'price_range' === $key ) {
				$data[ $key ] = null;
			} elseif ( 'price_html' === $key ) {
				$data[ $key ] = self::filter_price_html( '' );
			} elseif ( is_array( $value ) || $value instanceof stdClass ) {
				$data[ $key ] = self::strip_prices( $value );
			}
		}

		return $data;
	}

	/**
	 * Let BlockSocial Filters load products as the logged-in user.
	 *
	 * Filtering, sorting and "load more" fetch the product grid over REST without
	 * a nonce, so WordPress answers as if a guest had asked: no wholesale prices,
	 * or no prices at all. Pages for logged-in users are never cached, so the
	 * nonce printed here is always their own.
	 */
	public static function authenticate_filter_requests() {
		if ( ! function_exists( 'bsf' ) || ! is_user_logged_in() ) {
			return;
		}
		if ( self::MODE_ALL === self::mode() && ! WWPro_Pricing::current_role() ) {
			return;
		}

		$data = wp_json_encode(
			array(
				'url'   => rest_url( 'blocksocial-filters/v1/filter' ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);

		wp_print_inline_script_tag(
			'( function ( data ) {
	var original = window.fetch;
	if ( ! original ) {
		return;
	}
	window.fetch = function ( input, init ) {
		if ( typeof input === "string" && input.indexOf( data.url ) === 0 ) {
			init = Object.assign( {}, init );
			init.headers = new Headers( init.headers || {} );
			init.headers.set( "X-WP-Nonce", data.nonce );
		}
		return original.call( window, input, init );
	};
}( ' . $data . ' ) );',
			array( 'id' => 'wwpro-filter-auth' )
		);
	}

	/**
	 * Prepare a page for a visitor who may not see prices.
	 *
	 * Runs on template_redirect: payment callbacks (wc-api) and cron have already
	 * finished at this point, so nothing that writes data can pick up the empty
	 * price.
	 */
	public static function prepare_page() {
		if ( self::can_view_prices() ) {
			return;
		}

		wp_enqueue_style( 'wwpro-frontend', WWPRO_URL . 'assets/css/frontend.css', array(), WWPRO_VERSION );

		// The login box takes the place of the add to cart form, whatever the product type.
		foreach ( array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ) as $type ) {
			remove_all_actions( 'woocommerce_' . $type . '_add_to_cart' );
			add_action( 'woocommerce_' . $type . '_add_to_cart', array( __CLASS__, 'render_box' ), 30 );
		}

		if ( is_cart() || is_checkout() ) {
			return;
		}

		// Analytics and themes print the raw price into the page.
		add_filter( 'woocommerce_product_get_price', '__return_empty_string', PHP_INT_MAX );
		add_filter( 'woocommerce_product_variation_get_price', '__return_empty_string', PHP_INT_MAX );
		add_action( 'shutdown', array( __CLASS__, 'restore_raw_prices' ), -1000 );
	}

	/**
	 * Hand out the raw price again before shutdown handlers run.
	 */
	public static function restore_raw_prices() {
		remove_filter( 'woocommerce_product_get_price', '__return_empty_string', PHP_INT_MAX );
		remove_filter( 'woocommerce_product_variation_get_price', '__return_empty_string', PHP_INT_MAX );
	}

	/**
	 * Output the notice in place of the add to cart form.
	 */
	public static function render_box() {
		global $product;

		if ( $product instanceof WC_Product && ! $product->is_type( array( 'variable', 'grouped' ) ) ) {
			echo wc_get_stock_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce template.
		}

		if ( is_user_logged_in() ) {
			$text = (string) WWPro_Settings::get( 'hidden_price_pending' );
			$text = '' !== $text ? $text : __( 'Your account has not been approved yet. Prices and orders are available as soon as we have checked your proof of business or association.', 'woo-wholesale' );
			$link = '';
		} else {
			$text = (string) WWPro_Settings::get( 'hidden_price_guest' );
			$text = '' !== $text ? $text : __( 'We only supply retailers and growers associations. Please log in to see prices and to order.', 'woo-wholesale' );
			$url  = wc_get_page_permalink( 'myaccount' );
			$link = '<a class="button wwpro-login-button" href="' . esc_url( $url ? $url : wp_login_url() ) . '">' . esc_html__( 'Log in or register', 'woo-wholesale' ) . '</a>';
		}

		echo '<div class="wwpro-login-box"><p>' . wp_kses_post( make_clickable( esc_html( $text ) ) ) . '</p>' . wp_kses_post( $link ) . '</div>';
	}

	/**
	 * Body class for theming.
	 *
	 * @param string[] $classes Classes.
	 * @return string[]
	 */
	public static function body_class( $classes ) {
		if ( ! self::can_view_prices() ) {
			$classes[] = 'wwpro-prices-hidden';
		}
		return $classes;
	}
}
