# Kirby Kart

[![Kirby 6](https://flat.badgen.net/badge/Kirby/6?color=ECC748)](https://getkirby.com)
![PHP 8.3](https://flat.badgen.net/badge/PHP/8.3?color=4E5B93&icon=php&label)
![Release](https://flat.badgen.net/packagist/v/bnomei/kirby-kart?color=ae81ff&icon=github&label)
![Downloads](https://flat.badgen.net/packagist/dt/bnomei/kirby-kart?color=272822&icon=github&label)
![Unittests](https://github.com/bnomei/kirby-kart/actions/workflows/pest-tests.yml/badge.svg)
![PHPStan](https://github.com/bnomei/kirby-kart/actions/workflows/phpstan.yml/badge.svg)
[![Discord](https://flat.badgen.net/badge/discord/bnomei?color=7289da&icon=discord&label)](https://discordapp.com/users/bnomei)
[![Buy License](https://flat.badgen.net/badge/icon/Buy%20License?icon=lemonsqueezy&color=FFC233&label=$)](https://buy-kart.bnomei.com)

Streamlined E-Commerce Shopping Cart Solution

## Kirby 6 compatibility

Kart **6.x** supports Kirby 6 and requires PHP 8.3 or newer. Kirby 5 sites should stay on Kart 5.x.

Use a disposable checkout: `composer testBefore` replaces product, stock and order fixtures. Run `composer kirby`, `composer testBefore`, then `KIRBY_HOST=kart.test composer test` for the PHP suite.

In an Amp orb, run `composer testBefore && tests/panel-smoke.sh` for the Chromium check. It starts a loopback-only Panel, signs in with a temporary admin, checks catalog chips and gallery order, edits a price, verifies the stored price after reload, and opens Stocks and Orders. It removes its account and product and stops the server on exit. Run `composer testAfter` to remove the seeded catalog.

Existing `kart-magic-link` entries in `auth.methods` continue to enable frontend login/signup, in both list and map configurations. No configuration migration is required:

```php
'auth' => [
    'methods' => ['password', 'kart-magic-link'],
],
```

Alternatively, include `kart-magic-link` in `auth.challenges`. Either option enables the frontend endpoints; omitting it from both disables them. The method flag adds no Panel login option.

Kart's frontend routes send signed standalone login links, independent of Panel second-factor requirements. Registering the challenge in `auth.challenges` also makes it available to Kirby's native authentication flows, where it uses Kirby's email-code form and second-factor rules.

## Installation

- Composer: `composer require bnomei/kirby-kart:^6.3.1`
- ZIP: unpack the [v6.3.1 ZIP](https://github.com/bnomei/kirby-kart/archive/refs/tags/v6.3.1.zip) into `site/plugins/kirby-kart`.
- Git submodule: `git submodule add https://github.com/bnomei/kirby-kart.git site/plugins/kirby-kart`, then `git -C site/plugins/kirby-kart checkout v6.3.1`.

## Licensing

Kirby Kart is a commercial plugin that requires a license. You can install and test the plugin locally without a
license. However, production environments require a valid license. You
can [purchase a license here](https://buy-kart.bnomei.com).

## Quickstart

1. ⬇️ Install Kart using one of the methods above.
2. 🏎️ Access the `/kart`-route on your local setup to initialize Kart and start the demo.
3. 🪞 Copy the snippets and templates from the plugin into your project `site`-folder.
4. 🎨 Modify the copied snippets and templates to match your projects style and site structure.
5. 🔗 Link Kart to a Provider (like Stripe or Paypal) and fetch your products from them. Alternativly use Kirby to manage
   the products and the provider only for checkout.
6. 💅 Enhance your products within Kirby with additional text, images and downloadable files.
7. 🪪 Buy a license for Kirby Kart, register it in the config-file and go online with your shop.
8. 💰 The streamlined shopping cart, invoices and downloads will make your customers happy.
9. 📈 Track orders and remaining stock within Kirby.

## Documentation

You can find the full [documentation for Kirby Kart](https://kart.bnomei.com) on its dedicated website.

### Cart URL

The cart page defaults to `/cart`. To serve it at `/warenkorb`, add this to `site/config/config.php`:

```php
return [
    'bnomei.kart.cart.page' => 'warenkorb',
];
```

Use a single slug made of lowercase letters, digits and hyphens, without a leading slash. Kart uses an existing Kirby
page with that slug if present; otherwise it renders its built-in cart template. In your own templates, link to
`kart()->urls()->cart()` so the link follows the setting. The `/kart/…` checkout endpoints are unchanged.

### Date formatting

Before 6.3.1, Kirby's `intl` date handler could misread Kart's PHP date formats. **From 6.3.1, the defaults work
automatically with either handler.** You can keep your existing YAML, including the old `page.created.toDate("YmdHis")`
product numbering rule. Kirby can correct an old folder prefix when you list or save a listed product.

For custom Panel dates, set `bnomei.kart.dateformat` to a PHP pattern (`d.m.Y H:i`) or an ICU pattern with `intl`
(`dd.MM.yyyy HH:mm`). Blueprints using `toDate(site.kart.dateformat)` follow this setting. Editable date fields
still use Day.js for `display` and PHP for the stored `format`.

If you use `intl` and copied `site/templates/order.php` or `site/snippets/kart/order.pdf.php` before 6.3.1,
replace `$order->paidDate()->toDate('Y-m-d H:i')` with `\Bnomei\Kart\Kart::formatDate($order->paidDate())`
in those copies. [Cached PDFs](#order-pdf-cache) stay unchanged until you clear the cache.

### Order PDF cache

The `order.pdf` example requires `mpdf/mpdf`. It saves the first rendered PDF per order in Kirby's `bnomei.kart.order-pdfs`
file cache. Downloads reuse that file even after edits. The cache keeps one copy per order, with no revision history.
Flush just this cache with `kirby()->cache('bnomei.kart.order-pdfs')->flush()` to regenerate on the next download, or set
`bnomei.kart.cache.order-pdfs` to `false` to render every time.

If your site already has a copy of the template, bring the caching code into it. Keep the cache directory private and
keep the signed URL check.

If you use this template to issue invoices, retain the issued documents separately from this flushable cache.

## Provider feature matrix

| Provider      | Hosted Checkout | Order Flow          | Product sync | Hosted Portal | Invoice URL |
|---------------|-----------------|---------------------|--------------|---------------|-------------|
| chargebee     | ✅               | return URL          | ✅            | ✅             | ✅           |
| checkout      | ✅               | return URL          | -            | -             | -           |
| fastspring    | external        | -                   | ✅            | -             | -           |
| gumroad       | external        | webhook             | ✅            | -             | ✅           |
| invoice_ninja | ✅               | webhook             | ✅            | -             | ✅           |
| lemonsqueezy  | ✅               | return URL, webhook | ✅            | ✅             | ✅           |
| mollie        | ✅               | return URL          | -            | -             | -           |
| paddle        | JS snippet      | return URL          | ✅            | ✅             | ✅           |
| paypal        | ✅               | return URL          | ✅            | -             | -           |
| polar         | ✅               | return URL          | ✅            | -             | ✅           |
| shopify       | ✅               | webhook             | ✅            | -             | -           |
| snipcart      | JS snippet      | webhook             | ✅            | -             | -           |
| square        | ✅               | return URL          | -            | -             | ✅           |
| stripe        | ✅               | return URL; webhook for Managed Payments | ✅ | ✅ | ✅ |
| sumup         | JS snippet      | return URL          | -            | -             | -           |

### Stripe invoice sync

Kart reads the Stripe invoice number and link on the checkout return when available. To also sync invoices that arrive
later, create a **Your account → Snapshot** webhook destination in [Stripe Workbench](https://dashboard.stripe.com/webhooks)
for `invoice.paid` only. Use the shop's HTTPS `/kart/provider-webhook` URL and set the endpoint signing secret (`whsec_…`)
as `bnomei.kart.providers.stripe.webhook_secret` (or `STRIPE_WEBHOOK_SECRET` with the DotEnv plugin). Use the same canonical
shop URL for checkout and webhook delivery, and a separate destination and secret for your Stripe sandbox.

The webhook only updates invoices for existing Kart orders from newly tagged checkouts. It does not create orders or
change fulfillment. Automatic late sync needs one free Stripe invoice metadata slot for `kart_invoice_ref`. If Stripe sends
the invoice before the checkout return creates the order, Stripe can retry delivery.

### Stripe Managed Payments

Managed Payments is opt-in per Checkout Session and supports **one-time digital sales** in Kart. Enable it in your
Stripe account and use [eligible products and tax codes](https://docs.stripe.com/payments/managed-payments/eligibility).
Keep Kart orders enabled and use existing Stripe catalog prices in the shop currency. Set the account API version to
`2025-03-31.basil` or later, or set `bnomei.kart.providers.stripe.checkout_api_version` (also `STRIPE_API_VERSION` with
DotEnv) to override the version used for Checkout Session requests. This does not change the webhook destination's version.

```php
'bnomei.kart.providers.stripe.checkout_options' => [
    'managed_payments' => ['enabled' => true],
],
```

For a mixed catalog, use the `checkout_options` callback to opt in only when **every** item qualifies. Kart removes
[options Stripe controls](https://docs.stripe.com/payments/managed-payments/update-checkout#remove-unsupported-parameters-server-side)
from opted-in sessions. It does not fall back to standard Stripe when a managed request fails.

In Stripe Workbench, add `checkout.session.completed` and `checkout.session.async_payment_succeeded` to the **Your
account → Snapshot** destination for the canonical shop URL `/kart/provider-webhook`. Configure its signing secret as
described above. Keep `invoice.paid` if you also use ordinary Stripe invoice sync. The signed paid event creates the
Kart order even if the buyer closes Checkout. The browser return shows a pending response until the order exists.
Use one shared orders filesystem with working file locks for all webhook workers. Keep the endpoint connected when
turning the opt-in off so pending payments can still complete.

Link handles receipts, invoices and transaction support. Sync the Stripe catalog so Kart can resolve purchased items.
Kart retries delivery on the same order if fulfillment fails. Custom completion hooks can run again after a failure;
use the order's `stripeManagedSessionId` to deduplicate external actions. The webhook has no browser checkout form data.
Refunds and disputes do not automatically revoke Kart access. Test immediate and delayed payments in Stripe's sandbox
before accepting real payments.

### Provider product sync

For providers with product sync, configure their API credentials under `bnomei.kart.providers.<provider>` and grant read
access to the catalog. For example, Stripe needs `bnomei.kart.providers.stripe.secret_key` (or `STRIPE_SECRET_KEY` with the
DotEnv plugin) and access to both products and prices. If a refresh fails, the Panel shows an error without changing the
last cached catalog or its sync timestamp. If you copied the products blueprint into your site, replace the Sync Provider
button's `link` with `dialog: '{< site.kart.urls.sync_dialog() >}'`. The old link only opens Products; sync runs on dialog submission.

### Shopify product metafields

Shopify product metafields can be added to the product's raw provider data with an allowlist of `namespace.key` values:

```php
return [
    'bnomei.kart.providers.shopify.metafields' => [
        'custom.product_details',
    ],
];
```

The Shopify app needs the `read_products` and `read_metaobjects` access scopes. Scalar values and one level of referenced
metaobjects are available under `$product->raw()->yaml()['metafields']`; nested references are not resolved.

## Disclaimer

This plugin is provided "as is" with no guarantee. You can use it at your own risk and always test it before using it in
a production environment. If you find any issues,
please [create a new issue](https://github.com/bnomei/kirby-kart/issues/new).

## License

Kirby Kart License © 2025-PRESENT Bruno Meilick
