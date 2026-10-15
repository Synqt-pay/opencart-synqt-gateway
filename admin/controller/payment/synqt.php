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
		$data['payment_synqt_secret'] = $this->config->get('payment_synqt_secret');
		$data['payment_synqt_test'] = $this->config->get('payment_synqt_test');

		// Order Status
		$data['payment_synqt_order_status_id'] = (int)$this->config->get('payment_synqt_order_status_id');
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

		if (!$this->request->post['payment_synqt_secret']) {
			$json['error']['secret'] = $this->language->get('error_secret');
		}

		if (!$json) {
			// Setting
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_synqt', $this->request->post);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}
