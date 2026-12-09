<?php
/**
 * Action payment.
 *
 * @param array $params
 *
 * @return array
 *   API result array.
 * @throws CRM_Core_Exception
 */
function civicrm_api3_payment_processor_preapprove($params) {
  // Preapproval happens before the contribution exists - the contribution
  // is not something the caller should be specifying.
  unset($params['contributionID']);
  // This api is available to anonymous users for javascript pre-approval
  // flows (PayPal Checkout). Card details are never sent this way.
  if (isset($params['credit_card_number']) || isset($params['cvv2'])) {
    throw new CRM_Core_Exception('Card details cannot be submitted to preapprove');
  }
  $paymentProcessor = civicrm_api3('PaymentProcessor', 'getsingle', ['id' => $params['payment_processor_id']]);
  $processor = Civi\Payment\System::singleton()->getById($params['payment_processor_id']);
  if (empty($paymentProcessor['is_active'])
    || !$processor instanceof CRM_Core_Payment_OmnipayMultiProcessor
    || !$processor->isPreApproveViaApi()
  ) {
    throw new CRM_Core_Exception('This payment processor does not support preapprove');
  }
  $processor->setPaymentProcessor($paymentProcessor);
  $result = $processor->doPreApproval($params);
  if (is_a($result, 'CRM_Core_Error')) {
    throw CRM_Core_Exception('Payment failed');
  }
  return civicrm_api3_create_success([$result['pre_approval_parameters']], $params);
}

/**
 * Action payment.
 *
 * @param array $params
 *
 * @return array
 */
function _civicrm_api3_payment_processor_preapprove_spec(&$params) {
  $params['payment_processor_id']['api.required'] = 1;
  $params['amount']['api.required'] = 1;
  $params['component']['api.default'] = 'contribute';
  $params['component']['api.required'] = 'currency';
  $params['is_recur']['api.default'] = 0;
}
