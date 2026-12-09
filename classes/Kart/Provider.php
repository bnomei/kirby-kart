<?php

/**
 * Copyright (c) 2025 Bruno Meilick
 * All rights reserved.
 *
 * This file is part of Kirby Kart and is proprietary software.
 * Unauthorized copying, modification, or distribution is prohibited.
 */

namespace Bnomei\Kart;

use Closure;
use Exception;
use Kirby\Cache\Cache;
use Kirby\Cache\Value;
use Kirby\Cms\App;
use Kirby\Cms\User;
use Kirby\Content\Field;
use Kirby\Data\Yaml;
use Kirby\Filesystem\F;
use Kirby\Http\Remote;
use Kirby\Toolkit\A;
use Kirby\Toolkit\Date;
use Kirby\Toolkit\Str;
use stdClass;

#[\AllowDynamicProperties]
abstract class Provider
{
    protected string $name;

    protected Kart $kart;

    private array $options;

    private array $cache;

    public function __construct(protected App $kirby)
    {
        $this->kart = $this->kirby->site()->kart();
        $this->cache = [];
        $this->options = [];
    }

    public function title(): string
    {
        return implode(' ', array_map('ucfirst', explode('_', $this->name)));
    }

    public function virtual(): bool|array
    {
        $virtual = $this->kirby()->option(
            "bnomei.kart.providers.{$this->name}.virtual",
            true,
        );
        if (is_array($virtual) || is_bool($virtual)) {
            return $virtual;
        }

        return false;
    }

    public function option(string $key, bool $resolveCallables = true): mixed
    {
        if (isset($this->options[$key])) {
            return $this->options[$key];
        }

        $option = $this->kart->option("providers.{$this->name}.$key");
        if ($resolveCallables && $option instanceof Closure) {
            $option = $option();
        }
        $this->options[$key] = $option;

        return $option;
    }

    public function kirby(): App
    {
        return $this->kirby;
    }

    protected function checkoutFormData(): array
    {
        $data = Kart::sanitize($this->kart->checkoutFormData());
        if (! is_array($data)) {
            return [];
        }

        return $data;
    }

    protected function checkoutValue(
        array $data,
        string $key,
        ?string $fallbackKey = null,
    ): ?string {
        $value = A::get($data, $key);
        if (($value === null || $value === '') && $fallbackKey) {
            $value = A::get($data, $fallbackKey);
        }

        if (is_array($value)) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return strval($value);
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    protected function checkoutBool(
        array $data,
        string $key,
        bool $default = false,
    ): bool {
        $value = A::get($data, $key);
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return intval($value) === 1;
        }

        if (is_string($value)) {
            $value = strtolower(trim($value));

            return in_array($value, ['1', 'true', 'yes', 'on'], true);
        }

        return $default;
    }

    protected function checkoutNameParts(?array $data = null): array
    {
        $data ??= $this->checkoutFormData();

        $first = $this->checkoutValue($data, 'first_name', 'first');
        $last = $this->checkoutValue($data, 'last_name', 'last');
        $full = $this->checkoutValue($data, 'name');

        if (! $full) {
            $full = trim(strval($first ?? '').' '.strval($last ?? ''));
            $full = $full !== '' ? $full : null;
        }

        if ((! $first || ! $last) && $full && str_contains($full, ' ')) {
            $parts = preg_split("/\s+/", $full, 2);
            $first ??= $parts[0] ?? null;
            $last ??= $parts[1] ?? null;
        }

        return array_filter(
            [
                'first' => $first,
                'last' => $last,
                'full' => $full,
            ],
            fn ($value) => $value !== null && $value !== '',
        );
    }

