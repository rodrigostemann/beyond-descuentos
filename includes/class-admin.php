<?php
/**
 * "Discount campaigns" screen (WooCommerce → Marketing, next to Coupons): campaign list with
 * status and report, a form with a price preview, and general settings.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Admin {

	const SLUG = 'beyond-descuentos';
	const CAP  = 'manage_woocommerce';

	/** @var array|null Form to show again (preview or errors). */
	private static $form = null;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
	}

	public static function menu() {
		global $submenu;
		$parent = isset( $submenu['woocommerce-marketing'] ) ? 'woocommerce-marketing' : 'woocommerce';
		$title  = __( 'Discount campaigns', 'beyond-descuentos' );
		$hook   = add_submenu_page( $parent, $title, $title, self::CAP, self::SLUG, array( __CLASS__, 'page' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'handle' ) );
		}
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function assets() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || self::SLUG !== $_GET['page'] ) {
			return;
		}
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_script( 'wc-enhanced-select' );
	}

	/* ------------------------------------------------------------ Actions */

	public static function handle() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['bd_action'] ) ? sanitize_key( $_GET['bd_action'] ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// phpcs:enable

		if ( in_array( $action, array( 'toggle', 'delete' ), true ) && $id ) {
			check_admin_referer( 'bd_' . $action . '_' . $id );
			$before = Beyond_Descuentos_Campaigns::get( $id );
			if ( $before ) {
				if ( 'delete' === $action ) {
					Beyond_Descuentos_Campaigns::delete( $id );
					Beyond_Descuentos_Transitions::on_change( $before, null );
				} else {
					$cfg           = $before;
					$cfg['active'] = empty( $before['active'] );
					Beyond_Descuentos_Campaigns::save( $id, $before['name'], $cfg );
					Beyond_Descuentos_Transitions::on_change( $before, Beyond_Descuentos_Campaigns::get( $id ) );
				}
			}
			wp_safe_redirect( self::url( array( 'msg' => 'toggle' === $action ? 'toggled' : 'deleted' ) ) );
			exit;
		}

		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}

		if ( isset( $_POST['bd_settings_nonce'] ) ) {
			check_admin_referer( 'bd_settings', 'bd_settings_nonce' );
			$position = isset( $_POST['label_position'] ) ? sanitize_key( $_POST['label_position'] ) : 'price';
			$color    = sanitize_hex_color( wp_unslash( $_POST['label_color'] ?? '' ) );
			Beyond_Descuentos_Front::save_settings(
				array(
					'label_position' => $position,
					'label_color'    => $color ? $color : '#d63638',
					'label_font'     => Beyond_Descuentos_Front::safe_font( wp_unslash( $_POST['label_font'] ?? '' ) ),
					'show_savings'   => ! empty( $_POST['show_savings'] ),
				)
			);
			Beyond_Descuentos_Offers_Category::save_settings(
				array(
					'enabled'  => ! empty( $_POST['offers_enabled'] ),
					'category' => absint( $_POST['offers_category'] ?? 0 ),
					'undated'  => ! empty( $_POST['offers_undated'] ),
				)
			);
			Beyond_Descuentos_Transitions::purge_caches();
			wp_safe_redirect( self::url( array( 'msg' => 'settings' ) ) );
			exit;
		}

		if ( isset( $_POST['bd_nonce'] ) ) {
			check_admin_referer( 'bd_save', 'bd_nonce' );
			$id     = absint( $_POST['id'] ?? 0 );
			$name   = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
			$cfg    = self::read_form();
			$errors = self::validate( $name, $cfg );

			if ( isset( $_POST['preview'] ) || $errors ) {
				self::$form            = compact( 'id', 'name', 'cfg', 'errors' );
				self::$form['preview'] = isset( $_POST['preview'] ) && ! $errors;
				return;
			}
			$before = $id ? Beyond_Descuentos_Campaigns::get( $id ) : null;
			$saved  = Beyond_Descuentos_Campaigns::save( $id, $name, $cfg );
			if ( is_wp_error( $saved ) ) {
				self::$form            = compact( 'id', 'name', 'cfg' );
				self::$form['errors']  = array( $saved->get_error_message() );
				self::$form['preview'] = false;
				return;
			}
			Beyond_Descuentos_Transitions::on_change( $before, Beyond_Descuentos_Campaigns::get( $saved ) );
			Beyond_Descuentos_Report::flush();
			wp_safe_redirect( self::url( array( 'msg' => 'saved' ) ) );
			exit;
		}
	}

	private static function read_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle().
		$p    = wp_unslash( $_POST );
		$ints = function ( $k ) use ( $p ) {
			return array_values( array_filter( array_map( 'absint', (array) ( $p[ $k ] ?? array() ) ) ) );
		};
		$one  = function ( $k, array $allowed, $default ) use ( $p ) {
			$v = isset( $p[ $k ] ) ? (string) $p[ $k ] : $default;
			return in_array( $v, $allowed, true ) ? $v : $default;
		};
		$cfg  = Beyond_Descuentos_Campaigns::defaults();

		$cfg['active']             = ! empty( $p['active'] );
		$cfg['start']              = self::date_to_ts( $p['start'] ?? '' );
		$cfg['end']                = self::date_to_ts( $p['end'] ?? '' );
		$cfg['type']               = $one( 'type', array( 'percent', 'amount' ), 'percent' );
		$cfg['value']              = (float) wc_format_decimal( $p['value'] ?? 0 );
		$cfg['scope']              = $one( 'scope', array( 'store', 'categories', 'products' ), 'store' );
		$cfg['categories']         = $ints( 'categories' );
		$cfg['products']           = $ints( 'products' );
		$cfg['exclude_categories'] = $ints( 'exclude_categories' );
		$cfg['exclude_products']   = $ints( 'exclude_products' );
		$cfg['own_sale']           = $one( 'own_sale', array( 'respect', 'on_sale_price', 'best' ), 'best' );
		$cfg['coupons']            = $one( 'coupons', array( 'allow', 'block' ), 'allow' );
		$cfg['rounding']           = $one( 'rounding', array( 'no', '10', '100', '1000', '990' ), 'no' );
		$cfg['min_cart']           = max( 0, (float) wc_format_decimal( $p['min_cart'] ?? 0 ) );
		$cfg['min_qty']            = absint( $p['min_qty'] ?? 0 );
		$cfg['label']              = sanitize_text_field( $p['label'] ?? '' );
		$cfg['bar']                = ! empty( $p['bar'] );
		$cfg['bar_text']           = sanitize_text_field( $p['bar_text'] ?? '' );
		$cfg['bar_countdown']      = ! empty( $p['bar_countdown'] );
		$cfg['bar_bg']             = sanitize_hex_color( $p['bar_bg'] ?? '' ) ? sanitize_hex_color( $p['bar_bg'] ) : '#111111';
		$cfg['bar_color']          = sanitize_hex_color( $p['bar_color'] ?? '' ) ? sanitize_hex_color( $p['bar_color'] ) : '#ffffff';
		$cfg['add_to_offers']      = ! empty( $p['add_to_offers'] );
		// phpcs:enable
		return $cfg;
	}

	private static function validate( $name, array $cfg ) {
		$e = array();
		if ( '' === $name ) {
			$e[] = __( 'The campaign name is missing.', 'beyond-descuentos' );
		}
		if ( $cfg['value'] <= 0 ) {
			$e[] = __( 'The discount must be greater than zero.', 'beyond-descuentos' );
		}
		if ( 'percent' === $cfg['type'] && $cfg['value'] > 100 ) {
			$e[] = __( 'A percentage discount cannot exceed 100%.', 'beyond-descuentos' );
		}
		if ( $cfg['start'] && $cfg['end'] && $cfg['end'] <= $cfg['start'] ) {
			$e[] = __( 'The end date must be later than the start date.', 'beyond-descuentos' );
		}
		if ( 'categories' === $cfg['scope'] && ! $cfg['categories'] ) {
			$e[] = __( 'Choose at least one category.', 'beyond-descuentos' );
		}
		if ( 'products' === $cfg['scope'] && ! $cfg['products'] ) {
			$e[] = __( 'Choose at least one product.', 'beyond-descuentos' );
		}
		return $e;
	}

	private static function date_to_ts( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return 0;
		}
		$d = DateTime::createFromFormat( 'Y-m-d\TH:i', $v, wp_timezone() );
		return $d ? $d->getTimestamp() : 0;
	}

	private static function ts_to_date( $ts ) {
		return $ts ? wp_date( 'Y-m-d\TH:i', (int) $ts ) : '';
	}

	/** Short date and time for lists. */
	private static function short_date( $ts ) {
		return wp_date( _x( 'Y/m/d H:i', 'short date and time, see https://www.php.net/manual/datetime.format.php', 'beyond-descuentos' ), (int) $ts );
	}

	/** A price without HTML, for examples inside texts. */
	private static function plain_price( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/* ------------------------------------------------------------ Page */

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'beyond-descuentos' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$action = isset( $_GET['bd_action'] ) ? sanitize_key( $_GET['bd_action'] ) : '';
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// phpcs:enable

		echo '<div class="wrap bd-wrap">';
		self::admin_styles();
		$c = ( 'edit' === $action && $id ) ? Beyond_Descuentos_Campaigns::get( $id ) : null;
		if ( self::$form ) {
			self::form( self::$form['id'], self::$form['name'], self::$form['cfg'], self::$form['errors'], self::$form['preview'] );
		} elseif ( 'new' === $action ) {
			self::form( 0, '', Beyond_Descuentos_Campaigns::defaults(), array(), false );
		} elseif ( $c ) {
			self::form( $id, $c['name'], $c, array(), false );
		} else {
			self::campaign_list();
		}
		Beyond_Descuentos_Credit::render();
		echo '</div>';
	}

	private static function statuses() {
		return array(
			'live'      => array( _x( 'Live', 'campaign status', 'beyond-descuentos' ), '#00a32a' ),
			'scheduled' => array( _x( 'Scheduled', 'campaign status', 'beyond-descuentos' ), '#2271b1' ),
			'paused'    => array( _x( 'Paused', 'campaign status', 'beyond-descuentos' ), '#8c8f94' ),
			'ended'     => array( _x( 'Ended', 'campaign status', 'beyond-descuentos' ), '#50575e' ),
		);
	}

	private static function campaign_list() {
		$messages = array(
			'saved'    => __( 'Campaign saved.', 'beyond-descuentos' ),
			'toggled'  => __( 'Campaign status updated.', 'beyond-descuentos' ),
			'deleted'  => __( 'Campaign deleted.', 'beyond-descuentos' ),
			'settings' => __( 'Settings saved.', 'beyond-descuentos' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : '';
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Discount campaigns', 'beyond-descuentos' ); ?></h1>
		<a href="<?php echo esc_url( self::url( array( 'bd_action' => 'new' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'New campaign', 'beyond-descuentos' ); ?></a>
		<hr class="wp-header-end">
		<?php if ( isset( $messages[ $msg ] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $messages[ $msg ] ); ?></p></div>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'Store-wide discounts with a start and end date and time. The discounted price is calculated on the fly: the prices stored in the products are never modified. If several campaigns apply to the same product, the biggest discount wins (they do not stack). Products without a price are never touched.', 'beyond-descuentos' ); ?></p>
		<?php
		$campaigns = Beyond_Descuentos_Campaigns::all();
		$report    = Beyond_Descuentos_Report::by_campaign();
		$statuses  = self::statuses();
		?>
		<table class="widefat striped bd-table">
			<thead><tr>
				<th><?php esc_html_e( 'Campaign', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Status', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Discount', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Scope', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Dates', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Results', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'beyond-descuentos' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $campaigns ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'There are no campaigns yet.', 'beyond-descuentos' ); ?> <a href="<?php echo esc_url( self::url( array( 'bd_action' => 'new' ) ) ); ?>"><?php esc_html_e( 'Create the first one', 'beyond-descuentos' ); ?></a>.</td></tr>
			<?php endif; ?>
			<?php
			foreach ( $campaigns as $c ) :
				$status   = Beyond_Descuentos_Campaigns::status( $c );
				$r        = isset( $report[ $c['id'] ] ) ? $report[ $c['id'] ] : null;
				$edit_url = self::url(
					array(
						'bd_action' => 'edit',
						'id'        => $c['id'],
					)
				);
				?>
				<tr>
					<td><strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $c['name'] ); ?></a></strong></td>
					<td><span class="bd-status" style="background:<?php echo esc_attr( $statuses[ $status ][1] ); ?>"><?php echo esc_html( $statuses[ $status ][0] ); ?></span></td>
					<td><?php echo esc_html( self::discount_summary( $c ) ); ?></td>
					<td><?php echo esc_html( self::scope_summary( $c ) ); ?></td>
					<td><?php echo esc_html( self::dates_summary( $c ) ); ?></td>
					<td>
						<?php if ( $r ) : ?>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: number of orders */
									_n( '%s order', '%s orders', $r['orders'], 'beyond-descuentos' ),
									number_format_i18n( $r['orders'] )
								) . ' · ' . sprintf(
									/* translators: %s: number of units sold */
									_n( '%s unit', '%s units', (int) ceil( $r['units'] ), 'beyond-descuentos' ),
									wc_format_localized_decimal( $r['units'] + 0 )
								)
							);
							?>
							<br>
							<?php
							/* translators: %s: sales amount */
							echo wp_kses_post( sprintf( __( 'Sales %s', 'beyond-descuentos' ), wc_price( $r['sales'] ) ) );
							?>
							<br>
							<span class="description">
							<?php
							/* translators: %s: total savings given to customers */
							echo wp_kses_post( sprintf( __( 'Savings given %s', 'beyond-descuentos' ), wc_price( $r['savings'] ) ) );
							?>
							</span>
						<?php else : ?>
							<span class="description"><?php esc_html_e( 'No orders yet', 'beyond-descuentos' ); ?></span>
						<?php endif; ?>
					</td>
					<td class="bd-actions">
						<?php
						$toggle_url = wp_nonce_url(
							self::url(
								array(
									'bd_action' => 'toggle',
									'id'        => $c['id'],
								)
							),
							'bd_toggle_' . $c['id']
						);
						$delete_url = wp_nonce_url(
							self::url(
								array(
									'bd_action' => 'delete',
									'id'        => $c['id'],
								)
							),
							'bd_delete_' . $c['id']
						);
						?>
						<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'beyond-descuentos' ); ?></a> ·
						<a href="<?php echo esc_url( $toggle_url ); ?>"><?php echo $c['active'] ? esc_html__( 'Pause', 'beyond-descuentos' ) : esc_html__( 'Activate', 'beyond-descuentos' ); ?></a> ·
						<a class="bd-delete" href="<?php echo esc_url( $delete_url ); ?>" onclick="return confirm(<?php echo esc_attr( wp_json_encode( __( 'Delete this campaign? Orders already placed do not change.', 'beyond-descuentos' ) ) ); ?>);"><?php esc_html_e( 'Delete', 'beyond-descuentos' ); ?></a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Results: processing, completed and on-hold orders. Sales without taxes. Updated every 10 minutes.', 'beyond-descuentos' ); ?></p>

		<?php $s = Beyond_Descuentos_Front::settings(); ?>
		<h2><?php esc_html_e( 'General settings', 'beyond-descuentos' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'bd_settings', 'bd_settings_nonce' ); ?>
			<table class="form-table">
				<tr><th><?php esc_html_e( 'Discount badge', 'beyond-descuentos' ); ?></th><td>
					<label><input type="radio" name="label_position" value="price" <?php checked( $s['label_position'], 'price' ); ?>> <?php esc_html_e( 'Next to the price (works with any theme)', 'beyond-descuentos' ); ?></label><br>
					<label><input type="radio" name="label_position" value="image" <?php checked( $s['label_position'], 'image' ); ?>> <?php esc_html_e( 'On the product image (only if the theme uses the WooCommerce "Sale" badge)', 'beyond-descuentos' ); ?></label><br>
					<label><input type="radio" name="label_position" value="none" <?php checked( $s['label_position'], 'none' ); ?>> <?php esc_html_e( 'Do not show', 'beyond-descuentos' ); ?></label>
				</td></tr>
				<tr><th><label for="bd-color"><?php esc_html_e( 'Badge color', 'beyond-descuentos' ); ?></label></th><td><input type="color" id="bd-color" name="label_color" value="<?php echo esc_attr( $s['label_color'] ); ?>"></td></tr>
				<tr><th><label for="bd-font"><?php esc_html_e( 'Badge font', 'beyond-descuentos' ); ?></label></th><td><input type="text" id="bd-font" name="label_font" class="regular-text" value="<?php echo esc_attr( $s['label_font'] ); ?>" placeholder="inherit">
					<p class="description">
					<?php
					echo wp_kses(
						/* translators: 1: CSS value "inherit", 2 and 3: examples of CSS font values */
						sprintf( __( 'A CSS value. %1$s = the same as the price. To use the theme font, its variable or name: e.g. %2$s or %3$s.', 'beyond-descuentos' ), '<code>inherit</code>', '<code>var(--font-sans)</code>', '<code>"Montserrat", sans-serif</code>' ),
						array( 'code' => array() )
					);
					?>
					</p></td></tr>
				<tr><th><?php esc_html_e( 'Cart and checkout', 'beyond-descuentos' ); ?></th><td><label><input type="checkbox" name="show_savings" value="1" <?php checked( $s['show_savings'] ); ?>> <?php esc_html_e( 'Show the "You saved $X" row', 'beyond-descuentos' ); ?></label></td></tr>
				<?php $of = Beyond_Descuentos_Offers_Category::settings(); ?>
				<tr><th><?php esc_html_e( 'Automatic offers category', 'beyond-descuentos' ); ?></th><td>
					<label><input type="checkbox" name="offers_enabled" value="1" <?php checked( $of['enabled'] ); ?>> <?php esc_html_e( 'Add products to a category while they have a running sale', 'beyond-descuentos' ); ?></label><br>
					<label><?php esc_html_e( 'Category:', 'beyond-descuentos' ); ?> <?php self::category_select( 'offers_category', $of['category'] ); ?></label><br>
					<label><input type="checkbox" name="offers_undated" value="1" <?php checked( $of['undated'] ); ?>> <?php esc_html_e( 'Also include sale prices without dates', 'beyond-descuentos' ); ?></label>
					<p class="description"><?php esc_html_e( 'It counts the sale set on each product (its start and end dates) and the campaigns that have this option checked. The product keeps all its categories: only this one is added. When the sale ends, it is removed.', 'beyond-descuentos' ); ?><br>
					<?php esc_html_e( 'If a product with other categories is in this one without a running sale, it is removed (it comes back by itself on its next sale). If this is its only category, it is left alone.', 'beyond-descuentos' ); ?></p>
				</td></tr>
			</table>
			<?php submit_button( __( 'Save settings', 'beyond-descuentos' ), 'secondary' ); ?>
		</form>
		<?php
		self::offers_preview( $of );
	}

	private static function discount_summary( array $c ) {
		$t = Beyond_Descuentos_Campaigns::label( array_merge( $c, array( 'label' => '' ) ) );
		if ( (int) $c['min_qty'] > 1 ) {
			/* translators: %d: minimum quantity */
			$t .= ' ' . sprintf( __( 'when buying %d', 'beyond-descuentos' ), (int) $c['min_qty'] );
		}
		if ( (float) $c['min_cart'] > 0 ) {
			/* translators: %s: minimum cart amount */
			$t .= ' ' . sprintf( __( 'over %s', 'beyond-descuentos' ), self::plain_price( (float) $c['min_cart'] ) );
		}
		return $t;
	}

	private static function scope_summary( array $c ) {
		if ( 'categories' === $c['scope'] ) {
			$names = array();
			foreach ( (array) $c['categories'] as $tid ) {
				$t = get_term( (int) $tid, 'product_cat' );
				if ( $t && ! is_wp_error( $t ) ) {
					$names[] = $t->name;
				}
			}
			/* translators: %s: comma-separated category names */
			$text = sprintf( __( 'Categories: %s', 'beyond-descuentos' ), implode( ', ', $names ) );
		} elseif ( 'products' === $c['scope'] ) {
			$n = count( (array) $c['products'] );
			/* translators: %d: number of products */
			$text = sprintf( _n( '%d product', '%d products', $n, 'beyond-descuentos' ), $n );
		} else {
			$text = __( 'Whole store', 'beyond-descuentos' );
		}
		$excluded = count( (array) $c['exclude_products'] ) + count( (array) $c['exclude_categories'] );
		if ( ! $excluded ) {
			return $text;
		}
		/* translators: 1: scope description, 2: number of exclusions */
		return sprintf( _n( '%1$s (with %2$d exclusion)', '%1$s (with %2$d exclusions)', $excluded, 'beyond-descuentos' ), $text, $excluded );
	}

	private static function dates_summary( array $c ) {
		$from = $c['start'] ? self::short_date( $c['start'] ) : __( 'From activation', 'beyond-descuentos' );
		$to   = $c['end'] ? self::short_date( $c['end'] ) : __( 'no end', 'beyond-descuentos' );
		return $from . ' → ' . $to;
	}

	/* ------------------------------------------------------------ Form */

	private static function form( $id, $name, array $cfg, array $errors, $preview ) {
		$names = Beyond_Descuentos_Front::variable_names();
		?>
		<h1><?php echo $id ? esc_html__( 'Edit campaign', 'beyond-descuentos' ) : esc_html__( 'New campaign', 'beyond-descuentos' ); ?></h1>
		<p><a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( '← Back to campaigns', 'beyond-descuentos' ); ?></a></p>
		<?php foreach ( $errors as $e ) : ?>
			<div class="notice notice-error"><p><?php echo esc_html( $e ); ?></p></div>
		<?php endforeach; ?>

		<form method="post" id="bd-form">
			<?php wp_nonce_field( 'bd_save', 'bd_nonce' ); ?>
			<input type="hidden" name="id" value="<?php echo esc_attr( (int) $id ); ?>">

			<h2><?php esc_html_e( 'Campaign', 'beyond-descuentos' ); ?></h2>
			<table class="form-table">
				<tr><th><label for="bd-name"><?php esc_html_e( 'Name', 'beyond-descuentos' ); ?></label></th><td><input type="text" id="bd-name" name="name" class="regular-text" value="<?php echo esc_attr( $name ); ?>" placeholder="<?php esc_attr_e( 'E.g. Black Friday', 'beyond-descuentos' ); ?>" required></td></tr>
				<tr><th><?php esc_html_e( 'Status', 'beyond-descuentos' ); ?></th><td><label><input type="checkbox" name="active" value="1" <?php checked( $cfg['active'] ); ?>> <?php echo esc_html_x( 'Active', 'campaign checkbox', 'beyond-descuentos' ); ?></label>
					<p class="description"><?php esc_html_e( 'An active campaign applies by itself between the start and end dates. If you uncheck it, it is paused and prices go back to normal instantly.', 'beyond-descuentos' ); ?></p></td></tr>
				<tr><th><label for="bd-start"><?php esc_html_e( 'Start', 'beyond-descuentos' ); ?></label></th><td><input type="datetime-local" id="bd-start" name="start" value="<?php echo esc_attr( self::ts_to_date( $cfg['start'] ) ); ?>">
					<p class="description">
					<?php
					/* translators: %s: site time zone */
					echo esc_html( sprintf( __( 'Empty = as soon as it is activated. Time in %s.', 'beyond-descuentos' ), wp_timezone_string() ) );
					?>
					</p></td></tr>
				<tr><th><label for="bd-end"><?php esc_html_e( 'End', 'beyond-descuentos' ); ?></label></th><td><input type="datetime-local" id="bd-end" name="end" value="<?php echo esc_attr( self::ts_to_date( $cfg['end'] ) ); ?>">
					<p class="description"><?php esc_html_e( 'Empty = no end (until you pause it).', 'beyond-descuentos' ); ?></p></td></tr>
			</table>

			<h2><?php esc_html_e( 'Discount', 'beyond-descuentos' ); ?></h2>
			<table class="form-table">
				<tr><th><?php esc_html_e( 'Type', 'beyond-descuentos' ); ?></th><td>
					<label><input type="radio" name="type" value="percent" <?php checked( $cfg['type'], 'percent' ); ?>> <?php esc_html_e( 'Percentage (%)', 'beyond-descuentos' ); ?></label>&nbsp;&nbsp;
					<label><input type="radio" name="type" value="amount" <?php checked( $cfg['type'], 'amount' ); ?>> <?php esc_html_e( 'Fixed amount ($) per product', 'beyond-descuentos' ); ?></label>
				</td></tr>
				<tr><th><label for="bd-value"><?php esc_html_e( 'Value', 'beyond-descuentos' ); ?></label></th><td><input type="number" id="bd-value" name="value" min="0" step="any" value="<?php echo esc_attr( $cfg['value'] + 0 ); ?>" required> <span class="description"><?php esc_html_e( 'E.g. 20 = 20% or $20', 'beyond-descuentos' ); ?></span></td></tr>
				<tr><th><?php esc_html_e( 'Final price rounding', 'beyond-descuentos' ); ?></th><td>
					<select name="rounding">
						<?php
						$options = array(
							'no'   => __( 'No rounding', 'beyond-descuentos' ),
							/* translators: %s: example price */
							'10'   => sprintf( __( 'To the nearest ten (%s)', 'beyond-descuentos' ), self::plain_price( 27190 ) ),
							/* translators: %s: example price */
							'100'  => sprintf( __( 'To the nearest hundred (%s)', 'beyond-descuentos' ), self::plain_price( 27200 ) ),
							/* translators: %s: example price */
							'1000' => sprintf( __( 'To the nearest thousand (%s)', 'beyond-descuentos' ), self::plain_price( 27000 ) ),
							/* translators: %s: example price */
							'990'  => sprintf( __( 'Ending in 990 (%s)', 'beyond-descuentos' ), self::plain_price( 26990 ) ),
						);
						foreach ( $options as $v => $l ) :
							?>
							<option value="<?php echo esc_attr( $v ); ?>" <?php selected( (string) $cfg['rounding'], (string) $v ); ?>><?php echo esc_html( $l ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">
					<?php
					/* translators: %s: example price */
					echo esc_html( sprintf( __( 'Example with a calculated price of %s. Rounding never leaves the price above the regular one.', 'beyond-descuentos' ), self::plain_price( 27193 ) ) );
					?>
					</p>
				</td></tr>
				<tr><th><?php esc_html_e( 'Products that already have their own sale', 'beyond-descuentos' ); ?></th><td>
					<label><input type="radio" name="own_sale" value="best" <?php checked( $cfg['own_sale'], 'best' ); ?>> <?php esc_html_e( 'Use the lowest price between their sale and the campaign', 'beyond-descuentos' ); ?></label><br>
					<label><input type="radio" name="own_sale" value="respect" <?php checked( $cfg['own_sale'], 'respect' ); ?>> <?php esc_html_e( 'Respect their sale (the campaign leaves them alone)', 'beyond-descuentos' ); ?></label><br>
					<label><input type="radio" name="own_sale" value="on_sale_price" <?php checked( $cfg['own_sale'], 'on_sale_price' ); ?>> <?php esc_html_e( 'Apply the campaign on top of the sale price', 'beyond-descuentos' ); ?></label>
				</td></tr>
				<tr><th><?php esc_html_e( 'Coupons', 'beyond-descuentos' ); ?></th><td>
					<label><input type="radio" name="coupons" value="allow" <?php checked( $cfg['coupons'], 'allow' ); ?>> <?php esc_html_e( 'Allow coupons', 'beyond-descuentos' ); ?></label>&nbsp;&nbsp;
					<label><input type="radio" name="coupons" value="block" <?php checked( $cfg['coupons'], 'block' ); ?>> <?php esc_html_e( 'Block coupons if the cart has products from this campaign', 'beyond-descuentos' ); ?></label>
				</td></tr>
			</table>

			<h2><?php esc_html_e( 'Which products', 'beyond-descuentos' ); ?></h2>
			<table class="form-table">
				<tr><th><?php esc_html_e( 'Scope', 'beyond-descuentos' ); ?></th><td>
					<label><input type="radio" name="scope" value="store" <?php checked( $cfg['scope'], 'store' ); ?>> <?php esc_html_e( 'Whole store', 'beyond-descuentos' ); ?></label>&nbsp;&nbsp;
					<label><input type="radio" name="scope" value="categories" <?php checked( $cfg['scope'], 'categories' ); ?>> <?php esc_html_e( 'Some categories', 'beyond-descuentos' ); ?></label>&nbsp;&nbsp;
					<label><input type="radio" name="scope" value="products" <?php checked( $cfg['scope'], 'products' ); ?>> <?php esc_html_e( 'Some products', 'beyond-descuentos' ); ?></label>
					<p class="description"><?php esc_html_e( 'Products without a price (for example, items sold through a demo or a quote) are never touched.', 'beyond-descuentos' ); ?></p>
				</td></tr>
				<tr class="bd-if-categories"><th><?php esc_html_e( 'Included categories', 'beyond-descuentos' ); ?></th><td><?php self::category_checklist( 'categories', $cfg['categories'] ); ?><p class="description"><?php esc_html_e( 'Includes their subcategories.', 'beyond-descuentos' ); ?></p></td></tr>
				<tr class="bd-if-products"><th><?php esc_html_e( 'Included products', 'beyond-descuentos' ); ?></th><td><?php self::product_search( 'products', $cfg['products'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Exclude categories', 'beyond-descuentos' ); ?></th><td><?php self::category_checklist( 'exclude_categories', $cfg['exclude_categories'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Exclude products', 'beyond-descuentos' ); ?></th><td><?php self::product_search( 'exclude_products', $cfg['exclude_products'] ); ?></td></tr>
			</table>

			<h2><?php esc_html_e( 'Purchase conditions', 'beyond-descuentos' ); ?> <span class="description"><?php esc_html_e( '(optional)', 'beyond-descuentos' ); ?></span></h2>
			<table class="form-table">
				<tr><th><label for="bd-min-cart"><?php esc_html_e( 'Minimum cart amount', 'beyond-descuentos' ); ?></label></th><td><input type="number" id="bd-min-cart" name="min_cart" min="0" step="any" value="<?php echo esc_attr( $cfg['min_cart'] + 0 ); ?>"> <span class="description"><?php esc_html_e( '0 = no minimum', 'beyond-descuentos' ); ?></span></td></tr>
				<tr><th><label for="bd-min-qty"><?php esc_html_e( 'Minimum quantity per product', 'beyond-descuentos' ); ?></label></th><td><input type="number" id="bd-min-qty" name="min_qty" min="0" step="1" value="<?php echo esc_attr( (int) $cfg['min_qty'] ); ?>"> <span class="description"><?php esc_html_e( 'E.g. 2 = "buy 2 and get the discount". 0 or 1 = no minimum.', 'beyond-descuentos' ); ?></span></td></tr>
			</table>
			<p class="description bd-note"><?php esc_html_e( 'With conditions, the catalog price does not change (nor in Google Shopping): the discount applies in the cart once they are met, and the badge says so ("-20% when buying 2").', 'beyond-descuentos' ); ?></p>

			<h2><?php esc_html_e( 'How it is shown', 'beyond-descuentos' ); ?></h2>
			<table class="form-table">
				<tr><th><label for="bd-label"><?php esc_html_e( 'Badge text', 'beyond-descuentos' ); ?></label></th><td><input type="text" id="bd-label" name="label" class="regular-text" value="<?php echo esc_attr( $cfg['label'] ); ?>" placeholder="<?php /* translators: %s: example amount */ echo esc_attr( sprintf( __( 'Automatic: -20%% or -%s', 'beyond-descuentos' ), self::plain_price( 10000 ) ) ); ?>">
					<p class="description"><?php esc_html_e( 'Where it appears and its color are chosen in the general settings.', 'beyond-descuentos' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Top bar', 'beyond-descuentos' ); ?></th><td><label><input type="checkbox" name="bar" value="1" <?php checked( $cfg['bar'] ); ?>> <?php esc_html_e( 'Show a bar at the top of the whole site while the campaign is live', 'beyond-descuentos' ); ?></label></td></tr>
				<tr><th><label for="bd-bar-text"><?php esc_html_e( 'Bar text', 'beyond-descuentos' ); ?></label></th><td><input type="text" id="bd-bar-text" name="bar_text" class="large-text" value="<?php echo esc_attr( $cfg['bar_text'] ); ?>" placeholder="<?php echo esc_attr( $names['name'] . ': ' . $names['discount'] ); ?>">
					<p class="description">
					<?php
					echo wp_kses(
						/* translators: 1: campaign name variable, 2: discount variable, 3: end date variable */
						sprintf( __( 'Variables: %1$s, %2$s (e.g. -20%%), %3$s (end date and time).', 'beyond-descuentos' ), '<code>' . esc_html( $names['name'] ) . '</code>', '<code>' . esc_html( $names['discount'] ) . '</code>', '<code>' . esc_html( $names['end'] ) . '</code>' ),
						array( 'code' => array() )
					);
					?>
					</p></td></tr>
				<tr><th><?php esc_html_e( 'Countdown', 'beyond-descuentos' ); ?></th><td><label><input type="checkbox" name="bar_countdown" value="1" <?php checked( $cfg['bar_countdown'] ); ?>> <?php esc_html_e( 'Show "Ends in 2d 03:15:20" (needs an end date)', 'beyond-descuentos' ); ?></label></td></tr>
				<tr><th><?php esc_html_e( 'Bar colors', 'beyond-descuentos' ); ?></th><td><?php esc_html_e( 'Background', 'beyond-descuentos' ); ?> <input type="color" name="bar_bg" value="<?php echo esc_attr( $cfg['bar_bg'] ); ?>"> &nbsp; <?php esc_html_e( 'Text', 'beyond-descuentos' ); ?> <input type="color" name="bar_color" value="<?php echo esc_attr( $cfg['bar_color'] ); ?>"></td></tr>
				<tr><th><?php esc_html_e( 'Offers category', 'beyond-descuentos' ); ?></th><td><label><input type="checkbox" name="add_to_offers" value="1" <?php checked( ! empty( $cfg['add_to_offers'] ) ); ?>> <?php esc_html_e( 'Add its products to the offers category while it is live', 'beyond-descuentos' ); ?></label>
					<p class="description">
					<?php
					echo esc_html(
						Beyond_Descuentos_Offers_Category::enabled()
							? __( 'Without removing their other categories. Needs the automatic offers category turned on in the general settings.', 'beyond-descuentos' )
							: __( 'Without removing their other categories. Needs the automatic offers category turned on in the general settings (it is off right now).', 'beyond-descuentos' )
					);
					?>
					</p></td></tr>
			</table>

			<p class="submit">
				<button type="submit" name="preview" value="1" class="button button-secondary"><?php esc_html_e( 'Price preview', 'beyond-descuentos' ); ?></button>
				<button type="submit" name="save" value="1" class="button button-primary"><?php esc_html_e( 'Save campaign', 'beyond-descuentos' ); ?></button>
			</p>
		</form>
		<script>
		(function () {
			function scope() {
				var v = (document.querySelector('input[name="scope"]:checked') || {}).value;
				document.querySelectorAll('.bd-if-categories').forEach(function (e) { e.style.display = v === 'categories' ? '' : 'none'; });
				document.querySelectorAll('.bd-if-products').forEach(function (e) { e.style.display = v === 'products' ? '' : 'none'; });
			}
			document.querySelectorAll('input[name="scope"]').forEach(function (r) { r.addEventListener('change', scope); });
			scope();
		})();
		</script>
		<?php
		if ( $preview ) {
			self::price_preview( $id, $name, $cfg );
		}
	}

	private static function category_checklist( $field, array $checked ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) || ! $terms ) {
			echo '<em>' . esc_html__( 'There are no categories.', 'beyond-descuentos' ) . '</em>';
			return;
		}
		$children = array();
		foreach ( $terms as $t ) {
			$children[ (int) $t->parent ][] = $t;
		}
		echo '<div class="bd-cats">';
		$paint = function ( $parent, $level ) use ( &$paint, $children, $field, $checked ) {
			if ( empty( $children[ $parent ] ) ) {
				return;
			}
			foreach ( $children[ $parent ] as $t ) {
				printf(
					'<label style="margin-left:%sem"><input type="checkbox" name="%s[]" value="%d" %s> %s <span class="description">(%d)</span></label><br>',
					esc_attr( (string) ( $level * 1.5 ) ),
					esc_attr( $field ),
					(int) $t->term_id,
					checked( in_array( (int) $t->term_id, array_map( 'intval', $checked ), true ), true, false ),
					esc_html( $t->name ),
					(int) $t->count
				);
				$paint( (int) $t->term_id, $level + 1 );
			}
		};
		$paint( 0, 0 );
		echo '</div>';
	}

	private static function product_search( $field, array $ids ) {
		printf(
			'<select class="wc-product-search" multiple="multiple" style="width:100%%;max-width:600px" name="%s[]" data-placeholder="%s" data-action="woocommerce_json_search_products_and_variations">',
			esc_attr( $field ),
			esc_attr__( 'Search for products…', 'beyond-descuentos' )
		);
		foreach ( $ids as $pid ) {
			$p = wc_get_product( $pid );
			if ( $p ) {
				printf( '<option value="%d" selected="selected">%s</option>', (int) $pid, esc_html( wp_strip_all_tags( $p->get_formatted_name() ) ) );
			}
		}
		echo '</select>';
	}

	/* ------------------------------------------------------------ Preview */

	private static function products_in_scope( array $cfg ) {
		$args = array(
			'status' => 'publish',
			'limit'  => -1,
			'return' => 'ids',
		);
		if ( 'products' === $cfg['scope'] ) {
			return array_map( 'intval', (array) $cfg['products'] );
		}
		if ( 'categories' === $cfg['scope'] ) {
			$all = array();
			foreach ( (array) $cfg['categories'] as $tid ) {
				$all[] = (int) $tid;
				$all   = array_merge( $all, array_map( 'intval', (array) get_term_children( (int) $tid, 'product_cat' ) ) );
			}
			$slugs = array();
			foreach ( array_unique( $all ) as $tid ) {
				$t = get_term( $tid, 'product_cat' );
				if ( $t && ! is_wp_error( $t ) ) {
					$slugs[] = $t->slug;
				}
			}
			if ( ! $slugs ) {
				return array();
			}
			$args['category'] = $slugs;
		}
		return wc_get_products( $args );
	}

	private static function price_preview( $id, $name, array $cfg ) {
		$c = array_merge(
			$cfg,
			array(
				'id'   => (int) $id,
				'name' => $name,
			)
		);

		$rows     = array();
		$affected = 0;
		foreach ( self::products_in_scope( $c ) as $pid ) {
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$list = $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $p->get_children() ) ) : array( $p );
			foreach ( $list as $item ) {
				$own   = Beyond_Descuentos_Engine::own_prices( $item );
				$price = $own ? Beyond_Descuentos_Engine::campaign_price( $c, $item, $own ) : null;
				if ( ! $own ) {
					$note = __( 'No price: not touched', 'beyond-descuentos' );
				} elseif ( ! Beyond_Descuentos_Engine::applies( $c, $item ) ) {
					$note = __( 'Excluded', 'beyond-descuentos' );
				} elseif ( null === $price && null !== $own['sale'] ) {
					$note = 'respect' === $c['own_sale'] ? __( 'Has its own sale: respected', 'beyond-descuentos' ) : __( 'Its own sale is already better', 'beyond-descuentos' );
				} elseif ( null === $price ) {
					$note = __( 'No change', 'beyond-descuentos' );
				} else {
					$note = '';
					$affected++;
				}
				$rows[] = array( $item, $own, $price, $note );
			}
		}
		?>
		<h2 id="bd-preview"><?php esc_html_e( 'Price preview', 'beyond-descuentos' ); ?></h2>
		<p>
		<?php
		echo wp_kses(
			sprintf(
				/* translators: 1: products with a discount, 2: products checked */
				__( '%1$s products or variations with a discount, out of %2$s checked. Nothing has been saved yet.', 'beyond-descuentos' ),
				'<strong>' . esc_html( number_format_i18n( $affected ) ) . '</strong>',
				esc_html( number_format_i18n( count( $rows ) ) )
			),
			array( 'strong' => array() )
		);
		?>
		<?php if ( Beyond_Descuentos_Campaigns::is_conditional( $c ) ) : ?>
			<br><em><?php esc_html_e( 'This campaign has conditions: these prices apply in the cart only when they are met.', 'beyond-descuentos' ); ?></em>
		<?php endif; ?></p>
		<table class="widefat striped bd-table">
			<thead><tr>
				<th><?php esc_html_e( 'Product', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Regular price', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Own sale', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'With the campaign', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Actual discount', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Note', 'beyond-descuentos' ); ?></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( array_slice( $rows, 0, 500 ) as $r ) :
				list( $item, $own, $price, $note ) = $r;
				?>
				<tr>
					<td><?php echo esc_html( wp_strip_all_tags( $item->get_formatted_name() ) ); ?></td>
					<td><?php echo $own ? wp_kses_post( wc_price( $own['regular'] ) ) : '—'; ?></td>
					<td><?php echo ( $own && null !== $own['sale'] ) ? wp_kses_post( wc_price( $own['sale'] ) ) : '—'; ?></td>
					<td><?php echo null !== $price ? '<strong>' . wp_kses_post( wc_price( $price ) ) . '</strong>' : '—'; ?></td>
					<td><?php echo ( null !== $price && $own ) ? esc_html( wc_format_localized_decimal( round( ( 1 - $price / $own['regular'] ) * 100, 1 ) ) . '%' ) : '—'; ?></td>
					<td><?php echo esc_html( $note ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( count( $rows ) > 500 ) : ?>
			<p class="description"><?php esc_html_e( 'Showing the first 500.', 'beyond-descuentos' ); ?></p>
		<?php endif; ?>
		<script>document.getElementById('bd-preview').scrollIntoView();</script>
		<?php
	}

	private static function category_select( $field, $current ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		printf( '<select name="%s"><option value="0">%s</option>', esc_attr( $field ), esc_html__( 'Choose…', 'beyond-descuentos' ) );
		foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
			printf( '<option value="%d" %s>%s (%d)</option>', (int) $t->term_id, selected( $current, (int) $t->term_id, false ), esc_html( $t->name ), (int) $t->count );
		}
		echo '</select>';
	}

	/** What the automatic offers category does (or would do) today, without changing anything. */
	private static function offers_preview( array $of ) {
		if ( ! $of['category'] ) {
			return;
		}
		$term = get_term( $of['category'], 'product_cat' );
		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}
		$rows    = Beyond_Descuentos_Offers_Category::full_plan( $term );
		$enabled = $of['enabled'];
		$last    = Beyond_Descuentos_Offers_Category::last_sync();
		$texts   = array(
			'add'     => $enabled ? __( 'Added on the next check', 'beyond-descuentos' ) : __( 'Would be added', 'beyond-descuentos' ),
			'remove'  => $enabled ? __( 'Removed on the next check', 'beyond-descuentos' ) : __( 'Would be removed', 'beyond-descuentos' ),
			'keep'    => __( 'In it and stays', 'beyond-descuentos' ),
			'respect' => __( 'In it and left alone', 'beyond-descuentos' ),
		);
		?>
		<h2>
		<?php
		/* translators: %s: category name */
		echo esc_html( sprintf( __( 'Category “%s”: status today', 'beyond-descuentos' ), $term->name ) );
		?>
		</h2>
		<p class="description">
			<?php echo $enabled ? esc_html__( 'On. Checked when products are saved, when each sale starts or ends, and once an hour.', 'beyond-descuentos' ) : esc_html__( 'Off: this is what it would do if turned on. Nothing changes yet.', 'beyond-descuentos' ); ?>
			<?php
			if ( $enabled && $last ) {
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Last full check: %s.', 'beyond-descuentos' ), self::short_date( $last['time'] ) ) );
			}
			?>
		</p>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No product with a running sale or in the category.', 'beyond-descuentos' ); ?></p>
			<?php
			return;
		endif;
		?>
		<table class="widefat striped bd-table">
			<thead><tr>
				<th><?php esc_html_e( 'Product', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'What happens', 'beyond-descuentos' ); ?></th>
				<th><?php esc_html_e( 'Why', 'beyond-descuentos' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( get_edit_post_link( $r['id'] ) ); ?>"><?php echo esc_html( $r['name'] ); ?></a></td>
					<td><?php echo esc_html( $texts[ $r['action'] ] ?? $r['action'] ); ?></td>
					<td><?php echo esc_html( $r['reason'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private static function admin_styles() {
		?>
		<style>
		.bd-wrap .bd-status{display:inline-block;color:#fff;border-radius:3px;padding:2px 8px;font-size:12px;font-weight:600}
		.bd-wrap .bd-cats{max-height:220px;overflow:auto;border:1px solid #c3c4c7;background:#fff;padding:8px 12px;max-width:600px}
		.bd-wrap .bd-table td{vertical-align:top}
		.beyond-credit{margin:24px 0 8px;padding:14px 20px;border:1px solid #e4e4e7;border-radius:16px;background:#fff;box-shadow:0 8px 24px -12px rgba(0,0,0,.25);color:#646970;font-size:13px;line-height:1.6;text-align:center}
		.beyond-credit a{color:#6e5cf6;font-weight:600;text-decoration:none}
		.beyond-credit a:hover,.beyond-credit a:focus{color:#5847e0;text-decoration:underline}
		.bd-wrap .bd-note{max-width:780px}
		.bd-wrap .bd-actions a.bd-delete{color:#b32d2e}
		</style>
		<?php
	}
}
