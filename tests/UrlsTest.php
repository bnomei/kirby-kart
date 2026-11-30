<?php

/**
 * Copyright (c) 2025 Bruno Meilick
 * All rights reserved.
 *
 * This file is part of Kirby Kart and is proprietary software.
 * Unauthorized copying, modification, or distribution is prohibited.
 */

use Bnomei\Kart\Urls;
use Kirby\Cms\App;
use Kirby\Cms\ModelWithContent;

it('has a helper object to get urls from the router builder functions', function (): void {
    expect(Urls::class)->toBeString();

    $u = new Urls;
    expect($u->cart())->toBe(url('cart'))
        ->and($u->doesNotExit())->toBeNull()
        ->and($u->login_magic())->toBe($u->magiclink())
        ->and($u->toKerbs())->toBeArray();
});

it('serves and links to the cart at the configured slug', function (): void {
    $original = kirby();
    $app = $original->clone([
        'options' => [
            'bnomei.kart.cart.page' => 'warenkorb',
            'session' => ['cookieName' => 'kart_cart_url_test'],
        ],
    ]);

    try {
        $urls = new Urls;
        $cart = $app->call('warenkorb', 'GET');

        expect($urls->cart())->toBe(url('warenkorb'))
            ->and($urls->toKerbs()['cart'])->toBe(url('warenkorb'))
            ->and($cart->id())->toBe('warenkorb')
            ->and($cart->template()->name())->toBe('cart')
            ->and($cart->render())->toContain('href="'.url('warenkorb').'">Cart (')
            ->and($app->render('cart', 'GET')->code())->toBe(404);
    } finally {
        unset($_COOKIE['kart_cart_url_test']);
        App::instance($original);
        ModelWithContent::$kirby = $original;
    }
});
