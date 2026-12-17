<?php
/**
 * Configurable delivery-rate repository.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores a small multi-client rate catalogue in one versioned WordPress option. */
class MIDR_Location_Delivery_Rates {

	const OPTION_NAME = 'midr_location_delivery_rates';

	/** @var array<int, array<string, mixed>>|null Request-level cache. */
	private static $cache = null;

	/** Install an empty catalogue. Client data is never seeded automatically. */
	public static function install() {
		add_option(
			self::OPTION_NAME,
			array(
				'schema_version' => MIDR_LOCATION_DELIVERY_DB_VERSION,
				'rates'          => array(),
			),
			'',
			false
		);
	}

	/**
	 * Return valid records in configured order. Corrupt records are ignored.
	 *
	 * @param bool $enabled_only Whether to return enabled records only.
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( $enabled_only = false ) {
		if ( null === self::$cache ) {
			$document = get_option( self::OPTION_NAME, array() );
			$records  = is_array( $document ) && isset( $document['rates'] ) && is_array( $document['rates'] ) ? $document['rates'] : array();
			$clean    = array();

			foreach ( $records as $record ) {
				$validated = self::validate_record( $record, false );
				if ( ! is_wp_error( $validated ) ) {
					$clean[] = $validated;
				}
			}

			usort(
				$clean,
				function ( $left, $right ) {
					$order = $left['sort_order'] <=> $right['sort_order'];
					return 0 !== $order ? $order : strcasecmp( $left['area'], $right['area'] );
				}
			);
			self::$cache = $clean;
		}

		if ( ! $enabled_only ) {
			return self::$cache;
		}

		return array_values(
			array_filter(
				self::$cache,
				function ( $record ) {
					return ! empty( $record['enabled'] );
				}
			)
		);
	}

	/**
	 * Return one enabled authoritative rate.
	 *
	 * @param string $id Stable record ID received from checkout.
	 * @param string $country Expected ISO country code.
	 * @param string $state Expected WooCommerce state/region code.
	 * @return array<string, mixed>|null
	 */
	public static function get_enabled( $id, $country = '', $state = '' ) {
		$id      = sanitize_key( $id );
		$country = strtoupper( sanitize_text_field( $country ) );
		$state   = strtoupper( sanitize_text_field( $state ) );

		foreach ( self::all( true ) as $record ) {
			if ( $record['id'] !== $id ) {
				continue;
			}
			if ( $country && $record['country'] !== $country ) {
				return null;
			}
			if ( $state && $record['state'] !== $state ) {
				return null;
			}
			return $record;
		}

		return null;
	}

