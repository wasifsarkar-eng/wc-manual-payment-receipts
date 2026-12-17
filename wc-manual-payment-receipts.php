<?php
/**
 * Plugin Name: WooCommerce Manual Payment Receipts
 * Description: Secure manual-payment receipt uploads plus streamlined My Account addresses.
 * Version: 1.0.5
 * Author: Muhammad Wasif
 * Requires Plugins: woocommerce
 * Text Domain: wc-manual-payment-receipts
 */

defined( 'ABSPATH' ) || exit;

final class WCMPR_Manual_Payment_Receipts {
	const VERSION = '1.0.5';
	const OPTION  = 'wcmpr_settings';
	const META_FILE = '_wcmpr_receipt_file';
	const META_NAME = '_wcmpr_receipt_name';
	const META_MIME = '_wcmpr_receipt_mime';
	const META_DATE = '_wcmpr_receipt_date';
	const META_USER = '_wcmpr_receipt_user';
	const META_STATE = '_wcmpr_verification_state';
	const META_REJECT = '_wcmpr_rejection_reason';

	public static function init() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'hpos' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'remove_downloads' ), 99 );
		add_action( 'template_redirect', array( __CLASS__, 'protect_account_endpoints' ) );
		add_filter( 'woocommerce_my_account_get_addresses', array( __CLASS__, 'shipping_address_only' ), 99, 2 );
		add_filter( 'woocommerce_my_account_my_address_description', array( __CLASS__, 'shipping_address_description' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'set_manual_order_pending' ), 20, 3 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thankyou_receipt_area' ), 20 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'enforce_pending_at_thankyou' ), 1 );
		add_action( 'woocommerce_view_order', array( __CLASS__, 'view_order_receipt_area' ), 20 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_details_state' ), 15 );
		add_action( 'woocommerce_my_account_my_orders_column_order-status', array( __CLASS__, 'orders_state' ) );
		add_action( 'admin_post_wcmpr_upload_receipt', array( __CLASS__, 'handle_customer_upload' ) );
		add_action( 'admin_post_wcmpr_download_receipt', array( __CLASS__, 'download_receipt' ) );
		add_action( 'admin_post_wcmpr_confirm_payment', array( __CLASS__, 'confirm_payment' ) );
		add_action( 'admin_post_wcmpr_reject_receipt', array( __CLASS__, 'reject_receipt' ) );
		add_action( 'admin_post_wcmpr_remove_receipt', array( __CLASS__, 'remove_receipt' ) );
		add_action( 'admin_post_wcmpr_admin_upload_receipt', array( __CLASS__, 'admin_upload_receipt' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'admin_menu', array( __CLASS__, 'settings_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}

	public static function defaults() {
		return array( 'enabled' => 'yes', 'gateways' => array( 'bacs', 'cheque' ), 'max_mb' => 5, 'types' => array( 'jpg', 'jpeg', 'png', 'webp', 'pdf' ), 'after_submit' => 'pending', 'after_confirm' => 'processing', 'instructions' => 'Your order has been received and is currently pending payment confirmation. Please upload your payment receipt. The order will be confirmed after the administrator verifies the payment.', 'rejection_message' => 'Your receipt was rejected. Please upload a replacement receipt.', 'replacement' => 'yes', 'admin_notice' => 'yes' );
	}
	public static function settings() { return wp_parse_args( get_option( self::OPTION, array() ), self::defaults() ); }
	public static function is_manual( $order ) {
		$s = self::settings();
		return 'yes' === $s['enabled'] && $order instanceof WC_Order && in_array( $order->get_payment_method(), (array) $s['gateways'], true );
	}
	public static function remove_downloads( $items ) { unset( $items['downloads'] ); return $items; }
	public static function protect_account_endpoints() {
		if ( ! is_account_page() ) return;
		if ( is_wc_endpoint_url( 'downloads' ) ) { wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) ); exit; }
		if ( 'billing' === get_query_var( 'edit-address' ) ) { wp_safe_redirect( wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) ) ); exit; }
	}
	public static function shipping_address_only( $addresses, $customer_id ) {
		return array( 'shipping' => __( 'Shipping address', 'woocommerce' ) );
	}
	public static function shipping_address_description() { return esc_html__( 'Manage the shipping address used for your orders.', 'wc-manual-payment-receipts' ); }
	public static function set_manual_order_pending( $order_id, $posted, $order ) {
		if ( ! self::is_manual( $order ) ) return;
		$order->update_meta_data( self::META_STATE, 'awaiting_receipt' );
		$order->update_status( 'pending', __( 'Awaiting customer payment receipt verification.', 'wc-manual-payment-receipts' ), true );
		$order->save();
	}
	/** Some offline gateways set on-hold after checkout processing; retain the requested Pending payment state. */
	public static function enforce_pending_at_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( self::is_manual( $order ) && ! in_array( $order->get_status(), array( 'processing', 'completed', 'cancelled', 'refunded', 'failed' ), true ) ) {
			$order->set_status( 'pending' );
			$order->save();
		}
	}
	public static function order_can_upload( $order ) {
		return self::is_manual( $order ) && ! in_array( $order->get_meta( self::META_STATE ), array( 'confirmed' ), true );
	}
	public static function thankyou_receipt_area( $order_id ) { self::receipt_area( wc_get_order( $order_id ) ); }
	public static function view_order_receipt_area( $order_id ) { self::receipt_area( wc_get_order( $order_id ) ); }
	public static function receipt_area( $order ) {
		if ( ! $order || ! self::is_owner( $order ) || ! self::order_can_upload( $order ) ) return;
		$has = (bool) $order->get_meta( self::META_FILE ); $s = self::settings();
		echo '<section class="wcmpr-receipt"><h2>' . esc_html__( 'Payment receipt', 'wc-manual-payment-receipts' ) . '</h2><p>' . esc_html( $s['instructions'] ) . '</p>';
		self::state_html( $order );
		if ( $has ) { $receipt_url = wp_nonce_url( admin_url( 'admin-post.php?action=wcmpr_download_receipt&order_id=' . $order->get_id() ), 'wcmpr_download_' . $order->get_id() ); echo '<p class="woocommerce-message">' . esc_html__( 'A receipt has been submitted.', 'wc-manual-payment-receipts' ) . ' <a target="_blank" href="' . esc_url( $receipt_url ) . '">' . esc_html( $order->get_meta( self::META_NAME ) ) . '</a></p>'; }
		if ( ! $has || 'yes' === $s['replacement'] ) {
			echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p><label for="wcmpr_receipt"><strong>' . esc_html__( 'Upload Payment Receipt', 'wc-manual-payment-receipts' ) . '</strong></label><input required type="file" id="wcmpr_receipt" name="wcmpr_receipt" accept=".jpg,.jpeg,.png,.webp,.pdf"></p><p><small>' . esc_html( sprintf( __( 'Allowed: JPG, JPEG, PNG, WEBP, PDF. Maximum %s MB.', 'wc-manual-payment-receipts' ), $s['max_mb'] ) ) . '</small></p><input type="hidden" name="action" value="wcmpr_upload_receipt"><input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">'; wp_nonce_field( 'wcmpr_upload_' . $order->get_id(), 'wcmpr_nonce' ); echo '<button class="button" type="submit">' . esc_html__( 'Submit Receipt', 'wc-manual-payment-receipts' ) . '</button></form>';
		}
		echo '</section>';
	}
	public static function state_html( $order ) {
		$state = $order->get_meta( self::META_STATE ) ?: 'awaiting_receipt';
		$labels = array( 'awaiting_receipt' => __( 'Payment receipt required', 'wc-manual-payment-receipts' ), 'submitted' => __( 'Receipt submitted — payment under review', 'wc-manual-payment-receipts' ), 'rejected' => __( 'Receipt rejected', 'wc-manual-payment-receipts' ), 'confirmed' => __( 'Payment confirmed', 'wc-manual-payment-receipts' ) );
		echo '<p class="wcmpr-state wcmpr-' . esc_attr( $state ) . '"><strong>' . esc_html( $labels[ $state ] ?? $labels['awaiting_receipt'] ) . '</strong></p>';
		if ( 'rejected' === $state && $order->get_meta( self::META_REJECT ) ) echo '<p>' . esc_html__( 'Reason:', 'wc-manual-payment-receipts' ) . ' ' . esc_html( $order->get_meta( self::META_REJECT ) ) . '</p>';
	}
	public static function order_details_state( $order ) { if ( self::is_manual( $order ) ) self::state_html( $order ); }
	public static function orders_state( $order ) { if ( self::is_manual( $order ) ) self::state_html( $order ); }
	public static function is_owner( $order ) { return $order && get_current_user_id() && (int) $order->get_user_id() === get_current_user_id(); }
	public static function handle_customer_upload() {
		$order = wc_get_order( absint( $_POST['order_id'] ?? 0 ) );
		if ( ! $order || ! self::is_owner( $order ) || ! self::order_can_upload( $order ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcmpr_nonce'] ?? '' ) ), 'wcmpr_upload_' . $order->get_id() ) ) wp_die( esc_html__( 'Invalid receipt request.', 'wc-manual-payment-receipts' ), 403 );
		$result = self::store_upload( $_FILES['wcmpr_receipt'] ?? array() );
		if ( is_wp_error( $result ) ) { wc_add_notice( $result->get_error_message(), 'error' ); wp_safe_redirect( wc_get_endpoint_url( 'view-order', $order->get_id(), wc_get_page_permalink( 'myaccount' ) ) ); exit; }
		self::save_receipt( $order, $result, get_current_user_id(), false );
		wc_add_notice( __( 'Receipt submitted successfully. Payment remains pending verification.', 'wc-manual-payment-receipts' ), 'success' );
		wp_safe_redirect( wc_get_endpoint_url( 'view-order', $order->get_id(), wc_get_page_permalink( 'myaccount' ) ) ); exit;
	}
	private static function store_upload( $file ) {
		$s = self::settings(); $allowed = array( 'jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf' );
		$allowed = array_intersect_key( $allowed, array_flip( (array) $s['types'] ) );
		if ( empty( $file ) || UPLOAD_ERR_OK !== (int) $file['error'] ) return new WP_Error( 'upload', __( 'Please select a valid receipt file.', 'wc-manual-payment-receipts' ) );
		if ( (int) $file['size'] > absint( $s['max_mb'] ) * MB_IN_BYTES ) return new WP_Error( 'size', __( 'The receipt exceeds the configured maximum size.', 'wc-manual-payment-receipts' ) );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], sanitize_file_name( $file['name'] ), $allowed );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) || ! isset( $allowed[ $check['ext'] ] ) ) return new WP_Error( 'type', __( 'That file type is not allowed.', 'wc-manual-payment-receipts' ) );
		if ( function_exists( 'finfo_open' ) ) { $finfo = finfo_open( FILEINFO_MIME_TYPE ); $actual = $finfo ? finfo_file( $finfo, $file['tmp_name'] ) : false; if ( $finfo ) finfo_close( $finfo ); if ( $actual && ! in_array( $actual, $allowed, true ) ) return new WP_Error( 'contents', __( 'The uploaded file contents do not match an allowed receipt type.', 'wc-manual-payment-receipts' ) ); }
		$dir = wp_upload_dir(); $path = trailingslashit( $dir['basedir'] ) . 'wc-payment-receipts';
		if ( ! wp_mkdir_p( $path ) || ! is_writable( $path ) ) return new WP_Error( 'storage', __( 'Secure receipt storage is unavailable.', 'wc-manual-payment-receipts' ) );
		if ( ! file_exists( $path . '/.htaccess' ) ) { $rules = "Order deny,allow\nDeny from all\n"; @file_put_contents( $path . '/.htaccess', $rules ); @file_put_contents( $path . '/index.php', "<?php // Silence is golden." ); }
		$name = wp_generate_uuid4() . '.' . $check['ext'];
		if ( ! move_uploaded_file( $file['tmp_name'], $path . '/' . $name ) ) return new WP_Error( 'move', __( 'Unable to save the receipt.', 'wc-manual-payment-receipts' ) );
		return array( 'file' => $name, 'name' => sanitize_file_name( $file['name'] ), 'mime' => $check['type'], 'path' => $path . '/' . $name );
	}
	private static function save_receipt( $order, $data, $user_id, $admin ) {
		$old = $order->get_meta( self::META_FILE ); self::delete_stored_file( $old );
		$order->update_meta_data( self::META_FILE, $data['file'] ); $order->update_meta_data( self::META_NAME, $data['name'] ); $order->update_meta_data( self::META_MIME, $data['mime'] ); $order->update_meta_data( self::META_DATE, current_time( 'mysql' ) ); $order->update_meta_data( self::META_USER, $user_id ); $order->update_meta_data( self::META_STATE, 'submitted' ); $order->delete_meta_data( self::META_REJECT );
		$after = self::settings()['after_submit']; if ( $after && 'pending' !== $after ) $order->set_status( $after );
		$order->add_order_note( $admin ? __( 'Administrator uploaded/replaced a payment receipt.', 'wc-manual-payment-receipts' ) : __( 'Customer uploaded/replaced a payment receipt; awaiting manual verification.', 'wc-manual-payment-receipts' ) ); $order->save();
		if ( ! $admin && 'yes' === self::settings()['admin_notice'] ) wp_mail( get_option( 'admin_email' ), sprintf( __( 'Receipt uploaded for order #%s', 'wc-manual-payment-receipts' ), $order->get_order_number() ), __( 'A customer receipt is ready for review in WooCommerce.', 'wc-manual-payment-receipts' ) );
	}
	private static function receipt_path( $name ) { $u = wp_upload_dir(); return trailingslashit( $u['basedir'] ) . 'wc-payment-receipts/' . basename( $name ); }
	private static function delete_stored_file( $name ) { if ( $name ) { $file = self::receipt_path( $name ); if ( file_exists( $file ) ) @unlink( $file ); } }
	public static function download_receipt() {
		$order = wc_get_order( absint( $_GET['order_id'] ?? 0 ) ); $nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) );
		if ( ! $order || ! wp_verify_nonce( $nonce, 'wcmpr_download_' . $order->get_id() ) || ( ! self::is_owner( $order ) && ! current_user_can( 'manage_woocommerce' ) ) ) wp_die( esc_html__( 'You cannot access this receipt.', 'wc-manual-payment-receipts' ), 403 );
		$file = self::receipt_path( $order->get_meta( self::META_FILE ) ); if ( ! is_readable( $file ) ) wp_die( esc_html__( 'Receipt not found.', 'wc-manual-payment-receipts' ), 404 );
		nocache_headers(); header( 'Content-Type: ' . $order->get_meta( self::META_MIME ) ); header( 'Content-Disposition: inline; filename="' . rawurlencode( $order->get_meta( self::META_NAME ) ) . '"' ); header( 'Content-Length: ' . filesize( $file ) ); readfile( $file ); exit;
	}
	private static function admin_url_for( $action, $order ) { return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . '&order_id=' . $order->get_id() ), $action . '_' . $order->get_id() ); }
	public static function add_meta_box() { foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $screen ) add_meta_box( 'wcmpr_receipt', __( 'Payment Receipt Verification', 'wc-manual-payment-receipts' ), array( __CLASS__, 'meta_box' ), $screen, 'side', 'high' ); }
	public static function meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ); if ( ! $order || ! self::is_manual( $order ) ) { echo esc_html__( 'Not a configured manual-payment order.', 'wc-manual-payment-receipts' ); return; }
		self::state_html( $order ); $name = $order->get_meta( self::META_NAME ); $date = $order->get_meta( self::META_DATE ); $user = get_user_by( 'id', $order->get_meta( self::META_USER ) );
		if ( $name ) { $url = wp_nonce_url( admin_url( 'admin-post.php?action=wcmpr_download_receipt&order_id=' . $order->get_id() ), 'wcmpr_download_' . $order->get_id() ); echo '<p><a target="_blank" href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a><br><small>' . esc_html( $date ) . ( $user ? ' — ' . esc_html( $user->display_name ) : '' ) . '</small></p>'; if ( 0 === strpos( (string) $order->get_meta( self::META_MIME ), 'image/' ) ) echo '<p><a target="_blank" href="' . esc_url( $url ) . '"><img style="max-width:100%;height:auto" src="' . esc_url( $url ) . '" alt="' . esc_attr__( 'Receipt preview', 'wc-manual-payment-receipts' ) . '"></a></p>'; echo '<p><a class="button" href="' . esc_url( self::admin_url_for( 'wcmpr_confirm_payment', $order ) ) . '">' . esc_html__( 'Confirm Payment', 'wc-manual-payment-receipts' ) . '</a> <a class="button" href="' . esc_url( self::admin_url_for( 'wcmpr_remove_receipt', $order ) ) . '">' . esc_html__( 'Remove receipt', 'wc-manual-payment-receipts' ) . '</a></p>'; }
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wcmpr_admin_upload_receipt"><input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">'; wp_nonce_field( 'wcmpr_admin_upload_' . $order->get_id(), 'wcmpr_nonce' ); echo '<p><label>' . esc_html__( 'Replace / add receipt', 'wc-manual-payment-receipts' ) . '</label><input required type="file" name="wcmpr_receipt" accept=".jpg,.jpeg,.png,.webp,.pdf"></p><button class="button" type="submit">' . esc_html__( 'Upload receipt', 'wc-manual-payment-receipts' ) . '</button></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wcmpr_reject_receipt"><input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">'; wp_nonce_field( 'wcmpr_reject_' . $order->get_id(), 'wcmpr_nonce' ); echo '<p><label>' . esc_html__( 'Reject reason', 'wc-manual-payment-receipts' ) . '</label><textarea required name="reason" rows="3" style="width:100%"></textarea></p><button class="button" type="submit">' . esc_html__( 'Reject Receipt', 'wc-manual-payment-receipts' ) . '</button></form>';
	}
	private static function admin_order( $action ) { $order = wc_get_order( absint( $_REQUEST['order_id'] ?? 0 ) ); if ( ! $order || ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ?? $_REQUEST['wcmpr_nonce'] ?? '' ) ), $action . '_' . $order->get_id() ) ) wp_die( esc_html__( 'Unauthorized.', 'wc-manual-payment-receipts' ), 403 ); return $order; }
	public static function confirm_payment() { $o = self::admin_order( 'wcmpr_confirm_payment' ); if ( ! $o->get_meta( self::META_FILE ) ) wp_die( esc_html__( 'A receipt is required before payment can be confirmed.', 'wc-manual-payment-receipts' ) ); $o->update_meta_data( self::META_STATE, 'confirmed' ); $o->update_meta_data( '_wcmpr_confirmed_by', get_current_user_id() ); $o->update_meta_data( '_wcmpr_confirmed_date', current_time( 'mysql' ) ); $o->update_status( self::settings()['after_confirm'], __( 'Payment manually confirmed by administrator.', 'wc-manual-payment-receipts' ), true ); $o->save(); wp_safe_redirect( wp_get_referer() ?: admin_url( 'post.php?post=' . $o->get_id() . '&action=edit' ) ); exit; }
	public static function reject_receipt() { $o = self::admin_order( 'wcmpr_reject' ); $reason = sanitize_textarea_field( wp_unslash( $_POST['reason'] ?? '' ) ); $o->update_meta_data( self::META_STATE, 'rejected' ); $o->update_meta_data( self::META_REJECT, $reason ); $o->add_order_note( sprintf( __( 'Receipt rejected: %s', 'wc-manual-payment-receipts' ), $reason ), true ); $o->save(); wp_mail( $o->get_billing_email(), __( 'Payment receipt rejected', 'wc-manual-payment-receipts' ), self::settings()['rejection_message'] . "\n\n" . $reason ); wp_safe_redirect( wp_get_referer() ); exit; }
	public static function remove_receipt() { $o = self::admin_order( 'wcmpr_remove_receipt' ); self::delete_stored_file( $o->get_meta( self::META_FILE ) ); foreach ( array( self::META_FILE,self::META_NAME,self::META_MIME,self::META_DATE,self::META_USER ) as $m ) $o->delete_meta_data( $m ); $o->update_meta_data( self::META_STATE, 'awaiting_receipt' ); $o->add_order_note( __( 'Administrator removed the payment receipt.', 'wc-manual-payment-receipts' ) ); $o->save(); wp_safe_redirect( wp_get_referer() ); exit; }
	public static function admin_upload_receipt() { $o = self::admin_order( 'wcmpr_admin_upload' ); $result = self::store_upload( $_FILES['wcmpr_receipt'] ?? array() ); if ( is_wp_error( $result ) ) wp_die( esc_html( $result->get_error_message() ) ); self::save_receipt( $o, $result, get_current_user_id(), true ); wp_safe_redirect( wp_get_referer() ); exit; }
	public static function settings_page() { add_submenu_page( 'woocommerce', __( 'Manual Payment Receipts', 'wc-manual-payment-receipts' ), __( 'Manual Payment Receipts', 'wc-manual-payment-receipts' ), 'manage_woocommerce', 'wcmpr-settings', array( __CLASS__, 'settings_html' ) ); }
	public static function register_settings() { register_setting( 'wcmpr', self::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ) ) ); }
	public static function sanitize_settings( $input ) { $d = self::defaults(); $input = is_array( $input ) ? $input : array(); $submitted = sanitize_key($input['after_submit']??'pending'); $confirmed = sanitize_key($input['after_confirm']??'processing'); return array( 'enabled' => isset($input['enabled'])?'yes':'no', 'gateways'=>array_map('sanitize_key',(array)($input['gateways']??array())),'max_mb'=>max(1,min(25,absint($input['max_mb']??$d['max_mb']))),'types'=>array_values(array_intersect((array)($input['types']??array()),array('jpg','jpeg','png','webp','pdf'))),'after_submit'=>in_array($submitted,array('pending','on-hold'),true)?$submitted:'pending','after_confirm'=>in_array($confirmed,array('processing','completed'),true)?$confirmed:'processing','instructions'=>sanitize_textarea_field($input['instructions']??$d['instructions']),'rejection_message'=>sanitize_textarea_field($input['rejection_message']??$d['rejection_message']),'replacement'=>isset($input['replacement'])?'yes':'no','admin_notice'=>isset($input['admin_notice'])?'yes':'no' ); }
	public static function settings_html() { if ( ! current_user_can( 'manage_woocommerce' ) ) return; $s=self::settings(); $gateways=WC()->payment_gateways()->payment_gateways(); ?><div class="wrap"><h1><?php esc_html_e('Manual Payment Receipts','wc-manual-payment-receipts'); ?></h1><form method="post" action="options.php"><?php settings_fields('wcmpr'); ?><table class="form-table"><tr><th>Enable receipt uploads</th><td><input type="checkbox" name="<?php echo self::OPTION; ?>[enabled]" <?php checked($s['enabled'],'yes'); ?>></td></tr><tr><th>Payment methods</th><td><?php foreach($gateways as $id=>$gateway): ?><label><input type="checkbox" name="<?php echo self::OPTION; ?>[gateways][]" value="<?php echo esc_attr($id); ?>" <?php checked(in_array($id,$s['gateways'],true)); ?>> <?php echo esc_html($gateway->get_title()); ?></label><br><?php endforeach; ?></td></tr><tr><th>Maximum size (MB)</th><td><input type="number" min="1" max="25" name="<?php echo self::OPTION; ?>[max_mb]" value="<?php echo esc_attr($s['max_mb']); ?>"></td></tr><tr><th>Allowed types</th><td><?php foreach(array('jpg','jpeg','png','webp','pdf') as $type): ?><label><input type="checkbox" name="<?php echo self::OPTION; ?>[types][]" value="<?php echo $type; ?>" <?php checked(in_array($type,$s['types'],true)); ?>> <?php echo strtoupper($type); ?></label> <?php endforeach; ?></td></tr><tr><th>After receipt submission</th><td><?php self::status_select('after_submit',$s['after_submit']); ?></td></tr><tr><th>After payment confirmation</th><td><?php self::status_select('after_confirm',$s['after_confirm']); ?></td></tr><tr><th>Customer instructions</th><td><textarea rows="4" class="large-text" name="<?php echo self::OPTION; ?>[instructions]"><?php echo esc_textarea($s['instructions']); ?></textarea></td></tr><tr><th>Rejection message</th><td><textarea rows="3" class="large-text" name="<?php echo self::OPTION; ?>[rejection_message]"><?php echo esc_textarea($s['rejection_message']); ?></textarea></td></tr><tr><th>Options</th><td><label><input type="checkbox" name="<?php echo self::OPTION; ?>[replacement]" <?php checked($s['replacement'],'yes'); ?>> Allow customer replacement</label><br><label><input type="checkbox" name="<?php echo self::OPTION; ?>[admin_notice]" <?php checked($s['admin_notice'],'yes'); ?>> Notify administrator on upload</label></td></tr></table><?php submit_button(); ?></form></div><?php }
	public static function status_select( $key, $selected ) { $allowed = 'after_submit' === $key ? array( 'pending', 'on-hold' ) : array( 'processing', 'completed' ); echo '<select name="' . esc_attr(self::OPTION) . '[' . esc_attr($key) . ']">'; foreach(wc_get_order_statuses() as $status=>$label) { $value=str_replace('wc-','',$status); if ( ! in_array( $value, $allowed, true ) ) continue; echo '<option value="'.esc_attr($value).'" '.selected($selected,$value,false).'>'.esc_html($label).'</option>'; } echo '</select>'; }
	public static function assets() { if ( is_account_page() ) wp_enqueue_style( 'wcmpr', plugins_url( 'assets/css/receipt.css', __FILE__ ), array(), self::VERSION ); }
}
add_action( 'plugins_loaded', array( 'WCMPR_Manual_Payment_Receipts', 'init' ) );
