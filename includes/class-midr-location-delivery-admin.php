<?php
/**
 * Admin delivery-rate manager and CSV transport.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provides a focused WooCommerce submenu for authorized store staff. */
class MIDR_Location_Delivery_Admin {

	const CAPABILITY = 'midr_manage_location_delivery_rates';
	const PAGE_SLUG  = 'midr-location-based-delivery';
	const MAX_IMPORT_ROWS = 1000;
	const MAX_IMPORT_BYTES = 1048576;

	/** Register admin hooks. */
	public function hooks() {
		add_action( 'admin_init', array( __CLASS__, 'sync_capabilities' ) );
		add_action( 'admin_menu', array( $this, 'add_menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_midr_location_delivery_save', array( $this, 'save' ) );
		add_action( 'admin_post_midr_location_delivery_add', array( $this, 'add' ) );
		add_action( 'admin_post_midr_location_delivery_import', array( $this, 'import_csv' ) );
		add_action( 'admin_post_midr_location_delivery_export', array( $this, 'export_csv' ) );
	}

	/** Grant only administrators and recognized shop managers. */
	public static function sync_capabilities() {
		foreach ( array( 'administrator', 'midr_shop_manager', 'shop_manager' ) as $role_slug ) {
			$role = get_role( $role_slug );
			if ( $role && ! $role->has_cap( self::CAPABILITY ) ) {
				$role->add_cap( self::CAPABILITY );
			}
		}

		$product_manager = get_role( 'midr_product_manager' );
		if ( $product_manager && $product_manager->has_cap( self::CAPABILITY ) ) {
			$product_manager->remove_cap( self::CAPABILITY );
		}
	}

	/** Add the manager below WooCommerce without exposing general Woo settings. */
	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'MIDR Delivery Rates', 'midr-location-based-delivery' ),
			__( 'MIDR Delivery Rates', 'midr-location-based-delivery' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/** Load the small state-selector helper only on this page. */
	public function enqueue_assets( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'midr-location-delivery-admin',
			MIDR_LOCATION_DELIVERY_URL . 'assets/js/admin-rates.js',
			array(),
			MIDR_LOCATION_DELIVERY_VERSION,
			true
		);

		wp_localize_script(
			'midr-location-delivery-admin',
			'midrLocationDeliveryAdmin',
			array(
				'states'           => WC()->countries->get_states(),
				'selectStateLabel' => __( 'Select a state/region', 'midr-location-based-delivery' ),
				'noStatesLabel'    => __( 'No WooCommerce states available', 'midr-location-based-delivery' ),
			)
		);
	}

