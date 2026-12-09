<?php

/**
 * Copyright (c) 2025 Bruno Meilick
 * All rights reserved.
 *
 * This file is part of Kirby Kart and is proprietary software.
 * Unauthorized copying, modification, or distribution is prohibited.
 */

namespace Bnomei\Kart\Models;

use Bnomei\Kart\ContentPageEnum;
use Bnomei\Kart\Kart;
use Bnomei\Kart\Kerbs;
use Bnomei\Kart\ModelWithTurbo;
use Bnomei\Kart\OrderLine;
use Closure;
use Kirby\Cms\Collection;
use Kirby\Cms\File;
use Kirby\Cms\Files;
use Kirby\Cms\Page;
use Kirby\Content\Field;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Toolkit\Str;
use Throwable;
use ZipArchive;

/**
 * @method Field customer()
 * @method Field invnumber()
 * @method Field invoiceurl()
 * @method Field items()
 * @method Field notes()
 * @method Field paidDate()
 * @method Field paymentComplete()
 * @method Field paymentId()
 * @method Field paymentMethod()
 */
#[\AllowDynamicProperties]
class OrderPage extends Page implements Kerbs
{
    use ModelWithTurbo;

    public static function create(array $props): Page
    {
        $parent = kart()->page(ContentPageEnum::ORDERS);

        // enforce unique but short slug with the option to overwrite it in a closure
        $uuid = kart()->option('orders.order.uuid');
        if ($uuid instanceof Closure) {
            $uuid = $props['content']['uuid'] ?? $uuid($parent, $props);
            $props['slug'] = Str::slug($uuid);
            $props['content']['uuid'] = $uuid;
            $props['content']['title'] = strtoupper($uuid);
        }

        $props['parent'] = $parent;
        $props['isDraft'] = false;
        $props['template'] = kart()->option('orders.order.template', 'order');
        $props['model'] = kart()->option('orders.order.model', 'order');

        /** @var OrderPage $p */
        $p = parent::create($props);
        $p->uuid()->populate(); // add uuid to cache now to avoid full index later

        return $p->updateInvoiceNumber();
    }

    public function updateInvoiceNumber(): Page
    {
        $page = $this;
        $pageId = $this->id();
        $current = $page->invnumber()->isEmpty()
            ? null
            : $page->invnumber()->toInt();

        // if this order does have a num (from Merx) use that
        if ($page->num() !== null) {
            $current = $page->num();
            if ($this->invnumber()->toInt() !== $current) {
                $this->kirby()->impersonate(
                    'kirby',
                    fn () => page($pageId)?->update([
                        'invnumber' => $current,
                    ]),
                );
            }
        }

        // if the current is higher than the tracker in the parent then update the parent with current
        if ($current && $page->parent()?->invnumber()->toInt() <= $current) {
            $this->kirby()->impersonate('kirby', function () use (
                $pageId,
                $current,
            ): void {
                page($pageId)
                    ?->parent()
                    ?->update([
                        'invnumber' => $current,
                    ]);
            });
        }

        // if the order does not have an invoice number increment and fetch from parent
        if ($page->invnumber()->isEmpty()) {
            $page = $this->kirby()->impersonate('kirby', function () use (
                $pageId,
            ) {
                $order = page($pageId);
                $orders = $order?->parent();

                if ($order === null || $orders === null) {
                    return null;
                }

                // The page instance that entered this method can be stale when
                // another hook updated the order during creation.
                if ($order->invnumber()->isNotEmpty()) {
                    return $order;
                }

                $next = $orders
                    ->increment('invnumber', 1)
                    ->invnumber()
                    ->toInt();

                return $order->update([
                    'invnumber' => $next,
                ]);
            });
        }

        if ($page instanceof Page) {
            return $page;
        }

        return $this;
    }

