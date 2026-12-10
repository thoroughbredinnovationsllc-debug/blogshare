<?php
/**
 * "Blog Share" box in the post editor (works in the block editor and the
 * classic editor), plus its AJAX endpoints.
 *
 * @package BlogShare
 */

namespace BlogShare;

use BlogShare\Networks\Network_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Editor_Box {

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_blogshare_generate', array( __CLASS__, 'ajax_generate' ) );
		add_action( 'wp_ajax_blogshare_share', array( __CLASS__, 'ajax_share' ) );
	}

	/**
	 * Post types the box appears on.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		return (array) apply_filters( 'blogshare_post_types', array( 'post' ) );
	}

	public static function add() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		foreach ( self::post_types() as $type ) {
			add_meta_box( 'blogshare', __( 'Blog Share', 'blogshare' ), array( __CLASS__, 'render' ), $type, 'normal', 'default' );
		}
	}

	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		wp_enqueue_style( 'blogshare-editor', BLOGSHARE_URL . 'assets/editor.css', array(), BLOGSHARE_VERSION );
		wp_enqueue_script( 'blogshare-editor', BLOGSHARE_URL . 'assets/editor.js', array(), BLOGSHARE_VERSION, true );
		$labels = array();
		foreach ( Network_Registry::all() as $network ) {
			$labels[ $network->id() ] = array(
				'label' => $network->label(),
				'max'   => $network->max_length(),
			);
		}
		wp_localize_script(
			'blogshare-editor',
			'BlogShare',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'blogshare_editor' ),
				'networks' => $labels,
				'i18n'     => array(
					'pickAccount' => __( 'Pick at least one account.', 'blogshare' ),
					'generating'  => __( 'Writing teasers…', 'blogshare' ),
					'sharing'     => __( 'Sharing…', 'blogshare' ),
					'confirm'     => __( 'Post to the selected accounts now?', 'blogshare' ),
					'shared'      => __( 'Shared', 'blogshare' ),
					'failed'      => __( 'Failed', 'blogshare' ),
					'view'        => __( 'View', 'blogshare' ),
					'chars'       => __( 'characters', 'blogshare' ),
					'error'       => __( 'Something went wrong. Please try again.', 'blogshare' ),
				),
			)
		);
	}

	public static function render( \WP_Post $post ) {
		$accounts = Accounts::all();
		if ( empty( $accounts ) ) {
			echo '<p>' . wp_kses_post(
				sprintf(
					/* translators: %s: settings URL */
					__( 'No social accounts connected. <a href="%s">Connect them in Settings &gt; Blog Share</a>.', 'blogshare' ),
					esc_url( admin_url( 'options-general.php?page=blogshare' ) )
				)
			) . '</p>';
			return;
		}
		if ( 'publish' !== $post->post_status ) {
			echo '<p class="blogshare-note">' . esc_html__( 'Publish this post first. Shares link back to the live post.', 'blogshare' ) . '</p>';
		}

		$saved = Share_Service::saved_teasers( $post->ID );
		echo '<div id="blogshare-box" data-post="' . esc_attr( $post->ID ) . '">';
		echo '<fieldset class="blogshare-accounts"><legend>' . esc_html__( 'Share to', 'blogshare' ) . '</legend>';
		foreach ( $accounts as $account ) {
			$network = Network_Registry::get( $account['network'] );
			if ( ! $network ) {
				continue;
			}
			$blocker = $network->share_blocker( $post );
			echo '<label class="blogshare-account"><input type="checkbox" value="' . esc_attr( $account['key'] ) . '" data-network="' . esc_attr( $network->id() ) . '"' . disabled( '' !== $blocker, true, false ) . ' /> ';
			echo '<strong>' . esc_html( $network->label() ) . '</strong>: ' . esc_html( $account['name'] );
			if ( '' !== $blocker ) {
				echo ' <span class="blogshare-blocker">(' . esc_html( $blocker ) . ')</span>';
			}
			echo '</label>';
		}
		echo '</fieldset>';

		echo '<p><button type="button" class="button" id="blogshare-generate">' . esc_html__( 'Generate teasers', 'blogshare' ) . '</button></p>';

		echo '<div id="blogshare-teasers">';
		foreach ( Network_Registry::all() as $network ) {
			$id = $network->id();
			echo '<div class="blogshare-teaser" data-network="' . esc_attr( $id ) . '" hidden>';
			echo '<label for="blogshare-teaser-' . esc_attr( $id ) . '"><strong>' . esc_html( sprintf( /* translators: %s: network name */ __( '%s teaser', 'blogshare' ), $network->label() ) ) . '</strong></label>';
			echo '<textarea id="blogshare-teaser-' . esc_attr( $id ) . '" rows="7" class="widefat">' . esc_textarea( isset( $saved[ $id ] ) ? $saved[ $id ] : '' ) . '</textarea>';
			echo '<p class="description blogshare-count"></p><p class="blogshare-error" hidden></p></div>';
		}
		echo '</div>';

		echo '<p><button type="button" class="button button-primary" id="blogshare-share" disabled>' . esc_html__( 'Share now', 'blogshare' ) . '</button> <span class="spinner"></span> <span id="blogshare-status"></span></p>';
		echo '<ul id="blogshare-results"></ul>';

		$history = Share_Log::for_post( $post->ID, 10 );
		if ( $history ) {
			echo '<details class="blogshare-history"><summary>' . esc_html__( 'Share history', 'blogshare' ) . '</summary><ul>';
			foreach ( $history as $row ) {
				$network = Network_Registry::get( $row['network'] );
				$when    = get_date_from_gmt( $row['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
				echo '<li>' . esc_html( $when ) . ' · ' . esc_html( $network ? $network->label() : $row['network'] ) . ' · ' . esc_html( $row['account_name'] ) . ' · ';
				if ( $row['success'] ) {
					echo esc_html__( 'Shared', 'blogshare' );
					if ( $row['remote_url'] ) {
						echo ' (<a href="' . esc_url( $row['remote_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'view', 'blogshare' ) . '</a>)';
					}
				} else {
					echo esc_html__( 'Failed', 'blogshare' ) . ': ' . esc_html( $row['error'] );
				}
				echo '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div>';
	}

	/**
	 * Common AJAX checks. Returns the post.
	 *
	 * @return \WP_Post
	 */
	private static function ajax_post() {
		check_ajax_referer( 'blogshare_editor', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$post    = get_post( $post_id );
		if ( ! $post || ! current_user_can( Plugin::capability() ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to share this post.', 'blogshare' ) ), 403 );
		}
		return $post;
	}

	/**
	 * Selected account keys from the request.
	 *
	 * @return string[]
	 */
	private static function posted_accounts() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_post().
		$raw = isset( $_POST['accounts'] ) ? (array) wp_unslash( $_POST['accounts'] ) : array();
		return array_values( array_filter( array_map( 'sanitize_text_field', $raw ) ) );
	}

	public static function ajax_generate() {
		$post     = self::ajax_post();
		$networks = array_keys( Share_Service::group_by_network( self::posted_accounts() ) );
		if ( empty( $networks ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick at least one account.', 'blogshare' ) ), 400 );
		}
		wp_send_json_success( array( 'teasers' => Share_Service::generate_teasers( $post, $networks ) ) );
	}

	public static function ajax_share() {
		$post     = self::ajax_post();
		$accounts = self::posted_accounts();
		if ( empty( $accounts ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick at least one account.', 'blogshare' ) ), 400 );
		}
		$teasers = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_post().
		$raw = isset( $_POST['teasers'] ) && is_array( $_POST['teasers'] ) ? wp_unslash( $_POST['teasers'] ) : array();
		foreach ( $raw as $network_id => $text ) {
			$teasers[ sanitize_key( $network_id ) ] = sanitize_textarea_field( $text );
		}
		wp_send_json_success( array( 'results' => Share_Service::share( $post, $accounts, $teasers ) ) );
	}
}