	/** Save edits, enabled status, deletions, and ordering as one validated transaction. */
	public function save() {
		$this->authorize( 'midr_location_delivery_save' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Known record fields are individually validated.
		$posted = isset( $_POST['rates'] ) && is_array( $_POST['rates'] ) ? wp_unslash( $_POST['rates'] ) : array();
		$delete = isset( $_POST['delete'] ) && is_array( $_POST['delete'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['delete'] ) ) : array();
		$clean  = array();

		foreach ( MIDR_Location_Delivery_Rates::all() as $existing ) {
			if ( in_array( $existing['id'], $delete, true ) ) {
				continue;
			}
			if ( ! isset( $posted[ $existing['id'] ] ) || ! is_array( $posted[ $existing['id'] ] ) ) {
				$this->redirect_error( __( 'A configured rate was missing from the submitted form.', 'midr-location-based-delivery' ) );
			}

			$row            = $posted[ $existing['id'] ];
			$row['id']      = $existing['id'];
			$row['enabled'] = isset( $row['enabled'] ) ? 'yes' : 'no';
			$clean[]        = $row;
		}

		$result = MIDR_Location_Delivery_Rates::replace( $clean );
		if ( is_wp_error( $result ) ) {
			$this->redirect_error( $result->get_error_message() );
		}
		$this->redirect_success( __( 'Delivery rates saved.', 'midr-location-based-delivery' ) );
	}

	/** Add one new validated record. */
	public function add() {
		$this->authorize( 'midr_location_delivery_add' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The repository validates every field.
		$record = isset( $_POST['rate'] ) && is_array( $_POST['rate'] ) ? wp_unslash( $_POST['rate'] ) : array();
		$record['enabled'] = isset( $record['enabled'] ) ? 'yes' : 'no';
		$result = MIDR_Location_Delivery_Rates::add( $record );

		if ( is_wp_error( $result ) ) {
			$this->redirect_error( $result->get_error_message() );
		}
		$this->redirect_success( __( 'Delivery area added.', 'midr-location-based-delivery' ) );
	}

	/** Import a small, strictly validated CSV and merge by country/state/area identity. */
	public function import_csv() {
		$this->authorize( 'midr_location_delivery_import' );

		if ( empty( $_FILES['rates_csv'] ) || ! is_array( $_FILES['rates_csv'] ) ) {
			$this->redirect_error( __( 'Choose a CSV file to import.', 'midr-location-based-delivery' ) );
		}

		$file = $_FILES['rates_csv']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$name = isset( $file['name'] ) ? sanitize_file_name( $file['name'] ) : '';
		$tmp  = isset( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		$size = isset( $file['size'] ) ? absint( $file['size'] ) : 0;
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! $tmp || ! is_uploaded_file( $tmp ) ) {
			$this->redirect_error( __( 'The CSV upload failed.', 'midr-location-based-delivery' ) );
		}
		if ( 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) || 0 === $size || $size > self::MAX_IMPORT_BYTES ) {
			$this->redirect_error( __( 'Upload a CSV file no larger than 1 MB.', 'midr-location-based-delivery' ) );
		}

		$handle = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Uploaded CSV is streamed and never persisted.
		if ( false === $handle ) {
			$this->redirect_error( __( 'The CSV file could not be read.', 'midr-location-based-delivery' ) );
		}

		$headers = fgetcsv( $handle );
		if ( isset( $headers[0] ) ) {
			$headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $headers[0] );
		}
		$expected = array( 'country', 'state', 'area', 'fee', 'enabled' );
		if ( $expected !== $headers ) {
			fclose( $handle );
			$this->redirect_error( __( 'CSV headers must be: country,state,area,fee,enabled', 'midr-location-based-delivery' ) );
		}

		$records = array();
		$line    = 1;
		while ( false !== ( $row = fgetcsv( $handle ) ) ) {
			++$line;
			if ( array( null ) === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) {
				continue;
			}
			if ( count( $records ) >= self::MAX_IMPORT_ROWS || 5 !== count( $row ) ) {
				fclose( $handle );
				$this->redirect_error( sprintf( __( 'Malformed CSV row at line %d, or the 1,000-row limit was exceeded.', 'midr-location-based-delivery' ), $line ) );
			}

			$enabled = strtolower( trim( (string) $row[4] ) );
			if ( ! in_array( $enabled, array( '1', '0', 'yes', 'no', 'true', 'false' ), true ) ) {
				fclose( $handle );
				$this->redirect_error( sprintf( __( 'Invalid enabled value at CSV line %d.', 'midr-location-based-delivery' ), $line ) );
			}

			$records[] = array(
				'country'    => $row[0],
				'state'      => $row[1],
				'area'       => $row[2],
				'fee'        => $row[3],
				'enabled'    => in_array( $enabled, array( '1', 'yes', 'true' ), true ),
				'sort_order' => $line * 10,
			);
		}
		fclose( $handle );

		$result = MIDR_Location_Delivery_Rates::merge( $records );
		if ( is_wp_error( $result ) ) {
			$this->redirect_error( $result->get_error_message() );
		}
		$this->redirect_success( sprintf( _n( '%d CSV row imported.', '%d CSV rows imported.', $result, 'midr-location-based-delivery' ), $result ) );
	}

