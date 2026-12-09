<?php

/**
 * Copyright (c) 2025 Bruno Meilick
 * All rights reserved.
 *
 * This file is part of Kirby Kart and is proprietary software.
 * Unauthorized copying, modification, or distribution is prohibited.
 */

namespace Bnomei\Kart\Provider;

use Bnomei\Kart\CartLine;
use Bnomei\Kart\ContentPageEnum;
use Bnomei\Kart\Models\OrderPage;
use Bnomei\Kart\Models\OrdersPage;
use Bnomei\Kart\Models\ProductPage;
use Bnomei\Kart\ProductSyncException;
use Bnomei\Kart\Provider;
use Bnomei\Kart\ProviderEnum;
use Bnomei\Kart\Router;
use Bnomei\Kart\VirtualPage;
use Bnomei\Kart\WebhookResult;
use Closure;
use Exception;
use Kirby\Cms\Page;
use Kirby\Cms\Response;
use Kirby\Http\Remote;
use Kirby\Toolkit\A;

class Stripe extends Provider
{
    protected string $name = ProviderEnum::STRIPE->value;

    public function checkout(): string
    {
        $options = $this->option('checkout_options', false);
        if ($options instanceof Closure) {
            $options = $options($this->kart);
        }

        $lineItem = $this->option('checkout_line', false);
        if ($lineItem instanceof Closure === false) {
            $lineItem = fn ($kart, $item) => [];
        }

        $contact = $this->checkoutContact();
        $shippingRate = $this->checkoutShippingRate();
        $shippingMethod = $this->checkoutShippingMethod();

        $lines = A::get($options, 'line_items', []);
        unset($options['line_items']);

        $shippingOptions = null;
        if (! array_key_exists('shipping_options', $options) && $shippingRate !== null) {
            $shippingOptions = [[
                'shipping_rate_data' => [
                    'display_name' => $shippingMethod ?: 'Shipping',
                    'type' => 'fixed_amount',
                    'fixed_amount' => [
                        'amount' => (int) round($shippingRate * 100),
                        'currency' => strtolower($this->kart->currency()),
                    ],
                ],
            ]];
        }

        $data = array_filter(array_merge([
            'mode' => 'payment', // NOTE: if price is a recurring price this must be a `subscription`
            'payment_method_types' => ['card'],
            'currency' => strtolower($this->kart->currency()),
            'customer_email' => $contact['email'] ?? $this->kirby->user()?->email(),
            'success_url' => url(Router::PROVIDER_SUCCESS).'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => url(Router::PROVIDER_CANCEL),
            'invoice_creation' => ['enabled' => 'true'],
            'shipping_options' => $shippingOptions,
            'line_items' => array_merge($lines, $this->kart->cart()->lines()->values(fn (CartLine $l) => array_merge([
                'price' => $l->variant() ?
                        $l->product()?->priceIdForVariant($l->variant()) :
                        A::get($l->product()?->raw()->yaml(), 'default_price.id'), // @phpstan-ignore-line
                'quantity' => $l->quantity(),
            ], $lineItem($this->kart, $l)))),
        ], $options));
        $managed = filter_var($data['managed_payments[enabled]'] ?? A::get($data, 'managed_payments.enabled'), FILTER_VALIDATE_BOOLEAN);
        if ($managed) {
            $data = $this->managedCheckoutData($data, $shippingRate);
        } elseif ($this->supportsWebhooks() && $this->kart->option('orders.enabled') && ($data['mode'] ?? null) === 'payment'
            && filter_var(A::get($data, 'invoice_creation.enabled'), FILTER_VALIDATE_BOOLEAN)) {
            $metadata = A::get($data, 'invoice_creation.invoice_data.metadata');
            $metadata = is_array($metadata) ? $metadata : [];
            if (count($metadata) < 50 || array_key_exists('kart_invoice_ref', $metadata)) {
                $metadata['kart_invoice_ref'] = $this->invoiceScope().bin2hex(random_bytes(16));
                $data['invoice_creation']['invoice_data']['metadata'] = $metadata;
            }
        }

        // https://docs.stripe.com/api/checkout/sessions/create?lang=curl
        $remote = $this->checkoutRequest('POST', 'checkout/sessions', $data);

        $json = in_array($remote->code(), [200, 201]) ? $remote->json() : null;

        if (! is_array($json)) {
            throw new Exception('Checkout failed', $remote->code() ?? 0);
        }

        if ($managed) {
            $id = $json['id'] ?? null;
            if (! is_string($id) || $id === '' || ! is_string($json['url'] ?? null) || $json['url'] === '') {
                throw new Exception('Stripe did not return a Managed Payments Checkout Session');
            }
            $this->kirby->session()->set('bnomei.kart.'.$this->name.'.managed_cart', $this->kart->cart()->hash());
        } else {
            $this->kirby->session()->remove('bnomei.kart.'.$this->name.'.managed_cart');
        }
        $this->kirby->session()->set('bnomei.kart.'.$this->name.'.session_id', A::get($json, 'id'));

        return parent::checkout() && in_array($remote->code(), [200, 201], true) ?
            A::get($json, 'url') : '/';
    }

