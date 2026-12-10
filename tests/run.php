<?php
/**
 * Tiny test runner: php tests/run.php
 */

require __DIR__ . '/bootstrap.php';

use BlogShare\Accounts;
use BlogShare\Crypto;
use BlogShare\Settings;
use BlogShare\Share_Service;
use BlogShare\Teaser_Generator;
use BlogShare\Networks\Facebook;
use BlogShare\Networks\Instagram;

$failures = 0;
$count    = 0;
function check( $name, $condition ) {
	global $failures, $count;
	++$count;
	if ( $condition ) {
		echo "ok   - $name\n";
	} else {
		++$failures;
		echo "FAIL - $name\n";
	}
}
function reset_state() {
	$GLOBALS['bs_options'] = array();
	$GLOBALS['bs_meta']    = array();
	$GLOBALS['bs_http']    = array();
	$GLOBALS['bs_sent']    = array();
	$GLOBALS['bs_actions'] = array();
	$GLOBALS['wpdb']       = new FakeWpdb();
}

// Crypto.
$enc = Crypto::encrypt( 'secret-token' );
check( 'encrypt hides the plain text', false === strpos( $enc, 'secret-token' ) && 0 === strpos( $enc, 'bs1:' ) );
check( 'decrypt round-trips', 'secret-token' === Crypto::decrypt( $enc ) );
check( 'encrypt is randomized', Crypto::encrypt( 'x' ) !== Crypto::encrypt( 'x' ) );
check( 'tampered value decrypts to empty', '' === Crypto::decrypt( substr( $enc, 0, -2 ) . 'AA' ) );
check( 'plain value decrypts to empty', '' === Crypto::decrypt( 'secret-token' ) );

// Settings.
reset_state();
Settings::save( array( 'anthropic_api_key' => 'sk-ant-123', 'meta_app_id' => '42', 'anthropic_model' => '' ) );
$raw = get_option( Settings::OPTION );
check( 'API key stored encrypted', false === strpos( serialize( $raw ), 'sk-ant-123' ) );
check( 'API key reads back', 'sk-ant-123' === Settings::get( 'anthropic_api_key' ) );
check( 'empty model falls back to default', 'claude-sonnet-5-5' === Settings::get( 'anthropic_model' ) );
Settings::save( array( 'anthropic_api_key' => '' ) );
check( 'blank secret input keeps the saved key', 'sk-ant-123' === Settings::get( 'anthropic_api_key' ) );
Settings::save( array( 'clear_anthropic_api_key' => '1' ) );
check( 'clear removes the key', '' === Settings::get( 'anthropic_api_key' ) );

// Accounts.
reset_state();
Accounts::replace_group( 'meta', array( array( 'network' => 'facebook', 'remote_id' => '100', 'name' => 'Page', 'token' => 'page-token' ) ) );
Accounts::replace_group( 'other', array( array( 'network' => 'facebook', 'remote_id' => '200', 'name' => 'Other', 'token' => 't2' ) ) );
$acct = Accounts::get( 'facebook:100' );
check( 'account token stored encrypted', 'page-token' !== $acct['token'] && 'page-token' === Accounts::token( $acct ) );
Accounts::replace_group( 'meta', array() );
check( 'reconnect replaces only its own group', null === Accounts::get( 'facebook:100' ) && null !== Accounts::get( 'facebook:200' ) );

// Teaser response parsing.
$ok = Teaser_Generator::parse_response( array( 'body' => json_encode( array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'thinking', 'thinking' => '' ), array( 'type' => 'text', 'text' => "  Hook!\nMore.  " ) ) ) ) ) );
check( 'teaser text extracted, thinking ignored', "Hook!\nMore." === $ok );
$ref = Teaser_Generator::parse_response( array( 'body' => json_encode( array( 'stop_reason' => 'refusal', 'content' => array() ) ) ) );
check( 'refusal becomes an error', is_wp_error( $ref ) );
$err = Teaser_Generator::parse_response( array( 'body' => json_encode( array( 'type' => 'error', 'error' => array( 'message' => 'invalid x-api-key' ) ) ) ) );
check( 'API error message surfaced', is_wp_error( $err ) && false !== strpos( $err->get_error_message(), 'invalid x-api-key' ) );