	/** Export only business configuration, with no secrets or internal option structure. */
	public function export_csv() {
		$this->authorize( 'midr_location_delivery_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=midr-delivery-rates-' . gmdate( 'Y-m-d' ) . '.csv' );
		$output = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $output, array( 'country', 'state', 'area', 'fee', 'enabled' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		foreach ( MIDR_Location_Delivery_Rates::all() as $record ) {
			fputcsv( $output, array( $record['country'], $record['state'], $this->csv_safe_cell( $record['area'] ), $record['fee'], $record['enabled'] ? 'yes' : 'no' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv
		}
		fclose( $output );
		exit;
	}

	/** Render the CRUD, ordering, and CSV interface. */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage delivery rates.', 'midr-location-based-delivery' ), 403 );
		}

		$rates     = MIDR_Location_Delivery_Rates::all();
		$countries = WC()->countries->get_countries();
		$default_location = wc_format_country_state_string( get_option( 'woocommerce_default_country', 'NG' ) );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'MIDR Delivery Rates', 'midr-location-based-delivery' ); ?></h1>
			<p><?php echo esc_html__( 'Configure enabled delivery areas by WooCommerce country and state/region. Rates are looked up on the server.', 'midr-location-based-delivery' ); ?></p>
			<?php $this->render_notice(); ?>

			<h2><?php echo esc_html__( 'Configured areas', 'midr-location-based-delivery' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="midr_location_delivery_save">
				<?php wp_nonce_field( 'midr_location_delivery_save' ); ?>
				<table class="widefat striped">
					<thead><tr><th><?php echo esc_html__( 'Order', 'midr-location-based-delivery' ); ?></th><th><?php echo esc_html__( 'Country', 'midr-location-based-delivery' ); ?></th><th><?php echo esc_html__( 'State / Region', 'midr-location-based-delivery' ); ?></th><th><?php echo esc_html__( 'Area', 'midr-location-based-delivery' ); ?></th><th><?php echo esc_html__( 'Fee', 'midr-location-based-delivery' ); ?></th><th><?php echo esc_html__( 'Enabled', 'midr-location-based-delivery' ); ?></th><th><?php echo esc_html__( 'Delete', 'midr-location-based-delivery' ); ?></th></tr></thead>
					<tbody>
					<?php if ( ! $rates ) : ?><tr><td colspan="7"><?php echo esc_html__( 'No rates configured yet.', 'midr-location-based-delivery' ); ?></td></tr><?php endif; ?>
					<?php foreach ( $rates as $record ) : ?>
						<tr>
							<td><input class="small-text" type="number" min="0" step="1" name="rates[<?php echo esc_attr( $record['id'] ); ?>][sort_order]" value="<?php echo esc_attr( $record['sort_order'] ); ?>"></td>
							<td><?php $this->country_select( 'rates[' . $record['id'] . '][country]', $record['country'], $countries ); ?></td>
							<td><select class="midr-state-select" data-selected="<?php echo esc_attr( $record['state'] ); ?>" name="rates[<?php echo esc_attr( $record['id'] ); ?>][state]" required></select></td>
							<td><input type="text" maxlength="120" required name="rates[<?php echo esc_attr( $record['id'] ); ?>][area]" value="<?php echo esc_attr( $record['area'] ); ?>"></td>
							<td><input class="small-text" type="number" min="0" step="0.01" required name="rates[<?php echo esc_attr( $record['id'] ); ?>][fee]" value="<?php echo esc_attr( $record['fee'] ); ?>"></td>
							<td><input type="checkbox" name="rates[<?php echo esc_attr( $record['id'] ); ?>][enabled]" value="yes" <?php checked( $record['enabled'] ); ?>></td>
							<td><input type="checkbox" name="delete[]" value="<?php echo esc_attr( $record['id'] ); ?>"></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Save changes', 'midr-location-based-delivery' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Add delivery area', 'midr-location-based-delivery' ); ?></h2>
			<form class="midr-add-rate" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="midr_location_delivery_add">
				<?php wp_nonce_field( 'midr_location_delivery_add' ); ?>
				<?php $this->country_select( 'rate[country]', $default_location['country'], $countries ); ?>
				<select class="midr-state-select" data-selected="<?php echo esc_attr( $default_location['state'] ); ?>" name="rate[state]" required></select>
				<input type="text" maxlength="120" name="rate[area]" placeholder="<?php echo esc_attr__( 'Area name', 'midr-location-based-delivery' ); ?>" required>
				<input type="number" min="0" step="0.01" name="rate[fee]" placeholder="<?php echo esc_attr__( 'Fee', 'midr-location-based-delivery' ); ?>" required>
				<input type="number" min="0" step="1" name="rate[sort_order]" value="<?php echo esc_attr( ( count( $rates ) + 1 ) * 10 ); ?>" aria-label="<?php echo esc_attr__( 'Sort order', 'midr-location-based-delivery' ); ?>">
				<label><input type="checkbox" name="rate[enabled]" value="yes" checked> <?php echo esc_html__( 'Enabled', 'midr-location-based-delivery' ); ?></label>
				<?php submit_button( __( 'Add area', 'midr-location-based-delivery' ), 'secondary', 'submit', false ); ?>
			</form>

			<hr>
			<h2><?php echo esc_html__( 'CSV import / export', 'midr-location-based-delivery' ); ?></h2>
			<p><?php echo esc_html__( 'Format: country,state,area,fee,enabled. Import merges exact country/state/area matches and rejects the entire file when a row is malformed.', 'midr-location-based-delivery' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:1rem">
				<input type="hidden" name="action" value="midr_location_delivery_import">
				<?php wp_nonce_field( 'midr_location_delivery_import' ); ?>
				<input type="file" name="rates_csv" accept=".csv,text/csv" required>
				<?php submit_button( __( 'Import CSV', 'midr-location-based-delivery' ), 'secondary', 'submit', false ); ?>
			</form>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=midr_location_delivery_export' ), 'midr_location_delivery_export' ) ); ?>"><?php echo esc_html__( 'Export CSV', 'midr-location-based-delivery' ); ?></a>
		</div>
		<?php
	}

	/** Render a country selector tied to the state helper. */
	private function country_select( $name, $selected, $countries ) {
		$selected = strstr( $selected, ':', true ) ? strstr( $selected, ':', true ) : $selected;
		?>
		<select class="midr-country-select" name="<?php echo esc_attr( $name ); ?>" required>
			<?php foreach ( $countries as $code => $label ) : ?>
				<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $selected, $code ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/** Prevent spreadsheet formula execution when an administrator opens an export. */
	private function csv_safe_cell( $value ) {
		$value = (string) $value;
		return preg_match( '/^[=+\-@]/', $value ) ? "'" . $value : $value;
	}

	/** Render one escaped redirect notice. */
	private function render_notice() {
		if ( isset( $_GET['midr_message'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['midr_message'] ) ) ) . '</p></div>';
		}
		if ( isset( $_GET['midr_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['midr_error'] ) ) ) . '</p></div>';
		}
	}

	/** Enforce both the dedicated capability and an action-specific nonce. */
	private function authorize( $nonce_action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage delivery rates.', 'midr-location-based-delivery' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private function redirect_success( $message ) {
		wp_safe_redirect( add_query_arg( 'midr_message', $message, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) );
		exit;
	}

	private function redirect_error( $message ) {
		wp_safe_redirect( add_query_arg( 'midr_error', $message, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) );
		exit;
	}
}
