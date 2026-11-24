<?php

namespace Opencart\Catalog\Model\Extension\EcontDeliveryOc4\Payment;

/**
 * Econt Pay - OpenCart 4.0.2.0+ (getMethods() with options)
 */
class EcontPayment extends \Opencart\System\Engine\Model {

    /**
     * @param array $address Payment address; empty when the shop does not ask for one (config_checkout_payment_address)
     * @return array
     */
    public function getMethods(array $address = []): array {
        $this->load->language('extension/econt_delivery_oc4/payment/econt_payment');

        // Econt Pay is paid to Econt for the Econt shipment, so only with Econt delivery
        if (!$this->cart->hasShipping() || $this->cart->hasSubscription()
            || ($this->session->data['shipping_method']['code'] ?? '') !== 'econt_delivery.econt_delivery') {
            return [];
        }

        $minTotal = round((float)$this->config->get('payment_econt_payment_total'), 2);
        if ($minTotal > 0 && $minTotal > round($this->getCartTotal(), 2)) {
            return [];
        }

        $geoZoneId = (int)$this->config->get('payment_econt_payment_geo_zone_id');
        if ($geoZoneId) {
            // Without a payment address the geo zone is checked with the shipping address
            if (empty($address['country_id'])) {
                $address = $this->session->data['shipping_address'] ?? [];
            }

            $this->load->model('localisation/geo_zone');
            if (!$this->model_localisation_geo_zone->getGeoZone($geoZoneId, (int)($address['country_id'] ?? 0), (int)($address['zone_id'] ?? 0))) {
                return [];
            }
        }

        return [
            'code' => 'econt_payment',
            'name' => $this->language->get('heading_title'),
            'option' => [
                'econt_payment' => [
                    'code' => 'econt_payment.econt_payment',
                    'name' => $this->language->get('heading_title')
                ]
            ],
            'sort_order' => (int)$this->config->get('payment_econt_payment_sort_order')
        ];
    }

    /**
     * The order total with the totals of OpenCart (shipping, taxes, coupons, ...), as in checkout/confirm.
     * The call goes through a closure because the proxy cannot pass by reference.
     */
    private function getCartTotal(): float {
        $this->load->model('checkout/cart');

        $totals = [];
        $taxes = $this->cart->getTaxes();
        $total = 0;

        ($this->model_checkout_cart->getTotals)($totals, $taxes, $total);

        return (float)$total;
    }
}
