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
use Bnomei\Kart\ProductStorage;
use Bnomei\Kart\Router;
use Closure;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Cms\StructureObject;
use Kirby\Cms\User;
use Kirby\Content\Field;
use Kirby\Content\Storage;
use Kirby\Toolkit\A;
use Kirby\Toolkit\BlockCollectionAccess;
use Kirby\Toolkit\Str;

/**
 * Kart Product Page
 *
 * @method Field blocks()
 * @method Field categories()
 * @method Field created()
 * @method Field description()
 * @method Field details()
 * @method Field downloads()
 * @method Field featured()
 * @method Field gallery()
 * @method Field layout()
 * @method Field layouts()
 * @method Field maxapo()
 * @method Field price()
 * @method Field ptype()
 * @method Field raw()
 * @method Field rrprice()
 * @method Field tags()
 * @method Field tax()
 * @method Field variants()
 */
#[\AllowDynamicProperties]
class ProductPage extends Page implements Kerbs
{
    use ModelWithTurbo;

    private const PRODUCT_JSON_LD_VARIANT_PROPERTIES = [
        'color' => 'color',
        'material' => 'material',
        'pattern' => 'pattern',
        'size' => 'size',
    ];

    public static function create(array $props): Page
    {
        $parent = kart()->page(ContentPageEnum::PRODUCTS);

        // enforce unique but short slug with the option to overwrite it in a closure
        $uuid = kart()->option('products.product.uuid');
        if ($uuid instanceof Closure) {
            $uuid = $uuid($parent, $props);
            $props['slug'] = Str::slug($props['content']['title'] ?? $uuid);
            $props['content']['uuid'] = $uuid;
        }

        $props['parent'] = $parent;
        // $props['isDraft'] = false;
        $props['template'] = kart()->option(
            'products.product.template',
            'product',
        );
        $props['model'] = kart()->option('products.product.model', 'product');

        /** @var ProductPage $p */
        $p = parent::create($props);
        $p = $p->changeStatus('listed');
        $p->uuid()->populate(); // add uuid to cache now to avoid full index later

        return $p;
    }

    #[BlockCollectionAccess]
    public function createNum(?int $num = null): int
    {
        // Older copies of product.yml pass PHP date tokens to Kirby's ICU formatter.
        if (option('date.handler') === 'intl' && preg_match(
            '/^\s*{{\s*page\.created\.toDate\(\s*(["\'])YmdHis\1\s*\)\s*}}\s*$/',
            $this->blueprint()->num(),
        )) {
            return (int) Kart::formatDate($this->created(), 'YmdHis');
        }

        return parent::createNum($num);
    }

