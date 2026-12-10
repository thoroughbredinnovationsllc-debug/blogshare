<?php
/**
 * Settings > Blog Share screen.
 *
 * @package BlogShare
 */

namespace BlogShare;

use BlogShare\Networks\LinkedIn_Connection;
use BlogShare\Networks\Meta_Connection;
use BlogShare\Networks\Network_Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings_Page {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_blogshare_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_blogshare_remove_account', array( __CLASS__, 'remove_account' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BLOGSHARE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_options_page( __( 'Blog Share', 'blogshare' ), __( 'Blog Share', 'blogshare' ), Plugin::capability(), 'blogshare', array( __CLASS__, 'render' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=blogshare' ) ) . '">' . esc_html__( 'Settings', 'blogshare' ) . '</a>' );
		return $links;
	}

	public static function save() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'blogshare' ) );
		}
		check_admin_referer( 'blogshare_save_settings' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per field in Settings::save().
		$input = isset( $_POST['blogshare'] ) && is_array( $_POST['blogshare'] ) ? $_POST['blogshare'] : array();
		Settings::save( $input );
		set_transient( 'blogshare_notice_' . get_current_user_id(), array( 'success', __( 'Settings saved.', 'blogshare' ) ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=blogshare' ) );
		exit;
	}

	public static function remove_account() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to manage accounts.', 'blogshare' ) );
		}
		check_admin_referer( 'blogshare_remove_account' );
		$key = isset( $_POST['account'] ) ? sanitize_text_field( wp_unslash( $_POST['account'] ) ) : '';
		Accounts::remove( $key );
		set_transient( 'blogshare_notice_' . get_current_user_id(), array( 'success', __( 'Account removed.', 'blogshare' ) ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=blogshare' ) );
		exit;
	}

	/**
	 * Secret input: never prints the stored value.
	 *
	 * @param string $field Field name.
	 * @param string $label Label.
	 */
	private static function secret_row( $field, $label ) {
		$id = 'blogshare_' . $field;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( Settings::from_constant( $field ) ) {
			echo '<p>' . esc_html__( 'Set in wp-config.php.', 'blogshare' ) . '</p>';
		} else {
			$has = Settings::has( $field );
			echo '<input type="password" class="regular-text" autocomplete="new-password" id="' . esc_attr( $id ) . '" name="blogshare[' . esc_attr( $field ) . ']" value="" placeholder="' . esc_attr( $has ? __( 'Saved. Leave blank to keep it.', 'blogshare' ) : '' ) . '" />';
			if ( $has ) {
				echo ' <label><input type="checkbox" name="blogshare[clear_' . esc_attr( $field ) . ']" value="1" /> ' . esc_html__( 'Remove', 'blogshare' ) . '</label>';
			}
		}
		echo '</td></tr>';
	}

	public static function render() {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		$notice = get_transient( 'blogshare_notice_' . get_current_user_id() );
		delete_transient( 'blogshare_notice_' . get_current_user_id() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Blog Share', 'blogshare' ); ?></h1>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === $notice[0] ? 'error' : 'success' ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="blogshare_save_settings" />
				<?php wp_nonce_field( 'blogshare_save_settings' ); ?>

				<h2><?php esc_html_e( 'AI teasers (Claude)', 'blogshare' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php self::secret_row( 'anthropic_api_key', __( 'Anthropic API key', 'blogshare' ) ); ?>
					<tr>
						<th scope="row"><label for="blogshare_model"><?php esc_html_e( 'Model', 'blogshare' ); ?></label></th>
						<td><input type="text" class="regular-text" id="blogshare_model" name="blogshare[anthropic_model]" value="<?php echo esc_attr( Settings::get( 'anthropic_model' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Default: claude-sonnet-5-5.', 'blogshare' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="blogshare_voice"><?php esc_html_e( 'Brand voice (optional)', 'blogshare' ); ?></label></th>
						<td><textarea class="large-text" rows="3" id="blogshare_voice" name="blogshare[brand_voice]"><?php echo esc_textarea( Settings::get( 'brand_voice' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Tone, audience, words to use or avoid. Added to every teaser request.', 'blogshare' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Meta app (Facebook and Instagram)', 'blogshare' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="blogshare_app_id"><?php esc_html_e( 'App ID', 'blogshare' ); ?></label></th>
						<td><input type="text" class="regular-text" id="blogshare_app_id" name="blogshare[meta_app_id]" value="<?php echo esc_attr( Settings::get( 'meta_app_id' ) ); ?>" /></td>
					</tr>
					<?php self::secret_row( 'meta_app_secret', __( 'App Secret', 'blogshare' ) ); ?>
					<tr>
						<th scope="row"><label for="blogshare_config_id"><?php esc_html_e( 'Login configuration ID (optional)', 'blogshare' ); ?></label></th>
						<td><input type="text" class="regular-text" id="blogshare_config_id" name="blogshare[meta_config_id]" value="<?php echo esc_attr( Settings::get( 'meta_config_id' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Only for Business-type apps using Facebook Login for Business. Leave blank to request the permissions directly.', 'blogshare' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Redirect URI', 'blogshare' ); ?></th>
						<td><code><?php echo esc_html( Meta_Connection::redirect_uri() ); ?></code>
						<p class="description"><?php esc_html_e( 'Add this under Valid OAuth Redirect URIs in your Meta app\'s Facebook Login settings.', 'blogshare' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'LinkedIn app (company Pages)', 'blogshare' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="blogshare_li_client_id"><?php esc_html_e( 'Client ID', 'blogshare' ); ?></label></th>
						<td><input type="text" class="regular-text" id="blogshare_li_client_id" name="blogshare[linkedin_client_id]" value="<?php echo esc_attr( Settings::get( 'linkedin_client_id' ) ); ?>" /></td>
					</tr>
					<?php self::secret_row( 'linkedin_client_secret', __( 'Client Secret', 'blogshare' ) ); ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Redirect URL', 'blogshare' ); ?></th>
						<td><code><?php echo esc_html( LinkedIn_Connection::redirect_uri() ); ?></code>
						<p class="description"><?php esc_html_e( 'Add this under Auth > Authorized redirect URLs for your app in the LinkedIn Developer Portal.', 'blogshare' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'blogshare' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Connected accounts', 'blogshare' ); ?></h2>
			<?php self::render_accounts(); ?>

			<p>
			<?php if ( Meta_Connection::is_configured() ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=blogshare_meta_connect' ), 'blogshare_meta_connect' ) ); ?>"><?php esc_html_e( 'Connect Facebook & Instagram', 'blogshare' ); ?></a>
				<?php if ( Accounts::all( 'facebook' ) || Accounts::all( 'instagram' ) ) : ?>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=blogshare_meta_disconnect' ), 'blogshare_meta_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect all Meta accounts', 'blogshare' ); ?></a>
				<?php endif; ?>
			<?php else : ?>
				<em><?php esc_html_e( 'Save the Meta App ID and App Secret to connect Facebook and Instagram.', 'blogshare' ); ?></em>
			<?php endif; ?>
			</p>
			<p>
			<?php if ( LinkedIn_Connection::is_configured() ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=blogshare_linkedin_connect' ), 'blogshare_linkedin_connect' ) ); ?>"><?php esc_html_e( 'Connect LinkedIn', 'blogshare' ); ?></a>
				<?php if ( Accounts::all( 'linkedin' ) ) : ?>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=blogshare_linkedin_disconnect' ), 'blogshare_linkedin_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect LinkedIn', 'blogshare' ); ?></a>
				<?php endif; ?>
			<?php else : ?>
				<em><?php esc_html_e( 'Save the LinkedIn Client ID and Client Secret to connect LinkedIn Pages.', 'blogshare' ); ?></em>
			<?php endif; ?>
			</p>
			<?php
			$li_status = LinkedIn_Connection::status();
			if ( $li_status ) :
				$li_class = 'ok' === $li_status['level'] ? 'notice-info' : ( 'warning' === $li_status['level'] ? 'notice-warning' : 'notice-error' );
				?>
				<div class="notice inline <?php echo esc_attr( $li_class ); ?>"><p><?php echo esc_html( $li_status['text'] ); ?></p></div>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Connecting again refreshes the list of Pages and accounts.', 'blogshare' ); ?></p>
		</div>
		<?php
	}

	private static function render_accounts() {
		$accounts = Accounts::all();
		if ( empty( $accounts ) ) {
			echo '<p>' . esc_html__( 'No accounts connected yet.', 'blogshare' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:800px"><thead><tr><th>' . esc_html__( 'Network', 'blogshare' ) . '</th><th>' . esc_html__( 'Account', 'blogshare' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $accounts as $account ) {
			$network = Network_Registry::get( $account['network'] );
			echo '<tr><td>' . esc_html( $network ? $network->label() : $account['network'] ) . '</td><td>' . esc_html( $account['name'] );
			if ( ! empty( $account['extra']['page_name'] ) ) {
				/* translators: %s: Facebook Page name */
				echo ' <span class="description">(' . esc_html( sprintf( __( 'via %s', 'blogshare' ), $account['extra']['page_name'] ) ) . ')</span>';
			}
			echo '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
			echo '<input type="hidden" name="action" value="blogshare_remove_account" /><input type="hidden" name="account" value="' . esc_attr( $account['key'] ) . '" />';
			wp_nonce_field( 'blogshare_remove_account' );
			echo '<button type="submit" class="button-link button-link-delete">' . esc_html__( 'Remove', 'blogshare' ) . '</button></form>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
