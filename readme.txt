=== CardanoPress - Cardano Blockchain Integration for WordPress ===
Contributors: pbwebdev, gaft
Donate link: https://www.paypal.com/donate/?hosted_button_id=T8MR6AMVWWGK8
Tags: cardano, blockchain, web3, nft, token gating
Requires at least: 5.9
Tested up to: 7.2.99
Stable tag: 2.0.1
Requires PHP: 8.2
License: GPLv3
License URI: https://www.gnu.org/licenses/licenses.html

Integrate Cardano with WordPress: web3 wallet login, NFT & token gating, ADA payments, and stake pool delegation. Bridging Web2 and Web3.


== Description ==

CardanoPress handles the heavy lifting and integration with the Cardano blockchain through its Chain Provider, Demeter, enabling you to interact with the blockchain via your preferred Web3 wallet. Blockfrost is no longer supported.

We've done all the technical and hard work, so you, as a builder, can integrate Cardano quickly and easily. Use our Bootstrap starter and child theme, or use your favourite page builder, such as Divi, WPBakery, or Elementor, with shortcodes.

We support all the major CIP-30 Cardano web3 wallets, including:

* Lace
* Eternl
* Yoroi
* Typhon
* GeroWallet
* NuFi
* Begin
* VESPR

The plugin is created by the team at [Mesh With Us](https://meshwithus.com.au).

= Example Use Cases =

We have covered numerous use cases for projects that may wish to utilise the plugin, including small DApp developers, NFT projects, stake pool operators, and Initial Stake Pool Offering (ISPO) projects.

* Wallet login. Sign up and log in to a website using your Cardano Wallet. Message signing authentication
* Use an NFT or token to verify your access to the website by assigning policy IDs
* Stake pool delegation
* NFT Minting page for drops, not a vending machine; just the front end to handle minting with anti-bot protection.
* Lace, Eternl, Typhon, Yoroi, GeroWallet, NuFi, Begin and Vespr are currently supported
* Accepting payments with ADA
* Permissions and roles based on your stake delegation, e.g access content if the user has been delegated to your pool for a month
* Permissions and roles based on NFT in your wallet, giving the user access to paywall content for purchase and holding NFTs
* Permissions and roles based on NFT metadata, being able to assign an access level based on rarity, rarer NFTs have higher access


= Video: Installation and first steps =

https://www.youtube.com/watch?v=g26MLYmvGnc


= Video: Interview with Timmy from Cardano Ecosystem News =

https://youtu.be/YOm10Mu5XcM?t=1509

== Screenshots ==
1. CardanoPress configuration screen
2. NFT Configuration
3. Example wallet connector


== Follow Us ==

Follow us on [X](https://x.com/cardanopress)
Please view all of our repos on [GitHub](https://github.com/CardanoPress/)
Please view all of our documentation and resources on our [website](https://cardanopress.io)


== Installation ==

Requirements: WordPress 5.9 or higher, PHP 8.2 or higher, and a free API key from Demeter, the Chain Provider.

CardanoPress has been tested on shared and standalone hosting environments, including WordPress.com, Pressable, SiteGround, WP Engine, AWS and many more.

= 1. Install the plugin =

From your WordPress dashboard, go to **Plugins &rarr; Add New**, search for "CardanoPress", then click **Install Now**.

Alternatively, download the ZIP from this page and upload it via **Plugins &rarr; Add New &rarr; Upload Plugin**, or extract the ZIP and copy the `cardanopress` folder into your site's `/wp-content/plugins/` directory.

= 2. Activate the plugin =

Go to **Plugins** in the WordPress admin area and click **Activate** on CardanoPress. On activation, the plugin automatically creates the base pages you need to get started.

= 3. Get a free Demeter API key =

CardanoPress reads the Cardano blockchain through [Demeter](https://demeter.run/)'s Blockfrost-compatible API. Sign in to the Demeter Console, create a Blockfrost port for each network you use (Mainnet, Preprod or Preview), and copy each port's API key. Every port can start on Demeter's free tier; enroll the project in its free-tier program to keep it past 30 days. Blockfrost is no longer supported, and CardanoPress 2.1.0 removes saved Blockfrost Project IDs.

= 4. Configure CardanoPress =

Open the CardanoPress settings screen, paste in the Demeter API key for each network, and choose which network testnet wallets use. Once saved, your WordPress website is connected to the Cardano blockchain and ready to use wallet login, token gating, payments and delegation.

For detailed documentation, tutorials and shortcode references, visit the [CardanoPress documentation website](https://cardanopress.io).


== Get Support ==

We offer community support on our website, accessible under the [CardanoPress forums](https://cardanopress.io/community/). We encourage you to use the forums first, though, as it will help others who read through the forums for support.

You can find more documentation and support on our main website: https://cardanopress.io.

Agency design, development and support via our company, https://MeshWithUs.com.au

Support the development of our plugin by delegating to our Stake pool: Ticker *ADAOZ* - [https://cardanode.com.au](https://cardanode.com.au).



== Frequently Asked Questions ==

= Can I Get Paid Support? =

Yes you can, we offer subscription to support for our plugins and consultation to help get your project started and to a professional level.

= Where Can I See Other Projects That Are Using CardanoPress? =

If you visit our main website, [CardanoPress.io](https://cardanopress.io), there will be a section dedicated to all the websites and projects that have built using CardanoPress.

= Can I customise the look and feel of the plugin? =

Yes, we've built the plugin and sub plugins with hooks and template layouts that can over overridden in a child theme. We've followed the same methods as WooCommerce where you simply need to copy the template files into your child theme to start overriding the layouts.

We've also taking into account page builders and created short codes for all the template parts of the theme. This will allow builders such as Divi, Elementor, WPBakery to be used with CardanoPress.

= How do I use my own IPFS gateway? =

NFT images stored on IPFS are shown through Filebase's public gateway, `https://ipfs.filebase.io/ipfs`, by default. It is an interim default meant for light use and it is rate-limited, so sites that show many images should use a gateway of their own.

To stay within that limit, the images of a large collection are requested a few at a time on the default gateway, so they appear gradually as visitors scroll. A gateway of your own is not held back.

Return the gateway's path-style base, ending in `/ipfs`, from the `cardanopress_ipfs_gateway` filter:

    add_filter('cardanopress_ipfs_gateway', function () {
        return 'https://gateway.example.com/ipfs';
    });

Any other value falls back to the default. Subdomain gateway addresses such as `https://<cid>.ipfs.example.com` are not supported, but a path-style base that redirects to one works. Filebase does not allow putting another CDN in front of its gateway.

Images saved with the Blockfrost gateway or the Filebase default switch to your gateway at once. Images saved under any other gateway switch after the user's assets next refresh successfully, which normally happens at login, on a manual Sync or at the scheduled recheck.


== Privacy ==

This plugin does not collect or process any personal user data.


== Changelog ==

You can follow our [GitHub release](https://github.com/CardanoPress/cardanopress/releases) for full details on updates to the plugins.

= 2.0.1 =
- Fix testnet reading nothing on Demeter sites with one testnet API Key and no Testnet Network chosen; testnet now uses that key's Network, and admins see a notice when a Demeter testnet API Key is saved but testnet still cannot read
- Fix sign-ins and role rechecks waiting minutes when the Chain Provider cannot be reached; after a failed connection and its one retry, chain reads stop for the rest of that request

= 2.0.0 =
- Choose Blockfrost or Demeter as the Chain Provider, with a Demeter API Key for each Network (Mainnet, Preprod, Preview); sites with a Blockfrost Project ID keep using Blockfrost
- Require PHP 8.2 or higher; on older PHP, CardanoPress stays inactive and shows an admin notice
- Warn after a settings save when an API Key belongs to another Network, is rejected, or cannot be reached
- Show the Blockfrost shutdown notice only on sites that use Blockfrost, with the dates still to come, and let admins always dismiss it
- Count a stake pool's live delegators as a whole number from either Chain Provider, and look up an asset without registry metadata again after an hour instead of 12
- Fix testnet wallets showing assets and balances cached from the previous Network after the testnet Network changes
- Fix testnet Cardanoscan links going to the retired testnet explorer; they now open the Preview or Preprod explorer
- Fix PHP warnings, and wallets getting empty values to build transactions with, when the Chain Provider returns incomplete protocol parameters
- Fix a PHP deprecation and warnings on wallet sign-in when the signature holds a CBOR simple value
- Update the bundled CardanoPress framework to 3.0.0

= 1.36.9 =
- Only administrators can force cached pool and chain data to refresh
- Update the bundled CardanoPress framework to 2.19.5

= 1.36.8 =
- Fix activation not creating the member pages, and offer to create them on sites first activated on 1.29.0 or later
- Fix the user profile staying on the earlier user after a plugin signs a user in or out later in the same request
- Fix settings saves looking the delegation pool up on Blockfrost again when nothing changed, and with the old Project ID when it changed. Saving no longer refreshes the pool details; to refresh them, clear the pool ID, save, then enter it again
- Fix the settings page looking delegation pools up again on every load when a pool has no API Key for its network, or the Chain Provider does not find it or fails; a failed lookup is retried at most once an hour
- Fix the settings page looking each delegation pool up twice when no pool details are stored yet
- Fix admin-ajax requests without an action logging PHP warnings on sites with an extension that runs background tasks, such as Stake Pools or ISPO
- Update the bundled CardanoPress framework to 2.19.4 (Guzzle 7.18.0)

= 1.36.7 =
- Fix a fatal error on every page of a network that activates CardanoPress network-wide, and let sign-in plugins that load after CardanoPress log users in
- Fix a fatal error on the settings page when an extension with an older bundled framework loads first
- Fix a fatal error on wallet login when no Policy IDs were ever saved, and give settings that were never saved their defaults
- Fix a fatal error when CardanoPress is activated from a script or the REST API
- Fix asset names and image alt text for CIP-68 tokens
- Fix saving the settings page with no delegation pool ID sending failed pool lookups to Blockfrost
- Refuse a new wallet login, and keep a user's password in the old-password upgrade, when the site cannot hash the password
- Let plugins that load after CardanoPress replace WordPress pluggable functions such as `wp_mail()`
- Add the missing index.php guards to the plugin's root vendor folders
- Update the bundled CardanoPress framework to 2.19.3 (Guzzle 7.17.4)

= 1.36.6 =
- Show the Blockfrost shutdown notice in Network Admin on multisite
- Fix a PHP warning on the settings page; saving now shows the standard "Settings saved." notice, or what went wrong
- Update the bundled framework to 2.19.1

= 1.36.5 =
- Show admins when Blockfrost shuts down and what CardanoPress 2.0 needs: Demeter and PHP 8.2
- NFT images now load from Filebase's public IPFS gateway instead of Blockfrost's; set your own with the `cardanopress_ipfs_gateway` filter
- Saved images from the Blockfrost gateway switch to the current gateway automatically
- Fix image links for bare IPFS CIDs missing a slash
- Collection images load lazily
- Accept only mainnet or testnet as the wallet network
- Fix a fatal error when Blockfrost rate limits a request; it is now retried after a short backoff
- Keep API keys out of logged request errors
- Update the bundled framework to 2.19.0

= 1.36.4 =
- Security: harden template, option and conditional shortcodes. Please update
- Security: strengthen wallet login challenge and account linking
- Gated and delegation roles are now removed when the wallet no longer qualifies, with an hourly recheck
- Gated roles are only granted on mainnet
- Rate limit asset sync and cache asset lookups to protect the Blockfrost quota
- Fix the delegation minimum amount setting not being applied
- Update dependencies

= 1.36.3 =
- Security: strengthen wallet login verification. Please update
- Wallet login now signs with the stake key and needs a wallet with a stake address
- Fix wallet login failing for some mainnet addresses
- Fix a slow request on malformed wallet signatures

= 1.36.2 =
- Security: validate bech32 charset in address sanitizers
- Security: percent-encode Blockfrost API path segments
- Security: block data:image/svg+xml in template src attributes
- Security: use wp_safe_remote_get for pool metadata fetching
- Security: replace shortcode method denylist with allowlist
- Fix policy ID regex anchoring for multi-ID matching

= 1.36.1 =
- Security: fix wallet login account takeover. The stake address used as the account identity is now derived from the signed wallet address instead of a separate, unsigned request parameter, so it can no longer be spoofed with a victim's public stake address
- Reject enterprise addresses (no stake credential) at wallet login
- Thanks to Cullah ([@CullahMusic](https://x.com/CullahMusic), [valt.digital](http://valt.digital/)) for responsibly reporting the vulnerability

= 1.36.0 =
- Security hardening: fix login replay, XSS, reCAPTCHA bypass, and SSRF
- Harden outbound metadata and compatibility requests
- Fix sodium extension check for WP compatibility
- Update packages and dependencies

= 1.35.0 =
- Add automated test suite for core functionality
- Update packages and dependencies

= 1.34.0 =
- Organize codes; extends framework
- Update packages and dependencies

= 1.33.0 =
- Conditional script args pre 6.3
- Update packages and dependencies

= 1.32.0 =
- Never miss recaptcha init
- Update packages and dependencies
- Minor code cleanup: admin and template

= 1.31.0 =
- Chore: update dependencies
- No template forced scripts

= 1.30.0 =
- Remove filters in shortcodes
- Officially support the VESPR wallet
- Follow the order of wallets from PHP filter

= 1.29.1 =
- Correct loading order of scripts

= 1.29.0 =
- Always load AlpineJS last
- Vite builds handled in framework
- Minor code updates; stricter and clearer
- Update assets for extensions building transaction

= 1.28.0 =
- Directly log compatibility issues
- Require $_POST data signature key
- Always verify wallet on connects
- Updated framework and code types
- Handle possible incorrect values

= 1.27.0 =
- Own strings for the plugin requirements notice
- Remove old wallets; deprecated and unsupported
- Skip unnecessary check for active block themes
- Reset server and review notice on every update
- Only require dashboard and collection pages
- Only set the compatibility status once

= 1.26.0 =
- Templates with controlled components
- Bump PHP version on future updates
- Minor code and exports cleanup
- Updated framework and tests

= 1.25.0 =
- Used CIP30 Typhon namespace
- Exposed Buffer for extensions
- Cleanup assets and fully-typed

= 1.24.0 =
- Use latest CSL; version 14
- Break all long texts in templates
- Show notification while verifying wallet

= 1.23.1 =
- Updated dependencies fixing translations loaded too early

= 1.23.0 =
- Handle wallets with more data during message signing
- Rebuild assets to fully bypass the local server for WASM

= 1.22.0 =
- Fix data/message for certain wallets
- Use the prefixed PSR/Log dependency

= 1.21.0 =
- Data/message signing for wallet authentication
- Minor adjustments to framework and dependencies

= 1.20.0 =
- Add index.php files to all folders
- Protect log files from public access
- Escape missed attributes in shortcodes
- Sanitize provided shortcode template name

= 1.19.0 =
- Use WP core polyfilled function
- Revamp compatibility check notices
- Ensure correct scripts loading order

= 1.18.0 =
- Remove server support check for WASM
- Fix handling redundant dependencies
- Add check support for HTML5 script

= 1.17.0 =
- Expose current running version
- Use latest version of AlpineJS
- Fix increasing wallet array size
- Remove old packages from webpack
- Load WASM remotely in the CDN

= 1.16.0 =
- Add the order parameter for the account history
- Revamp the delegation access check conditions
  - Loop-through all history for the extensions hook
  - Add a field for the required delegation amount in ADA

= 1.15.0 =
- Identify wallets from VESPR; add indicator in button
- A template `connect-wallet` to show the specified type
- A hook to filter the list of wallets shown in the modal

= 1.14.0 =
- Solve code warnings; add default fallback values
- Show the re-check button for possible issue fix
- Strip down exposed `cardanoPress` object in JS
- Pass additional relevant protocol parameters

= 1.13.0 =
- New exposed method to do a multi-output transaction
- Split payments form/component now with a single send
- Disable the action buttons after successful operation

= 1.12.0 =
- Updated assets; bundle with Vite and now pure ESM
- Only show a console error message on actual issue
- Minor cleanup; remove old and unused bits of code

= 1.11.0 =
- Correctly render provided templates in block themes
- Handle non-existent pool metadata json file

= 1.10.0 =
- Grab the latest packages and dependencies
  - much slimmer assets and optimized loading
- Stop using shorthand syntax: `@`prefixed attributes
  - prevents HTML parsers from breaking JS actions

= 1.9.1 =
- Serve AlpineJS locally by default, instead from CDN
  - cardanopress_alpinejs_cdn filter to revert
- Bump plugin headers for WP version 6.5

= 1.9.0 =
- Made AlpineJS script as external requirement (CDN)
  - registered with handle `cardanopress-alpinejs`
- Adjusted dependency loading to skip on no wasm
- Print all possible issues in browser console
- A much lighter build; lazy-loaded modules

= 1.8.1 =
- Update selectable roles
  - exclude the `administrator` in every list
  - customizable via filter `cardanopress_selectable_roles`

= 1.8.0 =
- Add a new field for managed roles (selected roles will be removed every wallet connect)

= 1.7.0 =
- Adjusted payment component shortcode to support custom address
- Add shortcode for showing a wallet balance `cardanopress_wallet_balance`
- Minor code fixes to return types and values (explicitly defined and filtered)

= 1.6.0 =
- Fix PHP warning introduced in 2fceb32
- Handle CIP68 asset packed name
- Prevent infinite loop on misconfigured pages
- New filter for asset collection cardanopress_collection_asset

= 1.5.0 =
- add a template if shortcode cardanopress_template_if
- log helpful wallet action errors during AJAX requests customizable and translate-ready cardanopress_error_messages
- improve getting pool details on settings save with fallback on the first settings page load
- include the extended pool metadata in saved details
- helper method to check already delegated account
- always check the request origin; even if logged in

= 1.4.0 =
- Better handling of classic themes that do not support the wp_body_open hook
- Temporarily render blank the shipped templates on block themes
- Check the server for wasm mime type support
- Warn on the incompatible themes and server setup stated
  - Print readable notice on the admin dashboard
  - Dump issue message on console and logs
- Expose a JS method to force refresh the status of all supported wallets

= 1.3.0 =
- fixed compatibility issue with some plugins Psr\Log\LoggerInterface
- Added Lace Wallet support

= 1.2.1 =
- Hot fix for 1.2.0 deploy

= 1.2.0 =
- An updated framework with prefixed dependencies
- Persist notice review dismissal; also increased timeout
- Customizable sanitization messages and made translatable
- Added "the_content" function to the default page templates

= 1.1.0 =
Update for new testnet; preview and preprod
Hint as a translation-ready plugin
Add info notice for a review

= 1.0.0 =
First stable release (exact same version as 0.40.1)


== Upgrade Notice ==

Please ensure that you back up your website before upgrading or modifying any of the code.

= 2.1.0 =
Blockfrost is no longer supported: Demeter is the Chain Provider. Add a Demeter API Key for each Network you use. The upgrade removes saved Blockfrost Project IDs.

= 2.0.0 =
Requires PHP 8.2 or higher; update PHP first. Choose Blockfrost or Demeter as the Chain Provider, and add a Demeter API Key for each Network you use. Blockfrost closes Preview on December 15, 2026, Preprod on December 30, 2026 and Mainnet on January 31, 2027.

= 1.36.5 =
Blockfrost is shutting down. NFT images move to a new IPFS gateway, and an admin notice shows the shutdown dates and what CardanoPress 2.0 needs.