    private function managedCheckoutData(array $data, ?float $shippingRate): array
    {
        if (! $this->supportsWebhooks() || ! $this->kart->option('orders.enabled')
            || ! $this->kart->page(ContentPageEnum::ORDERS) instanceof OrdersPage) {
            throw new Exception('Stripe Managed Payments requires Kart orders and a Stripe webhook signing secret');
        }
        if (($data['mode'] ?? null) !== 'payment' || ($shippingRate ?? 0) > 0 || ! empty($data['shipping_options'])) {
            throw new Exception('Stripe Managed Payments supports one-time digital orders without shipping');
        }
        $lines = $data['line_items'] ?? [];
        if ($lines === [] || count($lines) > 100) {
            throw new Exception('Stripe Managed Payments requires between 1 and 100 catalog line items');
        }
        foreach ($lines as $line) {
            if (! str_starts_with(strval(A::get($line, 'price')), 'price_') || isset($line['price_data'])) {
                throw new Exception('Stripe Managed Payments requires existing Stripe catalog prices');
            }
        }

        $unsupported = [
            'adaptive_pricing', 'automatic_tax', 'tax_id_collection', 'payment_method_configuration',
            'payment_method_types', 'excluded_payment_method_types', 'shipping_address_collection',
            'shipping_options', 'invoice_creation', 'managed_payments', 'subscription_data',
            'mode', 'ui_mode', 'success_url', 'metadata[kart_managed_checkout]',
        ];
        foreach ([
            'customer_update' => ['name', 'address', 'shipping'],
            'payment_intent_data' => ['shipping', 'application_fee_amount', 'on_behalf_of', 'transfer_data',
                'transfer_group', 'statement_descriptor', 'statement_descriptor_suffix', 'receipt_email', 'capture_method'],
        ] as $group => $keys) {
            if (is_array($data[$group] ?? null)) {
                $data[$group] = array_diff_key($data[$group], array_flip($keys));
            }
            foreach ($keys as $key) {
                $unsupported[] = $group.'['.$key.']';
            }
        }
        foreach (array_keys($data) as $key) {
            foreach ($unsupported as $parameter) {
                if ($key === $parameter || str_starts_with((string) $key, $parameter.'[')) {
                    unset($data[$key]);
                    break;
                }
            }
        }

        $data['metadata']['kart_managed_checkout'] = $this->invoiceScope();
        $data['currency'] = strtolower($this->kart->currency());

        return $data + [
            'mode' => 'payment',
            'success_url' => url(Router::PROVIDER_SUCCESS).'?session_id={CHECKOUT_SESSION_ID}',
            'managed_payments' => ['enabled' => 'true'],
        ];
    }

