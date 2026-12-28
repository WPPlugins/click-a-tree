=== Click A Tree ===
Contributors: melsen
Tags: tree planting, carbon offset, sustainability, climate, checkout
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let customers add a real tree to their order at checkout. You keep the margin, Click A Tree plants the tree.

== Description ==

Click A Tree adds a simple "plant a tree" upsell to your WooCommerce shop. Customers can add one or more
real trees to their cart or checkout. The customer pays for the tree, you keep a margin, and Click A Tree
plants the tree and takes care of the certificate.

The plugin is deliberately thin. It handles the storefront and admin side inside your shop; the actual
planting, accounting and certificates run on the Click A Tree service (this is a Software-as-a-Service
model, see "External services" below). A free Click A Tree account and an API key connect the two.

= What the plugin does in your shop =

* Adds a hidden, virtual "tree" product (price configurable, default 5.00). One item = one tree.
* Shows an "add a tree" widget in both the classic and the block based cart and checkout.
* Reports paid orders that contain trees to Click A Tree so the trees get planted (HMAC signed request).
* Shows an impact dashboard in the WordPress admin: trees planted, CO2 and your margin.
* An onboarding page under WooCommerce to store your API key and set the tree price.

= What works without a Click A Tree account =

You can install the plugin and set the tree price. Trees are offered to your customers only while the
connection to Click A Tree works, so nobody pays for a tree that cannot be planted. No data is ever sent
anywhere until you enter an API key.

= Source code and build =

The block based cart and checkout widget is compiled into the "build" folder. The full human readable
source is shipped with the plugin in the "src" folder, together with the build configuration
("webpack.config.js" and "package.json"). The compiled files are generated with @wordpress/scripts. To
rebuild them from source, run "npm install" and then "npm run build" in the plugin folder. No code is
minified or obfuscated beyond this standard build step.

== External services ==

This plugin connects to the Click A Tree API at https://api.clickatree.com, a service operated by
Click A Tree. The connection is used for three things: to report purchased trees so they can be planted,
to show your shop's impact statistics in the admin, and to check that the connection works.

What data is sent, and when:

1. When an order that contains trees reaches a paid status (WooCommerce status "processing" or "completed"),
   the plugin sends: your shop URL, a one way hash of the order ID, the number of trees, the tree amount and
   the order currency. This is what tells Click A Tree to plant the trees for that order.
2. When you open the "Click A Tree Impact" page in the WordPress admin, the plugin sends your shop URL to
   retrieve your aggregated impact statistics (trees, CO2, margin).
3. To check the connection, the plugin sends the same request (your shop URL) when you save a new API key,
   when you click "Check connection now", when you open the settings page and the last check is older than an
   hour, and once an hour while a key is stored.

No personal data of your customers is transmitted. An order is identified only by a one way hash, never by
customer name, address or email. Nothing is sent until you enter your Click A Tree API key on the settings
page; entering the key and using the feature is what enables the data transfer.

This service is provided by Click A Tree. By using it you agree to their terms and privacy policy:

* Terms and conditions: https://clickatree.com/agb/
* Privacy policy: https://clickatree.com/datenschutz/

== Installation ==

1. Install and activate the plugin. WooCommerce must be installed and active.
2. Go to WooCommerce > Click A Tree.
3. Enter your Click A Tree API key and, if you want, change the price per tree.
4. The plugin checks a new key as soon as you save it. Once it says "Connected", the "add a tree" widget appears
   in your cart and checkout, and paid orders with trees are reported to Click A Tree automatically.

You can follow your results any time under WooCommerce > Click A Tree Impact.

== Frequently Asked Questions ==

= Do I need a Click A Tree account? =

Yes. The planting, the certificates and the impact statistics run on the Click A Tree service, which needs a
free account and an API key. Without a working key, no trees are offered in your shop.

= Who pays for the tree? =

The customer. They add the tree to their order and pay for it in your normal checkout. You keep a margin and
Click A Tree sends you a monthly invoice for the trees.

= Why does the widget not appear in my cart? =

Trees are only offered while the connection to Click A Tree works. Open WooCommerce > Click A Tree: the page
shows the connection status and the reason if something is wrong.

= Is any customer data sent to Click A Tree? =

No personal customer data. An order is identified only by a one way hash. See the "External services"
section for the exact list of what is sent and when.

= Does it work with the new cart and checkout blocks? =

Yes. The widget works with both the classic (shortcode) and the block based cart and checkout.

= In which languages is the plugin available? =

English and German. The plugin follows your WordPress language setting, so it switches automatically
when you change the site language under Settings, General, or your own language in your user profile.
Nothing needs to be configured in the plugin itself.

== Changelog ==

= 0.2.0 =
* Trees are only offered while the connection to Click A Tree works. A new API key is checked when you save it, once an hour and on request, and the settings page shows the result.
* A tree that is already in a cart is removed with a notice if the connection fails.
* When the plugin is deactivated, the tree product is set to draft, so trees cannot be bought without being reported.
* Removed the prepaid balance from the impact page. Click A Tree sends a monthly invoice.
* The cart and checkout block widget no longer bundles its own copy of a React helper file.
* The shop is always identified by its stored site address, independent of language plugins.

= 0.1.3 =
* Fixed: the German singular forms were missing, so a cart with exactly one tree still showed the English sentence.

= 0.1.2 =
* The plugin now speaks English by default and ships a German translation. WordPress picks the language from your site or user setting, so you can switch between them in the normal WordPress settings.
* Fixed: the cart and checkout block widget did not load translations at all, so it always stayed in the source language.

= 0.1.1 =
* Include the readable block source (src) and the build configuration in the plugin, and document the build in the readme.
* Removed the duplicate Plugin URI header.

= 0.1.0 =
* Initial release.
* Hidden, virtual tree product with a configurable price (one item = one tree).
* "Add a tree" widget for the classic and the block based cart and checkout.
* Reports paid orders containing trees to the Click A Tree service with an HMAC signed request.
* Impact dashboard in the WordPress admin (trees, CO2, margin, prepaid balance).
* Onboarding settings page (API key and tree price) under the WooCommerce menu.

== Upgrade Notice ==

= 0.2.0 =
Trees are only offered once your API key has been checked successfully.

= 0.1.0 =
Initial release.
