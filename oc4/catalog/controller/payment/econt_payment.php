<?php

namespace Opencart\Catalog\Controller\Extension\EcontDeliveryOc4\Payment;

/** @noinspection PhpUnused */

/**
 * Econt Pay - OpenCart 4.0.2.0+
 *
 * 1. index(): the confirm button in the checkout (checkout/confirm has already created the order, without a status).
 * 2. confirm() (AJAX): PaymentsService.createPayment for the order, status "Payment processing", the cart is emptied
 *    and the customer goes to the Econt payment page. It returns to paymentResponse() (success and failure).
 * 3. paymentResponse(): checks the signature of the return URL, PaymentsService.confirmPayment, saves the payment
 *    token (OrdersService.updateOrder sends it to Econt with the order) and sets the status "Payment completed".
 *
 * The Econt price with Econt Pay (shipping_price_cod_e) is in the shipping model (calculateShippingPrice()).
 * The OpenCart 3 version is oc3/catalog/controller/extension/payment/econt_payment.php.
 */
class EcontPayment extends \Opencart\System\Engine\Controller {

    private const ROUTE = 'extension/econt_delivery_oc4/payment/econt_payment';
    private const PAYMENT_CODE = 'econt_payment.econt_payment';

    public function index(): string {
        $this->load->language(self::ROUTE);

        return $this->load->view(self::ROUTE, [
            'button_confirm' => $this->language->get('button_confirm'),
            'confirm_url' => $this->url->link(self::ROUTE . '.confirm', 'language=' . $this->config->get('config_language'), true)
        ]);
    }

    public function confirm(): void {
        $this->load->language(self::ROUTE);
        $this->load->model('checkout/order');

        $json = [];
        $orderId = (int)($this->session->data['order_id'] ?? 0);
        $orderInfo = $orderId ? $this->model_checkout_order->getOrder($orderId) : [];

        if (!$orderId) {
            $json['error'] = $this->language->get('error_order');
        } elseif (!$orderInfo) {
            unset($this->session->data['order_id']);
            $json['redirect'] = $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true);
        } elseif (($this->session->data['payment_method']['code'] ?? '') !== self::PAYMENT_CODE
            || ($orderInfo['payment_method']['code'] ?? '') !== self::PAYMENT_CODE) {
            $json['error'] = $this->language->get('error_payment_method');
        } elseif ($orderInfo['order_status_id']) {
            // The customer was already sent to the payment page for this order (e.g. a second tab)
            $json['error'] = $this->language->get('error_order');
        }

        $payment = [];
        if (!$json) {
            $payment = $this->createPayment($orderId, $error);
            if (!$payment) {
                $json['error'] = $error;
            }
        }

        if (!$json) {
            $this->model_checkout_order->addHistory($orderId, (int)$this->config->get('payment_econt_payment_order_status_payment_processing_id'), 'EcontPay: Payment Processing / EcontPay: Очаква се плащане');

            $returnParams = [
                'order_id' => $orderId,
                'GECDPaymentIdentifier' => $payment['paymentIdentifier'],
                'GECDTime' => (string)time()
            ];
            $returnParams['GECDHash'] = $this->getProtectionHash($returnParams);
            $returnUrl = $this->url->link(self::ROUTE . '.paymentResponse', ['language' => $this->config->get('config_language')] + $returnParams, true);

            $customerInfo = $this->session->data['econt_delivery']['customer_info'] ?? [];
            $paymentUri = explode('?', $payment['paymentURI'], 2);
            parse_str($paymentUri[1] ?? '', $query);
            $json['redirect'] = $paymentUri[0] . '?' . http_build_query(array_merge($query, [
                'successUrl' => $returnUrl,
                'failUrl' => $returnUrl,
                'eMail' => trim((string)($customerInfo['email'] ?? '')) ?: $orderInfo['email']
            ]));

            // As checkout/success (the customer does not come back to it with this session: see paymentResponse())
            $this->cart->clear();
            unset(
                $this->session->data['order_id'],
                $this->session->data['payment_method'],
                $this->session->data['payment_methods'],
                $this->session->data['shipping_method'],
                $this->session->data['shipping_methods'],
                $this->session->data['comment'],
                $this->session->data['agree'],
                $this->session->data['coupon'],
                $this->session->data['reward']
            );
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * The return URL from the Econt payment page, after a successful and after a failed payment.
     *
     * It does not use the session: the session cookie of OpenCart 4 is SameSite=Strict by default, so the browser
     * does not send it when it comes from the payment page. The URL is signed with the connection code of the shop.
     */
    public function paymentResponse(): void {
        $language = 'language=' . $this->config->get('config_language');
        $notFound = $this->url->link('error/not_found', $language, true);

        $orderId = (int)($this->request->get['order_id'] ?? 0);
        $paymentIdentifier = trim((string)($this->request->get['GECDPaymentIdentifier'] ?? ''));
        $hash = $this->getProtectionHash([
            'order_id' => $orderId,
            'GECDPaymentIdentifier' => $paymentIdentifier,
            'GECDTime' => trim((string)($this->request->get['GECDTime'] ?? ''))
        ]);

        if ($orderId <= 0 || $paymentIdentifier === '' || $hash === ''
            || !hash_equals($hash, trim((string)($this->request->get['GECDHash'] ?? '')))) {
            $this->response->redirect($notFound);
        }

        $this->load->model('checkout/order');
        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!$orderInfo || ($orderInfo['payment_method']['code'] ?? '') !== self::PAYMENT_CODE) {
            $this->response->redirect($notFound);
        }

        // Already paid (the customer opened the return URL again)
        if ($this->getPaymentToken($orderId) !== '') {
            $this->response->redirect($this->url->link('checkout/success', $language, true));
        }

        $response = $this->sendRequest('/services/PaymentsService.confirmPayment.json', [
            'paymentIdentifier' => $paymentIdentifier
        ]);
        $paymentToken = trim((string)($response['paymentToken'] ?? ''));

        if ($paymentToken === '') {
            // A message from Econt: the payment failed or was cancelled
            $this->response->redirect(!empty($response['message']) ? $this->url->link('checkout/failure', $language, true) : $notFound);
        }

        $this->db->query("
            UPDATE `" . DB_PREFIX . "econt_delivery_customer_info`
            SET `payment_token` = '" . $this->db->escape($paymentToken) . "'
            WHERE `id_order` = " . $orderId
        );

        // The shipping module sends the order with the token to Econt after this (syncOrderWithEcont)
        $this->model_checkout_order->addHistory($orderId, (int)$this->config->get('payment_econt_payment_order_status_payment_completed_id'), 'EcontPay: Payment Completed / EcontPay: Успешно плащане');

        $this->response->redirect($this->url->link('checkout/success', $language, true));
    }