    public static function phpBlueprint(): array
    {
        return [
            'name' => 'product',
            'num' => '{{ site.kart.formatDate(page.created, "YmdHis") }}',
            'image' => [
                'icon' => 'blank',
                'cover' => true,
                'query' => 'page.gallery.toFiles.first',
            ],
            'options' => [
                'changeTemplate' => false,
            ],
            'tabs' => [
                'provider' => [
                    'label' => 'bnomei.kart.provider-storage',
                    'icon' => 'globe',
                    'sections' => [
                        'stats' => [
                            'label' => 'bnomei.kart.summary',
                            'type' => 'stats',
                            'reports' => [
                                [
                                    'label' => 'bnomei.kart.price',
                                    'value' => '{{ page.formattedPrice() }}',
                                ],
                                [
                                    'label' => 'bnomei.kart.sales-count',
                                    'value' => '{{ page.salesCount }}',
                                    'link' => '{{ site.kart.page("orders")?.panel.url }}',
                                ],
                                [
                                    'label' => 'bnomei.kart.stock',
                                    'value' => '{{ page.stockWithVariants }}',
                                    'link' => '{{ page.stockUrl }}',
                                ],
                            ],
                        ],
                        'meta' => [
                            'type' => 'fields',
                            'fields' => [
                                'line' => [
                                    'type' => 'line',
                                ],
                                'description' => [
                                    'label' => 'bnomei.kart.description',
                                    'type' => 'textarea',
                                    'virtual' => true,
                                ],
                                'details' => [
                                    'label' => 'bnomei.kart.details',
                                    'type' => 'structure',
                                    // 'virtual' => true,
                                    'fields' => [
                                        'summary' => [
                                            'label' => 'bnomei.kart.details.summary',
                                            'type' => 'text',
                                        ],
                                        'text' => [
                                            'label' => 'bnomei.kart.details.text',
                                            'type' => 'textarea',
                                        ],
                                        'open' => [
                                            'label' => 'bnomei.kart.details.open',
                                            'type' => 'toggle',
                                            'default' => false,
                                        ],
                                    ],
                                    'columns' => [
                                        'summary' => ['width' => '1/5'],
                                        'text' => ['width' => '3/5'],
                                        'open' => ['width' => '1/5'],
                                    ],
                                ],
                                'price' => [
                                    'label' => 'bnomei.kart.price',
                                    'type' => 'number',
                                    'min' => 0,
                                    'step' => 0.01,
                                    'default' => 0,
                                    // 'required' => true, // does not work with pruning
                                    'after' => '{{ kirby.option("bnomei.kart.currency") }}',
                                    'width' => '1/4',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                'rrprice' => [
                                    'label' => 'bnomei.kart.rrprice',
                                    'type' => 'number',
                                    'min' => 0,
                                    'step' => 0.01,
                                    'placeholder' => '{{ page.price }}',
                                    // 'default' => 0,
                                    // 'required' => true, // does not work with pruning
                                    'after' => '{{ kirby.option("bnomei.kart.currency") }}',
                                    'width' => '1/4',
                                    'translate' => false,
                                    'virtual' => false,
                                ],
                                /* tax and taxrate are handled by the checkout flow
                                'taxrate' => [
                                    'label' => 'bnomei.kart.taxrate',
                                    'type' => 'number',
                                    'min' => 0,
                                    'max' => 100,
                                    'step' => 0.01,
                                    'default' => 0,
                                    'required' => true,
                                    'after' => '%',
                                    'width' => '1/4',
                                ],
                                */
                                'maxapo' => [
                                    'label' => 'bnomei.kart.max-amount-per-order',
                                    'type' => 'number',
                                    // 'min' => 0, // allow stock to be negative when updating from orders
                                    'step' => 1,
                                    'translate' => false,
                                    'width' => '1/4',
                                    'placeholder' => '{{ site.kart.option("orders.order.maxapo") }}',
                                ],
                                'created' => [
                                    'label' => 'bnomei.kart.created',
                                    'type' => 'date',
                                    'time' => ['step' => 1],
                                    'default' => 'now',
                                    'translate' => false,
                                    'width' => '1/4',
                                    // 'virtual' => true, // needed for `num`
                                ],
                                'categories' => [
                                    'label' => 'bnomei.kart.categories',
                                    'type' => 'tags',
                                    'options' => [
                                        'type' => 'query',
                                        'query' => 'page.siblings.pluck("categories", ",", true)',
                                    ],
                                    'width' => '1/3',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                'tags' => [
                                    'label' => 'bnomei.kart.tags',
                                    'type' => 'tags',
                                    'options' => [
                                        'type' => 'query',
                                        'query' => 'page.siblings.pluck("tags", ",", true)',
                                    ],
                                    'width' => '1/3',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                'featured' => [
                                    'label' => '★ {{ t("bnomei.kart.featured") }}',
                                    'type' => 'toggle',
                                    'default' => false,
                                    'width' => '1/3',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                'gallery' => [
                                    'label' => 'bnomei.kart.gallery',
                                    'type' => 'files',
                                    'query' => 'page.parent.images',
                                    'uploads' => [
                                        'parent' => 'page.parent',
                                        // 'template' => 'product-gallery',
                                    ],
                                    'width' => '1/3',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                'downloads' => [
                                    'label' => '↓ {{ t("bnomei.kart.downloads") }}',
                                    'type' => 'files',
                                    'query' => 'page.parent.files',
                                    'uploads' => [
                                        'parent' => 'page.parent',
                                        // 'template' => 'product-downloads',
                                    ],
                                    'width' => '1/3',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                'variants' => [
                                    'label' => '❖ {{ t("bnomei.kart.variants") }}',
                                    'type' => 'structure',
                                    'translate' => false,
                                    'virtual' => true,
                                    'width' => '1/3',
                                    'fields' => [
                                        'price_id' => [
                                            'type' => 'hidden',
                                        ],
                                        'variant' => [
                                            'label' => 'bnomei.kart.variant',
                                            'type' => 'tags',
                                            'options' => [
                                                'type' => 'query',
                                                'query' => 'site.kart.allVariants',
                                            ],
                                        ],
                                        'price' => [
                                            'label' => 'bnomei.kart.price',
                                            'type' => 'number',
                                            'min' => 0,
                                            'step' => 0.01,
                                            // 'default' => 0, // leave blank instead which will use products price
                                            'after' => '{{ kirby.option("bnomei.kart.currency") }}',
                                        ],
                                        'image' => [
                                            'label' => 'field.blocks.image.name',
                                            'type' => 'files',
                                            'query' => 'page.parent.files',
                                            'uploads' => [
                                                'parent' => 'page.parent',
                                                // 'template' => 'product-downloads',
                                            ],
                                        ],
                                    ],
                                ],
                                'raw' => [
                                    'type' => 'hidden',
                                    'translate' => false,
                                    'virtual' => true,
                                ],
                                '_dump' => [
                                    'label' => 'bnomei.kart.raw-values',
                                    'type' => 'info',
                                    'theme' => 'info',
                                    'text' => '{< page.dump("raw", 82) >}',
                                ],
                            ],
                        ],
                    ],
                ],
                'local' => [
                    'label' => 'bnomei.kart.local-storage',
                    'icon' => 'server',
                    'extends' => 'tabs/product-local',
                ],
            ],
        ];
    }

    public function storage(): Storage
    {
        $this->storage ??= new ProductStorage(model: $this);

        return $this->storage;
    }

    /**
     * @kql-allowed
     */
    public function inStock(): bool
    {
        $stock = $this->stockWithVariants();
        if (is_string($stock)) {
            return true;
        }

        return $stock > 0;
    }

    /**
     * @kql-allowed
     */
    public function stockWithVariants(): int|string
    {
        $self = $this->stock();
        $variants = $this->stock(variant: '*');

        if (is_string($self) || is_string($variants)) {
            return $self;
        }

        return $self + $variants;
    }

    /**
     * @kql-allowed
     */
    public function stock(
        ?string $withHold = null,
        ?string $variant = null,
    ): int|string {
        /** @var StocksPage|null $stocks */
        $stocks = kart()->page(ContentPageEnum::STOCKS);

        return $stocks?->stock(
            $this->uuid()->toString(),
            $withHold,
            $variant,
        ) ?? '∞';
    }

    public function stockUrl(): ?string
    {
        /** @var Page|null $p */
        $p = kart()
            ->stocks()
            ->filterBy(
                fn (StockPage $page) => $page
                    ->page()
                    ->toPage()
                    ?->uuid()
                    ->id() === $this->uuid()->id(),
            )
            ->first();

        return $p?->panel()->url() ??
            kart()->page(ContentPageEnum::STOCKS)?->panel()->url();
    }

    /**
     * @kql-allowed
     */
    public function salesCount(): ?int
    {
        return array_sum(
            kart()
                ->orders()
                ->toArray(fn (OrderPage $order) => $order->productsCount($this)),
        );
    }

    /**
     * @kql-allowed
     */
    public function formattedPrice(): string
    {
        return Kart::formatCurrency($this->price()->toFloat());
    }

    public function addToCart(): string
    {
        return $this->add();
    }

    /**
     * @kql-allowed
     */
    public function add(): string
    {
        return Router::cart_add($this);
    }

    /**
     * @kql-allowed
     */
    public function setAmountInCart(): string
    {
        return Router::cart_set_amount($this);
    }

    public function buyNow(): string
    {
        return $this->buy();
    }

    /**
     * @kql-allowed
     */
    public function buy(): string
    {
        return Router::cart_buy($this);
    }

    public function removeFromCart(): string
    {
        return $this->remove();
    }

    /**
     * @kql-allowed
     */
    public function remove(): string
    {
        return Router::cart_remove($this);
    }

    public function moveFromCartToWishlist(): string
    {
        return $this->later();
    }

    /**
     * @kql-allowed
     */
    public function later(): string
    {
        return Router::cart_later($this);
    }

    public function addToWishlist(): string
    {
        return $this->wish();
    }

    /**
     * @kql-allowed
     */
    public function wish(): string
    {
        return Router::wishlist_add($this);
    }

    public function removeFromWishlist(): string
    {
        return $this->forget();
    }

    /**
     * @kql-allowed
     */
    public function forget(): string
    {
        return Router::wishlist_remove($this);
    }

    public function moveFromWishlistToCart(): string
    {
        return $this->now();
    }

    /**
     * @kql-allowed
     */
    public function now(): string
    {
        return Router::wishlist_now($this);
    }

    /**
     * @kql-allowed
     */
    public function firstGalleryImageUrl(): ?string
    {
        return $this->firstGalleryImage()?->resize(1920)->url();
    }

    /**
     * @kql-allowed
     */
    public function firstGalleryImage(): ?File
    {
        return $this->gallery()->toFile();
    }

    public function productJsonLd(): array
    {
        $url = $this->url();
        $name = $this->title()->toString();
        $image = $this->firstGalleryImageUrl();
        $description = self::productJsonLdText($this->description());
        $categories = self::productJsonLdValues($this->categories()->split());
        $keywords = self::productJsonLdValues($this->tags()->split());
        $variants = $this->productJsonLdVariants($name, $image, $description);

        if (empty($variants)) {
            $data = [
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                '@id' => $url.'#product',
                'name' => $name,
                'sku' => $this->slug(),
                'url' => $url,
                'mainEntityOfPage' => $url,
                'offers' => $this->productJsonLdOffer(),
            ];
        } else {
            $groupId = $url.'#product-group';
            $variesBy = [];
            foreach (array_keys($this->variantGroups()) as $group) {
                $property = self::productJsonLdVariantProperty($group);
                if ($property !== null) {
                    $variesBy[] = 'https://schema.org/'.$property;
                }
            }

            $data = [
                '@context' => 'https://schema.org',
                '@type' => 'ProductGroup',
                '@id' => $groupId,
                'name' => $name,
                'productGroupID' => $this->slug(),
                'url' => $url,
                'mainEntityOfPage' => $url,
                'hasVariant' => array_map(
                    static fn (array $variant): array => array_merge($variant, [
                        'isVariantOf' => ['@id' => $groupId],
                    ]),
                    $variants,
                ),
            ];

            if (! empty($variesBy)) {
                $variesBy = array_values(array_unique($variesBy));
                sort($variesBy);
                $data['variesBy'] = $variesBy;
            }
        }

        if ($image !== null) {
            $data['image'] = $image;
        }
        if ($description !== '') {
            $data['description'] = $description;
        }
        if (! empty($categories)) {
            $data['category'] = $categories;
        }
        if (! empty($keywords)) {
            $data['keywords'] = $keywords;
        }

        return $data;
    }

    private function productJsonLdOffer(?string $variant = null): array
    {
        $stock = $this->stock(variant: $variant);

        return [
            '@type' => 'Offer',
            'price' => $this->priceWithVariant($variant),
            'priceCurrency' => strtoupper(kart()->currency()),
            'availability' => 'https://schema.org/'.
                (is_string($stock) || $stock > 0 ? 'InStock' : 'OutOfStock'),
            'url' => $this->urlWithVariant($variant),
        ];
    }

    private function productJsonLdVariants(
        string $name,
        ?string $fallbackImage,
        string $fallbackDescription,
    ): array {
        $variants = [];

        foreach ($this->variants()->toStructure() as $item) {
            $tags = self::productJsonLdValues($item->variant()->split());
            sort($tags);
            $variant = implode(',', $tags);
            $options = self::variantOptions($tags);

            if ($variant === '' || empty($options)) {
                continue;
            }

            $url = $this->urlWithVariant($variant);
            $image = $item->image()->toFile()?->resize(1920)->url() ??
                $fallbackImage;
            $description = self::productJsonLdText($item->description());
            if ($description === '') {
                $description = $fallbackDescription;
            }

            $data = [
                '@type' => 'Product',
                '@id' => $url,
                'name' => $name.' – '.implode(', ', array_values($options)),
                'sku' => $this->slug().'-'.substr(hash('sha256', $variant), 0, 12),
                'url' => $url,
                'offers' => $this->productJsonLdOffer($variant),
            ];
            $additionalProperties = [];

            foreach ($options as $optionName => $value) {
                $property = self::productJsonLdVariantProperty($optionName);
                if ($property !== null) {
                    $data[$property] = $value;
                } else {
                    $additionalProperties[] = [
                        '@type' => 'PropertyValue',
                        'name' => $optionName,
                        'value' => $value,
                    ];
                }
            }

            if ($image !== null) {
                $data['image'] = $image;
            }
            if ($description !== '') {
                $data['description'] = $description;
            }
            if (! empty($additionalProperties)) {
                $data['additionalProperty'] = $additionalProperties;
            }

            $variants[] = $data;
        }

        return $variants;
    }

    private static function productJsonLdText(Field $field): string
    {
        return trim(html_entity_decode(
            strip_tags($field->kirbytext()->toString()),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8',
        ));
    }

    private static function productJsonLdValues(array $values): array
    {
        return array_values(array_filter(
            array_map(
                static fn ($value): string => trim(strval($value)),
                $values,
            ),
            static fn (string $value): bool => $value !== '',
        ));
    }

    private static function variantOptions(array $tags): array
    {
        $options = [];

        foreach ($tags as $tag) {
            foreach ([':', '=', '.'] as $separator) {
                if (! str_contains($tag, $separator)) {
                    continue;
                }

                [$name, $value] = array_map(
                    'trim',
                    explode($separator, $tag, 2),
                );
                if ($name !== '' && $value !== '') {
                    $options[$name] = $value;
                }
                break;
            }
        }

        ksort($options);

        return $options;
    }

    private static function productJsonLdVariantProperty(string $name): ?string
    {
        $name = strtolower(strval(preg_replace('/[^a-z]/i', '', $name)));

        return self::PRODUCT_JSON_LD_VARIANT_PROPERTIES[$name] ?? null;
    }

    /**
     * @kql-allowed
     */
    public function maxAmountPerOrder(): ?int
    {
        return $this->maxapo()->isEmpty()
            ? intval(kart()->option('orders.order.maxapo'))
            : $this->maxapo()->toInt();
    }

    public function updateStock(
        int $quantity,
        bool $set = false,
        ?string $variant = null,
    ): ProductPage {
        /** @var StocksPage $stocks */
        $stocks = kart()->page(ContentPageEnum::STOCKS);

        $stocks->updateStock($this, $quantity, $set, $variant);

        return $this;
    }

    /**
     * @kql-allowed
     */
    public function gumroadUrl(): ?string
    {
        return A::get($this->raw()->yaml(), 'short_url');
    }

    /**
     * @kql-allowed
     */
    public function lemonsqueezyUrl(): ?string
    {
        return A::get($this->raw()->yaml(), 'buy_now_url');
    }

    /**
     * @kql-allowed
     */
    public function rrpp(): float
    {
        return $this->rrprice()->isNotEmpty() && $this->rrprice()->toInt() !== 0
            ? round(
                (($this->rrprice()->toFloat() - $this->price()->toFloat()) /
                    $this->rrprice()->toFloat()) *
                    100,
            )
            : 0;
    }

    public function urlWithVariant(?string $variant = null): string
    {
        if (empty($variant)) {
            return $this->url();
        }

        $options = self::variantOptions(array_map('trim', explode(',', $variant)));
        if (empty($options)) {
            return $this->url();
        }

        return $this->url().
            '?'.
            http_build_query($options, '', '&', PHP_QUERY_RFC3986);
    }

    protected ?array $vardat = null;

    public function variantData(bool $resolveImage = false): array
    {
        if ($this->vardat) {
            return $this->vardat;
        }

        $values = $this->variants()
            ->toStructure()
            ->values(function (StructureObject $i) use ($resolveImage) {
                $variants = $i->variant()->split();
                sort($variants);
                $variant = implode(',', $variants); // no whitespace

                return array_filter(
                    array_merge($i->toArray(), [
                        'options' => $variants,
                        'price_id' => $i->price_id()->isNotEmpty()
                            ? $i->price_id()->value()
                            : null,
                        'price' => $i->price()->isNotEmpty()
                            ? $i->price()->toFloat()
                            : null,
                        'formattedPrice' => $i->price()->isNotEmpty()
                            ? $i->price()->toFormattedCurrency()
                            : null,
                        'image' => $resolveImage
                            ? $i->image()->toFile()?->toKerbs()
                            : $i->image()->toFile()?->name(),
                        'variant' => $variant,
                        'inStock' => $this->stock(
                            withHold: kart()->cart()->sessionToken(),
                            variant: $variant,
                        ) !== 0,
                    ]),
                    fn ($value) => $value !== null,
                );
            });

        $this->vardat = [];
        foreach ($values as $value) {
            $this->vardat[$value['variant']] = $value;
        }

        return $this->vardat;
    }

    public function variantDataForVariant(
        ?string $variant = null,
        bool $resolveImage = false,
    ): ?array {
        if (empty($variant)) {
            return null;
        }

        $variants = array_map('trim', explode(',', $variant));
        sort($variants);
        $variant = implode(',', $variants);

        return A::get($this->variantData($resolveImage), $variant);
    }

    /*
     * like A::get($product->variantGroups(), 'size.xl')
     */
    private ?array $variantGroups = null;

    public function variantGroups(?array $sortBy = null): array
    {
        if ($this->variantGroups) {
            return $this->variantGroups;
        }

        if (! $sortBy) {
            $sortBy = (array) kart()->option('products.variants', []);
        }

        $groups = [];
        foreach ($this->variants()->toStructure() as $item) {
            $tags = $item->variant()->split();
            sort($tags);
            foreach ($tags as $tag) {
                if (! is_string($tag)) {
                    continue;
                }
                $s = ':';
                if (str_contains($tag, $s) === false) {
                    $s = '.';
                }
                if (str_contains($tag, $s) === false) {
                    $s = '=';
                }
                $kv = explode($s, trim($tag));
                if (count($kv) === 2) {
                    $key = trim($kv[0]);
                    $var = trim($kv[1]);
                    $groups[$key][$var] = strval(
                        t($key.'.'.$var, str_replace('-', ' ', $var)),
                    );
                }
            }
        }

        // pre-sort with alphabetic desc order
        foreach (array_keys($groups) as $key) {
            $groups[$key] = array_unique($groups[$key]);
            asort($groups[$key]);
        }

        // apply custom sorting
        if (! empty($sortBy)) {
            $groups = Kart::arrayKeySort($groups, $sortBy);
            foreach ($sortBy as $group => $keys) {
                if (! array_key_exists($group, $groups)) {
                    continue;
                }
                $groups[$group] = Kart::arrayKeySort($groups[$group], $keys);
            }
        }

        $this->variantGroups = $groups;

        return $this->variantGroups;
    }

    public function hasVariant(?string $variant = null): bool
    {
        if (empty($variant)) {
            return false;
        }

        $variants = array_map('trim', explode(',', $variant));
        sort($variants);
        $variant = implode(',', $variants);

        // using the parsed groups to allow alternative spellings like: x:1,x=1,x.1
        // all tags within the variant must be present for a match to succeed
        $tags = explode(',', $variant);
        foreach ($tags as $tag) {
            if (
                ! A::get(
                    $this->variantGroups(),
                    str_replace([':', '='], ['.', '.'], $tag),
                )
            ) {
                return false;
            }
        }

        return true;
    }

    public function variantFromRequestData(array $data = []): ?string
    {
        // resolve a variant string to validatable parts
        if ($va = A::get($data, 'variant')) {
            if (is_string($va)) {
                foreach (explode(',', urldecode($va)) as $tag) {
                    $s = ':';
                    if (! str_contains($tag, $s)) {
                        $s = '=';
                    }
                    if (! str_contains($tag, $s)) {
                        $s = '.';
                    }
                    $t = explode($s, $tag);
                    if (count($t) === 2) {
                        $data[trim($t[0])] = trim($t[1]);
                    }
                }
            }
        }

        $data = Kart::sanitize($data);
        $variant = [];
        foreach (array_keys($this->variantGroups()) as $key) {
            if (! is_array($data)) {
                continue;
            }
            $value = A::get($data, $key);
            if ($value && is_string($value)) {
                $variant[] = $key.':'.trim($value);
            }
        }
        sort($variant);

        return empty($variant) ? null : implode(',', $variant);
    }

    public function pricesForVariants(bool $mustBeInStock = true): array
    {
        $prices = [];
        foreach ($this->variantData() as $v) {
            if ($mustBeInStock && ! $v['inStock']) {
                continue;
            }
            $prices[$v['variant']] = A::get($v, 'price');
        }

        return array_filter($prices, fn ($value) => $value !== null);
    }

    public function priceWithVariant(?string $variant = null): float
    {
        if (empty($variant)) {
            return $this->price()->toFloat();
        }

        $variants = array_map('trim', explode(',', $variant));
        sort($variants);
        $variant = implode(',', $variants);

        foreach ($this->variantData(false) as $v) {
            if ($v['variant'] === $variant) {
                $price = A::get($v, 'price');
                if ($price !== null) {
                    return $price;
                }
            }
        }

        return $this->price()->toFloat();
    }

    public function priceIdForVariant(string $variant): ?string
    {
        $variants = array_map('trim', explode(',', $variant));
        sort($variants);
        $variant = implode(',', $variants);

        foreach ($this->variantData(false) as $v) {
            if ($v['variant'] === $variant) {
                if ($priceId = A::get($v, 'price_id')) {
                    return $priceId;
                }
            }
        }

        return null;
    }

    public function ownedByUser(?User $user = null): bool
    {
        $user ??= kirby()->user();
        if ($user === null) {
            return false;
        }

        return $user->hasPurchased($this);
    }

    protected array $kerbs = [];

    public function toKerbs(bool $full = true): array
    {
        if ($kerbs = A::get($this->kerbs, $full ? 'full' : 'partial')) {
            return $kerbs;
        }

        $this->kerbs['partial'] = [
            'add' => $this->add(),
            'blocks' => $this->blocks()->isEmpty()
                ? null
                : $this->blocks()->toKerbs('blocks'),
            'buy' => $this->buy(),
            'categories' => $this->categories()->split(),
            'description' => $this->description()->kti()->value(),
            'featured' => $this->featured()->toBool(),
            'firstGalleryImage' => $this->firstGalleryImage()?->toKerbs(), // @phpstan-ignore-line
            'forget' => $this->forget(),
            'formattedPrice' => $this->formattedPrice(),
            'formattedRRPrice' => $this->rrprice()->isNotEmpty()
                ? $this->rrprice()->toFormattedCurrency()
                : null,
            'id' => $this->id(),
            'inStock' => $this->stock(kart()->cart()->sessionToken()) !== 0,
            'later' => $this->later(),
            'layouts' => $this->layout()
                ->or($this->layouts())
                ->toKerbs('layouts'),
            'now' => $this->now(),
            'price' => $this->price()->toFloat(),
            'remove' => $this->remove(),
            'rrpp' => $this->rrpp(),
            'rrprice' => $this->rrprice()->isNotEmpty()
                ? $this->rrprice()->toFloat()
                : null,
            'setAmountInCart' => $this->setAmountInCart(),
            // 'stock' => $this->stock(withHold: true),
            'tags' => $this->tags()->split(),
            'title' => $this->title()->value(),
            'url' => $this->url(),
            'variants' => $this->variantData(true),
            'variantGroups' => $this->variantGroups(),
            // 'uuid' => $this->uuid()->id(),
            'wish' => $this->wish(),
        ];

        $this->kerbs['full'] = array_merge($this->kerbs['partial'], [
            'details' => $full
                ? $this->details()
                    ->toStructure()
                    ->values(function (StructureObject $i) {
                        $s = $i->summary()->value() ?? '';

                        return [
                            'summary' => ! empty($s)
                                ? Kart::query(t($s, $s), $this)
                                : '',
                            'text' => Kart::query(
                                $i->text()->kt()->value(),
                                $this,
                            ),
                            'open' => $i->open()->toBool(),
                        ];
                    })
                : null,
            'gallery' => $full
                ? $this->gallery()
                    ->toFiles()
                    ->values(fn (File $f) => $f->toKerbs())
                : null,
            'related' => $full
                ? kart()
                    ->productsRelated($this)
                    ->not($this)
                    ->values(fn (ProductPage $p) => $p->id())
                : null,
        ]);

        return $this->kerbs[$full ? 'full' : 'partial'];
    }
}
