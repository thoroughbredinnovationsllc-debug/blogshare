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
use BlogShare\Networks\LinkedIn;
use BlogShare\Networks\LinkedIn_Client;
use BlogShare\Networks\LinkedIn_Connection;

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

// LinkedIn: little text escaping and hashtags.

check( 'LinkedIn escapes reserved characters', 'Price \\(2026\\) \\@ 50% off\\_now \\*wow\\* a\\\\b' === LinkedIn_Client::little_text( 'Price (2026) @ 50% off_now *wow* a\\b' ) );
check( 'LinkedIn turns hashtags into hashtag templates', 'Read it {hashtag|\\#|SEO} {hashtag|\\#|Marketing2026}' === LinkedIn_Client::little_text( 'Read it #SEO #Marketing2026' ) );
check( 'LinkedIn escapes # that is not a hashtag', 'Item \\#1 \\# ok' === LinkedIn_Client::little_text( 'Item #1 # ok' ) );

$li = new LinkedIn();
check( 'LinkedIn blocks unpublished posts', '' !== $li->share_blocker( $draft ) );
check( 'LinkedIn commentary kept within 3000 characters', 3000 === mb_strlen( $li->compose( str_repeat( 'b', 4000 ), new WP_Post() ) ) );
check( 'LinkedIn commentary has no URL added', 'Hello' === $li->compose( ' Hello ', new WP_Post() ) );

// LinkedIn sign-in: code -> token -> Pages the member can post to.
reset_state();
Settings::save( array( 'linkedin_client_id' => 'li-id', 'linkedin_client_secret' => 'li-secret' ) );
check( 'LinkedIn client secret stored encrypted', false === strpos( serialize( get_option( Settings::OPTION ) ), 'li-secret' ) && LinkedIn_Connection::is_configured() );
$auth_url = LinkedIn_Connection::authorize_url( 'st8' );
check( 'LinkedIn authorize URL asks for organization scopes', false !== strpos( $auth_url, 'scope=rw_organization_admin%20w_organization_social' ) && false !== strpos( $auth_url, 'state=st8' ) );
bs_fake_response( array( 'access_token' => 'li-token', 'expires_in' => 5184000 ) );
bs_fake_response(
	array(
		'elements' => array(
			array( 'role' => 'ADMINISTRATOR', 'organizationTarget' => 'urn:li:organization:111', 'state' => 'APPROVED' ),
			array( 'role' => 'CONTENT_ADMINISTRATOR', 'organization' => 'urn:li:organization:222', 'state' => 'APPROVED' ),
			array( 'role' => 'ANALYST', 'organizationTarget' => 'urn:li:organization:333', 'state' => 'APPROVED' ),
		),
	)
);
bs_fake_response( array( 'localizedName' => 'Thoroughbred Innovations', 'vanityName' => 'thoroughbred' ) );
bs_fake_response( array( 'message' => 'Not enough permissions' ), 403 );
$n = LinkedIn_Connection::import_accounts( 'li-code' );
check( 'LinkedIn imports Pages where the member can post', 2 === $n && null !== Accounts::get( 'linkedin:111' ) && null !== Accounts::get( 'linkedin:222' ) && null === Accounts::get( 'linkedin:333' ) );
$li_acct = Accounts::get( 'linkedin:111' );
check( 'LinkedIn Page name and link stored', 'Thoroughbred Innovations' === $li_acct['name'] && 'https://www.linkedin.com/company/thoroughbred/' === $li_acct['extra']['link'] );
check( 'LinkedIn Page name falls back when lookup fails', 'LinkedIn Page 222' === Accounts::get( 'linkedin:222' )['name'] );
check( 'LinkedIn token stored encrypted', 'li-token' !== $li_acct['token'] && 'li-token' === Accounts::token( $li_acct ) );
$tok_req = $GLOBALS['bs_sent'][0];
check( 'LinkedIn code exchange sends code, redirect and secret', 'authorization_code' === $tok_req[2]['body']['grant_type'] && 'li-code' === $tok_req[2]['body']['code'] && 'li-secret' === $tok_req[2]['body']['client_secret'] );
$acl_req = $GLOBALS['bs_sent'][1];
check( 'LinkedIn API calls send version and Rest.li headers', LinkedIn_Client::VERSION === $acl_req[2]['headers']['LinkedIn-Version'] && '2.0.0' === $acl_req[2]['headers']['X-Restli-Protocol-Version'] && 'Bearer li-token' === $acl_req[2]['headers']['Authorization'] );
$status = LinkedIn_Connection::status();
check( 'LinkedIn without refresh token shows expiry date', 'ok' === $status['level'] && false !== strpos( $status['text'], 'expires on' ) );
check( 'Meta accounts untouched by LinkedIn connect', array() === Accounts::all( 'facebook' ) );

