<?php

namespace Opencart\Admin\Controller\Extension\EcontDeliveryOc4\Payment;

/** @noinspection PhpUnused */

/**
 * Econt Pay (payment by card through Econt, with Econt delivery only) - OpenCart 4.0.2.0+
 *
 * The OpenCart 3 version is oc3/admin/controller/extension/payment/econt_payment.php.
 */
class EcontPayment extends \Opencart\System\Engine\Controller {

    private const ROUTE = 'extension/econt_delivery_oc4/payment/econt_payment';

    /**
     * Called by Extensions → Payments → Install (after the permissions are added)
     */
    public function install(): void {
        $this->load->model('setting/event');
        $this->load->model('setting/setting');

        $this->model_setting_event->deleteEventByCode('econt_payment_oc4');
        $this->model_setting_event->addEvent([
            'code'        => 'econt_payment_oc4',
            'description' => 'Econt Pay - Add the payment token column to the order list',
            'trigger'     => 'admin/view/sale/order_list/after',
            'action'      => self::ROUTE . '.afterAdminViewSaleOrderList',
            'status'      => 1,
            'sort_order'  => 2
        ]);

        $orderStatusId = (int)$this->config->get('config_order_status_id');
        $this->model_setting_setting->editSetting('payment_econt_payment', [
            'payment_econt_payment_total' => 0.01,
            'payment_econt_payment_geo_zone_id' => 0,
            'payment_econt_payment_order_status_payment_processing_id' => $orderStatusId,
            'payment_econt_payment_order_status_payment_completed_id' => $orderStatusId,
            'payment_econt_payment_status' => 0,
            'payment_econt_payment_sort_order' => 0
        ]);
    }

    /**
     * Called by Extensions → Payments → Uninstall (OpenCart deletes the payment_econt_payment settings itself)
     */
    public function uninstall(): void {
        $this->load->model('setting/event');

        $this->model_setting_event->deleteEventByCode('econt_payment_oc4');
    }