    public function managedCheckoutReturn(): ?Response
    {
        $session = $this->kirby->session();
        $cartHash = $session->get('bnomei.kart.'.$this->name.'.managed_cart');
        $id = get('session_id');
        if (! is_string($cartHash) || ! is_string($id) || $id !== $session->get('bnomei.kart.'.$this->name.'.session_id')) {
            return null;
        }

        $order = $this->managedOrder($this->kart->page(ContentPageEnum::ORDERS), $id);
        if (! $order?->content()->get('stripeManagedFulfilled')->toBool()) {
            return new Response('Your payment is still being confirmed. Refresh this page to check again.', 'text/plain', 202, ['Cache-Control' => 'no-store']);
        }

        $session->remove('bnomei.kart.'.$this->name.'.managed_cart');
        $session->remove('bnomei.kart.'.$this->name.'.session_id');
        $cart = $this->kart->cart();
        $url = $order->urlWithSignature();

        return Response::redirect($cart->hash() === $cartHash ? $cart->checkoutReturn($url) : $url);
    }

    public function completed(array $data = []): array
    {
        // get session from current session id param
        $sessionId = get('session_id');
        if (! $sessionId || ! is_string($sessionId) || $sessionId !== $this->kirby->session()->get('bnomei.kart.'.$this->name.'.session_id')
            || $this->kirby->session()->get('bnomei.kart.'.$this->name.'.managed_cart') !== null) {
            return [];
        }

        $remote = $this->checkoutRequest('GET', 'checkout/sessions/'.$sessionId, [
            'expand' => [
                'customer',
                'payment_intent.latest_charge',
                'payment_intent.payment_method',
            ],
        ]);

        $json = $remote->code() === 200 ? $remote->json() : null;
        if (! is_array($json)) {
            return [];
        }

        $paymentIntentStatus = A::get($json, 'payment_intent.status');
        $paymentMethod = A::get($json, 'payment_intent.latest_charge.payment_method_details.card.wallet.type') ??
            A::get($json, 'payment_intent.latest_charge.payment_method_details.type') ??
            A::get($json, 'payment_intent.payment_method.type');
        $invoiceId = A::get($json, 'invoice');
        $invoiceFields = [];
        if (is_string($invoiceId) && $invoiceId !== '') {
            try {
                $remote = $this->checkoutRequest('GET', 'invoices/'.$invoiceId);
                $invoice = $remote->code() === 200 ? $remote->json() : null;
                if (is_array($invoice)) {
                    $invoiceFields = $this->invoiceFields($invoice);
                }
            } catch (Exception) {
                // Invoice metadata is optional; a failed lookup must not block checkout.
            }
        }
        $data = array_merge($data, array_filter([
            // 'session_id' => $sessionId,
            'email' => A::get($json, 'customer_email'),
            'customer' => [
                'id' => A::get($json, 'customer.id'),
                'email' => A::get($json, 'customer.email'),
                'name' => A::get($json, 'customer.name'),
            ],
            'paidDate' => date('Y-m-d H:i:s', A::get($json, 'created', time())),
            'paymentMethod' => $paymentMethod,
            'paymentComplete' => A::get($json, 'payment_status') === 'paid' || $paymentIntentStatus === 'succeeded',
            'paymentAuthorized' => $paymentIntentStatus === 'requires_capture',
            'stripeInvoiceReference' => A::get($json, 'invoice_creation.invoice_data.metadata.kart_invoice_ref'),
            'paymentId' => A::get($json, 'payment_intent.id', A::get($json, 'id')),
        ]) + $invoiceFields);

        $remote = $this->checkoutRequest('GET', 'checkout/sessions/'.$sessionId.'/line_items', [
            'limit' => 100, // is max without pagination. $this->kart->cart()->lines()->count(),
        ]);

        $json = $remote->code() === 200 ? $remote->json() : null;
        if (! is_array($json)) {
            return [];
        }

        $data = $this->mapLineItems($data, $json);
        if ($data === []) {
            return [];
        }

        $this->kirby->session()->remove('bnomei.kart.'.$this->name.'.session_id');

        return parent::completed($data);
    }

