<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\Panel;

use Magento\Framework\App\State;

/**
 * Addresses of the AxiTrace panel, https://axitrace.com. It is a different host from
 * the API base URL of the configuration (stat.axitrace.com), which takes events and
 * serves nothing under /api/public.
 *
 * The only exception is a developer override for a local AxiTrace: in developer mode
 * AXITRACE_DEV_ADMIN_BASE_URL may hold a bare http(s) origin (no path, query or
 * whitespace), e.g. http://velitrack-admin:8000. A store in production or default mode
 * never reads the variable.
 */
class PanelUrl
{
    public const BASE_URL = 'https://axitrace.com';

    public const ENV_DEV_ADMIN_BASE_URL = 'AXITRACE_DEV_ADMIN_BASE_URL';

    public function __construct(private readonly State $appState)
    {
    }

    /**
     * @param string $path Absolute path, e.g. "/api/public/store-domains/claim".
     */
    public function to(string $path): string
    {
        return $this->baseUrl() . $path;
    }

    private function baseUrl(): string
    {
        if ($this->appState->getMode() !== State::MODE_DEVELOPER) {
            return self::BASE_URL;
        }

        $override = getenv(self::ENV_DEV_ADMIN_BASE_URL);
        $override = is_string($override) ? rtrim(trim($override), '/') : '';

        return preg_match('~^https?://[^\s/?#]+$~i', $override) === 1 ? $override : self::BASE_URL;
    }
}
