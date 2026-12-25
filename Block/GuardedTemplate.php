<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Block;

use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * Storefront block whose failure leaves an empty place, never a broken page.
 *
 * Magento itself catches only \Exception while it renders a block; an \Error (a
 * TypeError from a price plugin, a call on null) becomes HTTP 500 for the shopper.
 * Output buffers a failed template left open are closed, so nothing of it reaches the
 * page.
 */
class GuardedTemplate extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        protected readonly FailureGuard $guard,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return string
     */
    protected function _toHtml()
    {
        $bufferLevel = ob_get_level();
        $html = $this->guard->run('rendering ' . (string) $this->getNameInLayout(), fn () => parent::_toHtml());

        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }

        return is_string($html) ? $html : '';
    }

    /**
     * JSON that is safe inside an inline script and never fails on a broken product
     * name: invalid UTF-8 is substituted, INF and NAN become 0.
     */
    protected function inlineJson(mixed $data, int $flags = 0): string
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE
                | JSON_PARTIAL_OUTPUT_ON_ERROR | $flags
        );

        return is_string($json) ? $json : 'null';
    }
}