reset_state();
Settings::save( array( 'linkedin_client_id' => 'li-id', 'linkedin_client_secret' => 'li-secret' ) );
bs_fake_response( array( 'access_token' => 'li-token', 'expires_in' => 5184000 ) );
bs_fake_response( array( 'elements' => array() ) );
check( 'LinkedIn sign-in with no admin Pages is an error', is_wp_error( LinkedIn_Connection::import_accounts( 'c' ) ) );

// LinkedIn share: image upload + article post.
reset_state();
Settings::save( array( 'linkedin_client_id' => 'li-id', 'linkedin_client_secret' => 'li-secret' ) );
Accounts::replace_group( 'linkedin', array( array( 'network' => 'linkedin', 'remote_id' => '111', 'name' => 'TI', 'token' => 'li-token' ) ) );
update_option( LinkedIn_Connection::AUTH_OPTION, array( 'expires_at' => time() + 50 * DAY_IN_SECONDS ) );
bs_fake_response( array( 'value' => array( 'uploadUrl' => 'https://upload.example/abc', 'image' => 'urn:li:image:IMG1' ) ) );
bs_fake_response( '', 201 );
bs_fake_response( '', 201, array( 'x-restli-id' => 'urn:li:share:777' ) );
$post                       = new WP_Post();
$post->thumb_id             = 5;
$post->post_excerpt         = 'A short summary.';
$GLOBALS['bs_current_post'] = $post;
$results = Share_Service::share( $post, array( 'linkedin:111' ), array( 'linkedin' => 'Big news (really) #SEO' ) );
check( 'LinkedIn share succeeds with post URL', $results[0]['success'] && 'https://www.linkedin.com/feed/update/urn:li:share:777/' === $results[0]['remote_url'] );
$init = $GLOBALS['bs_sent'][0];
check( 'LinkedIn image upload initialized for the organization', false !== strpos( $init[1], 'rest/images?action=initializeUpload' ) && 'urn:li:organization:111' === json_decode( $init[2]['body'], true )['initializeUploadRequest']['owner'] );
$put = $GLOBALS['bs_sent'][1];
check( 'LinkedIn image bytes PUT to upload URL', 'PUT' === $put[0] && 'https://upload.example/abc' === $put[1] && 'image/jpeg' === $put[2]['headers']['Content-Type'] );
$li_post = json_decode( $GLOBALS['bs_sent'][2][2]['body'], true );
check( 'LinkedIn post is an article with link, title, excerpt and thumbnail', 'urn:li:organization:111' === $li_post['author'] && 'https://example.com/ten-ways/' === $li_post['content']['article']['source'] && 'Ten Ways To Train A Thoroughbred' === $li_post['content']['article']['title'] && 'A short summary.' === $li_post['content']['article']['description'] && 'urn:li:image:IMG1' === $li_post['content']['article']['thumbnail'] );
check( 'LinkedIn commentary is escaped', 'Big news \\(really\\) {hashtag|\\#|SEO}' === $li_post['commentary'] && 'PUBLIC' === $li_post['visibility'] && 'PUBLISHED' === $li_post['lifecycleState'] );
check( 'LinkedIn share is logged', 1 === count( $GLOBALS['wpdb']->rows ) && 'linkedin' === $GLOBALS['wpdb']->rows[0]['network'] && 1 === $GLOBALS['wpdb']->rows[0]['success'] );

// No featured image: posts without a thumbnail, no upload.
reset_state();
Accounts::replace_group( 'linkedin', array( array( 'network' => 'linkedin', 'remote_id' => '111', 'name' => 'TI', 'token' => 'li-token' ) ) );
update_option( LinkedIn_Connection::AUTH_OPTION, array( 'expires_at' => time() + 50 * DAY_IN_SECONDS ) );
bs_fake_response( '', 201, array( 'x-restli-id' => 'urn:li:share:778' ) );
$results = Share_Service::share( new WP_Post(), array( 'linkedin:111' ), array( 'linkedin' => 'Hi' ) );
$li_post = json_decode( $GLOBALS['bs_sent'][0][2]['body'], true );
check( 'LinkedIn without featured image skips upload', $results[0]['success'] && 1 === count( $GLOBALS['bs_sent'] ) && ! isset( $li_post['content']['article']['thumbnail'] ) && 'Hello world.' === $li_post['content']['article']['description'] );

