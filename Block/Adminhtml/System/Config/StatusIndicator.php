<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Block\Adminhtml\System\Config;

use AxiTrace\Tracking\Api\EventLogRepositoryInterface;
use AxiTrace\Tracking\Model\Config\ModuleConfig;
use AxiTrace\Tracking\Model\Safety\FailureGuard;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Phrase;

/**
 * Renders a coloured status dot: whether purchases of this shop reach AxiTrace.
 *
 *   green - the last purchase was sent, nothing waits
 *   amber - nothing sent yet, no key saved, or the last purchase went with a note, e.g.
 *           without product costs because AxiTrace did not accept the secret key
 *   red   - purchases have been waiting for over 30 minutes (AxiTrace refuses them, or
 *           Magento cron does not run), or the module's table cannot be read
 */
class StatusIndicator extends Field
{
    private const GREEN = '#28a745';
    private const AMBER = '#d4a017';
    private const RED   = '#dc3545';

    /** The cron sends every minute; one that waits longer than this is not on its way. */
    private const STUCK_AFTER_MINUTES = 30;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly EventLogRepositoryInterface $eventLogRepo,
        private readonly ModuleConfig $config,
        private readonly FailureGuard $guard,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        [$color, $label] = $this->guard->run('reading the connection status', fn (): array => $this->status(), [
            self::RED,
            __('The status could not be read. If the module was just installed or updated, run bin/magento setup:upgrade. Details are in var/log/axitrace.log.'),
        ]);

        return sprintf(
            '<span style="display:inline-block;width:10px;height:10px;border-radius:50%%;background:%s;margin-right:8px;vertical-align:middle"></span><span style="vertical-align:middle">%s</span>',
            $color,
            $this->_escaper->escapeHtml((string) $label)
        );
    }

    /**
     * @return array{string, Phrase}
     */
    private function status(): array
    {
        $storeId = $this->scopeStoreId();
        if ($this->config->hasUnreadableKey($storeId)) {
            return [self::RED, __('A saved key cannot be decrypted, for example after the shop was copied to another server. Enter the workspace public key and the secret key again and save.')];
        }
        if ($this->config->getWorkspacePublicKey($storeId) === '') {
            return [self::AMBER, __('No workspace public key is saved for this scope, so nothing is tracked.')];
        }
        if (!$this->config->isEnabled($storeId)) {
            return [self::AMBER, __('Tracking is off: set Enable AxiTrace tracking to Yes and save.')];
        }

        $stuck = $this->eventLogRepo->findOldestStuck(self::STUCK_AFTER_MINUTES);
        if ($stuck !== null) {
            $since = (string) $stuck->getData('created_at');
            $error = trim((string) $stuck->getData('last_error'));

            return [self::RED, $error === ''
                ? __('Purchases are waiting since %1 (UTC) and are not being sent. Magento cron does not seem to run; check it with your hosting.', $since)
                : __('Purchases are waiting since %1 (UTC). Last error: %2. AxiTrace tries again automatically.', $since, $error)];
        }

        $last = $this->eventLogRepo->findLastSuccess();
        $sentAt = $last?->getSentAt();
        if ($last === null || $sentAt === null) {
            return [self::AMBER, __('No purchases sent yet. The first paid order appears here within a few minutes.')];
        }

        $note = trim((string) $last->getData('last_error'));
        if ($note !== '') {
            return [self::AMBER, __('Connected, but check your settings: %1', $note)];
        }

        $minutesAgo = intdiv(max(0, time() - (int) strtotime($sentAt . ' UTC')), 60);

        return [self::GREEN, match (true) {
            $minutesAgo <= 1  => __('Connected - last purchase sent just now'),
            $minutesAgo < 120 => __('Connected - last purchase sent %1 minutes ago', $minutesAgo),
            default           => __('Connected - last purchase sent %1 (UTC)', $sentAt),
        }];
    }

    private function scopeStoreId(): ?int
    {
        $store = (string) $this->getRequest()->getParam('store', '');

        if ($store !== '') {
            return (int) $this->_storeManager->getStore($store)->getId();
        }
        $website = (string) $this->getRequest()->getParam('website', '');

        // The settings of a website are read through its default store view.
        return $website === '' ? null : $this->storeOfWebsite($website);
    }

    private function storeOfWebsite(string $website): ?int
    {
        $group = $this->_storeManager->getGroup($this->_storeManager->getWebsite($website)->getDefaultGroupId());
        $storeId = (int) $group->getDefaultStoreId();

        return $storeId === 0 ? null : $storeId;
    }
}
