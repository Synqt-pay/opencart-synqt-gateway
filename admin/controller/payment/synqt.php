<?php
namespace Opencart\Admin\Controller\Extension\Synqt\Payment;
/**
 * Class Synqt
 *
 * @package Opencart\Admin\Controller\Extension\Synqt\Payment
 */
class Synqt extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/synqt/payment/synqt');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/synqt/payment/synqt', 'user_token=' . $this->session->data['user_token'])
		];

		$data['save'] = $this->url->link('extension/synqt/payment/synqt.save', 'user_token=' . $this->session->data['user_token']);
		$data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment');

		$data['payment_synqt_merchant_code'] = $this->config->get('payment_synqt_merchant_code');
		// 1 = sandbox (default), 0 = live, stable = development only
		$data['payment_synqt_test'] = (string)($this->config->get('payment_synqt_test') ?? '1');

		// Stable is only offered when SYNQT_DEVELOPMENT is set in config.php
		$data['development'] = defined('SYNQT_DEVELOPMENT') && SYNQT_DEVELOPMENT;
		$data['payment_synqt_callback_url'] = $this->config->get('payment_synqt_callback_url');
		$data['payment_synqt_debug'] = $this->config->get('payment_synqt_debug');

		// Saved keys are never printed into the page, a blank field keeps them
		$data['private_key_saved'] = (bool)$this->config->get('payment_synqt_private_key');
		$data['secret_saved'] = (bool)$this->config->get('payment_synqt_secret');

		$data['help_callback_url'] = sprintf($this->language->get('help_callback_url'), HTTP_CATALOG . 'index.php?route=extension/synqt/payment/synqt.callback');

		// Order Status
		$data['payment_synqt_order_status_id'] = (int)$this->config->get('payment_synqt_order_status_id');
		$data['payment_synqt_review_status_id'] = (int)$this->config->get('payment_synqt_review_status_id');
		$data['payment_synqt_failed_status_id'] = (int)$this->config->get('payment_synqt_failed_status_id');

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		// Geo Zone
		$data['payment_synqt_geo_zone_id'] = $this->config->get('payment_synqt_geo_zone_id');

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['payment_synqt_status'] = $this->config->get('payment_synqt_status');
		$data['payment_synqt_sort_order'] = $this->config->get('payment_synqt_sort_order');

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/synqt/payment/synqt', $data));
	}

	/**
	 * Save
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/synqt/payment/synqt');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/synqt/payment/synqt')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		if (!$this->request->post['payment_synqt_merchant_code']) {
			$json['error']['merchant-code'] = $this->language->get('error_merchant_code');
		}

		$post = $this->request->post;

		// A blank key field keeps the saved value, as the page never shows it
		foreach (['payment_synqt_private_key', 'payment_synqt_secret'] as $key) {
			$post[$key] = trim($post[$key] ?? '') ?: (string)$this->config->get($key);
		}

		if ($post['payment_synqt_private_key'] && !openssl_pkey_get_private($post['payment_synqt_private_key'])) {
			$json['error']['private-key'] = $this->language->get('error_private_key');
		}

		if (!$post['payment_synqt_private_key'] && !$post['payment_synqt_secret']) {
			$json['error']['private-key'] = $this->language->get('error_credentials');
		}

		if ($post['payment_synqt_callback_url'] && !filter_var($post['payment_synqt_callback_url'], FILTER_VALIDATE_URL)) {
			$json['error']['callback-url'] = $this->language->get('error_callback_url');
		}

		if (!$json) {
			// Setting
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_synqt', $post);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Install
	 *
	 * Called by Extensions > Payments when the method is installed.
	 *
	 * @return void
	 */
	public function install(): void {
		// One row per payment attempt; kept on uninstall as a payment record
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "synqt_payin` (
			`id_payin` varchar(64) NOT NULL,
			`order_id` int(11) NOT NULL,
			`status` varchar(16) NOT NULL DEFAULT '',
			`date_added` datetime NOT NULL,
			`date_modified` datetime NOT NULL,
			PRIMARY KEY (`id_payin`),
			KEY `order_id` (`order_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->load->model('setting/cron');

		if (!$this->model_setting_cron->getCronByCode('synqt')) {
			$this->model_setting_cron->addCron('synqt', 'SYNQT: check pending payments', 'hour', 'extension/synqt/payment/synqt.cron', true);
		}
	}

	/**
	 * Uninstall
	 *
	 * @return void
	 */
	public function uninstall(): void {
		$this->load->model('setting/cron');

		$this->model_setting_cron->deleteCronByCode('synqt');
	}
}
