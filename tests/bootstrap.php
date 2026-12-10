<?php
/**
 * Minimal WordPress stand-ins so the plugin's logic can be tested without a
 * WordPress install. Run: php tests/run.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['bs_options'] = array();
$GLOBALS['bs_meta']    = array();
$GLOBALS['bs_http']    = array(); // Queue of fake responses.
$GLOBALS['bs_sent']    = array(); // Requests made.
$GLOBALS['bs_actions'] = array();

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_code() {
		return $this->code;
	}
}

class WP_Post {
	public $ID           = 1;
	public $post_status  = 'publish';
	public $post_title   = 'Ten Ways To Train A Thoroughbred';
	public $post_content = '<p>Hello <b>world</b>.</p>';
	public $post_excerpt = '';
	public $thumb_id     = 0;
	public $thumb_mime   = 'image/jpeg';
}

class FakeWpdb {
	public $prefix    = 'wp_';
	public $insert_id = 0;
	public $rows      = array();
	public function insert( $table, $row ) {
		$this->rows[]    = $row;
		$this->insert_id = count( $this->rows );
	}
}
$GLOBALS['wpdb'] = new FakeWpdb();

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function __( $text ) {
	return $text;
}
function wp_salt( $scheme ) {
	return 'test-salt-' . $scheme;
}
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['bs_options'] ) ? $GLOBALS['bs_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['bs_options'][ $name ] = $value;
	return true;
}
function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, $args );
}
function sanitize_text_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function sanitize_textarea_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function wp_unslash( $v ) {
	return $v;
}
function apply_filters( $hook, $value ) {
	return $value;
}
function do_action( $hook, ...$args ) {
	$GLOBALS['bs_actions'][] = array( $hook, $args );
}
function add_query_arg( $args, $url ) {
	$pairs = array();
	foreach ( $args as $k => $v ) {
		$pairs[] = $k . '=' . $v;
	}
	return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . implode( '&', $pairs );
}
function wp_json_encode( $data ) {
	return json_encode( $data );
}
function bs_fake_response( $body, $code = 200, $headers = array() ) {
	$GLOBALS['bs_http'][] = array(
		'body'     => is_string( $body ) ? $body : json_encode( $body ),
		'response' => array( 'code' => $code ),
		'headers'  => $headers,
	);
}
function wp_remote_request( $url, $args = array() ) {
	$GLOBALS['bs_sent'][] = array( $args['method'], $url, $args );
	return array_shift( $GLOBALS['bs_http'] );
}
function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? $response['response']['code'] : '';
}
function wp_remote_retrieve_header( $response, $name ) {
	return isset( $response['headers'][ $name ] ) ? $response['headers'][ $name ] : '';
}
function delete_option( $name ) {
	unset( $GLOBALS['bs_options'][ $name ] );
}
function wp_date( $format, $ts ) {
	return gmdate( 'Y-m-d', $ts );
}
function get_attached_file( $id ) {
	return __DIR__ . '/fixtures/photo.jpg';
}
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['bs_sent'][] = array( 'GET', $url, $args );
	return array_shift( $GLOBALS['bs_http'] );
}
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['bs_sent'][] = array( 'POST', $url, $args );
	return array_shift( $GLOBALS['bs_http'] );
}
function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? $response['body'] : '';
}
function get_permalink( $post ) {
	return 'https://example.com/ten-ways/';
}
function get_the_title( $post ) {
	return $post->post_title;
}
function get_post_thumbnail_id( $post ) {
	return $post->thumb_id;
}
function get_post_mime_type( $id ) {
	global $bs_current_post;
	return $bs_current_post ? $bs_current_post->thumb_mime : '';
}
function wp_get_attachment_image_url( $id, $size ) {
	return 'https://example.com/wp-content/uploads/photo.jpg';
}
function get_current_user_id() {
	return 7;
}
function current_time( $type, $gmt = false ) {
	return '2026-12-10 20:00:00';
}
function get_post_meta( $id, $key, $single ) {
	return isset( $GLOBALS['bs_meta'][ $id ][ $key ] ) ? $GLOBALS['bs_meta'][ $id ][ $key ] : '';
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['bs_meta'][ $id ][ $key ] = $value;
}
function strip_shortcodes( $s ) {
	return $s;
}
function wp_strip_all_tags( $s ) {
	return trim( strip_tags( $s ) );
}
function has_excerpt( $post ) {
	return '' !== $post->post_excerpt;
}
function admin_url( $path = '' ) {
	return 'https://example.com/wp-admin/' . $path;
}
function get_bloginfo( $what ) {
	return 'Test Site';
}

$root = dirname( __DIR__ );
require $root . '/includes/class-crypto.php';
require $root . '/includes/class-settings.php';
require $root . '/includes/class-accounts.php';
require $root . '/includes/networks/class-share-result.php';
require $root . '/includes/class-share-log.php';
require $root . '/includes/class-teaser-generator.php';
require $root . '/includes/networks/interface-network.php';
require $root . '/includes/networks/class-network-registry.php';
require $root . '/includes/networks/class-meta-client.php';
require $root . '/includes/networks/class-facebook.php';
require $root . '/includes/networks/class-instagram.php';
require $root . '/includes/networks/class-meta-connection.php';
require $root . '/includes/networks/class-linkedin-client.php';
require $root . '/includes/networks/class-linkedin-connection.php';
require $root . '/includes/networks/class-linkedin.php';
require $root . '/includes/class-share-service.php';
