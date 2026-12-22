<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Controller\Adminhtml\System;

use AxiTrace\Tracking\Model\Domain\DomainStatusMessages;
use AxiTrace\Tracking\Model\Domain\StoreDomainClaimer;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Admin AJAX endpoint: POST /admin/axitrace/system/verifystoredomain.
 *
 * Claims every storefront host again right away (the "Verify store domain"
 * button) and returns the status lines the configuration page shows.
 */
class VerifyStoreDomain extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'AxiTrace_Tracking::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly StoreDomainClaimer $claimer,
        private readonly DomainStatusMessages $messages,
        private readonly FailureGuard $guard,
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        // Without `lines` the button shows "could not be verified".
        $lines = $this->guard->run(
            'verifying the store domain',
            fn (): array => $this->messages->lines($this->claimer->claim())
        );

        return $this->jsonFactory->create()->setData(
            $lines === null ? ['success' => false] : ['success' => true, 'lines' => $lines]
        );
    }
}
