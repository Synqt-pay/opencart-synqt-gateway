<?php
namespace Opencart\Catalog\Model\Extension\Synqt\Payment;
/**
 * Class Synqt
 *
 * Can be called from $this->load->model('extension/synqt/payment/synqt');
 *
 * @package Opencart\Catalog\Model\Extension\Synqt\Payment
 */
class Synqt extends \Opencart\System\Engine\Model {
	/**
	 * Get Methods
	 *
	 * @param array<string, mixed> $address array of data
	 *
	 * @return array<string, mixed>
	 */
	public function getMethods(array $address = []): array {
		$this->load->language('extension/synqt/payment/synqt');

		if ($this->cart->hasSubscription()) {
			$status = false;
		} elseif (!$this->config->get('config_checkout_payment_address')) {
			$status = true;
		} elseif (!$this->config->get('payment_synqt_geo_zone_id')) {
			$status = true;
		} else {
			// Geo Zone
			$this->load->model('localisation/geo_zone');

			$results = $this->model_localisation_geo_zone->getGeoZone((int)$this->config->get('payment_synqt_geo_zone_id'), (int)$address['country_id'], (int)$address['zone_id']);

			if ($results) {
				$status = true;
			} else {
				$status = false;
			}
		}

		$method_data = [];

		if ($status) {
			$option_data['synqt'] = [
				'code' => 'synqt.synqt',
				'name' => $this->language->get('heading_title')
			];

			$method_data = [
				'code'       => 'synqt',
				'name'       => $this->language->get('heading_title'),
				'option'     => $option_data,
				'sort_order' => $this->config->get('payment_synqt_sort_order')
			];
		}

		return $method_data;
	}
}
