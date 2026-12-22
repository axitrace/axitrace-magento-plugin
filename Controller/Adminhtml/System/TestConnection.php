<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Controller\Adminhtml\System;

use AxiTrace\Tracking\Model\Panel\ConnectionCheck;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Admin AJAX endpoint of the "Test Connection" and "Auto-Detect Domain" buttons:
 * POST /admin/axitrace/system/testconnection. See ConnectionCheck.
 */
class TestConnection extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'AxiTrace_Tracking::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly ConnectionCheck $check,
        private readonly FailureGuard $guard,
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $request = $this->getRequest();
        $answer = $this->guard->run('testing the connection', fn (): array => $this->check->run(
            (string) $request->getParam('workspace_public_key', ''),
            (string) $request->getParam('website', ''),
            (string) $request->getParam('store', '')
        )) ?? [
            'success' => false,
            'message' => (string) __('The connection could not be tested. Details are in var/log/axitrace.log.'),
            'domain'  => '',
        ];

        return $this->jsonFactory->create()->setData($answer);
    }
}
