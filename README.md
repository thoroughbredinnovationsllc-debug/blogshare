# Blog Share

WordPress plugin that shares an existing post to social accounts. Claude writes a teaser tuned for each platform, and every share links back to the original post.

**Supported:** Facebook Pages, Instagram professional accounts, and LinkedIn company Pages.
**Planned:** Bluesky, Blogger, Tumblr, Threads, Google Business Profile, maybe Medium and Substack, plus a client-facing share log in SuiteDash.

## How it works

1. In the post editor, the **Blog Share** box lists the connected accounts. Tick the ones to post to.
2. Click **Generate teasers**. Claude writes one teaser per platform. Edit them if you like (they are saved on the post).
3. Click **Share now**. Each result shows a link to the new social post, and every attempt is recorded in the share history.

Sharing is always manual, never automatic on publish. Only administrators see the box (filter `blogshare_capability` to change that).

### Platform rules

| Platform | What gets posted |
| --- | --- |
| Facebook Page | Link post: the teaser plus the post URL, which Facebook shows as a preview card. |
| LinkedIn Page | Article post: the teaser plus a link card for the post, built from the post title, excerpt (or opening text), and featured image (JPEG, PNG or GIF). If the image upload fails, the post goes out without a thumbnail. Hashtags in the teaser become real LinkedIn hashtags. |
| Instagram | The post's featured image with the teaser as caption, ending in "Read the full post: link in bio" and the URL. Instagram does not make caption links clickable. The featured image must be a JPEG, and the site must be publicly reachable so Instagram can fetch it. |

## Setup

### 1. Install

Copy this folder to `wp-content/plugins/blogshare` (or zip it and upload it under Plugins > Add New), then activate **Blog Share**.

### 2. Anthropic API key

Settings > Blog Share > **Anthropic API key**. Get a key at <https://console.anthropic.com/>. The default model is `claude-sonnet-5-5`; you can change it on the same screen. Optional **Brand voice** notes are added to every teaser request.

### 3. Meta app (one-time, reusable across your sites)

1. At <https://developers.facebook.com/apps> create an app (type **Business**) and add the **Facebook Login for Business** product.
2. Under Facebook Login settings, add each site's **Redirect URI** (shown on Settings > Blog Share) to **Valid OAuth Redirect URIs**.
3. Request these permissions: `pages_show_list`, `pages_read_engagement`, `pages_manage_posts`, `instagram_basic`, `instagram_content_publish`, `business_management`. If you create a Login for Business *configuration* with them, paste its ID in **Login configuration ID**; otherwise leave it blank and the plugin requests them directly.
4. Copy the **App ID** and **App Secret** into Settings > Blog Share and save.
5. Click **Connect Facebook & Instagram**, sign in with an account that manages the Pages, and select the Pages (and their Instagram accounts) to share to.

Because only people with a role on the app (you and your team) sign in, Meta's App Review should not be needed. Each Instagram account must be a Business or Creator account linked to one of the Facebook Pages.

Connecting again refreshes the list. Page tokens made this way do not expire, but they stop working if the person who connected changes their Facebook password or loses access to the Page; reconnect then.

### 4. LinkedIn app (one-time, reusable across your sites)

LinkedIn only lets apps post to company Pages after it approves them for the **Community Management API**. The approval is for registered businesses; a personal email address will not pass.

1. At <https://www.linkedin.com/developers/apps> click **Create app**. Use your company LinkedIn Page as the app's Page, and a name and logo that do not contain "LinkedIn", "Linked" or "In".
2. On the app's **Settings** tab, click **Verify** next to the Page and send the link to a **super admin** of that Page, who approves it.
3. On the **Products** tab, request **Community Management API**. Use a new app that has no other products: LinkedIn only offers it on such apps. Fill in the Development tier form with your business email (it gets verified), legal business name, registered address, website and privacy policy URL, and pick the **Page Management** use case.
4. Wait for LinkedIn's review. The Development tier is enough for posting to your own Pages: it allows 500 API calls per app per day, and each share uses 2 to 4. LinkedIn expects apps to move to the Standard tier within 12 months; that review needs a screen recording of the plugin and is only needed if LinkedIn asks.
5. On the **Auth** tab, add each site's **Redirect URL** (shown on Settings > Blog Share) under **Authorized redirect URLs for your app**, and copy the **Client ID** and **Client Secret** into Settings > Blog Share.
6. Click **Connect LinkedIn** and sign in as a LinkedIn member who is an **Admin** or **Content admin** of the Pages. Every such Page is added.

LinkedIn sign-ins last 60 days. If LinkedIn has approved the app for refresh tokens, the plugin renews the sign-in automatically for up to a year; otherwise click **Connect LinkedIn** again before it expires. The settings page shows the expiry date, and every admin screen shows a warning in the last 14 days.

LinkedIn retires each API version about a year after release. The plugin sends version `202611` (`BlogShare\Networks\LinkedIn_Client::VERSION`); update it, or use the `blogshare_linkedin_api_version` filter, before November 2027.

## Security

- The Anthropic key, Meta App Secret, LinkedIn Client Secret, and every access and refresh token are encrypted (libsodium secretbox) before they are saved in the database, and are never shown again after saving.
- The encryption key is derived from the site's WordPress salts. To use your own, add `define( 'BLOGSHARE_ENCRYPTION_KEY', '...long random string...' );` to `wp-config.php` before connecting accounts. Changing the key or the salts means reconnecting accounts and re-entering keys.
- Optionally keep secrets out of the database entirely: `define( 'BLOGSHARE_ANTHROPIC_API_KEY', '...' );` and `define( 'BLOGSHARE_META_APP_SECRET', '...' );` and `define( 'BLOGSHARE_LINKEDIN_CLIENT_SECRET', '...' );`.
- Graph API calls include `appsecret_proof`.

## Share log (for the SuiteDash dashboard later)

Every attempt, successful or not, is stored in the `{prefix}blogshare_shares` table: post id, post title, post URL, network, account, success, link to the social post, message, error, user, and time. The `synced_at` column is reserved for the future SuiteDash sync. Each new row also fires:

```php
do_action( 'blogshare_share_recorded', $row );
```

Uninstalling removes settings and tokens but keeps the log, unless `BLOGSHARE_DELETE_LOG_ON_UNINSTALL` is defined as `true`.

## Adding a platform

Implement `BlogShare\Networks\Network` (`id`, `label`, `teaser_guidelines`, `max_length`, `share_blocker`, `compose`, `share`), store accounts with `BlogShare\Accounts::replace_group()`, and register the class:

```php
add_filter( 'blogshare_networks', function ( $networks ) {
	$networks[] = new My_Bluesky_Network();
	return $networks;
} );
```

Teaser generation, the editor box, and the share log pick it up automatically.

## Development

```sh
php tests/run.php   # unit tests with WordPress stubs, no WordPress install needed
```

Code follows the WordPress-Extra coding standard (`phpcs --standard=WordPress-Extra --ignore=tests/ .`).
