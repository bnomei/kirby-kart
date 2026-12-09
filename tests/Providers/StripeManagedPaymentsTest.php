<?php

/**
 * Copyright (c) 2025 Bruno Meilick
 * All rights reserved.
 *
 * This file is part of Kirby Kart and is proprietary software.
 * Unauthorized copying, modification, or distribution is prohibited.
 */

use Bnomei\Kart\Provider\Stripe;
use Bnomei\Kart\WebhookResult;
use Kirby\Http\Remote;
use Kirby\Http\Request;

beforeEach(function (): void {
    foreach (['orders.enabled', 'customers.enabled', 'currency', 'products.product.uuid', 'orders.order.zip'] as $key) {
        $this->savedOptions[$key] = kart()->option($key);
    }
    kart()->setOption('orders.enabled', true);
    kart()->setOption('customers.enabled', false);
    kart()->setOption('currency', 'EUR');
    $productId = page('products')->children()->first()->uuid()->id();
    kart()->setOption('products.product.uuid', fn () => $productId);
    $this->originalCheckout = kirby()->session()->pull('bnomei.kart.checkout_form_data');

    $this->stripe = new class(kirby()) extends Stripe
    {
        public array $session = [];

        public array $sent = [];

        public bool $paid = false;

        public bool $linesAvailable = true;

        public string $secret = 'whsec_managed_fixture';

        public function option(string $key, bool $resolveCallables = true): mixed
        {
            return match ($key) {
                'webhook_secret' => $this->secret,
                'checkout_options' => [
                    'managed_payments[enabled]' => 'true',
                    'automatic_tax' => ['enabled' => true],
                    'customer_update[address]' => 'auto',
                    'payment_intent_data' => ['metadata' => ['merchant' => 'keep'], 'receipt_email' => 'receipt@example.test'],
                    'metadata' => ['merchant' => 'keep'],
                    'line_items' => [['price' => 'price_basic', 'quantity' => 2], ['price' => 'price_plus', 'quantity' => 1]],
                ],
                default => parent::option($key, $resolveCallables),
            };
        }

        protected function checkoutRequest(string $method, string $path, array $data = []): Remote
        {
            $this->sent[] = $data;
            $response = Remote::get('https://api.stripe.com/v1/'.$path, ['test' => true]);
            $response->info['http_code'] = 200;
            $body = match ($path) {
                'checkout/sessions' => $this->session = [
                    'id' => 'cs_test_managed_fixture',
                    'url' => 'https://checkout.stripe.com/fixture',
                    'mode' => 'payment',
                    'currency' => 'eur',
                    'livemode' => false,
                    'managed_payments' => ['enabled' => true],
                    'metadata' => $data['metadata'],
                    'customer_details' => ['email' => 'buyer@example.test', 'name' => 'Buyer'],
                    'payment_intent' => 'pi_managed_fixture',
                    'presentment_details' => ['presentment_currency' => 'usd', 'presentment_amount' => 4839],
                ],
                'checkout/sessions/cs_test_managed_fixture' => $this->session + [
                    'payment_status' => $this->paid ? 'paid' : 'unpaid',
                ],
                'checkout/sessions/cs_test_managed_fixture/line_items' => $this->linesAvailable ? ['data' => [
                    ['currency' => 'eur', 'price' => ['product' => 'prod_fixture', 'unit_amount' => 1250],
                        'quantity' => 2, 'amount_subtotal' => 2500, 'amount_tax' => 310, 'amount_discount' => 120, 'amount_total' => 2690],
                    ['currency' => 'eur', 'price' => ['product' => 'prod_fixture', 'unit_amount' => 1700],
                        'quantity' => 1, 'amount_subtotal' => 1700, 'amount_tax' => 190, 'amount_discount' => 210, 'amount_total' => 1680],
                ], 'has_more' => false] : [],
            };
            $response->content = json_encode($body, JSON_THROW_ON_ERROR);

            return $response;
        }
    };

    $request = new ReflectionProperty(kirby(), 'request');
    $this->originalRequest = $request->getValue(kirby());
    $request->setValue(kirby(), new Request(['query' => 'session_id=cs_test_managed_fixture']));
});

afterEach(function (): void {
    kirby()->impersonate('kirby', fn () => kart()->page('orders')->children()->findBy('stripeManagedSessionId', 'cs_test_managed_fixture')?->delete());
    foreach ($this->savedOptions as $key => $value) {
        kart()->setOption($key, $value);
    }
    (new ReflectionProperty(kirby(), 'request'))->setValue(kirby(), $this->originalRequest);
    foreach (['bnomei.kart.stripe.managed_cart', 'bnomei.kart.stripe.session_id', 'kart.redirect.success', 'kart.redirect.canceled'] as $key) {
        kirby()->session()->remove($key);
    }
    if ($this->originalCheckout !== null) {
        kirby()->session()->set('bnomei.kart.checkout_form_data', $this->originalCheckout);
    }
});

