<?php
namespace Opencart\Catalog\Controller\Extension\Synqt\Payment;
/**
 * Class Synqt
 *
 * Redirects the customer to the SYNQT Payment Web App.
 * See https://developers.synqt.io/api/payin-webapp.html
 *
 * The callback, the customer's return and the hourly cron only trigger sync(),
 * which reads the authoritative status from GET /payins/{idPayin}. Callbacks are
 * unsigned, so their contents are never trusted.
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
			// A new idPayin per attempt, so a customer can retry after a failed payment
			$id_payin = $order_info['order_id'] . '-' . oc_token(12);

			$amount = $this->getAmount($order_info);

			// The token travels in the redirect URL, so it is locked to this payin and amount
			$token = $this->getToken([
				'POST /payins/!availablePaymentOptions',
				'POST /payins/' . $id_payin,
				'GET /payins/' . $id_payin,
				'GET /merchant-info'
			], [
				'money' => [
					'amount'       => (float)$amount,
					'currencyCode' => $order_info['currency_code']
				]
			]);

			if ($token) {
				$this->load->model('extension/synqt/payment/synqt');

				$this->model_extension_synqt_payment_synqt->addPayin($id_payin, $order_info['order_id']);

				$this->debug('Order ' . $order_info['order_id'] . ': redirecting with idPayin ' . $id_payin . ' for ' . $amount . ' ' . $order_info['currency_code']);

				$query = [
					'merchantCode' => $this->config->get('payment_synqt_merchant_code'),
					'idPayin'      => $id_payin,
					'token'        => $token,
					'amount'       => $amount,
					'currencyCode' => $order_info['currency_code'],
					'callbackUrl'  => $this->config->get('payment_synqt_callback_url') ?: $this->url->link('extension/synqt/payment/synqt.callback', '', true),
					// Static page that forwards to synqt.complete, so a SameSite=Strict session cookie survives the return
					'returnUrl'    => $this->config->get('config_url') . 'extension/synqt/catalog/view/return.html?' . http_build_query(['language' => $this->config->get('config_language'), 'id_payin' => $id_payin]),
					'emailAddress' => $order_info['email']
				];

				$json['redirect'] = $this->getHost('webapp') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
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
	 * The customer lands here (returnUrl) after the Payment Web App. This is not
	 * proof of payment, the status is read from the API.
	 *
	 * @return void
	 */
	public function complete(): void {
		$this->load->model('extension/synqt/payment/synqt');

		$payin_info = $this->model_extension_synqt_payment_synqt->getPayin($this->request->get('id_payin', 'string'));

		$status = $payin_info ? $this->sync($payin_info['id_payin']) : 'NOT_FOUND';

		if (in_array($status, ['FAILED', 'REFUSED', 'NOT_FOUND'])) {
			$route = 'checkout/failure';
		} else {
			if (!$status) {
				// SYNQT could not be reached; show the order as pending and let the callback or cron settle it
				$this->load->model('checkout/order');

				$order_info = $this->model_checkout_order->getOrder($payin_info['order_id']);

				if ($order_info && !$order_info['order_status_id']) {
					$this->model_checkout_order->addHistory($order_info['order_id'], (int)$this->config->get('config_order_status_id'), 'SYNQT ' . $payin_info['id_payin'] . ': status not confirmed yet', true);
				}
			}

			$route = 'checkout/success';
		}

		$this->response->redirect($this->url->link($route, 'language=' . $this->config->get('config_language'), true));
	}

	/**
	 * Callback
	 *
	 * SYNQT posts {"idEntity": "<idPayin>"} on every status change and retries
	 * non 200 responses 4 times at 2 minute intervals.
	 *
	 * @return void
	 */
	public function callback(): void {
		$body = json_decode((string)file_get_contents('php://input'), true);

		$id_payin = is_array($body) ? (string)($body['idEntity'] ?? '') : '';

		if (!preg_match('/^[A-Za-z0-9_-]{1,250}$/', $id_payin)) {
			$code = 400;
		} else {
			$this->load->model('extension/synqt/payment/synqt');

			// Unknown payins are acknowledged so SYNQT stops retrying them
			if (!$this->model_extension_synqt_payment_synqt->getPayin($id_payin)) {
				$code = 200;
			} else {
				$code = $this->sync($id_payin) ? 200 : 500;
			}
		}

		// The ID is untrusted input, so it is length limited and JSON quoted in the log
		$this->debug('Callback for idPayin ' . json_encode(substr($id_payin, 0, 250)) . ': HTTP ' . $code);

		if ($code != 200) {
			$this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' ' . $code . ' ' . ($code == 400 ? 'Bad Request' : 'Internal Server Error'));
		}

		// Response only sends headers along with a body
		$this->response->setOutput($code == 200 ? 'OK' : 'ERROR');
	}

	/**
	 * Cron
	 *
	 * Checks attempts without a final status, in case a callback never arrived.
	 * Registered as an hourly cron job when the extension is installed.
	 *
	 * @param int $cron_id
	 *
	 * @return void
	 */
	public function cron(int $cron_id = 0): void {
		// Only run by the cron runner, which passes a cron_id, not as a public route
		if (!$cron_id) {
			return;
		}

		$this->load->model('extension/synqt/payment/synqt');

		// shortcut: checks pending payins one by one; batch them if volume nears SYNQT's 5 req/s limit
		foreach ($this->model_extension_synqt_payment_synqt->getPendingPayins() as $result) {
			$this->sync($result['id_payin']);
		}
	}

	/**
	 * Sync
	 *
	 * Fetches the payin from SYNQT and moves the order to the matching status.
	 * Idempotent and serialised per order.
	 *
	 * @param string $id_payin
	 *
	 * @return string SYNQT status, NOT_FOUND if the customer never submitted the payin, or empty on error
	 */
	private function sync(string $id_payin): string {
		$this->load->model('extension/synqt/payment/synqt');
		$this->load->model('checkout/order');

		$payin_info = $this->model_extension_synqt_payment_synqt->getPayin($id_payin);

		if (!$payin_info || !$this->model_extension_synqt_payment_synqt->lock($payin_info['order_id'])) {
			return '';
		}

		try {
			$order_info = $this->model_checkout_order->getOrder($payin_info['order_id']);

			$token = $order_info ? $this->getToken(['GET /payins/' . $id_payin], ['validitySecs' => 60]) : '';

			if (!$token) {
				return '';
			}

			$payin = $this->api('GET', '/payins/' . $id_payin, '', $token);

			if ($payin === null) {
				// Never submitted; stop polling once the Payment Web App token has expired
				$this->model_extension_synqt_payment_synqt->expirePayin($id_payin);

				return 'NOT_FOUND';
			}

			$status = $payin['process']['status'] ?? '';

			if (!$status) {
				return '';
			}

			$this->debug('Payin ' . $id_payin . ' (order ' . $order_info['order_id'] . '): status ' . $status . ', requested ' . ($payin['paymentRequested']['money']['amount'] ?? '?') . ' ' . ($payin['paymentRequested']['money']['currencyCode'] ?? '?') . ', test ' . (empty($payin['process']['isTest']) ? 'no' : 'yes') . ', failure reasons ' . json_encode($payin['process']['failureReasons'] ?? []));

			// Re-read after the lock, an earlier request may already have applied this status
			$payin_info = $this->model_extension_synqt_payment_synqt->getPayin($id_payin);

			if ($payin_info['status'] == $status) {
				return $status;
			}

			$payins = $this->model_extension_synqt_payment_synqt->getPayins($order_info['order_id']);

			$paid_id = '';

			foreach ($payins as $result) {
				if ($result['status'] == 'SUCCESS' && $result['id_payin'] != $id_payin) {
					$paid_id = $result['id_payin'];
				}
			}

			$order_status_id = 0;
			$comment = 'SYNQT ' . $id_payin . ': ' . $status;
			$notify = false;

			switch ($status) {
				case 'SUCCESS':
					if ($paid_id) {
						$order_status_id = (int)$order_info['order_status_id'];
						$comment = 'SYNQT payin ' . $id_payin . ' also succeeded after this order was already paid by ' . $paid_id . '. Check for a duplicate payment and refund it in the SYNQT Merchant Back-office.';
					} elseif (!$this->isMatch($payin, $order_info) || ($this->config->get('payment_synqt_test') === '0' && !empty($payin['process']['isTest']))) {
						// Falls back to the store's fraud status until a review status is saved
						$order_status_id = (int)($this->config->get('payment_synqt_review_status_id') ?: $this->config->get('config_fraud_status_id'));
						$comment .= ' but its amount, currency or test flag does not match this order. Check it in the SYNQT Merchant Back-office before fulfilling.';

						$this->log->write($comment);
					} else {
						$order_status_id = (int)$this->config->get('payment_synqt_order_status_id');
						$notify = true;
					}
					break;
				case 'PROCESSING':
					// Only makes a new order visible, a status set earlier is kept
					if (!$paid_id && !$order_info['order_status_id']) {
						$order_status_id = (int)$this->config->get('config_order_status_id');
						$notify = true;
					}
					break;
				case 'FAILED':
				case 'REFUSED':
					// Ignore failures of earlier attempts; the customer may have retried
					if (!$paid_id && $payins[0]['id_payin'] == $id_payin && $payin_info['status'] != 'SUCCESS') {
						$order_status_id = (int)$this->config->get('payment_synqt_failed_status_id');
						$comment .= ': ' . json_encode($payin['process']['failureReasons'] ?? []);
					}
					break;
			}

			if ($order_status_id) {
				$this->model_checkout_order->addHistory($order_info['order_id'], $order_status_id, $comment, $notify);
			}

			$this->model_extension_synqt_payment_synqt->editStatus($id_payin, $status);

			return $status;
		} finally {
			$this->model_extension_synqt_payment_synqt->unlock($payin_info['order_id']);
		}
	}

	/**
	 * Is Match
	 *
	 * The amount travels in the customer's browser URL and SYNQT can confirm a
	 * different amount received, so a paid payin must match the order.
	 *
	 * @param array<string, mixed> $payin
	 * @param array<string, mixed> $order_info
	 *
	 * @return bool
	 */
	private function isMatch(array $payin, array $order_info): bool {
		// Requested, credited (money) and owed by the customer (moneyRequired) must all equal the order total
		$amounts = [$payin['paymentRequested']['money'] ?? []];

		foreach (['money', 'moneyRequired'] as $key) {
			if (isset($payin['paymentMethodResponse'][$key])) {
				$amounts[] = $payin['paymentMethodResponse'][$key];
			}
		}

		foreach ($amounts as $money) {
			$amount = number_format((float)($money['amount'] ?? 0), $this->currency->getDecimalPlace($order_info['currency_code']), '.', '');

			if ($amount != $this->getAmount($order_info) || ($money['currencyCode'] ?? '') != $order_info['currency_code']) {
				return false;
			}
		}

		// failureReasons is a single object or a list
		$reasons = $payin['process']['failureReasons'] ?? [];
		$codes = isset($reasons['failureReasonCode']) ? [$reasons['failureReasonCode']] : array_column($reasons, 'failureReasonCode');

		return !in_array('DIFFERENT_AMOUNT_CONFIRMED', $codes);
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
	 * Signs the request with the private key when one is set, otherwise sends
	 * the deprecated merchant secret.
	 *
	 * @param array<string>        $operations
	 * @param array<string, mixed> $extra      request fields, e.g. money or validitySecs
	 *
	 * @return string JWT, or empty on error
	 */
	private function getToken(array $operations, array $extra = []): string {
		$request = array_merge([
			'merchantCode' => $this->config->get('payment_synqt_merchant_code'),
			'validitySecs' => 3600,
			'operations'   => $operations
		], $extra);

		$headers = [];

		$private_key = (string)$this->config->get('payment_synqt_private_key');

		if ($private_key) {
			$request['timestamp'] = time();

			// SYNQT verifies the signature against these exact bytes
			$body = json_encode($request);

			if (!openssl_sign($body, $signature, $private_key, OPENSSL_ALGO_SHA256)) {
				$this->log->write('SYNQT could not sign the token request, check the private key');

				return '';
			}

			$headers[] = 'X-Signature: ' . base64_encode($signature);
		} else {
			$request['secret'] = $this->config->get('payment_synqt_secret');

			$body = json_encode($request);
		}

		$response = $this->api('POST', '/auth-tokens', $body, '', $headers);

		return $response['token'] ?? '';
	}

	/**
	 * API
	 *
	 * @param string        $method
	 * @param string        $path
	 * @param string        $body    JSON, sent exactly as given as it may be signed
	 * @param string        $token
	 * @param array<string> $headers
	 *
	 * @return array<string, mixed>|null decoded response, empty on error, null if the entity does not exist (HTTP 410)
	 */
	private function api(string $method, string $path, string $body = '', string $token = '', array $headers = []): ?array {
		$headers[] = 'Accept: application/json';
		$headers[] = 'X-API-Version: 2';

		if ($token) {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		$url = $this->getHost('api') . $path;

		$curl = curl_init($url);

		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($curl, CURLOPT_TIMEOUT, 30);

		if ($method == 'POST') {
			$headers[] = 'Content-Type: application/json';

			curl_setopt($curl, CURLOPT_POST, true);
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}

		curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

		$response = curl_exec($curl);
		$code = curl_getinfo($curl, CURLINFO_HTTP_CODE);

		// Bodies are not logged on success, they carry tokens and customer details
		$this->debug('API ' . $method . ' ' . $url . ': HTTP ' . $code);

		if ($code == 410) {
			return null;
		}

		if ($code != 200) {
			// Request body is not logged, it holds the merchant secret
			$this->log->write('SYNQT ' . $method . ' ' . $path . ' failed with HTTP ' . $code . ': ' . ($response ?: curl_error($curl)));

			return [];
		}

		return json_decode((string)$response, true) ?: [];
	}

	/**
	 * Get Host
	 *
	 * @param string $type api or webapp
	 *
	 * @return string
	 */
	private function getHost(string $type): string {
		// Keyed by the saved payment_synqt_test value, which was a sandbox on/off switch before Stable was added
		$environments = [
			'1'      => ['api' => 'https://api.sandbox.synqt.io', 'webapp' => 'https://payment.sandbox.synqt.io/'],
			'0'      => ['api' => 'https://api.synqt.io', 'webapp' => 'https://payment.synqt.io/'],
			'stable' => ['api' => 'https://api.stable.aopay.io', 'webapp' => 'https://payment.stable.aopay.io/']
		];

		$environment = (string)$this->config->get('payment_synqt_test');

		// Stable is only for developing this extension, so it needs SYNQT_DEVELOPMENT in config.php
		if ($environment == 'stable' && !(defined('SYNQT_DEVELOPMENT') && SYNQT_DEVELOPMENT)) {
			$environment = '1';
		}

		return ($environments[$environment] ?? $environments['1'])[$type];
	}

	/**
	 * Debug
	 *
	 * Writes to the error log when Debug Logging is on.
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	private function debug(string $message): void {
		if ($this->config->get('payment_synqt_debug')) {
			$this->log->write('SYNQT ' . $message);
		}
	}
}
