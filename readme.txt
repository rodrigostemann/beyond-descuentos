=== Beyond Descuentos ===
Contributors: rodrigostemann
Tags: woocommerce, discounts, sale, scheduled sale, countdown
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
WC requires at least: 7.0
Stable tag: 2.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scheduled discount campaigns for WooCommerce, with strikethrough prices, a badge, a countdown bar and a report per campaign. Stored prices are never rewritten.

== Description ==

Beyond Descuentos ("descuentos" is Spanish for "discounts") runs store-wide, category or product discounts that start and end at an exact date and time:

* Percentage or fixed amount, with optional rounding (tens, hundreds, thousands, ending in 990)
* Prices calculated on the fly: pausing or ending a campaign brings prices back instantly
* Exclusions, no stacking (the lowest price wins), products without a price never touched
* Three ways to treat products that already have their own sale
* Purchase conditions (minimum cart amount or quantity) applied in the cart
* Coupon blocking per campaign
* Discount badge, top bar with countdown and a "You saved" row in the cart
* Discount details on order lines, emails and the admin order screen
* Report per campaign: orders, units, sales and savings (HPOS compatible)
* Price preview before saving
* Automatic offers category that follows each product's running sale
* Cache purge and product feed regeneration at the exact start and end

Built by Rodrigo Stemann at Beyond Agency.

== Installation ==

1. Upload the plugin folder to /wp-content/plugins/ or install the ZIP from Plugins → Add New.
2. Activate the plugin.
3. Open Marketing → Discount campaigns and create a campaign.

== Frequently Asked Questions ==

= Does it change my product prices? =

No. The discounted price is calculated on every request through WooCommerce filters. Deactivating the plugin or pausing a campaign brings the regular prices back at once.

= What happens to past orders if I delete the plugin? =

Orders keep their discount marks, and campaigns and settings are kept too. Reinstalling the plugin brings everything back.

== Changelog ==

= 2.0.1 =
* "Made by Beyond Agency" line at the foot of the screen and a "Custom development" link in the plugins list.

= 2.0.0 =
* English base with a bundled Spanish (es_ES) translation, also used on other Spanish locales.
* New bootstrap class and upgrade routine. Cron hooks get English names and are migrated automatically, keeping the time and arguments of every scheduled start and end.
* Campaigns, settings and order marks keep their 1.x storage format, so existing campaigns, reports and orders keep working.
* Front-end elements carry English CSS classes next to the 1.x ones (bd-etiqueta, bd-barra...), so existing theme CSS keeps working. The top bar id is now bd-bar.
* Bar text variables {name}, {discount} and {end}, in the site language; the 1.x names still work.
* Reactivating the plugin schedules the start and end of every campaign again.
* Correct singular and plural forms in the admin.
* Hooks renamed: filter beyond_descuentos_campaigns and action beyond_descuentos_transition_done.

= 1.2.0 =
* Discount details on orders: regular price and discount per line, "Subtotal before discount" and one discount row per campaign in emails, the thank-you page, My Account and the admin order screen.

= 1.1.0 =
* Automatic offers category with a preview, checked on product saves, at each sale boundary, on campaign transitions and hourly.

= 1.0.0 =
* First release: scheduled campaigns, on-the-fly prices, rounding, own-sale handling, purchase conditions, coupon blocking, badge, top bar with countdown, savings row, report per campaign, price preview, cache purge and feed regeneration.