// Image upload fails: still posts, without thumbnail.
reset_state();
Accounts::replace_group( 'linkedin', array( array( 'network' => 'linkedin', 'remote_id' => '111', 'name' => 'TI', 'token' => 'li-token' ) ) );
bs_fake_response( array( 'message' => 'nope' ), 500 );
bs_fake_response( '', 201, array( 'x-restli-id' => 'urn:li:share:779' ) );
$post                       = new WP_Post();
$post->thumb_id             = 5;
$GLOBALS['bs_current_post'] = $post;
$results = Share_Service::share( $post, array( 'linkedin:111' ), array( 'linkedin' => 'Hi' ) );
check( 'LinkedIn image failure does not block the post', $results[0]['success'] && ! isset( json_decode( $GLOBALS['bs_sent'][1][2]['body'], true )['content']['article']['thumbnail'] ) );

// Expired without refresh token: clear error, nothing sent.
reset_state();
Accounts::replace_group( 'linkedin', array( array( 'network' => 'linkedin', 'remote_id' => '111', 'name' => 'TI', 'token' => 'li-token' ) ) );
update_option( LinkedIn_Connection::AUTH_OPTION, array( 'expires_at' => time() - 10 ) );
$results = Share_Service::share( new WP_Post(), array( 'linkedin:111' ), array( 'linkedin' => 'Hi' ) );
check( 'expired LinkedIn sign-in fails with reconnect message', ! $results[0]['success'] && false !== strpos( $results[0]['error'], 'Reconnect' ) && empty( $GLOBALS['bs_sent'] ) );
check( 'expired LinkedIn sign-in shows as error status', 'error' === LinkedIn_Connection::status()['level'] );

// Near expiry with refresh token: renews first, then posts with new token.
reset_state();
Settings::save( array( 'linkedin_client_id' => 'li-id', 'linkedin_client_secret' => 'li-secret' ) );
Accounts::replace_group( 'linkedin', array( array( 'network' => 'linkedin', 'remote_id' => '111', 'name' => 'TI', 'token' => 'old-token' ) ) );
update_option( LinkedIn_Connection::AUTH_OPTION, array( 'expires_at' => time() + 2 * DAY_IN_SECONDS, 'refresh' => Crypto::encrypt( 'refresh-1' ), 'refresh_expires_at' => time() + 300 * DAY_IN_SECONDS ) );
bs_fake_response( array( 'access_token' => 'new-token', 'expires_in' => 5184000, 'refresh_token' => 'refresh-1', 'refresh_token_expires_in' => 25000000 ) );
bs_fake_response( '', 201, array( 'x-restli-id' => 'urn:li:share:780' ) );
$results = Share_Service::share( new WP_Post(), array( 'linkedin:111' ), array( 'linkedin' => 'Hi' ) );
check( 'LinkedIn refresh request uses the refresh token', 'refresh_token' === $GLOBALS['bs_sent'][0][2]['body']['grant_type'] && 'refresh-1' === $GLOBALS['bs_sent'][0][2]['body']['refresh_token'] );
check( 'LinkedIn posts with the renewed token', $results[0]['success'] && 'Bearer new-token' === $GLOBALS['bs_sent'][1][2]['headers']['Authorization'] );
check( 'renewed LinkedIn token saved', 'new-token' === Accounts::token( Accounts::get( 'linkedin:111' ) ) && LinkedIn_Connection::auth()['expires_at'] > time() + 50 * DAY_IN_SECONDS );
check( 'LinkedIn with refresh token reports auto-renewal', false !== strpos( LinkedIn_Connection::status()['text'], 'automatically' ) );
check( 'refresh token stored encrypted', false === strpos( serialize( get_option( LinkedIn_Connection::AUTH_OPTION ) ), 'refresh-1' ) );

// LinkedIn API error is reported.
reset_state();
Accounts::replace_group( 'linkedin', array( array( 'network' => 'linkedin', 'remote_id' => '111', 'name' => 'TI', 'token' => 'li-token' ) ) );
bs_fake_response( array( 'message' => 'Token revoked', 'status' => 401 ), 401 );
$results = Share_Service::share( new WP_Post(), array( 'linkedin:111' ), array( 'linkedin' => 'Hi' ) );
check( 'LinkedIn 401 suggests reconnecting', ! $results[0]['success'] && false !== strpos( $results[0]['error'], 'Token revoked' ) && false !== strpos( $results[0]['error'], 'Reconnect LinkedIn' ) );
check( 'LinkedIn is registered as a network', null !== \BlogShare\Networks\Network_Registry::get( 'linkedin' ) );

echo "\n" . ( $count - $failures ) . " of $count passed\n";
exit( $failures ? 1 : 0 );