    /**
     * PaymentsService.createPayment for the order
     *
     * @return array ['paymentIdentifier' => ..., 'paymentURI' => ...], empty on error ($error has the message)
     */
    private function createPayment(int $orderId, ?string &$error): array {
        $error = $this->language->get('error_payment_generation_error');

        $customerInfo = $this->session->data['econt_delivery']['customer_info'] ?? null;
        if (empty($customerInfo['id'])) {
            return [];
        }

        // Normally written after checkout/confirm.confirm (afterCheckoutConfirmConfirm), but not when the order was
        // created on the first load of the checkout page
        $this->db->query("
            INSERT INTO `" . DB_PREFIX . "econt_delivery_customer_info`
            SET `id_order` = " . $orderId . ",
                `customer_info` = '" . $this->db->escape(json_encode($customerInfo)) . "'
            ON DUPLICATE KEY UPDATE `customer_info` = VALUES(`customer_info`)
        ");

        $this->load->model('extension/econt_delivery_oc4/shipping/econt_delivery');
        $prepared = $this->model_extension_econt_delivery_oc4_shipping_econt_delivery->prepareOrder($orderId, true);
        if (empty($prepared['order'])) {
            return [];
        }

        $response = $this->sendRequest('/services/PaymentsService.createPayment.json', [
            'order' => $prepared['order'],
            'shopName' => $this->config->get('config_name')
        ]);

        $paymentIdentifier = trim((string)($response['paymentIdentifier'] ?? ''));
        $paymentUri = trim((string)($response['paymentURI'] ?? ''));
        if ($paymentIdentifier === '' || $paymentUri === '') {
            $message = trim((string)($response['message'] ?? ''));
            if ($message !== '') {
                $error = $message;
            }
            return [];
        }

        return ['paymentIdentifier' => $paymentIdentifier, 'paymentURI' => $paymentUri];
    }

    private function getPaymentToken(int $orderId): string {
        $result = $this->db->query("
            SELECT `payment_token` FROM `" . DB_PREFIX . "econt_delivery_customer_info` WHERE `id_order` = " . $orderId
        );

        return trim((string)($result->row['payment_token'] ?? ''));
    }

    /**
     * Signature of the return URL with the connection code of the shop (as in OpenCart 3). '' without a code.
     */
    private function getProtectionHash(array $params): string {
        $privateKey = (string)$this->config->get('shipping_econt_delivery_private_key');
        if ($privateKey === '') {
            return '';
        }

        return hash_hmac('sha1', serialize([
            'order_id' => (int)$params['order_id'],
            'GECDPaymentIdentifier' => (string)$params['GECDPaymentIdentifier'],
            'GECDTime' => (string)$params['GECDTime']
        ]), $privateKey);
    }

    /**
     * POST to the Econt delivery system with the connection code of the shop
     *
     * @return array The JSON response, empty on error
     */
    private function sendRequest(string $path, array $data): array {
        $systemUrl = (string)$this->config->get('shipping_econt_delivery_system_url');
        $privateKey = (string)$this->config->get('shipping_econt_delivery_private_key');
        if ($systemUrl === '' || $privateKey === '') {
            return [];
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $systemUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: ' . $privateKey
            ],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15
        ]);
        $response = curl_exec($curl);
        if ($response === false) {
            $this->log->write(sprintf('Econt Pay: %s failed: [%d] %s', $path, curl_errno($curl), curl_error($curl)));
        }
        curl_close($curl);

        $decoded = is_string($response) ? json_decode($response, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