    private function mapLineItems(array $data, array $json, int $divisor = 100): array
    {
        $uuid = kart()->option('products.product.uuid');
        if ($uuid instanceof Closure === false) {
            return [];
        }

        /** @var Closure $likey */
        $likey = kart()->option('licenses.license.uuid');

        // https://docs.stripe.com/api/checkout/sessions/line_items
        foreach (A::get($json, 'data') as $line) {
            $data['items'][] = [
                'key' => ['page://'.$uuid(null, ['id' => A::get($line, 'price.product')])],  // pages field expect an array
                'variant' => A::get($line, 'price.metadata.variant', ''),
                'quantity' => A::get($line, 'quantity'),
                'price' => round(A::get($line, 'price.unit_amount', 0) / $divisor, $divisor === 1000 ? 3 : 2),
                // these values include the multiplication with quantity
                'total' => round(A::get($line, 'amount_total', 0) / $divisor, $divisor === 1000 ? 3 : 2),
                'subtotal' => round(A::get($line, 'amount_subtotal', 0) / $divisor, $divisor === 1000 ? 3 : 2),
                'tax' => round(A::get($line, 'amount_tax', 0) / $divisor, $divisor === 1000 ? 3 : 2),
                'discount' => round(A::get($line, 'amount_discount', 0) / $divisor, $divisor === 1000 ? 3 : 2),
                'licensekey' => $likey($data + $json + ['line' => $line]),
            ];
        }

        return $data;
    }

    protected function checkoutRequest(string $method, string $path, array $data = []): Remote
    {
        $url = 'https://api.stripe.com/v1/'.$path;
        $options = [
            'headers' => [
                'Content-Type' => $method === 'POST' ? 'application/x-www-form-urlencoded' : 'application/json',
                'Authorization' => 'Bearer '.strval($this->option('secret_key')),
            ],
            'data' => $data,
        ];
        $version = trim(strval($this->option('checkout_api_version')));
        if (str_starts_with($path, 'checkout/sessions') && $version !== '') {
            $options['headers']['Stripe-Version'] = $version;
        }

        return $method === 'POST' ? Remote::post($url, $options) : Remote::get($url, $options);
    }

    private function invoiceScope(): string
    {
        return hash('sha256', rtrim(strval($this->kirby->url('index')), '/')).'.';
    }

    /** @return array<string, string> */
    private function invoiceFields(array $invoice): array
    {
        $fields = [];
        if (is_string($number = $invoice['number'] ?? null) && $number !== '') {
            $fields['stripeInvoiceNumber'] = $number;
        }
        foreach (['hosted_invoice_url', 'invoice_pdf'] as $key) {
            $url = $invoice[$key] ?? null;
            if (is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL)) {
                $fields['invoiceurl'] = $url;
                break;
            }
        }

