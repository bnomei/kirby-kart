<?php

use Bnomei\Kart\Licenses;
use Bnomei\Kart\Models\OrderPage;
use Bnomei\Kart\Models\OrdersPage;
use Bnomei\Kart\Models\ProductPage;
use Bnomei\Kart\OrderLine;
use Kirby\Toolkit\Str;

it('has a helper to work with licenses', function (): void {
    kirby()->cache('bnomei.kart.licenses')->flush();
    expect(Licenses::class)->toBeString();

    /** @var ProductPage $p */
    $p = kart()->products()->first();
    /** @var OrdersPage $orders */
    $orders = kart()->page('orders');
    $customer = kirby()->impersonate('kirby', fn () => kirby()->users()->create([
        'email' => Str::random(5).'@kart.test',
        'role' => 'customer',
        'password' => Str::random(16),
    ]));

    $lk = kart()->option('licenses.license.uuid')();
    /** @var OrderPage $o */
    $o = $orders->createOrder([
        'paymentComplete' => true,
        'paidDate' => '2026-05-16 14:07:00',
        'items' => [
            [
                'key' => [$p->uuid()->toString()],
                'quantity' => 2,
                'price' => $p->price()->toInt() * 2,
                'total' => $p->price()->toInt() * 2 - 3 + 5,
                'subtotal' => $p->price()->toInt() * 2,
                'tax' => 5,
                'discount' => 3,
                'licensekey' => $lk,
            ],
        ],
    ], $customer);

    $lickey = null;
    /** @var OrderLine $line */
    foreach ($o->orderLines() as $line) {
        $lickey = $line->licensekey();
        break;
    }

    $l = new Licenses;
    expect($lickey)->toBe($lk)
        ->and($l->order($lickey)->id())->toBe($o->id())
        ->and($l->customer($lickey))->not()->toBeNull();

    $createdAt = date('c', strtotime('2026-05-16 14:07:00'));
    foreach (['activate', 'deactivate', 'validate'] as $action) {
        expect($l->$action($lickey)['license_key']['created_at'])->toBe($createdAt)
            ->and($l->$action('invalid')['license_key']['created_at'])->toBeNull();
    }
});