it('uses the managed Checkout flag and keeps compatible merchant options', function (): void {
    expect($this->stripe->checkout())->toBe('https://checkout.stripe.com/fixture');
    $data = $this->stripe->sent[0];
    expect($data)->not->toHaveKeys(['invoice_creation', 'payment_method_types', 'automatic_tax', 'customer_update[address]', 'managed_payments[enabled]'])
        ->and($data['managed_payments'])->toBe(['enabled' => 'true'])
        ->and($data['payment_intent_data'])->toBe(['metadata' => ['merchant' => 'keep']])
        ->and($data['metadata']['merchant'])->toBe('keep')
        ->and($this->stripe->managedCheckoutReturn()?->code())->toBe(202);
    $this->stripe->secret = '';
    expect(fn () => $this->stripe->checkout())->toThrow(Exception::class, 'webhook signing secret');
    expect($this->stripe->sent)->toHaveCount(1);
});

it('fulfills a paid managed session without the buyer and reconciles retries by session', function (): void {
    $this->stripe->checkout();
    $browser = kirby()->session()->pull('bnomei.kart.stripe.session_id');
    $orders = kart()->page('orders');
    $send = function (string $type, ?array $metadata = null, bool $valid = true): WebhookResult {
        $object = $this->stripe->session;
        $object['metadata'] = $metadata ?? $object['metadata'];
        $event = ['type' => $type, 'livemode' => false, 'data' => ['object' => $object]];
        $raw = json_encode($event, JSON_THROW_ON_ERROR);
        $time = time();
        $signature = hash_hmac('sha256', $time.'.'.$raw, $valid ? $this->stripe->secret : 'wrong');

        return $this->stripe->handleWebhook($event, ['@raw_body' => $raw, 'stripe-signature' => "t=$time,v1=$signature"]);
    };

    expect($this->stripe->managedCheckoutReturn())->toBeNull()
        ->and($send('checkout.session.completed', valid: false)->isInvalid())->toBeTrue()
        ->and($send('checkout.session.completed', [])->isIgnored())->toBeTrue()
        ->and($send('checkout.session.completed')->isIgnored())->toBeTrue()
        ->and($send('checkout.session.async_payment_succeeded')->status)->toBe(WebhookResult::STATUS_RETRY)
        ->and($orders->children()->findBy('paymentId', 'pi_managed_fixture'))->toBeNull();

    $this->stripe->paid = true;
    $lock = fopen($orders->root().'/.stripe-managed.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        expect($send('checkout.session.async_payment_succeeded')->status)->toBe(WebhookResult::STATUS_RETRY);
    } finally {
        fclose($lock);
    }
    $this->stripe->linesAvailable = false;
    expect($send('checkout.session.async_payment_succeeded')->status)->toBe(WebhookResult::STATUS_RETRY);
    $this->stripe->linesAvailable = true;
    kart()->setOption('orders.order.zip', fn () => throw new RuntimeException('temporary zip failure'));
    expect($send('checkout.session.async_payment_succeeded')->status)->toBe(WebhookResult::STATUS_RETRY);
    $pending = $orders->children()->findBy('paymentId', 'pi_managed_fixture');
    expect($pending)->not->toBeNull();
    kart()->setOption('orders.order.zip', static function ($order, string $dir): void {
        file_put_contents($dir.'/download.txt', 'Managed Payments download');
    });
    expect($send('checkout.session.async_payment_succeeded')->isOk())->toBeTrue();
    $order = $orders->clone()->children()->findBy('paymentId', 'pi_managed_fixture');
    expect($order->id())->toBe($pending->id())
        ->and($order->download())->not->toBeNull()
        ->and($order->total())->toBe(43.7)
        ->and($order->tax())->toBe(5.0)
        ->and($order->discount())->toBe(3.3)
        ->and($order->invoice())->toBe('https://app.link.com')
        ->and($order->items()->toStructure())->toHaveCount(2);

    $requests = count($this->stripe->sent);
    expect($send('checkout.session.completed')->isOk())->toBeTrue()
        ->and($this->stripe->sent)->toHaveCount($requests);
    kirby()->session()->set('bnomei.kart.stripe.session_id', $browser);
    expect($this->stripe->managedCheckoutReturn()?->code())->toBe(302);
});
