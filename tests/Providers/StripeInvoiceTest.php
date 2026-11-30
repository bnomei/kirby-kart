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
    $this->ordersEnabled = kart()->option('orders.enabled');
    kart()->setOption('orders.enabled', true);
    $this->stripe = new class(kirby()) extends Stripe
    {
        public array $checkoutOptions = [];

        public string $webhookSecret = 'whsec_fixture';

        public array $session = [];

        public array|Exception $invoice = [];

        public function option(string $key, bool $resolveCallables = true): mixed
        {
            return match ($key) {
                'checkout_options' => $this->checkoutOptions,
                'webhook_secret' => $this->webhookSecret,
                default => parent::option($key, $resolveCallables),
            };
        }

        protected function checkoutRequest(string $method, string $path, array $data = []): Remote
        {
            $body = match ([$method, $path]) {
                ['POST', 'checkout/sessions'] => $this->session = $data + [
                    'id' => 'cs_test_invoice',
                    'url' => 'https://checkout.stripe.com/fixture',
                    'payment_status' => 'paid',
                    'payment_intent' => ['id' => 'pi_fixture'],
                    'invoice' => 'in_fixture',
                ],
                ['GET', 'checkout/sessions/cs_test_invoice'] => $this->session,
                ['GET', 'invoices/in_fixture'] => is_array($this->invoice) ? $this->invoice : throw $this->invoice,
                ['GET', 'checkout/sessions/cs_test_invoice/line_items'] => ['data' => []],
            };

            $response = Remote::get('https://api.stripe.com/v1/'.$path, ['test' => true]);
            $response->info['http_code'] = 200;
            $response->content = json_encode($body, JSON_THROW_ON_ERROR);

            return $response;
        }
    };

    $request = new ReflectionProperty(kirby(), 'request');
    $this->originalRequest = $request->getValue(kirby());
    $request->setValue(kirby(), new Request(['query' => 'session_id=cs_test_invoice']));
});

afterEach(function (): void {
    kart()->setOption('orders.enabled', $this->ordersEnabled);
    (new ReflectionProperty(kirby(), 'request'))->setValue(kirby(), $this->originalRequest);
    foreach (['bnomei.kart.stripe.session_id', 'kart.redirect.success', 'kart.redirect.canceled'] as $key) {
        kirby()->session()->remove($key);
    }
});

it('stores the exact number and hosted invoice URL without requiring a webhook', function (): void {
    $this->stripe->webhookSecret = '';
    $this->stripe->invoice = [
        'number' => 'ABC-0042',
        'hosted_invoice_url' => 'https://invoice.stripe.com/hosted',
        'invoice_pdf' => 'https://invoice.stripe.com/pdf',
    ];

    expect($this->stripe->supportsWebhooks())->toBeFalse();
    $this->stripe->checkout();
    $completed = $this->stripe->completed();
    $order = kart()->page('orders')->createOrder($completed);

    try {
        expect($completed)->not->toHaveKey('stripeInvoiceReference')
            ->and($order->invoiceNumber())->toBe('ABC-0042')
            ->and($order->invoice())->toBe('https://invoice.stripe.com/hosted');
    } finally {
        kirby()->impersonate('kirby', fn () => $order->delete());
    }
});