    public static function phpBlueprint(): array
    {
        return [
            'name' => 'order',
            'image' => [
                'back' => 'var(--color-black)',
                'color' => 'var(--color-gray-500)',
                'cover' => true,
                'icon' => 'kart-order',
                'query' => false,
            ],
            'options' => [
                'preview' => '{{page.urlWithSignature}}',
                'changeSlug' => false,
                'changeTitle' => false,
                'changeTemplate' => false,
            ],
            'create' => [
                'title' => 'auto',
                'slug' => 'auto',
            ],
            'tabs' => [
                'order' => [
                    'label' => 'bnomei.kart.order',
                    'icon' => 'kart-order',
                    'sections' => [
                        'stats' => [
                            'label' => 'bnomei.kart.summary',
                            'size' => 'huge',
                            'type' => 'stats',
                            'reports' => [
                                [
                                    'label' => 'bnomei.kart.invoiceNumber',
                                    'value' => '#{{ page.invoiceNumber }}',
                                    'info' => '{{ page.paidDate.toDate(site.kart.dateformat) }}',
                                ],
                                [
                                    'label' => 'bnomei.kart.total',
                                    'value' => '{{ page.formattedTotal }}',
                                    'info' => '{{ page.formattedSubtotal }} - {{ page.formattedDiscount }} + {{ page.formattedTax }}',
                                ],
                                [
                                    'label' => 'bnomei.kart.items',
                                    'value' => '{{ page.items.toStructure.count }}',
                                ],
                            ],
                        ],
                        'order' => [
                            'type' => 'fields',
                            'fields' => [
                                'customer' => [
                                    'label' => 'bnomei.kart.customer',
                                    'type' => 'users',
                                    'multiple' => false,
                                    // 'query' => 'kirby.users.filterBy("role", "customer")',
                                    'translate' => false,
                                    'width' => '1/4',
                                ],
                                'invnumber' => [
                                    'label' => 'bnomei.kart.invoiceNumber',
                                    'type' => 'number',
                                    'min' => 1,
                                    'step' => 1,
                                    // 'default' => 1, // Do not do this. Messes with auto-incrementing.
                                    // 'required' => true,
                                    'translate' => false,
                                    'width' => '1/4',
                                ],
                                'paymentComplete' => [
                                    'label' => 'bnomei.kart.paymentcomplete',
                                    'type' => 'toggle',
                                    'width' => '1/4',
                                    'text' => [
                                        ['en' => 'No', 'de' => 'Nein'],
                                        ['en' => 'Yes', 'de' => 'Ja'],
                                    ],
                                    'translate' => false,
                                ],
                                'paymentMethod' => [
                                    'label' => 'bnomei.kart.paymentmethod',
                                    'type' => 'text',
                                    'width' => '1/4',
                                    'translate' => false,
                                ],
                                'paidDate' => [
                                    // Merx 1.7+ https://github.com/wagnerwagner/merx/blob/8cadc64a0c4e98144c33b476094601560f204191/models/orderPageAbstract.php#L76C25-L76C33
                                    'label' => 'bnomei.kart.paidDate',
                                    'type' => 'date',
                                    'required' => true,
                                    'time' => ['step' => 1],
                                    'default' => 'now',
                                    'translate' => false,
                                    'width' => '1/3',
                                ],
                                'paymentId' => [
                                    'label' => 'bnomei.kart.paymentid',
                                    'type' => 'text',
                                    'translate' => false,
                                    'width' => '1/3',
                                ],
                                'invoiceurl' => [
                                    'label' => 'bnomei.kart.invoice',
                                    'type' => 'url',
                                    'translate' => false,
                                    'width' => '1/3',
                                ],
                                'line' => [
                                    'type' => 'line',
                                ],
                                'items' => [
                                    // use `items` for Merx compatibility
                                    'label' => 'bnomei.kart.items',
                                    'type' => 'structure',
                                    'translate' => false,
                                    'fields' => [
                                        'key' => [
                                            // use `key` for Merx compatibility, `id` breaks Structures
                                            'label' => 'bnomei.kart.product',
                                            'type' => 'pages',
                                            'query' => 'site.kart.page("products")',
                                            'multiple' => false,
                                            'subpages' => false,
                                        ],
                                        'variant' => [
                                            'label' => 'bnomei.kart.variant',
                                            'type' => 'tags',
                                        ],
                                        'price' => [
                                            // Merx
                                            'label' => 'bnomei.kart.price',
                                            'type' => 'number',
                                            'min' => 0,
                                            'step' => 0.01,
                                            'default' => 0,
                                        ],
                                        'quantity' => [
                                            // Merx
                                            'label' => 'bnomei.kart.quantity',
                                            'type' => 'number',
                                            'min' => 1,
                                            'step' => 1,
                                            'default' => 1,
                                        ],
                                        'total' => [
                                            // (price * quantity - discount) * tax
                                            'label' => 'bnomei.kart.total',
                                            'type' => 'number',
                                            'min' => 0,
                                            'step' => 0.01,
                                            'default' => 0,
                                        ],
                                        'subtotal' => [
                                            // (price * quantity - discount)
                                            'label' => 'bnomei.kart.subtotal',
                                            'type' => 'number',
                                            'min' => 0,
                                            'step' => 0.01,
                                            'default' => 0,
                                        ],
                                        'tax' => [
                                            // plain tax value (not taxrate)
                                            'label' => 'bnomei.kart.tax',
                                            'type' => 'number',
                                            'min' => 0,
                                            'step' => 0.01,
                                            'default' => 0,
                                        ],
                                        'discount' => [
                                            // total discount applied to price * quantity
                                            'label' => 'bnomei.kart.discount',
                                            'type' => 'number',
                                            'min' => 0,
                                            'step' => 0.01,
                                            'default' => 0,
                                        ],
                                        'licensekey' => [
                                            'label' => 'license', // i18n from kirby
                                            'type' => 'text',
                                        ],
                                    ],
                                ],
                                'line2' => [
                                    'type' => 'line',
                                ],
                            ],
                        ],
                        'files' => [
                            'type' => 'files',
                            'info' => '{{ file.niceSize }} ・ {{ file.modifiedAt }}',
                        ],
                        'meta' => [
                            'type' => 'fields',
                            'fields' => [
                                'note' => [
                                    'label' => 'bnomei.kart.note',
                                    'type' => 'textarea',
                                    'translate' => false,
                                    'buttons' => false,
                                ],
                            ],
                        ],
                    ],
                ],
                'local' => [
                    'label' => 'bnomei.kart.local-storage',
                    'icon' => 'server',
                    'extends' => 'tabs/order-local',
                ],
            ],
        ];
    }

