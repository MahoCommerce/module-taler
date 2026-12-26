<?php

/**
 * SPDX-FileCopyrightText: 2026 Maho <https://mahocommerce.com>
 * SPDX-License-Identifier: OSL-3.0
 * @package Maho_Taler
 */

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * An API client that gets one canned response and needs no Mage application.
 */
function talerApiWithResponse(string $body, int $statusCode): Maho_Taler_Model_Api
{
    return new class ($body, $statusCode) extends Maho_Taler_Model_Api {
        public function __construct(private string $body, private int $statusCode)
        {
            parent::__construct();
        }

        #[\Override]
        protected function _createHttpClient(): HttpClientInterface
        {
            return new MockHttpClient(new MockResponse($this->body, ['http_code' => $this->statusCode]));
        }

        #[\Override]
        protected function _getHelper(): Maho_Taler_Helper_Data
        {
            return new class extends Maho_Taler_Helper_Data {
                #[\Override]
                public function getApiBaseUrl(?int $storeId = null): string
                {
                    return 'https://backend.example.com';
                }

                #[\Override]
                public function getApiToken(?int $storeId = null): string
                {
                    return '';
                }

                #[\Override]
                public function log(string $message, \Monolog\Level $level = Mage::LOG_INFO, ?int $storeId = null): void {}

                #[\Override]
                public function __(string|array ...$args): string
                {
                    return sprintf(...$args);
                }
            };
        }
    };
}

function talerCatch(callable $call): ?\Throwable
{
    try {
        $call();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}

test('not-found errors are catchable as the generic Maho exception', function (): void {
    // Cron/refund flows rely on catching the specific 404 exception while
    // generic \Throwable handlers keep working.
    expect(new Maho_Taler_Model_Api_NotFoundException('gone'))
        ->toBeInstanceOf(Mage_Core_Exception::class);
});

test('accepts the store id via constructor args like Mage::getModel passes it', function (): void {
    $api = new Maho_Taler_Model_Api(['store_id' => '3']);
    expect($api)->toBeInstanceOf(Maho_Taler_Model_Api::class)
        ->and($api->setStoreId(5))->toBe($api);
});

test('a response that is not JSON is a Maho error with the HTTP status, never a not-found', function (int $statusCode): void {
    // The cron cancels an order on the not-found exception, so an HTML 404
    // from a proxy must not look like one.
    $api = talerApiWithResponse('<html><body>nginx</body></html>', $statusCode);
    $error = talerCatch(fn() => $api->getOrder('order-1'));

    expect($error)->toBeInstanceOf(Mage_Core_Exception::class)
        ->not->toBeInstanceOf(Maho_Taler_Model_Api_NotFoundException::class)
        ->and($error?->getMessage())->toContain("HTTP {$statusCode}");
})->with([200, 404, 502, 504]);

test('a JSON 404 from the backend is a not-found', function (): void {
    $api = talerApiWithResponse('{"code": 2005, "hint": "The proposal is not known to the backend."}', 404);

    expect(talerCatch(fn() => $api->getOrder('order-1')))
        ->toBeInstanceOf(Maho_Taler_Model_Api_NotFoundException::class);
});
