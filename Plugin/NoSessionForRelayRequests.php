<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Plugin;

use AxiTrace\Tracking\Model\Relay\MagentoRelayAdapter;
use AxiTrace\Tracking\Model\Relay\MagentoRelayAdapterFactory;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Session\SessionStartChecker;

/**
 * A relay request of a visitor without a session starts none.
 *
 * On a page from the full page cache a new visitor has no session cookie yet, and the
 * SDK's relay request runs next to the shopper's own. Magento starts a session for
 * every controller (Magento\Customer\Model\App\Action\ContextPlugin): its cookie on
 * our answer, arriving after the one of an add to cart, replaced the session that
 * holds the cart. Magento keeps PayPal's return requests away from the session the
 * same way (Magento\Paypal\Plugin\TransparentSessionChecker).
 *
 * A visitor with a session keeps it: nothing new is sent then, and without it Magento
 * would take the visitor for a guest and delete the page cache's vary cookie.
 */
class NoSessionForRelayRequests
{
    /** Magento\Framework\App\Response\Http::COOKIE_VARY_STRING */
    private const VARY_COOKIE = 'X-Magento-Vary';

    public function __construct(
        private readonly HttpRequest $request,
        private readonly MagentoRelayAdapterFactory $adapterFactory,
        private readonly FailureGuard $guard,
    ) {
    }

    public function afterCheck(SessionStartChecker $subject, bool $result): bool
    {
        return $result && !$this->guard->run('checking for a relay request', $this->isRelayWithoutSession(...), false);
    }

    private function isRelayWithoutSession(): bool
    {
        return MagentoRelayAdapter::mayBeRelayRequest($this->request)
            && $this->request->getCookie((string) session_name(), null) === null
            && $this->request->getCookie(self::VARY_COOKIE, null) === null
            && $this->adapterFactory->create()->relayRequest($this->request) !== null;
    }
}