    public function hasProduct(
        string|ProductPage $key,
        ?string $variant = null,
    ): bool {
        return $this->productsCount($key, true) > 0;
    }

    public function productsCount(
        string|ProductPage|null $key = null,
        bool $oneIsEnough = false,
        ?string $variant = null,
    ): int {
        if ($key instanceof ProductPage) {
            $key = $key->id();
        }

        $sum = 0;
        foreach ($this->items()->toStructure() as $item) {
            // it does not matter if id or uuid is stored with this query
            if (
                ! $key ||
                $item->key()->toPage()?->id() === $key ||
                $item->key()->toPage()?->uuid()->toString() === $key
            ) {
                if ($variant && $variant !== $item->variant()->value()) {
                    continue;
                }
                $sum += $item->quantity()->toInt();
                if ($oneIsEnough) {
                    return $sum;
                }
            }
        }

        return $sum;
    }

    /**
     * @kql-allowed
     */
    public function formattedDiscount(): string
    {
        return Kart::formatCurrency($this->discount());
    }

    /**
     * @kql-allowed
     */
    public function discount(): float
    {
        return $this->itemsSum('discount');
    }

    public function itemsSum(string $field): float
    {
        $sum = 0.0;
        foreach ($this->items()->toStructure() as $item) {
            $sum += $item->$field()->toFloat();
        }

        return (float) $sum;
    }

    /**
     * @kql-allowed
     */
    public function formattedTotal(): string
    {
        return Kart::formatCurrency($this->total());
    }

    /**
     * @kql-allowed
     */
    public function total(): float
    {
        return $this->itemsSum('total');
    }

    /**
     * @kql-allowed
     */
    public function formattedSubtotal(): string
    {
        return Kart::formatCurrency($this->subtotal());
    }

    /**
     * @kql-allowed
     */
    public function subtotal(): float
    {
        return $this->itemsSum('subtotal');
    }

    /**
     * @kql-allowed
     */
    public function formattedSum(): string
    {
        return Kart::formatCurrency($this->sum());
    }

