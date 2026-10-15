<?php
namespace Opencart\Catalog\Controller\Extension\Synqt\Payment;
/**
 * Class Synqt
 *
 * Redirects the customer to the SYNQT Payment Web App.
 * See https://developers.synqt.io/api/payin-webapp.html
 *
 * @package Opencart\Catalog\Controller\Extension\Synqt\Payment
 */
class Synqt extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return string
	 */
	public function index(): string {
		$this->load->language('extension/synqt/payment/synqt');

		$data['language'] = $this->config->get('config_language');

		return $this->load->view('extension/synqt/payment/synqt', $data);
	}

	/**
	 * Confirm
	 *
	 * Builds the Payment Web App URL for the current order.
	 *
	 * @return void
	 */
	public function confirm(): void {
		$this->load->language('extension/synqt/payment/synqt');

		$json = [];

		// Order
		if (isset($this->session->data['order_id'])) {
			$this->load->model('checkout/order');

			$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

			if (!$order_info) {
				$json['redirect'] = $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true);

				unset($this->session->data['order_id']);
			}
		} else {
			$json['error'] = $this->language->get('error_order');
		}

		if (!isset($this->session->data['payment_method']) || $this->session->data['payment_method']['code'] != 'synqt.synqt') {
			$json['error'] = $this->language->get('error_payment_method');
		}

		if (!$json) {
			// idPayin must be unique per attempt, so a retried order gets a new one
			$id_payin = $order_info['order_id'] . '-' . time();

			$token = $this->getToken([
				'POST /payins/!availablePaymentOptions',
				'POST /payins/' . $id_payin,
				'GET /payins/' . $id_payin,
				'GET /merchant-info'
			]);

			if ($token) {
				$query = [
					'merchantCode' => $this->config->get('payment_synqt_merchant_code'),
					'idPayin'      => $id_payin,
					'token'        => $token,
					'amount'       => $this->getAmount($order_info),
					'currencyCode' => $order_info['currency_code'],
					'callbackUrl'  => $this->url->link('extension/synqt/payment/synqt.callback', '', true),
					'returnUrl'    => $this->url->link('extension/synqt/payment/synqt.complete', 'language=' . $this->config->get('config_language') . '&id_payin=' . $id_payin, true)
				];

				// shortcut: live web app host is assumed from the API host naming, confirm with SYNQT before go-live
				$host = $this->config->get('payment_synqt_test') ? 'https://payment.sandbox.synqt.io/' : 'https://payment.synqt.io/';

				$json['redirect'] = $host . '?' . http_build_query($query);
			} else {
				$json['error'] = $this->language->get('error_api');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Complete
	 *
	 * The customer lands here (returnUrl) after the Payment Web App.
	 *
	 * @return void
	 */
	public function complete(): void {
		$status = $this->process($this->request->get('id_payin', 'string'));

		if ($status == 'SUCCESS' || $status == 'PROCESSING') {
			$route = 'checkout/success';
		} else {
			$route = 'checkout/failure';
		}

		$this->response->redirect($this->url->link($route, 'language=' . $this->config->get('config_language'), true));
	}

	/**
	 * Callback
	 *
	 * SYNQT posts {"idEntity": "<idPayin>"} on every status change. The body is not signed,
	 * so the status is always fetched from the API instead of trusted.
	 *
	 * @return void
	 */
	public function callback(): void {
		$body = json_decode((string)file_get_contents('php://input'), true);

		if (!$this->process((string)($body['idEntity'] ?? ''))) {
			// Non 200 makes SYNQT retry the callback
			$this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 500 Internal Server Error');
		}
	}

	/**
	 * Process
	 *
	 * Fetches the payin from SYNQT and moves the order to the matching status.
	 *
	 * @param string $id_payin
	 *
	 * @return string SYNQT status, or empty on error
	 */
	private function process(string $id_payin): string {
		if (!preg_match('/^(\d+)-\d+$/', $id_payin, $match)) {
			return '';
		}

		$this->load->model('checkout/order');

		$order_info = $this->model_checkout_order->getOrder((int)$match[1]);

		if (!$order_info) {
			return '';
		}

		$token = $this->getToken(['GET /payins/' . $id_payin]);

		$payin = $token ? $this->api('GET', '/payins/' . $id_payin, [], $token) : [];

		$status = $payin['process']['status'] ?? '';

		if (!$status) {
			return '';
		}

		$comment = 'SYNQT ' . $id_payin . ': ' . $status;

		// The amount travels in the customer's browser URL, so a paid payin must match the order
		$money = $payin['paymentRequested']['money'] ?? [];
		$paid = number_format((float)($money['amount'] ?? 0), $this->currency->getDecimalPlace($order_info['currency_code']), '.', '');

		if ($status == 'SUCCESS' && ($paid != $this->getAmount($order_info) || ($money['currencyCode'] ?? '') != $order_info['currency_code'])) {
			$status = 'FAILED';

			$comment .= ' but amount ' . $paid . ' ' . ($money['currencyCode'] ?? '') . ' does not match the order total';

			$this->log->write($comment);
		}

		$order_status_ids = [
			'PROCESSING' => (int)$this->config->get('config_order_status_id'),
			'SUCCESS'    => (int)$this->config->get('payment_synqt_order_status_id'),
			'FAILED'     => (int)$this->config->get('payment_synqt_failed_status_id'),
			'REFUSED'    => (int)$this->config->get('payment_synqt_failed_status_id')
		];

		$order_status_id = $order_status_ids[$status] ?? 0;

		// Never move a paid order back, e.g. a late callback for an earlier failed attempt
		if ($order_status_id && $order_info['order_status_id'] != $order_status_id && $order_info['order_status_id'] != $order_status_ids['SUCCESS']) {
			$this->model_checkout_order->addHistory($order_info['order_id'], $order_status_id, $comment, $status == 'SUCCESS' || $status == 'PROCESSING');
		}

		return $status;
	}

	/**
	 * Get Amount
	 *
	 * @param array<string, mixed> $order_info
	 *
	 * @return string order total in the order currency, e.g. "42.05"
	 */
	private function getAmount(array $order_info): string {
		$amount = (float)$this->currency->format((float)$order_info['total'], $order_info['currency_code'], (float)$order_info['currency_value'], false);

		return number_format($amount, $this->currency->getDecimalPlace($order_info['currency_code']), '.', '');
	}

	/**
	 * Get Token
	 *
	 * @param array<string> $operations
	 *
	 * @return string JWT, or empty on error
	 */
	private function getToken(array $operations): string {
		$response = $this->api('POST', '/auth-tokens', [
			'merchantCode' => $this->config->get('payment_synqt_merchant_code'),
			'secret'       => $this->config->get('payment_synqt_secret'),
			'validitySecs' => 3600,
			'operations'   => $operations
		]);

		return $response['token'] ?? '';
	}

	/**
	 * API
	 *
	 * @param string               $method
	 * @param string               $path
	 * @param array<string, mixed> $body
	 * @param string               $token
	 *
	 * @return array<string, mixed> decoded response, or empty on error
	 */
	private function api(string $method, string $path, array $body = [], string $token = ''): array {
		$headers = [
			'Accept: application/json',
			'X-API-Version: 2'
		];

		if ($token) {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		$curl = curl_init(($this->config->get('payment_synqt_test') ? 'https://api.sandbox.synqt.io' : 'https://api.synqt.io') . $path);

		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($curl, CURLOPT_TIMEOUT, 30);

		if ($method == 'POST') {
			$headers[] = 'Content-Type: application/json';

			curl_setopt($curl, CURLOPT_POST, true);
			curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));
		}

		curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

		$response = curl_exec($curl);
		$code = curl_getinfo($curl, CURLINFO_HTTP_CODE);

		if ($code != 200) {
			// Request body is not logged, it holds the merchant secret
			$this->log->write('SYNQT ' . $method . ' ' . $path . ' failed with HTTP ' . $code . ': ' . ($response ?: curl_error($curl)));

			return [];
		}

		return json_decode((string)$response, true) ?: [];
	}
}