    public function index(): void {
        $this->load->language(self::ROUTE);
        $this->load->model('localisation/order_status');
        $this->load->model('localisation/geo_zone');
        $this->load->model('setting/extension');

        $this->document->setTitle($this->language->get('heading_title'));

        $userToken = 'user_token=' . $this->session->data['user_token'];

        $data['breadcrumbs'] = [
            [
                'text' => $this->language->get('text_home'),
                'href' => $this->url->link('common/dashboard', $userToken)
            ],
            [
                'text' => $this->language->get('text_extension'),
                'href' => $this->url->link('marketplace/extension', $userToken . '&type=payment')
            ],
            [
                'text' => $this->language->get('heading_title'),
                'href' => $this->url->link(self::ROUTE, $userToken)
            ]
        ];

        $data['save'] = $this->url->link(self::ROUTE . '.save', $userToken);
        $data['back'] = $this->url->link('marketplace/extension', $userToken . '&type=payment');
        $data['order_statuses_url'] = $this->url->link('localisation/order_status', $userToken);

        // Econt Pay works only with the Econt delivery of this module (its customer info and its connection code)
        $data['error_delivery'] = $this->model_setting_extension->getExtensionByCode('shipping', 'econt_delivery')
            ? '' : $this->language->get('error_delivery_not_installed');

        foreach ([
            'payment_econt_payment_total',
            'payment_econt_payment_order_status_payment_processing_id',
            'payment_econt_payment_order_status_payment_completed_id',
            'payment_econt_payment_geo_zone_id',
            'payment_econt_payment_status',
            'payment_econt_payment_sort_order'
        ] as $key) {
            $data[$key] = $this->config->get($key);
        }

        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();
        $data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view(self::ROUTE, $data));
    }

    public function save(): void {
        $this->load->language(self::ROUTE);

        $json = [];

        if (!$this->user->hasPermission('modify', self::ROUTE)) {
            $json['error'] = $this->language->get('error_permission');
        }

        $total = trim((string)($this->request->post['payment_econt_payment_total'] ?? ''));
        if (!$json && $total !== '' && (!is_numeric($total) || $total < 0)) {
            $json['error'] = $this->language->get('error_total');
        }

        if (!$json) {
            $this->load->model('setting/setting');

            $oldStatus = (int)$this->config->get('payment_econt_payment_status');
            $settings = [
                'payment_econt_payment_total' => $total === '' ? 0 : round((float)$total, 2),
                'payment_econt_payment_order_status_payment_processing_id' => (int)($this->request->post['payment_econt_payment_order_status_payment_processing_id'] ?? 0),
                'payment_econt_payment_order_status_payment_completed_id' => (int)($this->request->post['payment_econt_payment_order_status_payment_completed_id'] ?? 0),
                'payment_econt_payment_geo_zone_id' => (int)($this->request->post['payment_econt_payment_geo_zone_id'] ?? 0),
                'payment_econt_payment_status' => (int)!empty($this->request->post['payment_econt_payment_status']),
                'payment_econt_payment_sort_order' => (int)($this->request->post['payment_econt_payment_sort_order'] ?? 0)
            ];
            $this->model_setting_setting->editSetting('payment_econt_payment', $settings);

            if ($settings['payment_econt_payment_status'] !== $oldStatus) {
                $this->logStatusChange($settings['payment_econt_payment_status']);
            }

            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * Tells Econt that Econt Pay is switched on or off in the shop (as in OpenCart 3)
     */
    private function logStatusChange(int $status): void {
        $this->load->model('setting/setting');
        $settings = $this->model_setting_setting->getSetting('shipping_econt_delivery');

        if (empty($settings['shipping_econt_delivery_system_url']) || empty($settings['shipping_econt_delivery_private_key'])) {
            return;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $settings['shipping_econt_delivery_system_url'] . '/services/PluginsService.logEvent.json',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: ' . $settings['shipping_econt_delivery_private_key']
            ],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([[
                'plugin_type' => 'opencart4',
                'action' => 'payment_enabled',
                'value' => $status
            ]]),
            CURLOPT_TIMEOUT => 6
        ]);
        if (curl_exec($curl) === false) {
            $this->log->write(sprintf('Econt Pay: PluginsService.logEvent failed: [%d] %s', curl_errno($curl), curl_error($curl)));
        }
        curl_close($curl);
    }

    /**
     * Event admin/view/sale/order_list/after: an Econt Pay column in the order list. For the orders with Econt
     * delivery it says if the order is paid with Econt Pay (there is a payment token from Econt).
     *
     * The list is loaded with AJAX as well (sale/order.list), so the script is in the list HTML itself.
     */
    public function afterAdminViewSaleOrderList(string &$route, array &$args, string &$output): void {
        if (empty($args['orders'])) {
            return;
        }

        $this->load->model('setting/extension');
        if (!$this->model_setting_extension->getExtensionByCode('shipping', 'econt_delivery')) {
            return; // no econt_delivery_customer_info table
        }

        $orderIds = array_filter(array_map(function ($order) {
            return (int)$order['order_id'];
        }, $args['orders']));

        if (!$orderIds) {
            return;
        }

        $result = $this->db->query("
            SELECT o.`order_id`, o.`shipping_method`, ci.`payment_token`
            FROM `" . DB_PREFIX . "order` AS o
            LEFT JOIN `" . DB_PREFIX . "econt_delivery_customer_info` AS ci ON ci.`id_order` = o.`order_id`
            WHERE o.`order_id` IN (" . implode(',', $orderIds) . ")
        ");

        $orders = [];
        foreach ($result->rows as $row) {
            $shippingMethod = json_decode((string)$row['shipping_method'], true);
            if (($shippingMethod['code'] ?? '') === 'econt_delivery.econt_delivery') {
                $orders[(int)$row['order_id']] = trim((string)$row['payment_token']) !== '';
            }
        }

        $this->load->language(self::ROUTE, 'econt_payment');

        $output .= $this->load->view('extension/econt_delivery_oc4/payment/econt_payment_order_list', [
            'orders' => json_encode((object)$orders),
            'texts' => json_encode([
                'header' => $this->language->get('econt_payment_text_order_list_column'),
                'yes' => $this->language->get('econt_payment_text_order_list_paid'),
                'no' => $this->language->get('econt_payment_text_order_list_not_paid')
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)
        ]);
    }
}
