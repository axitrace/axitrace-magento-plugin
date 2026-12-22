<?php

declare(strict_types=1);

namespace AxiTrace\Tracking\Model\HttpClient;

use Magento\Framework\HTTP\Client\Curl;

/**
 * Magento's Curl client takes the status of a request from the first status line it sees.
 * "100 Continue", or the "200 Connection established" of a proxy, would then hide the real
 * answer: a delivered purchase would count as failed, a refused one as delivered.
 */
final class SingleResponse
{
    public static function enforce(Curl $curl): void
    {
        $curl->addHeader('Expect', '');
        $curl->setOption(CURLOPT_SUPPRESS_CONNECT_HEADERS, true);
    }
}
