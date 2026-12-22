<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Controller\Relay;

use AxiTrace\Tracking\Model\Relay\Core\RelayHandler;
use AxiTrace\Tracking\Model\Relay\Core\RelayResponse;
use AxiTrace\Tracking\Model\Relay\MagentoRelayAdapter;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

/**
 * Answers one shop-domain relay request matched by Router with the shared relay
 * core (RelayHandler): `c` and `l` are GET, `s` and `k` POST (decision A15), the
 * core refuses anything else (400 unknown op, 405 wrong method).
 *
 * Public machine endpoint of the browser SDK: no session, login or form key. The
 * SDK's POSTs carry no form key, so CSRF validation is not applied; the relay
 * changes nothing in the shop and only forwards to the configured AxiTrace
 * ingestion. The answer carries the core's own Cache-Control (never cacheable for
 * `s` and `k`, which may set cookies).
 */
class Endpoint implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly HttpRequest $request,
        private readonly RawFactory $rawFactory,
        private readonly MagentoRelayAdapter $adapter,
        private readonly RelayHandler $handler,
        private readonly FailureGuard $guard,
    ) {
    }

    public function execute(): Raw
    {
        $answer = $this->guard->run('relaying an SDK request', function (): RelayResponse {
            $relayRequest = $this->adapter->relayRequest($this->request);

            return $relayRequest === null
                ? RelayResponse::error(404, 'relay_off')
                : $this->handler->handle($relayRequest);
        }) ?? RelayResponse::error(503, 'relay_failed');

        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($answer->status);
        $result->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        foreach ($answer->headers as [$name, $value]) {
            // Several Set-Cookie lines must all survive; every other header replaces.
            $result->setHeader($name, $value, strcasecmp($name, 'Set-Cookie') !== 0);
        }
        $result->setContents($answer->body);

        return $result;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
