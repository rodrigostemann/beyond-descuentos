# Beyond Descuentos

Scheduled discount campaigns for WooCommerce. A campaign can cover the whole store, some categories or some products, and starts and ends at an exact date and time. It shows strikethrough prices, a discount badge and an optional top bar with a countdown. Prices are calculated on the fly, so the prices stored in your products are never rewritten. When a campaign is paused or ends, every price goes back to normal by itself.

"Descuentos" is Spanish for "discounts". The plugin keeps the name it has on the stores where it runs.

Built and maintained by Rodrigo Stemann at [Beyond Agency](https://www.beyondagency.cl), where it runs on client stores in production.

## Features

### Campaigns

A campaign starts and ends down to the minute, in the site's time zone. Its status is active, scheduled, paused or ended, and it can be paused or resumed with one click.

The discount is a percentage or a fixed amount per product, with optional rounding of the final price (to tens, hundreds, thousands, or ending in 990). Rounding never takes a price above the regular one.

The scope is the whole store, some categories (subcategories included) or some products and variations, minus any excluded categories or products. Products without a price are never touched, which is useful for items sold through a quote or a demo.

Campaigns don't stack. When several apply to the same product, the one that leaves the lowest price wins. For products that already have their own sale, each campaign decides whether to use the lowest price, respect the existing sale, or apply the campaign on top of it.

A campaign can also require a minimum cart amount or a minimum quantity per product ("buy 2 and get 20% off"). These conditional campaigns leave the catalog price alone, apply in the cart, and their badge explains the condition. Coupons can be blocked when the cart holds products from a campaign.

Before saving, the price preview lists every affected product and variation with its regular price, new price and actual discount.

### On the store

The badge goes next to the price or on the product image, in your own color and font. The top bar has its own colors, text variables and a live countdown, and pushes fixed headers down while it is visible. The cart and checkout show a "You saved" row.

Every order line records which campaign applied and how much the customer saved. Emails, the thank-you page, My Account and the admin order screen show the regular price, the discount and a "Subtotal before discount" row, with taxes taken into account.

The report shows orders, units, sales and savings given per campaign, from a single query. It is compatible with HPOS.

### Offers category

Products can join a chosen category (for example "Offers") while they have a running sale, whether it comes from their own sale dates or from a campaign, and leave it when the sale ends. They keep all their other categories. A preview shows what the sync will do before it runs.

### Starts and ends on time

At every start and end the plugin purges WooCommerce price caches and page caches (LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround). It also asks Product Feed Pro to regenerate its feeds, so Google Shopping and Meta show the right price. With LiteSpeed, the page cache lifetime never runs past the next campaign start or end.

The interface is in English, with a bundled Spanish (`es_ES`) translation that is also used on other Spanish locales (`es_CL`, `es_MX`, …).

## Requirements

- WordPress 6.0+
- WooCommerce 7.0+
- PHP 7.4+

## Installation

1. Download this repository as a ZIP, or clone it into `wp-content/plugins/beyond-descuentos`.
2. Activate Beyond Descuentos in *Plugins*.
3. Open *Marketing → Discount campaigns* (or *WooCommerce → Discount campaigns*) and create a campaign. Use *Price preview* to check the prices before saving.

Deactivating the plugin brings every price back to normal at once and purges caches. Deleting it removes its scheduled tasks and working data. Campaigns, settings and the discount marks on orders stay, so past orders keep their details and a reinstall brings the campaigns back.

## For developers

- Filter `beyond_descuentos_campaigns` (array of campaigns): add or change campaigns in memory.
- Action `beyond_descuentos_transition_done` (campaign id): fires after a campaign starts, ends, or is saved, paused or deleted.
- Campaigns are a private post type, `beyond_descuento`, with their configuration in one meta field. Order lines carry `_beyond_descuento` (campaign id) and `_beyond_descuento_ahorro` (line savings).

## Structure

```
beyond-descuentos.php            Plugin header and bootstrap
includes/
  class-plugin.php               Lifecycle: translations, activation, upgrades
  class-campaigns.php            Storage, status and badge text
  class-engine.php               Price calculation through WooCommerce filters, cart and coupons
  class-front.php                Badge, top bar, savings row, page cache lifetime
  class-transitions.php          Cache purge and feed regeneration at each start and end
  class-orders.php               Discount details on orders and emails
  class-credit.php               "Made by Beyond Agency" line and plugins-list link
  class-report.php               Results per campaign
  class-offers-category.php      Automatic offers category
  class-admin.php                Admin screen
languages/                       .pot template and the es_ES translation
uninstall.php                    Cleanup on deletion
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
