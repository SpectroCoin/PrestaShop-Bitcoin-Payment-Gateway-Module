<?php
/**
 * SpectroCoin Module
 *
 * Copyright (C) 2014-2025 SpectroCoin
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU
 * General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software Foundation,
 * Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 *
 * @author SpectroCoin
 * @copyright 2014-2025 SpectroCoin
 * @license https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */
declare(strict_types=1);

namespace SpectroCoin\SCMerchantClient;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use PrestaShop\PrestaShop\Adapter\Configuration;
use SpectroCoin\SCMerchantClient\Exception\ApiError;
use SpectroCoin\SCMerchantClient\Exception\GenericError;
use SpectroCoin\SCMerchantClient\Http\CreateOrderRequest;
use SpectroCoin\SCMerchantClient\Http\CreateOrderResponse;

use GuzzleHttp\Exception\RequestException;
use InvalidArgumentException;
use Exception;

use RuntimeException;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/../vendor/autoload.php';

class SCMerchantClient
{
    private string $project_id;
    private string $client_id;
    private string $client_secret;
    private string $encryption_key;

    protected Client $http_client;

    protected Configuration $configuration;

    /**
     * Constructor
     *
     * @param string $project_id Project ID
     * @param string $client_id Client ID
     * @param string $client_secret Client Secret
     */
    public function __construct(string $project_id, string $client_id, string $client_secret)
    {
        $this->project_id = $project_id;
        $this->client_id = $client_id;
        $this->client_secret = $client_secret;

        $this->encryption_key = hash('sha256', _COOKIE_KEY_);
        $this->http_client = new Client([
            'headers' => [
                'User-Agent' => self::pluginUserAgent(),
            ],
        ]);
        $this->configuration = new Configuration();
    }

    /**
     * Create an order
     *
     * @param array $order_data Order data
     * @return CreateOrderResponse|ApiError|GenericError|null
     */
    public function createOrder(array $order_data)
    {
        $access_token_data = $this->getAccessTokenData();

        if (!$access_token_data || $access_token_data instanceof ApiError) {
            return $access_token_data;
        }

        try {
            $create_order_request = new CreateOrderRequest($order_data);
        } catch (\InvalidArgumentException $e) {
            return new GenericError($e->getMessage(), $e->getCode());
        }

        $order_payload = $create_order_request->toArray();
        $order_payload['projectId'] = $this->project_id;

        return $this->sendCreateOrderRequest(json_encode($order_payload));
    }

    /**
     * Send create order request
     *
     * @param string $order_payload JSON-encoded order payload
     * @return CreateOrderResponse|ApiError|GenericError
     */
    private function sendCreateOrderRequest(string $order_payload)
    {
        try {
            $response = $this->http_client->request('POST', Config::MERCHANT_API_URL . '/merchants/orders/create', [
                RequestOptions::HEADERS => [
                    'Authorization' => 'Bearer ' . $this->getAccessTokenData()['access_token'],
                    'Content-Type' => 'application/json',
                ],
                RequestOptions::BODY => $order_payload,
            ]);

            $body = json_decode($response->getBody()->getContents(), true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new \RuntimeException('Failed to parse JSON response: ' . json_last_error_msg());
            }

            $responseData = [
                'preOrderId' => $body['preOrderId'] ?? null,
                'orderId' => $body['orderId'] ?? null,
                'validUntil' => $body['validUntil'] ?? null,
                'payCurrencyCode' => $body['payCurrencyCode'] ?? null,
                'payNetworkCode' => $body['payNetworkCode'] ?? null,
                'receiveCurrencyCode' => $body['receiveCurrencyCode'] ?? null,
                'payAmount' => $body['payAmount'] ?? null,
                'receiveAmount' => $body['receiveAmount'] ?? null,
                'depositAddress' => $body['depositAddress'] ?? null,
                'memo' => $body['memo'] ?? null,
                'redirectUrl' => $body['redirectUrl'] ?? null,
            ];

            return new CreateOrderResponse($responseData);
        } catch (\InvalidArgumentException $e) {
            return new GenericError($e->getMessage(), $e->getCode());
        } catch (GuzzleException $e) {
            return new ApiError($e->getMessage(), $e->getCode());
        } catch (\Exception $e) {
            return new GenericError($e->getMessage(), $e->getCode());
        }
    }

    /**
     * Retrieves the current access token data
     *
     * @return array|null
     */
    public function getAccessTokenData()
    {
        $current_time = time();
        $encrypted_access_token_data = $this->configuration->get(Config::SPECTROCOIN_ACCESS_TOKEN_CONFIG_KEY);

        if ($encrypted_access_token_data) {
            $access_token_data = json_decode(Utils::DecryptAuthData($encrypted_access_token_data, $this->encryption_key), true);

            if ($this->isTokenValid($access_token_data, $current_time)) {
                return $access_token_data;
            }
        }

        return $this->refreshAccessToken($current_time);
    }

