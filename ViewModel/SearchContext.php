<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\ViewModel;

use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Catalog\Model\Layer\Resolver;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Search\Model\QueryFactory;

/**
 * What the visitor searched for and what the shop found, for the AxiTrace SDK, which
 * sends the search and the clicks on its results.
 *
 * Read from the collection the product list of this page has already loaded, with its
 * layered navigation filters, order and page. A list that is not loaded (a search
 * service that fills the page in the browser, a cached product list, a search engine
 * that does not answer) is not loaded here either: the number is unknown then and left
 * out, never 0. Everything is the same for every visitor of the URL, so the page cache
 * may keep it.
 */
class SearchContext implements ArgumentInterface
{
    private const RESULTS_PAGE = 'catalogsearch_result_index';
    private const MAX_ITEMS = 100;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly QueryFactory $queryFactory,
        private readonly Resolver $layerResolver,
        private readonly FailureGuard $guard,
    ) {
    }

    /**
     * @return array<string, mixed>|null null on a page without a text search
     */
    public function getSearchPayload(): ?array
    {
        if ((string) $this->request->getFullActionName() !== self::RESULTS_PAGE) {
            return null;
        }

        $query = $this->queryFactory->get();
        $term = trim((string) $query->getQueryText());
        if ($term === '') {
            return null;
        }

        $payload = ['platform' => 'magento', 'term' => $term];
        $list = $this->guard->run('reading the search results', fn () => $this->loadedList());
        if ($list === null) {
            return $payload;
        }

        $total = $this->guard->run('reading the number of search results', static fn (): int => (int) $list->getSize());
        // "Minimum Search query length is 3" says that nothing was looked up, not that nothing was found.
        if ($total === null || ($total === 0 && $query->isQueryTextShort())) {
            return $payload;
        }
        $payload['total'] = $total;

        $items = $this->guard->run('reading the products of the search results', fn (): array => $this->items($list));

        return $items === null ? $payload : $payload + ['items' => $items];
    }

    private function loadedList(): ?Collection
    {
        $list = $this->layerResolver->get()->getProductCollection();

        return $list instanceof Collection && $list->isLoaded() ? $list : null;
    }

    /**
     * The products of this page in display order, each with the id of the pixel's product
     * view and the address the list links to. One product that cannot be read costs the
     * whole list: every position after it would be wrong.
     *
     * @return list<array{id: string, name: string, url: string}>
     */
    private function items(Collection $list): array
    {
        $items = [];
        foreach ($list->getItems() as $product) {
            if (count($items) === self::MAX_ITEMS) {
                break;
            }
            $id = (string) $product->getId();
            $url = (string) $product->getProductUrl();
            if ($id === '' || $url === '') {
                throw new \UnexpectedValueException('A product of the search results has no id or no address.');
            }
            $items[] = ['id' => $id, 'name' => (string) $product->getName(), 'url' => $url];
        }

        return $items;
    }
}