    protected function checkoutContact(): array
    {
        $data = $this->checkoutFormData();
        $name = $this->checkoutNameParts($data);

        $email = $this->checkoutValue($data, 'email');
        if (! $email) {
            $email = $this->kirby->user()?->email();
        }

        $phone = $this->checkoutValue($data, 'phone', 'phone_number');
        $fullName =
            $name['full'] ??
            trim(
                strval($name['first'] ?? '').
                    ' '.
                    strval($name['last'] ?? ''),
            );
        $fullName = $fullName !== '' ? $fullName : null;

        return array_filter(
            [
                'email' => $email,
                'phone' => $phone,
                'name' => $fullName,
                'first_name' => $name['first'] ?? null,
                'last_name' => $name['last'] ?? null,
            ],
            fn ($value) => $value !== null && $value !== '',
        );
    }

    protected function checkoutAddress(
        string $prefix = '',
        ?array $data = null,
    ): array {
        $data ??= $this->checkoutFormData();

        $address = array_filter(
            [
                'first_name' => $this->checkoutValue(
                    $data,
                    $prefix.'first_name',
                    $prefix.'first',
                ),
                'last_name' => $this->checkoutValue(
                    $data,
                    $prefix.'last_name',
                    $prefix.'last',
                ),
                'company' => $this->checkoutValue($data, $prefix.'company'),
                'address1' => $this->checkoutValue(
                    $data,
                    $prefix.'address1',
                    $prefix.'address_1',
                ),
                'address2' => $this->checkoutValue(
                    $data,
                    $prefix.'address2',
                    $prefix.'address_2',
                ),
                'city' => $this->checkoutValue($data, $prefix.'city'),
                'state' => $this->checkoutValue($data, $prefix.'state'),
                'postal_code' => $this->checkoutValue(
                    $data,
                    $prefix.'postal_code',
                    $prefix.'zip',
                ),
                'country' => $this->checkoutValue(
                    $data,
                    $prefix.'country',
                    $prefix.'country_code',
                ),
                'phone' => $this->checkoutValue($data, $prefix.'phone'),
            ],
            fn ($value) => $value !== null && $value !== '',
        );

        $name = trim(
            strval($address['first_name'] ?? '').
                ' '.
                strval($address['last_name'] ?? ''),
        );
        if ($name !== '') {
            $address['name'] = $name;
        }

        return $address;
    }

