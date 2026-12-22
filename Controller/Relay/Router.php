<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Controller\Relay;

use AxiTrace\Tracking\Model\Relay\MagentoRelayAdapter;
use AxiTrace\Tracking\Model\Relay\MagentoRelayAdapterFactory;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;

/**
 * Storefront router of the shop-domain relay (etc/frontend/di.xml, sort order 15:
 * before the URL rewrite and the standard router).
 *
 * Matches only a request to a store view's home URL that carries the installation's
 * relay query parameter (`/?<param>=c|s|l|k`, MagentoRelayAdapter::relayRequest)
 * and hands it to Endpoint. Every other request returns null at once and goes on
 * to the next router untouched: a request without a query key from the relay pool
 * never builds the adapter nor reads the stored credentials, and a failure while matching is "no match".
 */
class Router implements RouterInterface
{
    public function __construct(
        private readonly ActionFactory $actionFactory,
        private readonly MagentoRelayAdapterFactory $adapterFactory,
        private readonly FailureGuard $guard,
    ) {
    }

    public function match(RequestInterface $request): ?ActionInterface
    {
        if (!$request instanceof HttpRequest) {
            return null;
        }

        return $this->guard->run('matching a relay request', fn (): ?ActionInterface => $this->endpointFor($request));
    }

    private function endpointFor(HttpRequest $request): ?ActionInterface
    {
        if (!MagentoRelayAdapter::mayBeRelayRequest($request) || $this->adapterFactory->create()->relayRequest($request) === null) {
            return null;
        }

        $request->setModuleName('axitrace')
            ->setControllerName('relay')
            ->setActionName('endpoint');
        $request->setRouteName('axitrace');

        return $this->actionFactory->create(Endpoint::class);
    }
}
