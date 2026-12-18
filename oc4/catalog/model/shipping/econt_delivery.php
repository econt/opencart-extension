<?php

namespace Opencart\Catalog\Model\Extension\EcontDeliveryOc4\Shipping;

/**
 * Econt Delivery Model - OpenCart 4
 * 
 * Handles shipping quotes and order preparation for Econt delivery
 */
class EcontDelivery extends \Opencart\System\Engine\Model {

    /**
     * Get shipping quote for Econt delivery
     * 
     * @param array $address Shipping address
     * @return array Shipping quote data
     */
    public function getQuote(array $address): array {
        $this->load->language('extension/econt_delivery_oc4/shipping/econt_delivery');

        // Check geo zone restriction
        $geoZoneId = (int)$this->config->get('shipping_econt_delivery_geo_zone_id');

        if ($geoZoneId !== 0 && !empty($address['country_id']) && !empty($address['zone_id'])) {
            $result = $this->db->query("
                SELECT COUNT(z.zone_to_geo_zone_id) AS zoneIdsCount
                FROM " . DB_PREFIX . "zone_to_geo_zone AS z
                WHERE TRUE
                    AND z.geo_zone_id = " . (int)$geoZoneId . "
                    AND z.country_id = " . (int)$address['country_id'] . "
                    AND z.zone_id IN (0, " . (int)$address['zone_id'] . ")
                LIMIT 1
            ");

            if ((int)$result->row['zoneIdsCount'] <= 0) {
                return [];
            }
        }

        // Calculate shipping price (will be 0 initially, updated after address selection)
        $shippingPrice = $this->calculateShippingPrice();

        return [
            'code' => 'econt_delivery',
            'name' => $this->language->get('text_delivery_method_title'),
            'quote' => [
                'econt_delivery' => [
                    'code' => 'econt_delivery.econt_delivery',
                    'name' => $this->language->get('text_delivery_method_description'),
                    'cost' => $shippingPrice,
                    'tax_class_id' => 0,
                    'text' => $this->currency->format($shippingPrice, $this->session->data['currency'])
                ]
            ],
            'sort_order' => (int)$this->config->get('shipping_econt_delivery_sort_order'),
            'error' => false
        ];
    }

    /**
     * Put the shipping prices from the Econt server in the data from the Econt form
     *
     * The prices in the form data come from the browser, so they are not trusted. The server asks
     * OrdersService.getPrice with the order total, weight and currency that the form gets. Econt has no getPrice for
     * the Econt Pay price, so that one is kept only between the prices without and with cash on delivery
     * (Econt blocks the Econt Pay amount with its own price anyway).
     *
     * The Econt form keeps its customer info id when the customer changes the address in it, so the address from the
     * form is in the cache key too, and $fresh asks Econt even if the prices are in the cache.
     *
     * When Econt does not allow cash on delivery (e.g. above the legal limit for cash payments), the price without it
     * is kept, shipping_price_cod and shipping_price_cod_e are null and shipment_error_cod has the reason from Econt:
     * the order is possible only with a payment method without cash on delivery (see getCodError()).
     *
     * @param array $customerInfo Data from the Econt form
     * @param bool $fresh Ask Econt even if the prices are in the cache
     * @return array|null The data with the server prices, or null if the prices cannot be checked
     */
    public function withServerPrices(array $customerInfo, bool $fresh = false): ?array {
        $customerInfoId = trim((string)($customerInfo['id'] ?? ''));

        if ($customerInfoId === '') {
            return null;
        }

        $orderTotal = round($this->getOrderTotal(), 2);
        $orderWeight = round((float)$this->cart->getWeight(), 3);
        $currency = $this->session->data['currency'] ?? $this->config->get('config_currency');

        // One request to Econt per address and cart, not on every step of the checkout
        $cacheKey = md5(implode('|', [$customerInfoId, $this->addressKey($customerInfo), $orderTotal, $orderWeight, $currency]));
        $prices = $fresh ? null : ($this->session->data['econt_delivery_server_prices'][$cacheKey] ?? null);

        if (!$prices) {
            $price = $this->getEcontPrice($customerInfoId, $orderTotal, $orderWeight, $currency, false);

            if ($price === null) {
                return null;
            }

            // Like the Econt form: an order without a total has no cash on delivery
            $codError = '';
            $priceCod = $orderTotal > 0 ? $this->getEcontPrice($customerInfoId, $orderTotal, $orderWeight, $currency, true, $codError) : $price;

            if ($priceCod === null && $codError === '') {
                $this->load->language('extension/econt_delivery_oc4/shipping/econt_delivery');
                $codError = $this->language->get('err_cod_price');
            }

            $prices = ['shipping_price' => $price, 'shipping_price_cod' => $priceCod, 'cod_error' => $priceCod === null ? $codError : ''];
            $this->session->data['econt_delivery_server_prices'] = [$cacheKey => $prices];
        }

        $customerInfo['shipping_price'] = $prices['shipping_price'];
        unset($customerInfo['shipment_error_cod']);

        if ($prices['shipping_price_cod'] === null) {
            $customerInfo['shipping_price_cod'] = null;
            $customerInfo['shipping_price_cod_e'] = null;
            $customerInfo['shipment_error_cod'] = $prices['cod_error'] ?? '';

            return $customerInfo;
        }

        $minPrice = min($prices['shipping_price'], $prices['shipping_price_cod']);
        $maxPrice = max($prices['shipping_price'], $prices['shipping_price_cod']);
        $priceCodE = round((float)($customerInfo['shipping_price_cod_e'] ?? $maxPrice), 2);

        $customerInfo['shipping_price_cod'] = $prices['shipping_price_cod'];
        $customerInfo['shipping_price_cod_e'] = min(max($priceCodE, $minPrice), $maxPrice);

        return $customerInfo;
    }

    /**
     * Why Econt does not allow cash on delivery (and Econt Pay, which Econt sends with cash on delivery too) for the
     * data from the Econt form after withServerPrices()
     *
     * @param array|null $customerInfo
     * @param string $paymentCode Payment code without the method ('cod', not 'cod.cod')
     * @return string Message for the customer, empty if the payment method is possible
     */
    public function getCodError(?array $customerInfo, string $paymentCode): string {
        if (!$customerInfo || !in_array($paymentCode, ['cod', 'econt_payment'], true)) {
            return '';
        }

        $this->load->language('extension/econt_delivery_oc4/shipping/econt_delivery');
        $reason = is_string($customerInfo['shipment_error_cod'] ?? null) ? trim($customerInfo['shipment_error_cod']) : '';

        if ($reason === '' && array_key_exists('shipping_price_cod', $customerInfo) && $customerInfo['shipping_price_cod'] === null) {
            $reason = $this->language->get('err_cod_price');
        }

        return $reason === '' ? '' : sprintf($this->language->get('err_cod_not_possible'), $reason);
    }

    /**
     * The address fields of the data from the Econt form, for the cache key of the prices
     *
     * @param array $customerInfo
     * @return string
     */
    private function addressKey(array $customerInfo): string {
        $address = [];

        foreach (['country_code', 'city_name', 'post_code', 'office_code', 'address', 'zip'] as $field) {
            $address[] = is_scalar($customerInfo[$field] ?? null) ? (string)$customerInfo[$field] : '';
        }

        return implode('|', $address);
    }

    /**
     * Shipping price (receiverDueAmount) from OrdersService.getPrice. Without an order number Econt calculates it
     * on a temporary order and does not save anything.
     *
     * @param string $error Set to the message from Econt when there is no price
     * @return float|null Null on a connection error or an error from Econt
     */
    private function getEcontPrice(string $customerInfoId, float $orderTotal, float $orderWeight, string $currency, bool $cod, string &$error = ''): ?float {
        $this->load->model('setting/setting');
        $settings = $this->model_setting_setting->getSetting('shipping_econt_delivery');

        if (empty($settings['shipping_econt_delivery_system_url']) || empty($settings['shipping_econt_delivery_private_key'])) {
            return null;
        }

        $this->load->language('extension/econt_delivery_oc4/shipping/econt_delivery');
        $request = [
            'cod' => $cod,
            'currency' => $currency,
            'customerInfo' => ['id' => $customerInfoId],
            'items' => [[
                'name' => $this->language->get('text_econt_delivery_order'),
                'count' => 1,
                'totalPrice' => $orderTotal,
                'totalWeight' => $orderWeight
            ]]
        ];

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $settings['shipping_econt_delivery_system_url'] . '/services/OrdersService.getPrice.json');
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: ' . $settings['shipping_econt_delivery_private_key']
        ]);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($request));
        curl_setopt($curl, CURLOPT_TIMEOUT, 6);
        $response = curl_exec($curl);
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        $result = is_string($response) ? json_decode($response, true) : null;

        if ($httpCode !== 200 || !isset($result['receiverDueAmount']) || !is_numeric($result['receiverDueAmount'])) {
            $this->log->write(sprintf('Econt Delivery: getPrice failed [%d] %s %s', $httpCode, $curlError, $result['message'] ?? ''));
            $error = is_string($result['message'] ?? null) ? trim(strip_tags($result['message'])) : '';
            return null;
        }

        return round((float)$result['receiverDueAmount'], 2);
    }

    /**
     * Calculate shipping price based on selected address and payment method
     * 
     * @return float Shipping price
     */
    public function calculateShippingPrice(): float {
        if (!isset($this->session->data['econt_delivery']['customer_info'])) {
            return 0.00;
        }

        $customerInfo = $this->session->data['econt_delivery']['customer_info'];

        if (empty($customerInfo)) {
            return 0.00;
        }

        // The prices follow the cart: a changed cart is asked from Econt again (otherwise they come from the cache)
        $checked = $this->withServerPrices($customerInfo);
        if ($checked) {
            $customerInfo = $this->session->data['econt_delivery']['customer_info'] = $checked;
        }

        // Default shipping price
        $shippingPrice = (float)($customerInfo['shipping_price'] ?? 0);

        // Adjust price based on payment method. Without a price with cash on delivery (Econt does not allow it, e.g.
        // above the legal limit for cash payments) the price without it is shown; the order with it is not confirmed.
        if (isset($this->session->data['payment_method']['code'])) {
            // 'cod' up to OpenCart 4.0.1, 'cod.cod' from 4.0.2
            $paymentCode = explode('.', $this->session->data['payment_method']['code'])[0];

            switch ($paymentCode) {
                case 'cod':
                    $shippingPrice = (float)($customerInfo['shipping_price_cod'] ?? $shippingPrice);
                    break;
                case 'econt_payment':
                    $shippingPrice = (float)($customerInfo['shipping_price_cod_e'] ?? $shippingPrice);
                    break;
            }
        }

        return round($shippingPrice, 2);
    }

    /**
     * Get order total for Econt API (excluding shipping)
     * 
     * @return float Order total
     */
    public function getOrderTotal(): float {
        $this->load->model('checkout/cart');

        $totals = [];
        $taxes = $this->cart->getTaxes();
        $total = 0;

        // The totals of OpenCart itself (sub-total, taxes, coupons, ...), as in checkout/confirm.
        // The OpenCart 3 way (extension/total/<code>, getTotal($total_data)) finds no totals in OpenCart 4, so the
        // order total was always 0. The call goes through a closure because the proxy cannot pass by reference.
        ($this->model_checkout_cart->getTotals)($totals, $taxes, $total);

        // Sum all totals except shipping and final total
        return array_reduce($totals, function($sum, $currentRow) {
            
            if (!in_array($currentRow['code'], ['shipping', 'total'])) {
                $sum += $currentRow['value'];
            }
            return $sum;
        }, 0);
    }

    /**
     * Prepare order data for Econt API
     * 
     * @param int $orderId Order ID
     * @param bool $unconfirmed Also an order without a status yet (Econt Pay creates the payment before the order
     *                          gets its first status)
     * @return array|null Prepared order data or null on failure
     */
    public function prepareOrder(int $orderId = 0, bool $unconfirmed = false): ?array {
        if ($orderId <= 0 && isset($this->session->data['order_id'])) {
            $orderId = (int)$this->session->data['order_id'];
        }

        if ($orderId <= 0) {
            return null;
        }

        $this->load->model('checkout/order');
        $this->load->language('extension/econt_delivery_oc4/shipping/econt_delivery');

        $orderData = $this->model_checkout_order->getOrder($orderId);

        if (empty($orderData) || $orderData['shipping_method']['code'] !== 'econt_delivery.econt_delivery') {
            return null;
        }

        if ($orderData['order_status_id'] == 0 && !$unconfirmed) {
            return null;
        }

        $this->load->model('localisation/order_status');
        $orderStatus = $this->model_localisation_order_status->getOrderStatus($orderData['order_status_id']);

        // Get customer info from database
        $customerInfoResult = $this->db->query("
            SELECT ci.customer_info, ci.payment_token
            FROM " . DB_PREFIX . "econt_delivery_customer_info AS ci
            WHERE ci.id_order = " . (int)$orderId . "
            LIMIT 1
        ");

        if (!$customerInfoResult->num_rows) {
            return null;
        }

        $customerInfo = json_decode($customerInfoResult->row['customer_info'] ?? '{}', true);
        $paymentToken = trim($customerInfoResult->row['payment_token'] ?? '');

        if (empty($customerInfo['id'])) {
            return null;
        }

        // Prepare order for Econt API
        $order = [
            'customerInfo' => [
                'id' => $customerInfo['id']
            ],
            'orderNumber' => $orderId,
            'shipmentDescription' => sprintf("%s #%d", $this->language->get('text_econt_delivery_order'), $orderId),
            'status' => $orderStatus['name'] ?? 'Processing status',
            'orderTime' => $orderData['date_added'],
            'currency' => $orderData['currency_code'],
            'cod' => in_array($orderData['payment_method']['code'], ['cod.cod', 'econt_payment.econt_payment']) ? 1 : 0,
            'partialDelivery' => 1,
            'paymentToken' => $paymentToken,
            'items' => []
        ];

        // Get order products
        $productTotal = 0;
        $dbp = DB_PREFIX;
        
        $orderProducts = $this->db->query("
            SELECT
                op.*,
                p.weight + COALESCE(SUM(IF(ov.weight_prefix = '-', -ov.weight, ov.weight)), 0) as weight,
                p.weight_class_id,
                p.shipping
            FROM {$dbp}order_product op
            JOIN {$dbp}product p ON p.product_id = op.product_id
            LEFT JOIN {$dbp}order_option oo ON oo.order_id = op.order_id AND oo.order_product_id = op.order_product_id
            LEFT JOIN {$dbp}product_option_value ov ON ov.product_option_value_id = oo.product_option_value_id
            WHERE op.order_id = " . (int)$orderId . "
            GROUP BY op.order_product_id
        ");

        if ($orderProducts->num_rows) {
            // If single product, use its name as shipment description
            if ($orderProducts->num_rows === 1) {
                $order['shipmentDescription'] = $orderProducts->row['name'];
            }

            $skus = $this->getProductSkus(array_column($orderProducts->rows, 'product_id'));

            foreach ($orderProducts->rows as $product) {
                $itemPrice = (float)$product['total'] + ((float)$product['tax'] * (int)$product['quantity']);

                // As cart->getWeight() in the checkout (the Econt form and getPrice): in the weight class of the shop
                // (kg), only for the products with shipping. The weight of a product is in its own weight class (e.g. g).
                $weight = $product['shipping'] ? $this->weight->convert((float)$product['weight'], (int)$product['weight_class_id'], (int)$this->config->get('config_weight_class_id')) : 0.0;

                $order['items'][] = [
                    'name' => $product['name'],
                    'SKU' => $skus[$product['product_id']] ?? '',
                    'URL' => $this->url->link('product/product', 'product_id=' . $product['product_id'], true),
                    'count' => (int)$product['quantity'],
                    'totalPrice' => $itemPrice,
                    'totalWeight' => round($weight * (int)$product['quantity'], 3)
                ];
                
                $productTotal += $itemPrice;
            }
        }

        // Handle discounts
        $orderTotals = $this->model_checkout_order->getTotals($orderId);
        
        if (!empty($orderTotals)) {
            $orderTotal = array_reduce($orderTotals, function($sum, $currentRow) {
                if (!in_array($currentRow['code'], ['shipping', 'total'])) {
                    $sum += $currentRow['value'];
                }
                return $sum;
            }, 0);

            $discount = round($orderTotal - $productTotal, 2);
            
            if ($discount != 0) {
                $order['partialDelivery'] = 0;
                $order['items'][] = [
                    'name' => $this->language->get('text_econt_delivery_order_discount'),
                    'count' => 1,
                    'totalPrice' => $discount
                ];
            }
        }

        return [
            'order' => $order,
            'orderData' => $orderData,
            'customerInfo' => $customerInfo
        ];
    }

    /**
     * SKU на продуктите: product_id => SKU.
     * До OpenCart 4.1 е в колоната product.sku, от 4.1 е в product_code с code = 'SKU'.
     *
     * @param array $productIds
     * @return array
     */
    private function getProductSkus(array $productIds): array {
        $productIds = array_unique(array_map('intval', $productIds));

        if (!$productIds) {
            return [];
        }

        $dbp = DB_PREFIX;
        $ids = implode(',', $productIds);

        if ($this->db->query("SHOW COLUMNS FROM `{$dbp}product` LIKE 'sku'")->num_rows) {
            $query = $this->db->query("SELECT product_id, sku FROM `{$dbp}product` WHERE product_id IN ({$ids})");
        } else {
            $query = $this->db->query("SELECT product_id, `value` AS sku FROM `{$dbp}product_code` WHERE `code` = 'SKU' AND product_id IN ({$ids})");
        }

        return array_column($query->rows, 'sku', 'product_id');
    }
}