	/** Group enabled records by WooCommerce country/state pair. */
	public static function grouped() {
		$groups = array();
		foreach ( self::all( true ) as $record ) {
			$key = self::region_key( $record['country'], $record['state'] );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array();
			}
			$groups[ $key ][] = $record;
		}
		return $groups;
	}

	/** Whether at least one enabled rate serves a destination. */
	public static function serves( $country, $state ) {
		$key    = self::region_key( $country, $state );
		$groups = self::grouped();
		return isset( $groups[ $key ] ) && ! empty( $groups[ $key ] );
	}

	/** Add a record while preventing duplicate country/state/area combinations. */
	public static function add( $record ) {
		$record = self::validate_record( $record, true );
		if ( is_wp_error( $record ) ) {
			return $record;
		}

		$records = self::all();
		if ( self::has_duplicate( $records, $record ) ) {
			return new WP_Error( 'midr_duplicate_rate', __( 'That country, state/region, and area already exists.', 'midr-location-based-delivery' ) );
		}

		$records[] = $record;
		self::persist( $records );
		return $record;
	}

	/** Replace the editable catalogue with a validated list. */
	public static function replace( $records ) {
		if ( ! is_array( $records ) ) {
			return new WP_Error( 'midr_invalid_rates', __( 'Invalid delivery-rate data.', 'midr-location-based-delivery' ) );
		}

		$clean = array();
		$ids   = array();
		foreach ( $records as $record ) {
			$validated = self::validate_record( $record, false );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
			if ( self::has_duplicate( $clean, $validated ) ) {
				return new WP_Error( 'midr_duplicate_rate', __( 'Duplicate country, state/region, and area combinations are not allowed.', 'midr-location-based-delivery' ) );
			}
			if ( in_array( $validated['id'], $ids, true ) ) {
				return new WP_Error( 'midr_duplicate_id', __( 'Duplicate delivery-rate identifiers are not allowed.', 'midr-location-based-delivery' ) );
			}
			$clean[] = $validated;
			$ids[]   = $validated['id'];
		}

		self::persist( $clean );
		return true;
	}

	/** Merge imported records, updating exact location matches and adding new ones. */
	public static function merge( $imported ) {
		if ( ! is_array( $imported ) ) {
			return new WP_Error( 'midr_invalid_import', __( 'Invalid import data.', 'midr-location-based-delivery' ) );
		}

		$records = self::all();
		$count   = 0;
		foreach ( $imported as $candidate ) {
			$validated = self::validate_record( $candidate, empty( $candidate['id'] ) );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			$match = self::identity( $validated );
			$found = false;
			foreach ( $records as $index => $existing ) {
				if ( self::identity( $existing ) === $match ) {
					$validated['id'] = $existing['id'];
					$records[ $index ] = $validated;
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				$base = $validated['id'];
				$used = wp_list_pluck( $records, 'id' );
				$next = 2;
				while ( in_array( $validated['id'], $used, true ) ) {
					$validated['id'] = $base . '-' . $next;
					++$next;
				}
				$records[] = $validated;
			}
			++$count;
		}

		$result = self::replace( $records );
		return is_wp_error( $result ) ? $result : $count;
	}

	/** Validate and normalize one record. */
	public static function validate_record( $record, $generate_id = false ) {
		if ( ! is_array( $record ) ) {
			return new WP_Error( 'midr_invalid_rate', __( 'Each delivery rate must be a record.', 'midr-location-based-delivery' ) );
		}

		$country = strtoupper( sanitize_text_field( isset( $record['country'] ) ? $record['country'] : '' ) );
		$state   = strtoupper( sanitize_text_field( isset( $record['state'] ) ? $record['state'] : '' ) );
		$area    = sanitize_text_field( isset( $record['area'] ) ? $record['area'] : '' );
		$fee     = isset( $record['fee'] ) && is_scalar( $record['fee'] ) ? trim( (string) $record['fee'] ) : '';

		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return new WP_Error( 'midr_invalid_country', __( 'Country must be a two-letter ISO code.', 'midr-location-based-delivery' ) );
		}
		if ( ! preg_match( '/^[A-Z0-9_-]{1,20}$/', $state ) ) {
			return new WP_Error( 'midr_invalid_state', __( 'State/region must use a valid WooCommerce code.', 'midr-location-based-delivery' ) );
		}
		if ( '' === $area || strlen( $area ) > 120 ) {
			return new WP_Error( 'midr_invalid_area', __( 'Area name is required and must be 120 characters or fewer.', 'midr-location-based-delivery' ) );
		}
		if ( '' === $fee || ! is_numeric( $fee ) || (float) $fee < 0 ) {
			return new WP_Error( 'midr_invalid_fee', sprintf( __( 'Enter a non-negative numeric fee for %s.', 'midr-location-based-delivery' ), $area ) );
		}

		$id = isset( $record['id'] ) ? sanitize_key( $record['id'] ) : '';
		if ( ! $id && $generate_id ) {
			$id = self::new_id( $country, $state, $area );
		}
		if ( ! $id ) {
			return new WP_Error( 'midr_invalid_id', __( 'A valid rate identifier is required.', 'midr-location-based-delivery' ) );
		}

		return array(
			'id'         => $id,
			'country'    => $country,
			'state'      => $state,
			'area'       => $area,
			'fee'        => wc_format_decimal( $fee, wc_get_price_decimals() ),
			'enabled'    => isset( $record['enabled'] ) ? wc_string_to_bool( $record['enabled'] ) : true,
			'sort_order' => isset( $record['sort_order'] ) ? max( 0, absint( $record['sort_order'] ) ) : 0,
		);
	}

	/** Build a normalized region key. */
	public static function region_key( $country, $state ) {
		return strtoupper( sanitize_text_field( $country ) ) . '|' . strtoupper( sanitize_text_field( $state ) );
	}

	/** Build the Additional Checkout Fields API ID for a region. */
	public static function checkout_field_id( $country, $state ) {
		return 'midr-location-based-delivery/area-' . strtolower( sanitize_key( $country . '-' . $state ) );
	}

	/** Friendly WooCommerce state name with a safe code fallback. */
	public static function state_name( $country, $state ) {
		if ( function_exists( 'WC' ) && WC()->countries ) {
			$states = WC()->countries->get_states( $country );
			if ( is_array( $states ) && isset( $states[ $state ] ) ) {
				return $states[ $state ];
			}
		}
		return $state;
	}

	/** Generate a stable-looking unique ID without exposing the fee. */
	private static function new_id( $country, $state, $area ) {
		$base = sanitize_title( $country . '-' . $state . '-' . $area );
		$id   = $base;
		$used = wp_list_pluck( self::all(), 'id' );
		$next = 2;
		while ( in_array( $id, $used, true ) ) {
			$id = $base . '-' . $next;
			++$next;
		}
		return $id;
	}

	/** Normalized duplicate identity. */
	private static function identity( $record ) {
		return strtolower( $record['country'] . '|' . $record['state'] . '|' . trim( $record['area'] ) );
	}

	/** Check a candidate against an array of records. */
	private static function has_duplicate( $records, $candidate ) {
		$identity = self::identity( $candidate );
		foreach ( $records as $record ) {
			if ( self::identity( $record ) === $identity && $record['id'] !== $candidate['id'] ) {
				return true;
			}
		}
		return false;
	}

	/** Persist the complete validated document. */
	private static function persist( $records ) {
		update_option(
			self::OPTION_NAME,
			array(
				'schema_version' => MIDR_LOCATION_DELIVERY_DB_VERSION,
				'rates'          => array_values( $records ),
			),
			false
		);
		self::$cache = null;
	}
}
