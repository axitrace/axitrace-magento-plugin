<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Renders the "Auto-Detect Domain" button in the AxiTrace system config form.
 *
 * On click, asks the same admin controller as "Test Connection" and fills the
 * tracking_domain field when the workspace has its own tracking domain.
 */
class AutoDetectDomainButton extends Field
{
    /**
     * @var string
     */
    protected $_template = 'AxiTrace_Tracking::system/config/auto_detect_domain.phtml';

    public function __construct(
        Context $context,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $this->addData([
            'button_label' => __('Auto-Detect Domain'),
            'html_id'      => $element->getHtmlId(),
            'ajax_url'     => $this->getUrl('axitrace/system/testconnection', array_filter([
                'website' => (string) $this->getRequest()->getParam('website', ''),
                'store'   => (string) $this->getRequest()->getParam('store', ''),
            ])),
        ]);

        return $this->_toHtml();
    }
}
