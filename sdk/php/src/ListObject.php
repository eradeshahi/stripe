<?php

namespace BillingPlatform\Sdk;

use Generator;
use InvalidArgumentException;
use LogicException;
use Traversable;

/**
 * `{object: "list", data, has_more, url}` and `{object: "search_result", data, has_more, next_page}`.
 * Iterating gives the current page; `autoPagingIterator()` walks every page.
 */
class ListObject extends BillingObject
{
    private ?BillingClient $client = null;

    private string $path = '';

    /** @var array<string, mixed> */
    private array $params = [];

    /** @var array<string, mixed> */
    private array $opts = [];

    /**
     * @internal Lists nested in an object page through the `url` the API gave them.
     *
     * @param  array<string, mixed>  $opts
     */
    public function bind(?BillingClient $client, array $opts = []): void
    {
        $this->client = $client;
        $this->opts = $opts;
        $url = (string) ($this->values['url'] ?? '');

        if ($url !== '') {
            $this->path = (string) strtok($url, '?');
            parse_str((string) parse_url($url, PHP_URL_QUERY), $this->params);
        }
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $opts
     */
    public function setRequest(BillingClient $client, string $path, array $params, array $opts): void
    {
        [$this->client, $this->path, $this->params, $this->opts] = [$client, $path, $params, $opts];
    }

    /** @return list<mixed> */
    public function data(): array
    {
        return $this->values['data'] ?? [];
    }

    public function hasMore(): bool
    {
        return (bool) ($this->values['has_more'] ?? false);
    }

    public function getIterator(): Traversable
    {
        yield from $this->data();
    }

    public function count(): int
    {
        return count($this->data());
    }

    /** Fetches the page after this one, keeping the filters and limit of the original request. */
    public function nextPage(): self
    {
        if (! $this->client || $this->path === '') {
            throw new LogicException('This list cannot fetch further pages: it was not created by a request.');
        }

        $params = $this->params;

        if (($this->values['object'] ?? '') === 'search_result') {
            $params['page'] = $this->values['next_page'] ?? throw new LogicException('There is no next page.');
        } else {
            $data = $this->data();
            $last = $data === [] ? null : $data[array_key_last($data)];
            $id = $last['id'] ?? null;

            if ($id === null) {
                throw new LogicException('Cannot page: the last item has no id.');
            }

            unset($params['ending_before']);
            $params['starting_after'] = $id;
        }

        $page = $this->client->request('GET', $this->path, $params, $this->opts);

        return $page instanceof self ? $page : throw new LogicException('The API did not return a list.');
    }

    /** @return Generator<int, mixed> every item of every page, fetching pages lazily */
    public function autoPagingIterator(): Generator
    {
        if (isset($this->params['ending_before'])) {
            throw new InvalidArgumentException('Auto-pagination only walks forward: drop ending_before.');
        }

        $page = $this;

        while (true) {
            yield from $page->data();

            if (! $page->hasMore() || $page->data() === []) {
                return;
            }

            $page = $page->nextPage();
        }
    }
}
