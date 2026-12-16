<?php

/**
 * Copyright (c) 2026 Bruno Meilick
 * All rights reserved.
 *
 * This file is part of Kirby Kart and is proprietary software.
 * Unauthorized copying, modification, or distribution is prohibited.
 */

use Bnomei\Kart\Kart;
use Bnomei\Kart\Models\OrderPage;
use Bnomei\Kart\Models\ProductPage;
use Kirby\Cms\App;
use Kirby\Cms\ModelWithContent;
use Kirby\Cms\Pages;

it('keeps order dates and product numbers consistent across Kirby date handlers', function (string $handler): void {
    $original = kirby();
    $locale = Locale::getDefault();
    $original->clone(['options' => ['date.handler' => $handler]]);

    try {
        $date = '2026-05-16 14:07:31';
        $order = new OrderPage([
            'slug' => 'paid',
            'template' => 'order',
            'content' => ['paidDate' => $date],
        ]);
        $open = new OrderPage(['slug' => 'open', 'template' => 'order']);
        $orders = new Pages([$order, $open]);

        expect($orders->interval('paidDate', $date, $date)->first())->toBe($order)
            ->and($orders->interval('paidDate', '2026-05-16 14:07:32')->count())->toBe(0)
            ->and($order->toKerbs()['paidDate'])->toBe('2026-05-16T14:07:31'.date('P', strtotime($date)))
            ->and($open->toKerbs())->not->toHaveKey('paidDate')
            ->and(snippet('kart/order.pdf', ['order' => $order], return: true))->toContain('<td>2026-05-16 14:07</td>')
            ->and(option('bnomei.kart.dateformat'))->toBe('Y-m-d H:i')
            ->and($order->toString('{{ page.paidDate.toDate(site.kart.dateformat) }}'))->toBe('2026-05-16 14:07');

        $kart = new Kart;
        $custom = $handler === 'intl' ? 'dd.MM.yyyy' : 'd.m.Y';
        $kart->setOption('dateformat', $custom);
        expect($kart->dateformat())->toBe($custom);

        $props = [
            'slug' => 'sample',
            'template' => 'product',
            'content' => ['created' => $date, 'rank' => 42],
        ];
        $product = new ProductPage($props);
        Locale::setDefault('ar_EG');
        expect($product->toString($product->blueprint()->num()))->toBe('20260516140731')
            ->and($product->createNum())->toBe(20260516140731);

        foreach ([
            '{{ page.created.toDate("YmdHis") }}' => 20260516140731,
            "{{page.created.toDate('YmdHis')}}" => 20260516140731,
            '{{ page.rank }}' => 42,
        ] as $num => $expected) {
            $copy = new ProductPage($props + ['blueprint' => ['name' => 'product', 'num' => $num]]);
            expect($copy->createNum())->toBe($expected);
        }
    } finally {
        Locale::setDefault($locale);
        App::instance($original);
        ModelWithContent::$kirby = $original;
    }
})->with(['date', 'intl']);