    /**
     * @kql-allowed
     */
    public function sum(): float
    {
        // Merx
        return $this->itemsSum('subtotal');
    }

    /**
     * @kql-allowed
     */
    public function formattedTax(): string
    {
        return Kart::formatCurrency($this->tax());
    }

    /**
     * @kql-allowed
     */
    public function tax(): float
    {
        return $this->itemsSum('tax'); // this in NOT Merx compatible, which stored taxrate
    }

    /**
     * @kql-allowed
     */
    public function formattedSumTax(): string
    {
        return Kart::formatCurrency($this->sumtax());
    }

    /**
     * @kql-allowed
     */
    public function sumtax(): float
    {
        // Merx
        return $this->itemsSum('total');
    }

    /*
     * takes care of migrating the Merx invoiceNumber from their
     * virtual 0000x of $page->num to a persisted value.
     */

    /**
     * @kql-allowed
     */
    public function invoiceNumber(): string
    {
        // $page = $this->updateInvoiceNumber(); // this would auto-fix Merx pages but it's not needed otherwise

        $stripeNumber = $this->content()->get('stripeInvoiceNumber')->value();
        if (is_string($stripeNumber) && $stripeNumber !== '') {
            return $stripeNumber;
        }

        return str_pad(
            strval($this->invnumber()->value()),
            5,
            '0',
            STR_PAD_LEFT,
        );
    }

    /**
     * @kql-allowed
     */
    public function invoice(): string
    {
        $url = $this->url().'.pdf';

        if (kart()->option('crypto.signature')) {
            $url .= '?signature='.Kart::signature($url);
        }

        return $this->invoiceurl()->isNotEmpty()
            ? strval($this->invoiceurl()->value())
            : $url;
    }

    /**
     * @kql-allowed
     */
    public function download(): ?string
    {
        $url = $this->url().'.zip?token='.time();

        if (kart()->option('crypto.signature')) {
            $url .= '&signature='.Kart::signature($url);
        }

        // append time to allow for easier tracking and cache busting
        return $this->downloads() && $this->isPayed() ? $url : null;
    }

    public function downloads(): ?File
    {
        /** @var File|null $file */
        $file = $this->files()
            ->filterBy('extension', 'zip')
            ->sortBy('modified', 'desc')
            ->first();

        if (
            $file === null &&
            kart()->option('orders.order.create-missing-zips')
        ) {
            $file = $this->createZipWithFiles();
        }

        return $file;
    }

    private static function normalizeVariant(?string $variant): ?string
    {
        if (empty($variant)) {
            return null;
        }

        $variants = array_map('trim', explode(',', $variant));
        sort($variants);

        return implode(',', $variants);
    }