        return $fields;
    }

    public function supportsWebhooks(): bool
    {
        return trim(strval($this->option('webhook_secret'))) !== '';
    }

    public function handleWebhook(array $payload, array $headers = []): WebhookResult
    {
        if (! $this->verifyWebhookSignature(
            strval($headers['@raw_body'] ?? ''),
            strval($headers['stripe-signature'] ?? ''),
        )) {
            return WebhookResult::invalid('invalid Stripe signature');
        }

        if (in_array($payload['type'] ?? null, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return $this->fulfillManagedCheckout($payload);
        }

        $invoice = A::get($payload, 'data.object');
        if (($payload['type'] ?? null) !== 'invoice.paid' || ! is_array($invoice)
            || ($invoice['object'] ?? null) !== 'invoice' || ($invoice['status'] ?? null) !== 'paid'
            || ! $this->kart->option('orders.enabled')) {
            return WebhookResult::ignored('not a paid Stripe invoice for Kart');
        }

        $reference = A::get($invoice, 'metadata.kart_invoice_ref');
        if (! is_string($reference) || ! preg_match('/^[a-f0-9]{64}\.[a-f0-9]{32}$/D', $reference)) {
            return WebhookResult::ignored('not a Kart invoice reference');
        }

        $fields = $this->invoiceFields($invoice);
        if ($fields === []) {
            return WebhookResult::ignored('no Stripe invoice details to sync');
        }

        $order = $this->kart->page(ContentPageEnum::ORDERS)?->children()->findBy('stripeInvoiceReference', $reference);
        if (! $order instanceof OrderPage && ! str_starts_with($reference, $this->invoiceScope())) {
            return WebhookResult::ignored('not a Stripe invoice for this shop');
        }
        if (! $order instanceof OrderPage || $order->invnumber()->isEmpty()) {
            return WebhookResult::retry('waiting for the Stripe checkout return to create the order');
        }

        $changes = array_filter($fields, fn (string $value, string $field) => $order->content()->get($field)->value() !== $value, ARRAY_FILTER_USE_BOTH);
        if ($changes !== []) {
            // Merge just the invoice fields without running order update hooks.
            $this->kirby->impersonate('kirby', fn () => $order->save($changes));
            $this->kirby->cache('pages')->flush();
        }

        // No order data: the shared webhook route must not run checkout completion.
        return WebhookResult::ok();
    }

    private function managedOrder(?Page $orders, string $sessionId): ?OrderPage
    {
        // The parent can have cached its children before the webhook acquired the lock.
        $order = $orders?->clone()->children()->findBy('stripeManagedSessionId', $sessionId);

        return $order instanceof OrderPage ? $order : null;
    }

    private function fulfillManagedCheckout(array $payload): WebhookResult
    {
        $id = A::get($payload, 'data.object.id');
        $reference = $this->invoiceScope();
        if (! is_string($id) || ! preg_match('/^cs_(?:test|live)_[a-zA-Z0-9_]+$/D', $id)
            || A::get($payload, 'data.object.metadata.kart_managed_checkout') !== $reference || isset($payload['account'])) {
            return WebhookResult::ignored('not a Managed Payments checkout for this shop');
        }

        $orders = $this->kart->page(ContentPageEnum::ORDERS);
        if (! $orders instanceof OrdersPage || ! $this->kart->option('orders.enabled')) {
            return WebhookResult::retry('Managed Payments requires Kart orders');
        }

        // Lock on the order volume, not the webhook cache; concurrent events can have different IDs.
        $lock = @fopen($orders->root().'/.stripe-managed.lock', 'c');
        if ($lock === false) {
            return WebhookResult::retry('Managed Payments order lock unavailable');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return WebhookResult::retry('Managed Payments fulfillment in progress');
            }
            if ($order = $this->managedOrder($orders, $id)) {
                return $this->finishManagedOrder($order);
            }

            $remote = $this->checkoutRequest('GET', 'checkout/sessions/'.$id);
            $session = $remote->code() === 200 ? $remote->json() : null;
            if (! is_array($session)) {
                return WebhookResult::retry('could not retrieve the Stripe Checkout Session');
            }
            if (($session['id'] ?? null) !== $id || ($session['mode'] ?? null) !== 'payment'
                || ($session['livemode'] ?? null) !== ($payload['livemode'] ?? null)
                || A::get($session, 'managed_payments.enabled') !== true
                || A::get($session, 'metadata.kart_managed_checkout') !== $reference) {
                return WebhookResult::ignored('not a matching Managed Payments checkout');
            }
            if (($session['payment_status'] ?? null) !== 'paid') {
                if (($payload['type'] ?? null) === 'checkout.session.async_payment_succeeded'
                    || A::get($payload, 'data.object.payment_status') === 'paid') {
                    return WebhookResult::retry('Stripe Checkout Session is not yet marked paid');
                }

                return WebhookResult::ignored('payment not completed');
            }

            $remote = $this->checkoutRequest('GET', 'checkout/sessions/'.$id.'/line_items', ['limit' => 100]);
            $lines = $remote->code() === 200 ? $remote->json() : null;
            $currency = strtolower($this->kart->currency());
            if (! is_array($lines) || empty($lines['data']) || ! empty($lines['has_more']) || ($session['currency'] ?? null) !== $currency) {
                return WebhookResult::retry('could not reconcile Managed Payments order lines and shop currency');
            }
            foreach ($lines['data'] as $line) {
                if (A::get($line, 'currency') !== $currency || ! is_string(A::get($line, 'price.product'))) {
                    return WebhookResult::retry('Managed Payments order lines must use catalog products and the shop currency');
                }
            }
            $divisor = match ($currency) {
                'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' => 1,
                'bhd', 'jod', 'kwd', 'omr', 'tnd' => 1000,
                default => 100,
            };
            $email = A::get($session, 'customer_details.email') ?? ($session['customer_email'] ?? null);
            $data = $this->mapLineItems([
                'email' => $email,
                'customer' => [
                    'id' => $session['customer'] ?? null,
                    'email' => $email,
                    'name' => A::get($session, 'customer_details.name'),
                ],
                'paidDate' => date('Y-m-d H:i:s', (int) ($payload['created'] ?? time())),
                'paymentComplete' => true,
                'paymentId' => $session['payment_intent'] ?? $id,
                'stripeManagedSessionId' => $id,
                'invoiceurl' => 'https://app.link.com',
            ], $lines, $divisor);
            foreach ($data['items'] ?? [] as $item) {
                $product = $this->kirby->page($item['key'][0]);
                if (! $product instanceof ProductPage || ($item['variant'] !== '' && ! $product->hasVariant($item['variant']))) {
                    return WebhookResult::retry('sync the Stripe products and variants before retrying fulfillment');
                }
            }

            $data = $this->completeWithCheckout($data, []);
            if (empty($data['items']) || ! filter_var($data['paymentComplete'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return WebhookResult::retry('Kart completion hook did not accept the paid Stripe order');
            }
            $data['stripeManagedSessionId'] = $id;
            $customer = $this->kart->createOrUpdateCustomer($data);
            $order = $orders->createOrder($data, $customer);
            if (! $order instanceof OrderPage) {
                return WebhookResult::retry('could not create Managed Payments order');
            }
            // Stock is applied on creation only, never during a fulfillment retry.
            $this->kart->cart()->updateOrderStock($data);

            return $this->finishManagedOrder($order);
        } finally {
            fclose($lock);
        }
    }

    private function finishManagedOrder(OrderPage $order): WebhookResult
    {
        if ($order->content()->get('stripeManagedFulfilled')->toBool()) {
            return WebhookResult::ok();
        }

        try {
            if ($order->files()->filterBy('extension', 'zip')->isEmpty()) {
                $order->createZipWithFiles(throwOnFailure: true);
            }
            $this->kart->cart()->notifyOrderCompleted(['paymentComplete' => true], $order->customer()->toUser(), $order);
            $this->kirby->impersonate('kirby', fn () => $order->save(['stripeManagedFulfilled' => true]));
        } catch (\Throwable) {
            return WebhookResult::retry('Managed Payments order fulfillment did not finish');
        }

        return WebhookResult::ok();
    }

    private function verifyWebhookSignature(string $raw, string $header): bool
    {
        $secret = trim(strval($this->option('webhook_secret')));
        if ($secret === '' || $raw === '') {
            return false;
        }

        $timestamp = '';
        $signatures = [];
        foreach (explode(',', $header) as $entry) {
            [$key, $value] = explode('=', trim($entry), 2) + [1 => ''];
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$raw, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public function fetchProducts(): array
    {
        $this->requireProductSyncOptions('secret_key');
        $products = [];
        $cursor = null;

        while (true) {
            $previousCursor = $cursor;
            // https://docs.stripe.com/api/products/list?lang=curl
            $json = $this->catalogPage('products', array_filter([
                'active' => 'true',
                'limit' => 100,
                'starting_after' => $cursor,
                'expand' => ['data.default_price'],
            ]));

            foreach ($json['data'] as $product) {
                $cursor = $product['id'] ?? null;
                if (! is_string($cursor) || $cursor === '') {
                    throw new ProductSyncException('Stripe returned a product without an ID. Try syncing again.');
                }
                $products[$cursor] = $product;

                // https://docs.stripe.com/api/prices/list?lang=curl
                $productPrices = $this->catalogPage('prices', [
                    'product' => $cursor,
                    // 'type' => 'one_time', // otherwise checkout needs to switch to subscription
                    'active' => 'true',
                    'limit' => 100,
                    'currency' => strtolower($this->kart->currency()),
                ]);
                $products[$cursor]['prices'] = $productPrices['data'];
            }

            if (! A::get($json, 'has_more')) {
                break;
            }
            if ($cursor === null || $cursor === $previousCursor) {
                throw new ProductSyncException('Stripe returned an incomplete products page. Try syncing again.');
            }
        }

        return array_map(fn (array $data) =>
            // NOTE: changes here require a cache flush to take effect
            (new VirtualPage(
                $data,
                [
                    // MAP: kirby <=> stripe
                    'id' => 'id', // id, uuid and slug will be hashed in ProductPage::create based on this `id`
                    'title' => 'name',
                    'content' => [
                        'created' => fn ($i) => date('Y-m-d H:i:s', $i['created']),
                        'description' => 'description',
                        'price' => fn ($i) => A::get($i, 'default_price.unit_amount', 0) / 100.0,
                        'tags' => fn ($i) => A::get($i, 'metadata.tags', A::get($i, 'metadata.tag', '')),
                        'categories' => fn ($i) => A::get($i, 'metadata.categories', A::get($i, 'metadata.category', '')),
                        'gallery' => fn ($i) => $this->findImagesFromUrls(
                            A::get($i, 'images', A::get($i, 'metadata.gallery', []))
                        ),
                        'downloads' => fn ($i) => $this->findFilesFromUrls(
                            A::get($i, 'metadata.downloads', [])
                        ),
                        'featured' => fn ($i) => boolval(filter_var(A::get($i, 'metadata.featured'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false),
                        'variants' => function ($i) {
                            $variants = [];
                            foreach (A::get($i, 'prices', []) as $price) {
                                $v = A::get($price, 'metadata.variant', '');
                                if (! $v || empty(trim($v))) {
                                    continue;
                                }

                                $variants[] = [
                                    'price_id' => $price['id'],
                                    'variant' => A::get($price, 'metadata.variant', ''),
                                    'price' => round(A::get($price, 'unit_amount', 0) / 100.0, 2),
                                    'image' => explode(',', A::get($price, 'metadata.image', '')),
                                ];
                            }

                            return empty($variants) ? null : $variants;
                        },
                    ],
                ],
                $this->kart->page(ContentPageEnum::PRODUCTS))
        )->mixinProduct($data)->toArray(), $products);
    }

    private function catalogPage(string $resource, array $data): array
    {
        return $this->productSyncJson(
            $resource,
            fn () => $this->sendProductSyncRequest('GET', 'https://api.stripe.com/v1/'.$resource, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer '.trim(strval($this->option('secret_key'))),
                ],
                'data' => $data,
            ]),
            'data',
        );
    }

    public function portal(?string $returnUrl = null): ?string
    {
        $customer = $this->userData('customerId');
        if (! $customer) {
            return null;
        }

        $remote = Remote::post('https://api.stripe.com/v1/billing_portal/sessions', [
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Bearer '.strval($this->option('secret_key')),
            ],
            'data' => array_filter([
                'customer' => $customer,
                'return_url' => $returnUrl,
            ]),
        ]);

        $json = $remote->code() === 200 ? $remote->json() : null;
        if (! is_array($json)) {
            return null;
        }

        return A::get($json, 'url');
    }
}