it('retries an early Stripe invoice and enriches only the matching existing order', function (): void {
    $this->stripe->checkoutOptions = [
        'invoice_creation' => ['enabled' => 'true', 'invoice_data' => ['metadata' => ['merchant' => 'keep']]],
    ];
    $this->stripe->invoice = new RuntimeException('invoice lookup timed out');
    $this->stripe->checkout();
    $metadata = $this->stripe->session['invoice_creation']['invoice_data']['metadata'];
    expect($metadata)->toHaveKey('merchant', 'keep')->toHaveKey('kart_invoice_ref');

    $orders = kart()->page('orders');
    $count = $orders->children()->count();
    $event = [
        'type' => 'invoice.paid',
        'data' => ['object' => [
            'object' => 'invoice',
            'id' => 'in_fixture',
            'status' => 'paid',
            'metadata' => $metadata,
            'number' => 'EXT-0027',
            'hosted_invoice_url' => null,
            'invoice_pdf' => 'https://invoice.stripe.com/pdf',
        ]],
    ];
    $deliver = function (array $payload, int $timestamp, string $suffix = ''): WebhookResult {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $signature = hash_hmac('sha256', $timestamp.'.'.$raw, 'whsec_fixture');

        return $this->stripe->handleWebhook($payload, [
            '@raw_body' => $raw.$suffix,
            'stripe-signature' => "t=$timestamp,v1=wrong,v1=$signature,v0=ignored",
        ]);
    };

    $oldReference = hash('sha256', 'previous shop URL').substr($metadata['kart_invoice_ref'], 64);
    $oldEvent = $event;
    $oldEvent['data']['object']['metadata']['kart_invoice_ref'] = $oldReference;
    expect($deliver($oldEvent, time())->isIgnored())->toBeTrue()
        ->and($deliver($event, time() - 301)->isInvalid())->toBeTrue()
        ->and($deliver($event, time(), "\n")->isInvalid())->toBeTrue()
        ->and($deliver($event, time())->status)->toBe(WebhookResult::STATUS_RETRY)
        ->and($orders->children()->count())->toBe($count);

    $completed = $this->stripe->completed();
    expect($completed)->toHaveKey('paymentComplete', true)
        ->toHaveKey('stripeInvoiceReference', $metadata['kart_invoice_ref'])
        ->not->toHaveKey('invoiceurl');
    $order = $orders->createOrder(array_replace($completed, ['stripeInvoiceReference' => $oldReference]));
    $orderId = $order->id();
    $localNumber = $order->invoiceNumber();
    $counter = page('orders')->invnumber()->value();
    $licenses = kirby()->cache('bnomei.kart.licenses');
    $licenses->set('stripe-invoice-hook-check', true);

    try {
        expect($localNumber)->toMatch('/^\d{5,}$/');
        kirby()->impersonate('kirby', fn () => $order->save(['invnumber' => '']));
        expect($deliver($oldEvent, time())->status)->toBe(WebhookResult::STATUS_RETRY)
            ->and(page($orderId)->invoiceurl()->isEmpty())->toBeTrue();
        kirby()->impersonate('kirby', fn () => page($orderId)->save(['invnumber' => (int) $localNumber]));

        foreach ([1, 2] as $_delivery) {
            $result = $deliver($oldEvent, time());
            expect($result->isOk())->toBeTrue()->and($result->orderData)->toBe([]);
        }
        $saved = page($orderId);
        expect($saved->invoiceNumber())->toBe('EXT-0027')
            ->and($saved->invoice())->toBe('https://invoice.stripe.com/pdf')
            ->and($saved->paymentId()->value())->toBe('pi_fixture')
            ->and($saved->invnumber()->toInt())->toBe((int) $localNumber)
            ->and($licenses->get('stripe-invoice-hook-check'))->toBeTrue()
            ->and(page('orders')->invnumber()->value())->toBe($counter)
            ->and($saved->parent()->children()->count())->toBe($count + 1);
    } finally {
        $licenses->remove('stripe-invoice-hook-check');
        kirby()->impersonate('kirby', fn () => page($orderId)->delete());
    }
});

it('leaves invoice creation disabled or full invoice metadata alone', function (array $invoiceCreation): void {
    $this->stripe->checkoutOptions = ['invoice_creation' => $invoiceCreation];
    $this->stripe->checkout();

    expect($this->stripe->session['invoice_creation'])->toBe($invoiceCreation);
})->with([
    'disabled' => [['enabled' => false]],
    '50 existing metadata keys' => [['enabled' => true, 'invoice_data' => ['metadata' => array_fill_keys(range('a', 'z'), 'keep') + array_fill_keys(range('A', 'X'), 'keep')]]],
]);