    /** @phpstan-ignore-next-line */
    public function createZipWithFiles(
        Files|array $files = [],
        ?string $zipFilename = null,
        bool $throwOnFailure = false,
    ): ?File {
        try {
            $tmpId = date('U-v');
            $tmpDir = kirby()->root('cache').'/zips/'.$tmpId;
            Dir::make($tmpDir);

            if ($files instanceof Files) {
                /** @var File $file */
                foreach ($files as $file) {
                    if ($file->root()) {
                        F::copy(
                            $file->root(),
                            $tmpDir.'/'.$file->filename(),
                        );
                    }
                }
            }

            foreach ($this->items()->toStructure() as $item) {
                $product = $item->key()->toPage();
                if (! $product) {
                    continue;
                }
                foreach ($product->downloads()->toFiles() as $file) {
                    F::copy($file->root(), $tmpDir.'/'.$file->filename());
                }

                $lineVariant = self::normalizeVariant(
                    $item->variant()->value(),
                );
                if ($lineVariant === null) {
                    continue;
                }

                foreach ($product->variants()->toStructure() as $variant) {
                    if (
                        self::normalizeVariant($variant->variant()->value()) !==
                        $lineVariant
                    ) {
                        continue;
                    }
                    foreach ($variant->downloads()->toFiles() as $file) {
                        F::copy(
                            $file->root(),
                            $tmpDir.'/'.$file->filename(),
                        );
                    }
                    break;
                }
            }

            if (is_array($files)) {
                foreach ($files as $file) {
                    F::copy($file, $tmpDir.'/'.basename((string) $file));
                }
            }

            $zipper = kart()->option('orders.order.zip', false);
            if ($zipper instanceof Closure) {
                $zipper($this, $tmpDir);
            }

            clearstatcache(true, $tmpDir); // make extra sure all file changes have been applied
            $existingFiles = Dir::read($tmpDir);

            if (! is_dir($tmpDir) || count($existingFiles) === 0) {
                Dir::remove($tmpDir);

                return null;
            }

            if (
                count($existingFiles) === 1 &&
                pathinfo((string) $existingFiles[0], PATHINFO_EXTENSION) ===
                    'zip'
            ) {
                $zipFile = $tmpDir.'/'.$existingFiles[0];
            } else {
                $zipFile = $tmpDir.'.zip';
                $zip = new ZipArchive;
                if ($zip->open($zipFile, ZipArchive::CREATE) === true) {
                    foreach (Dir::read($tmpDir) as $file) {
                        $filePath = $tmpDir.'/'.$file;
                        if (is_file($filePath)) {
                            $zip->addFile(
                                $filePath,
                                $this->slug().'/'.$file,
                            );
                            $zip->setCompressionName(
                                $file,
                                ZipArchive::CM_STORE,
                            ); // store is quickest
                        }
                    }
                    $zip->close();
                }
            }

            $file = kirby()->impersonate(
                'kirby',
                fn () => $this->createFile(
                    [
                        'filename' => $zipFilename ?? md5($tmpId).'.zip', // make unguessable
                        'source' => $zipFile,
                    ],
                    move: true,
                ),
            );

            Dir::remove($tmpDir);

            return $file; // @phpstan-ignore-line
        } catch (Throwable $e) {
            if ($throwOnFailure) {
                throw $e;
            }
            kirby()->trigger('kart.log.error', ['error' => $e]);
        }

        return null;
    }

    /**
     * @kql-allowed
     */
    public function isPayed(): bool
    {
        return $this->paymentComplete()->toBool();
    }

    /**
     * @return Collection<mixed>
     */
    /** @phpstan-ignore-next-line */
    public function orderLines(): Collection
    {
        $lines = [];
        foreach ($this->items()->toStructure() as $line) {
            $variant = $line->variant()->isNotEmpty()
                ? $line->variant()->value()
                : null;
            $lines[] = new OrderLine(
                ($line->key()->toPage()?->uuid()->toString() ??
                    $line->key()->value()[0]).
                    ($variant ? '|'.$variant : ''),
                $line->price()->toFloat(),
                $line->quantity()->toInt(),
                $line->total()->toFloat(),
                $line->subtotal()->toFloat(),
                $line->tax()->toFloat(),
                $line->discount()->toFloat(),
                $line->licensekey()->value(),
                $variant,
            );
        }

        return new Collection($lines);
    }

    public function urlWithSignature(string|array|null $options = null): string
    {
        $url = $this->url($options);

        if (kart()->option('crypto.signature')) {
            $url .= '?signature='.Kart::signature($url);
        }

        return $url;
    }

    protected ?array $kerbs = null;

    public function toKerbs(): array
    {
        if ($this->kerbs) {
            return $this->kerbs;
        }

        return $this->kerbs = array_filter(
            [
                'discount' => $this->discount(),
                'download' => $this->download(),
                'formattedDiscount' => $this->formattedDiscount(),
                'formattedSubtotal' => $this->formattedSubtotal(),
                'formattedTax' => $this->formattedTax(),
                'formattedTotal' => $this->formattedTotal(),
                'invoice' => $this->invoice(),
                'invoiceNumber' => $this->invoiceNumber(),
                'isPayed' => $this->isPayed(),
                'orderLines' => $this->orderLines()->values(
                    fn (OrderLine $o) => $o->toKerbs(),
                ),
                'paidDate' => $this->paidDate()->toDate('c'), // ISO 8601 date
                'subtotal' => $this->subtotal(),
                'tax' => $this->tax(),
                'title' => $this->title()->value(),
                'total' => $this->total(),
                'url' => $this->urlWithSignature(),
            ],
            fn ($value) => $value !== null,
        );
    }
}