// Teaser request shape.
reset_state();
Settings::save( array( 'anthropic_api_key' => 'sk-ant-123' ) );
bs_fake_response( array( 'content' => array( array( 'type' => 'text', 'text' => 'Teaser' ) ) ) );
$post = new WP_Post();
$t    = Teaser_Generator::generate( $post, new Facebook() );
$req  = $GLOBALS['bs_sent'][0];
$body = json_decode( $req[2]['body'], true );
check( 'teaser generated', 'Teaser' === $t );
check( 'sends API key and version headers', 'sk-ant-123' === $req[2]['headers']['x-api-key'] && '2026-10-21' === $req[2]['headers']['anthropic-version'] );
check( 'uses configured model and no sampling params', 'claude-sonnet-5-5' === $body['model'] && ! isset( $body['temperature'] ) );
check( 'system prompt carries platform guidance', false !== strpos( $body['system'], 'Facebook Page post' ) );
check( 'article text is sent without HTML', false !== strpos( $body['messages'][0]['content'], 'Hello world.' ) );

// Instagram rules.
$ig                       = new Instagram();
$post                     = new WP_Post();
$GLOBALS['bs_current_post'] = $post;
check( 'Instagram blocks posts without a featured image', '' !== $ig->share_blocker( $post ) );
$post->thumb_id   = 5;
$post->thumb_mime = 'image/png';
check( 'Instagram blocks non-JPEG images', '' !== $ig->share_blocker( $post ) );
$post->thumb_mime = 'image/jpeg';
check( 'Instagram allows a JPEG featured image', '' === $ig->share_blocker( $post ) );
$caption = $ig->compose( 'Great tips', $post );
check( 'Instagram caption adds link-in-bio and URL', false !== strpos( $caption, 'link in bio' ) && false !== strpos( $caption, 'https://example.com/ten-ways/' ) );
$long = $ig->compose( str_repeat( 'a', 5000 ), $post );
check( 'Instagram caption kept within 2200 characters', mb_strlen( $long ) <= 2200 && false !== strpos( $long, 'https://example.com/ten-ways/' ) );
$draft              = new WP_Post();
$draft->post_status = 'draft';
check( 'Facebook blocks unpublished posts', '' !== ( new Facebook() )->share_blocker( $draft ) );

// Full share flow: Facebook success + Instagram publish, both logged.
reset_state();
Settings::save( array( 'meta_app_secret' => 'app-secret' ) );
Accounts::replace_group(
	'meta',
	array(
		array( 'network' => 'facebook', 'remote_id' => '100', 'name' => 'My Page', 'token' => 'page-token' ),
		array( 'network' => 'instagram', 'remote_id' => '900', 'name' => '@me', 'token' => 'page-token' ),
	)
);
bs_fake_response( array( 'id' => '100_555' ) );                         // FB feed post.
bs_fake_response( array( 'id' => 'container-1' ) );                     // IG container.
bs_fake_response( array( 'status_code' => 'FINISHED' ) );               // IG status.
bs_fake_response( array( 'id' => 'media-1' ) );                         // IG publish.
bs_fake_response( array( 'permalink' => 'https://instagram.com/p/x' ) ); // IG permalink.
$post             = new WP_Post();
$post->thumb_id   = 5;
$GLOBALS['bs_current_post'] = $post;
$results = Share_Service::share( $post, array( 'facebook:100', 'instagram:900' ), array( 'facebook' => 'FB teaser', 'instagram' => 'IG teaser' ) );
check( 'both shares succeed', 2 === count( $results ) && $results[0]['success'] && $results[1]['success'] );
check( 'Facebook post URL returned', 'https://www.facebook.com/100_555' === $results[0]['remote_url'] );
check( 'Instagram permalink returned', 'https://instagram.com/p/x' === $results[1]['remote_url'] );
$fb = $GLOBALS['bs_sent'][0];
check( 'Facebook posts to the Page feed with the link', false !== strpos( $fb[1], '/100/feed' ) && 'https://example.com/ten-ways/' === $fb[2]['body']['link'] && 'FB teaser' === $fb[2]['body']['message'] );
check( 'Graph calls include appsecret_proof', hash_hmac( 'sha256', 'page-token', 'app-secret' ) === $fb[2]['body']['appsecret_proof'] );
$igc = $GLOBALS['bs_sent'][1];
check( 'Instagram container uses featured image and composed caption', 'https://example.com/wp-content/uploads/photo.jpg' === $igc[2]['body']['image_url'] && 0 === strpos( $igc[2]['body']['caption'], 'IG teaser' ) );
check( 'each share is logged', 2 === count( $GLOBALS['wpdb']->rows ) && 'facebook' === $GLOBALS['wpdb']->rows[0]['network'] && 1 === $GLOBALS['wpdb']->rows[0]['success'] );
check( 'log row has title and link', 'Ten Ways To Train A Thoroughbred' === $GLOBALS['wpdb']->rows[0]['post_title'] && 'https://example.com/ten-ways/' === $GLOBALS['wpdb']->rows[0]['post_url'] );
check( 'share_recorded action fires per share', 2 === count( array_filter( $GLOBALS['bs_actions'], function ( $a ) { return 'blogshare_share_recorded' === $a[0]; } ) ) );