    /**
     * Refreshes the access token
     *
     * @param int $current_time Current timestamp
     * @return array|null
     * @throws GuzzleException
     */
    public function refreshAccessToken(int $current_time)
    {
        try {
            $response = $this->http_client->post(Config::AUTH_URL, [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->client_id,
                    'client_secret' => $this->client_secret,
                ],
            ]);

            $access_token_data = json_decode((string) $response->getBody(), true);

            if (!isset($access_token_data['access_token'], $access_token_data['expires_in'])) {
                return new ApiError('Invalid access token response');
            }

            $access_token_data['expires_at'] = $current_time + $access_token_data['expires_in'];

            return $access_token_data;
        } catch (GuzzleException $e) {
            return new ApiError($e->getMessage(), $e->getCode());
        }
    }

    /**
     * Checks if the current access token is valid
     *
     * @param array $access_token_data
     * @param int $current_time
     * @return bool
     */
    private function isTokenValid(array $access_token_data, int $current_time): bool
    {
        return isset($access_token_data['expires_at']) && $current_time < $access_token_data['expires_at'];
    }

        /**
     * Uses unique order's UUID and access token data to request GET /merchants/orders/{$id} and retrieve the data of the order in array format.
     * @param string $order_id
     * @param array $access_token_data
     * 
     * @return array|ApiError|GenericError The response array containing order details or an error object if an error occurs.
     */
    public function getOrderById(string $order_id)
    {
        try {
            $access_token_data = $this->getAccessTokenData();
            $response = $this->http_client->request(
                'GET',
                Config::MERCHANT_API_URL . '/merchants/orders/' . $order_id,
                [
                    RequestOptions::HEADERS => [
                        'Authorization' => 'Bearer ' . $access_token_data['access_token'],
                        'Content-Type'  => 'application/json',
                    ],
                ]
            );

            $order = json_decode($response->getBody()->getContents(), true);

            return $order;
        } catch (InvalidArgumentException $e) {
            return new GenericError($e->getMessage(), $e->getCode());
        } catch (RequestException $e) {
            return new ApiError($e->getMessage(), $e->getCode());
        } catch (Exception $e) {
            return new GenericError($e->getMessage(), $e->getCode());
        }
    }

    /**
     * Lists this project's orders whose orderId contains the given value, via
     * GET /merchants/orders.
     *
     * The search is a substring match, so callers must compare orderId (and
     * merchantProjectId) exactly before using a result.
     *
     * @param string $order_id The shop-side orderId the order was created with.
     *
     * @return array|ApiError|GenericError The orders found, or an error object if the request fails.
     */
    public function findOrdersByOrderId(string $order_id)
    {
        try {
            $access_token_data = $this->getAccessTokenData();
            if (!is_array($access_token_data) || empty($access_token_data['access_token'])) {
                return $access_token_data instanceof ApiError
                    ? $access_token_data
                    : new GenericError('Failed to get access token');
            }

            $response = $this->http_client->request(
                'GET',
                Config::MERCHANT_API_URL . '/merchants/orders',
                [
                    RequestOptions::HEADERS => [
                        'Authorization' => 'Bearer ' . $access_token_data['access_token'],
                        'Content-Type'  => 'application/json',
                    ],
                    RequestOptions::QUERY => [
                        'merchantProjectId' => $this->project_id,
                        'query' => $order_id,
                        'page' => 0,
                        'size' => 20,
                    ],
                ]
            );

            $page = json_decode($response->getBody()->getContents(), true);
            if (!is_array($page) || !isset($page['content']) || !is_array($page['content'])) {
                return new GenericError('Malformed order list response');
            }

            return $page['content'];
        } catch (RequestException $e) {
            return new ApiError($e->getMessage(), $e->getCode());
        } catch (Exception $e) {
            return new GenericError($e->getMessage(), $e->getCode());
        }
    }

    /** Platform this build of the client ships with. */
    private const PLUGIN_PLATFORM = 'PrestaShop';

    /** Bump with the release: this is what identifies the build server-side. */
    private const PLUGIN_VERSION = '2.1.9';

    /**
     * Identifies the plugin and its version on every API call, so the version
     * actually deployed across merchant installations is visible to us without
     * having to ask anyone.
     *
     * Carries no merchant or site identity: the request is already
     * authenticated, so the caller is known, and the shop URL is not ours to
     * volunteer.
     *
     * @return string
     */
    private static function pluginUserAgent()
    {
        return sprintf(
            'SpectroCoin-%s/%s (PHP/%s)',
            self::PLUGIN_PLATFORM,
            self::PLUGIN_VERSION,
            PHP_VERSION
        );
    }
}