    protected function checkoutHasBillingFields(?array $data = null): bool
    {
        $data ??= $this->checkoutFormData();
        foreach ($data as $key => $value) {
            $key = strval($key);
            if (! str_starts_with($key, 'billing_')) {
                continue;
            }
            if ($key === 'billing_same_as_shipping') {
                continue;
            }
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    protected function checkoutShippingAddress(): array
    {
        $data = $this->checkoutFormData();
        $address = $this->checkoutAddress('', $data);
        if (empty($address)) {
            return [];
        }

        $contact = $this->checkoutContact();
        if (! isset($address['first_name']) && isset($contact['first_name'])) {
            $address['first_name'] = $contact['first_name'];
        }
        if (! isset($address['last_name']) && isset($contact['last_name'])) {
            $address['last_name'] = $contact['last_name'];
        }
        if (! isset($address['phone']) && isset($contact['phone'])) {
            $address['phone'] = $contact['phone'];
        }
        if (! isset($address['name']) && isset($contact['name'])) {
            $address['name'] = $contact['name'];
        }

        return $address;
    }

    protected function checkoutBillingAddress(): array
    {
        $data = $this->checkoutFormData();
        $billingSame = $this->checkoutBool(
            $data,
            'billing_same_as_shipping',
            true,
        );
        if ($billingSame && $this->checkoutHasBillingFields($data)) {
            $billingSame = false;
        }

        $billing = $billingSame
            ? []
            : $this->checkoutAddress('billing_', $data);
        if (empty($billing) && $billingSame) {
            $billing = $this->checkoutShippingAddress();
        }

        return $billing;
    }

    protected function checkoutShippingRate(): ?float
    {
        $data = $this->checkoutFormData();
        $value = $this->checkoutValue(
            $data,
            'shipping_rate',
            'shipping_amount',
        );
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        return floatval($value);
    }

    protected function checkoutShippingMethod(): ?string
    {
        $data = $this->checkoutFormData();
        $value = $this->checkoutValue(
            $data,
            'shipping_method',
            'shipping_option',
        );

        return $value ?: null;
    }

    public function userData(string $key): mixed
    {
        return A::get($this->getUserData(), $key);
    }

    protected function freshUser(?User $user = null): ?User
    {
        $user ??= $this->kirby->user();
        if (! $user) {
            return null;
        }

        return $this->kirby()->user($user->email()) ?? $user;
    }

    public function getUserData(?User $user = null): array
    {
        $user = $this->freshUser($user);

        if (! $user || $user->isCustomer() === false) {
            return [];
        }

        $field = $this->name; // no prefix to align with KLUB

        return $user->$field()->isNotEmpty()
            ? Yaml::decode($user->$field()->value())
            : [];
    }

    public function setUserData(array $data, ?User $user): ?User
    {
        $user = $this->freshUser($user);
        $data = array_filter($data);

        if (empty($data) || ! $user || $user->isCustomer() === false) {
            return $user;
        }

        $data = array_merge($this->getUserData($user), $data);

        $updated = kirby()->impersonate('kirby', function () use ($user, $data) {
            $field = $this->name; // no prefix to align with KLUB

            return $user->update([
                $field => Yaml::encode($data),
            ]);
        });

        // fetch most current model
        return $this->freshUser($updated instanceof User ? $updated : $user);
    }

    public function removeUserData(string|array $keys, ?User $user = null): ?User
    {
        $user = $this->freshUser($user);

        if (! $user || $user->isCustomer() === false) {
            return $user;
        }

        if (is_string($keys)) {
            $keys = [$keys];
        }
        $keys = array_values(
            array_filter(
                array_map(fn ($key) => trim(strval($key)), $keys),
                fn ($key) => $key !== '',
            ),
        );
        if (empty($keys)) {
            return $user;
        }

        $data = $this->getUserData($user);
        if (empty($data)) {
            return $user;
        }

        foreach ($keys as $key) {
            unset($data[$key]);
        }

        $updated = kirby()->impersonate('kirby', function () use ($user, $data) {
            $field = $this->name; // no prefix to align with KLUB

            return $user->update([
                $field => empty($data) ? '' : Yaml::encode($data),
            ]);
        });

        // fetch most current model
        return $this->freshUser($updated instanceof User ? $updated : $user);
    }

    public function sync(ContentPageEnum|string|null $sync = null): int
    {
        $all = [ContentPageEnum::PRODUCTS->value];

        if (! $sync) {
            $sync = $all;
        }
        if ($sync instanceof ContentPageEnum) {
            $sync = [$sync->value];
        }
        if (is_string($sync)) {
            $sync = [$sync];
        }

        // only allow valid interfaces
        $sync = array_intersect($sync, $all);

        $t = microtime(true);

        foreach ($sync as $interface) {
            $this->read($interface, refresh: true);
        }

        return intval(round(($t - microtime(true)) * 1000));
    }

    public function cache(): Cache
    {
        return $this->kirby()->cache('bnomei.kart.'.$this->name);
    }

    public function updatedAt(ContentPageEnum|string|null $sync = null): string
    {
        $u = 'updatedAt';
        if ($sync instanceof ContentPageEnum) {
            $u .= '-'.$sync->value;
        } elseif (is_string($sync)) {
            $u .= '-'.$sync;
        }
        $u = $this->cache()->get($u);

        $formatted = $u
            ? (new Field(null, 'updatedAt', $u))->toDate(kart()->dateFormat())
            : '?';

        return is_string($formatted) ? $formatted : '?';
    }

    public function findImagesFromUrls(string|array $urls): array
    {
        if (empty($urls)) {
            return [];
        }

        if (is_string($urls)) {
            $urls = Str::contains($urls, ',') ? explode(',', $urls) : [$urls];
        }

        $urls = array_map(fn ($i) => trim($i), $urls);

        // media pool in the products page
        $images = $this->kirby()
            ->site()
            ->kart()
            ->page(ContentPageEnum::PRODUCTS)
            ->images();

        return array_filter(
            array_map(
                // fn ($url) => $this->kart()->option('products.page').'/'.F::filename($url), // simple but does not resolve change in extension
                fn ($url) => Str::startsWith($url, 'file://')
                    ? $url
                    : $images
                        ->filter('name', F::name($url))
                        ->first()
                        ?->uuid()
                        ->toString(), // slower but better results
                $urls,
            ),
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    protected function moneyValue(float|int $amount): string
    {
        return number_format(max(0, $amount), 2, '.', '');
    }

    public function findFilesFromUrls(string|array $urls): array
    {
        if (empty($urls)) {
            return [];
        }

        if (is_string($urls)) {
            $urls = Str::contains($urls, ',') ? explode(',', $urls) : [$urls];
        }

        $urls = array_map(fn ($i) => trim($i), $urls);

        // media pool in the products page
        $images = $this->kirby()
            ->site()
            ->kart()
            ->page(ContentPageEnum::PRODUCTS)
            ->files();

        return array_filter(
            array_map(
                // fn ($url) => $this->kart()->option('products.page').'/'.F::filename($url), // simple but does not resolve change in extension
                fn ($url) => Str::startsWith($url, 'file://')
                    ? $url
                    : $images
                        ->filter('name', F::name($url))
                        ->first()
                        ?->uuid()
                        ->toString(), // slower but better results
                $urls,
            ),
        );
    }

    public function portal(?string $returnUrl = null): ?string
    {
        return null;
    }

    public function products(): array
    {
        return $this->read('products');
    }

    protected function requireProductSyncOptions(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (trim(strval($this->option($key))) === '') {
                throw new ProductSyncException("{$this->title()} product sync requires bnomei.kart.providers.{$this->name}.$key.");
            }
        }
    }

    protected function sendProductSyncRequest(string $method, string $url, array $options): Remote
    {
        return $method === 'GET'
            ? Remote::get($url, $options)
            : Remote::post($url, $options);
    }

    /** @param Closure(): Remote $request */
    protected function productSyncJson(string $resource, Closure $request, ?string $listField = null): array
    {
        try {
            $remote = $request();
        } catch (ProductSyncException $e) {
            throw $e;
        } catch (Exception) {
            throw new ProductSyncException("Could not reach {$this->title()} to load $resource. Check the connection and try again.");
        }

        $status = $remote->code();
        // Never echo provider error bodies or transport messages; they can include credentials.
        if ($status === 401 || $status === 403) {
            throw new ProductSyncException("{$this->title()} denied access to $resource. Check the API credentials and their read permissions, then try again.");
        }
        if ($status !== 200) {
            throw new ProductSyncException("{$this->title()} could not load $resource (HTTP $status). Check the provider configuration and try again.");
        }

        // Decode as objects for validation so an empty JSON object is not mistaken for an empty list.
        $object = $remote->json(false);
        if (! $object instanceof stdClass || ($listField !== null && ! is_array($object->{$listField} ?? null))) {
            throw new ProductSyncException("{$this->title()} returned an invalid $resource response. Try syncing again.");
        }

        return $remote->json() ?? [];
    }

    public function read(string $interface, bool $refresh = false): array
    {
        if ($interface !== ContentPageEnum::PRODUCTS->value) {
            return [];
        }

        // static per request cache
        if ($refresh === false && is_array($data = A::get($this->cache, $interface))) {
            return $data;
        }

        // Expiry controls when to refresh, not when to discard the last good catalog.
        $expire = $this->kart->option('expire');
        $cache = $this->cache();
        $snapshot = $expire === null ? null : $cache->retrieve($interface);
        $cached = $snapshot?->value();
        if ($refresh === false && $snapshot !== null && is_array($cached)) {
            $expires = (new Value($cached, intval($expire), $snapshot->created()))->expires();
            if ($expires === null || $expires > time()) {
                return $this->cache[$interface] = $cached;
            }
        }

        $method = 'fetch'.ucfirst($interface);
        try {
            $data = $this->$method(); // concrete implementation
        } catch (ProductSyncException $e) {
            if ($refresh) {
                throw $e;
            }

            // With no successful snapshot, a cold read can still show local pages.
            return $this->cache[$interface] = is_array($cached) ? $cached : [];
        }

        if (
            ! $this->kirby()->environment()->isLocal() &&
            $this->kirby()
                ->plugin('bnomei/kart')
                ->license()
                ->status()
                ->value() !== 'active'
        ) {
            $data = array_slice($data, 0, 10);
        }

        if ($expire !== null) {
            $cache->set($interface, $data);
            if ($cached !== $data) {
                foreach (['products', 'categories', 'tags', 'variants'] as $derived) {
                    $this->kirby()->cache('bnomei.kart.'.$derived)->flush();
                }
            }
        }

        // update timestamp
        $this->cache[$interface] = $data;
        $t = str_replace('+00:00', '', Date::now()->toString());
        $cache->set('updatedAt', $t);
        $cache->set('updatedAt-'.$interface, $t);

        return $data;
    }

    public function checkout(): ?string
    {
        $this->kirby()
            ->session()
            ->set(
                'kart.redirect.success',
                $this->kart->option('successPage'), // if null will use order page after creation
            );

        $redirect = Router::get('redirect');
        $this->kirby()
            ->session()
            ->set(
                'kart.redirect.canceled',
                Router::safeRedirect(
                    is_string($redirect) ? $redirect : null,
                    '/',
                ),
            );

        // put stock into hold
        kart()->cart()->holdStock();

        $this->kirby()->trigger('kart.provider.'.$this->name.'.checkout');

        if (
            ! $this->kirby()->environment()->isLocal() &&
            $this->kirby()
                ->plugin('bnomei/kart')
                ->license()
                ->status()
                ->value() !== 'active'
        ) {
            return null;
        }

        return '/';
    }

    public function supportsWebhooks(): bool
    {
        return false;
    }

    public function handleWebhook(
        array $payload,
        array $headers = [],
    ): WebhookResult {
        return WebhookResult::ignored(
            'Webhooks not implemented for '.$this->name,
        );
    }

    protected function webhookCacheKey(string $eventId): string
    {
        return 'webhook.'.$eventId;
    }

    protected function isDuplicateWebhook(string $eventId): bool
    {
        return $this->cache()->get($this->webhookCacheKey($eventId)) !== null;
    }

    protected function rememberWebhook(string $eventId, int $days = 7): void
    {
        $this->cache()->set(
            $this->webhookCacheKey($eventId),
            true,
            $days * 24 * 60,
        );
    }

    public function canceled(): string
    {
        kirby()->trigger('kart.provider.'.$this->name.'.canceled');
        kart()->cart()->releaseStock();

        $target = $this->kirby()
            ->session()
            ->pull('kart.redirect.canceled', $this->kirby()->site()->url());

        return Router::safeRedirect(
            is_string($target) ? $target : null,
            $this->kirby()->site()->url(),
        );
    }

    public function completed(array $data = []): array
    {
        $checkout = kirby()
            ->session()
            ->get('bnomei.kart.checkout_form_data', []);

        return $this->completeWithCheckout($data, is_array($checkout) ? $checkout : []);
    }

    protected function completeWithCheckout(array $data, array $checkout): array
    {
        $completed = kart()->option('completed');
        if ($completed instanceof Closure) {
            $data = $completed($data, $checkout) ?? $data;
        }

        kirby()->trigger('kart.provider.'.$this->name.'.completed', [
            'data' => $data,
        ]);

        return $data;
    }

    public function paymentAccepted(array $data): bool
    {
        foreach (['paymentComplete', 'paymentAuthorized'] as $key) {
            if (filter_var(
                A::get($data, $key),
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            ) === true) {
                return true;
            }
        }

        return false;
    }

    public function fetchProducts(): array
    {
        return [];
    }
}