// Failure is logged too.
reset_state();
Accounts::replace_group( 'meta', array( array( 'network' => 'facebook', 'remote_id' => '100', 'name' => 'My Page', 'token' => 'tok' ) ) );
bs_fake_response( array( 'error' => array( 'message' => 'Invalid token', 'code' => 190 ) ) );
$results = Share_Service::share( new WP_Post(), array( 'facebook:100' ), array( 'facebook' => 'Hi' ) );
check( 'Meta error reported', ! $results[0]['success'] && false !== strpos( $results[0]['error'], 'Invalid token' ) );
check( 'failed share is logged as failed', 1 === count( $GLOBALS['wpdb']->rows ) && 0 === $GLOBALS['wpdb']->rows[0]['success'] );

reset_state();
Accounts::replace_group( 'meta', array( array( 'network' => 'facebook', 'remote_id' => '100', 'name' => 'My Page', 'token' => 'tok' ) ) );
$results = Share_Service::share( new WP_Post(), array( 'facebook:100' ), array( 'facebook' => '  ' ) );
check( 'empty teaser is not posted', ! $results[0]['success'] && empty( $GLOBALS['bs_sent'] ) );

// Meta login: code -> long-lived token -> Pages + linked Instagram accounts.
reset_state();
Settings::save( array( 'meta_app_id' => '42', 'meta_app_secret' => 'app-secret' ) );
bs_fake_response( array( 'access_token' => 'short' ) );
bs_fake_response( array( 'access_token' => 'long' ) );
bs_fake_response(
	array(
		'data'   => array(
			array( 'id' => '100', 'name' => 'Barn Page', 'access_token' => 'pt1', 'instagram_business_account' => array( 'id' => '900', 'username' => 'barn' ) ),
			array( 'id' => '101', 'name' => 'No IG Page', 'access_token' => 'pt2' ),
		),
		'paging' => array( 'cursors' => array( 'after' => 'c1' ) ),
	)
);
$counts = \BlogShare\Networks\Meta_Connection::import_accounts( 'the-code' );
check( 'Meta import counts Pages and Instagram accounts', array( 'facebook' => 2, 'instagram' => 1 ) === $counts );
$ig_acct = Accounts::get( 'instagram:900' );
check( 'Instagram account uses its Page token and @username', '@barn' === $ig_acct['name'] && 'pt1' === Accounts::token( $ig_acct ) );
check( 'code exchange sends the redirect URI', false !== strpos( $GLOBALS['bs_sent'][0][1], 'redirect_uri=' ) && false !== strpos( $GLOBALS['bs_sent'][0][1], 'code=the-code' ) );
check( 'short token exchanged for long-lived token', false !== strpos( $GLOBALS['bs_sent'][1][1], 'fb_exchange_token=short' ) );
check( 'Pages listed with the long-lived token', false !== strpos( $GLOBALS['bs_sent'][2][1], 'access_token=long' ) );
reset_state();
Settings::save( array( 'meta_app_id' => '42', 'meta_app_secret' => 'app-secret' ) );
bs_fake_response( array( 'access_token' => 'short' ) );
bs_fake_response( array( 'access_token' => 'long' ) );
bs_fake_response( array( 'data' => array() ) );
check( 'login with no Pages is an error', is_wp_error( \BlogShare\Networks\Meta_Connection::import_accounts( 'c' ) ) );

echo "\n" . ( $count - $failures ) . " of $count passed\n";
exit( $failures ? 1 : 0 );
