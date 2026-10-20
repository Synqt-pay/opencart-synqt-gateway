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

		// Only offered once credentials are set
		if ($this->cart->hasSubscription() || !$this->config->get('payment_synqt_merchant_code') || !($this->config->get('payment_synqt_private_key') || $this->config->get('payment_synqt_secret'))) {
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

	/**
	 * Add Payin
	 *
	 * Records a payment attempt before the customer is redirected.
	 *
	 * @param string $id_payin
	 * @param int    $order_id
	 *
	 * @return void
	 */
	public function addPayin(string $id_payin, int $order_id): void {
		$this->db->query("INSERT INTO `" . DB_PREFIX . "synqt_payin` SET `id_payin` = '" . $this->db->escape($id_payin) . "', `order_id` = '" . (int)$order_id . "', `status` = '', `date_added` = NOW(), `date_modified` = NOW()");
	}

	/**
	 * Get Payin
	 *
	 * @param string $id_payin
	 *
	 * @return array<string, mixed>
	 */
	public function getPayin(string $id_payin): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "synqt_payin` WHERE `id_payin` = '" . $this->db->escape($id_payin) . "'");

		return $query->row;
	}

	/**
	 * Get Payins
	 *
	 * @param int $order_id
	 *
	 * @return array<int, array<string, mixed>> newest attempt first
	 */
	public function getPayins(int $order_id): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "synqt_payin` WHERE `order_id` = '" . (int)$order_id . "' ORDER BY `date_added` DESC");

		return $query->rows;
	}

	/**
	 * Get Pending Payins
	 *
	 * @return array<int, array<string, mixed>> attempts from the last 2 days without a final status
	 */
	public function getPendingPayins(): array {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "synqt_payin` WHERE `status` IN ('', 'PROCESSING') AND `date_added` > DATE_SUB(NOW(), INTERVAL 2 DAY)");

		return $query->rows;
	}

	/**
	 * Edit Status
	 *
	 * @param string $id_payin
	 * @param string $status
	 *
	 * @return void
	 */
	public function editStatus(string $id_payin, string $status): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "synqt_payin` SET `status` = '" . $this->db->escape($status) . "', `date_modified` = NOW() WHERE `id_payin` = '" . $this->db->escape($id_payin) . "'");
	}

	/**
	 * Expire Payin
	 *
	 * Marks an attempt the customer never submitted as EXPIRED once its 1 hour Payment Web App token has run out.
	 *
	 * @param string $id_payin
	 *
	 * @return void
	 */
	public function expirePayin(string $id_payin): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "synqt_payin` SET `status` = 'EXPIRED', `date_modified` = NOW() WHERE `id_payin` = '" . $this->db->escape($id_payin) . "' AND `status` = '' AND `date_added` < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
	}

	/**
	 * Lock
	 *
	 * Serialises updates to one order, as the callback, return and cron can run together.
	 *
	 * @param int $order_id
	 *
	 * @return bool false if the lock was not acquired within 30 seconds
	 */
	public function lock(int $order_id): bool {
		$query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape(DB_DATABASE . '_synqt_' . $order_id) . "', 30) AS `lock`");

		return (bool)$query->row['lock'];
	}

	/**
	 * Unlock
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function unlock(int $order_id): void {
		$this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape(DB_DATABASE . '_synqt_' . $order_id) . "')");
	}
}
