<?php
/*
 +--------------------------------------------------------------------+
 | CiviCRM version 4.5                                                |
 +--------------------------------------------------------------------+
 | Copyright CiviCRM LLC (c) 2004-2014                                |
 +--------------------------------------------------------------------+
 | This file is a part of CiviCRM.                                    |
 |                                                                    |
 | CiviCRM is free software; you can copy, modify, and distribute it  |
 | under the terms of the GNU Affero General Public License           |
 | Version 3, 19 November 2007 and the CiviCRM Licensing Exception.   |
 |                                                                    |
 | CiviCRM is distributed in the hope that it will be useful, but     |
 | WITHOUT ANY WARRANTY; without even the implied warranty of         |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.               |
 | See the GNU Affero General Public License for more details.        |
 |                                                                    |
 | You should have received a copy of the GNU Affero General Public   |
 | License and the CiviCRM Licensing Exception along                  |
 | with this program; if not, contact CiviCRM LLC                     |
 | at info[AT]civicrm[DOT]org. If you have questions about the        |
 | GNU Affero General Public License or the licensing of CiviCRM,     |
 | see the CiviCRM license FAQ at http://civicrm.org/licensing        |
 +--------------------------------------------------------------------+
*/

use Civi\Core\Lock\LockInterface;
use CiviOmniPay\Omnipay\Omnipay;
use CiviOmniPay\Omnipay\Common\AbstractGateway;
use CRM_Omnipaymultiprocessor_ExtensionUtil as E;
use CiviOmniPay\GuzzleHttp\Middleware;
use CiviOmniPay\GuzzleHttp\HandlerStack;
use CiviOmniPay\Omnipay\Common\Http\Client;
use CiviOmniPay\Http\Adapter\Guzzle6\Client as HttpPlugClient;
use Civi\Api4\Contribution;

/**
 * Class CRM_Core_Payment_OmnipayMultiProcessor.
 */
class CRM_Core_Payment_OmnipayMultiProcessor extends CRM_Core_Payment_PaymentExtended implements serializable {

  /**
   * names of fields in payment processor table that relate to configuration of the processor instance
   *
   * @var array
   */
  protected $_configurationFields = [
    'user_name',
    'password',
    'signature',
    'subject',
  ];

  /**
   * Lock interface for the mysql lock.
   *
   * Note this releases the lock on __destruct so needs
   * to outlive calls to `getLock`.
   *
   * @var LockInterface
   */
  protected $lock;

  /**
   * Retrieved contribution.
   *
   * @var \Civi\Api4\Generic\Result
   */
  protected $contribution;

  /**
   * Instance of property bag.
   *
   * Note that we might opt to copy the class into this extension & modify it
   * if we decide to adopt the property bag more thoroughly. Alternatively we
   * will use the core one if the core processors (or at least some) are migrated
   * to use it.
   *
   * @var \Civi\Payment\PropertyBag
   */
  protected $propertyBag;

  /**
   * For PHP8.1
   * https://www.php.net/manual/en/language.oop5.magic.php#object.serialize
   * @return array
   */
  public function __serialize(): array {
    $data = (object) get_object_vars($this);
    $this->cleanupObjectForSerialization($data, TRUE);
    return (array) $data;
  }

  /**
   * Serialize, first removing gateway
   *
   * https://www.php.net/manual/en/class.serializable.php
   *
   * @return string
   */
  public function serialize(): string {
    return serialize($this->__serialize());
  }

  /**
   * Unserialize
   *
   * https://www.php.net/manual/en/class.serializable.php
   *
   * @param string $data
   */
  public function unserialize($data) {
    $values = unserialize($data);
    $this->__unserialize($values);
  }

  /**
   * For PHP8.1
   * https://www.php.net/manual/en/language.oop5.magic.php#object.unserialize
   *
   * @param array $data
   */
  public function __unserialize(array $data): void {
    foreach ($data as $key => $value) {
      if (property_exists($this, $key)) {
        $this->$key = $value;
      }
    }
  }

  /**
   * Omnipay gateway.
   *
   * @var AbstractGateway
   */
  protected $gateway;

  /**
   * Quickform key.
   *
   * This value references the user session if being used within a session.
   *
   * @var string
   */
  protected $qfKey;

  /**
   * @return string
   */
  public function getQfKey(): string {
    return $this->qfKey;
  }

  /**
   * @param string $qfKey
   */
  public function setQfKey(string $qfKey): void {
    $this->qfKey = $qfKey;
  }

  /**
   * Process payment with external gateway.
   *
   * @param array $params assoc array of input parameters for this transaction
   *
   * @param string $component
   *
   * @return array
   *   The result in an nice formatted array (or an error object)
   * @throws CRM_Core_Exception
   */
  public function doPayment(&$params, $component = 'contribute'): array {
    // If we have a $0 amount, skip call to processor and set payment_status to Completed.
    if ($params['amount'] == 0) {
      return $this->setStatusPaymentCompleted([]);
    }
    if (is_object($params)) {
      // I recently tried to fix the checking in the Dummmy processor to be strict & enforce the documented payment
      // processor contract for recurring. That work was reverted in core but it became apparent in the process that
      // a) There is custom code passing the PropertyBag to the payment processors. I did think we decided to avoid passing
      // propertyBag to payment processors as it seems to be a really complicated & brittle way to get around documenting
      // the contract & patching code to meet the contact. However, if you are reading this you are probably using an
      // extension that does pass the object out.
      // b) it became apparent PropertyBag does not set the 'is_recur' value such that it is accessible to payment
      // Processors like Omnipay & Authorize.net that rely on that value being passed. Core code does pass it
      // and has done since 2014.
      // c) I made a really good decision 2 years ago to officially pass off any engagement with PropertyBag to the
      // rest of the core team. My recent experience made it clear to me that I should continue to avoid any
      // engagement with the PropertyBag - so If you are reading this and choose to try to fix the extension or
      // PropertyBag please do not ping me or otherwise try
      // to involve me.
      CRM_Core_Error::deprecatedWarning('A property bag object has been passed into the Omnipay processor. As of CiviCRM 5.69 this will mean that Omnipay (and Authorize.net, and others) will not behave as expected for recurring contributions. PropertyBag does not meet the recurring contribution contract https://docs.civicrm.org/dev/en/latest/extensions/payment-processors/paymentclass/#recurring-contribution-parameters & may not work properly. Core code does not pass the propertyBag to the payment processor so this is coming from an extension you are using');
    }

    $params['component'] = strtolower($component);
    $this->initialize($params);
    $this->saveBillingAddressIfRequired($params);

    try {
      if (!empty($params['token'])) {
        $response = $this->doTokenPayment($params);
      }
      // 'create_card_action' is a bit of a sagePay hack - see https://github.com/thephpleague/omnipay-sagepay/issues/157
      // don't rely on it being unchanged - tests & comments are your friend.
      elseif (!empty($params['is_recur']) && $this->getProcessorTypeMetadata('create_card_action') !== 'purchase') {
        $response = $this->gateway->createCard($this->getCreditCardOptions(array_merge($params, ['action' => 'Purchase']), $this->_component))->send();
      }
      else {
        $response = $this->gateway->purchase($this->getCreditCardOptions($params))
          ->send();
      }
      if ($response->isSuccessful()) {
        if (method_exists($response, 'getCardReference') && $response->getCardReference()) {
          $params['token'] = $response->getCardReference();
        }
        // mark order as complete
        if (!empty($params['is_recur'])) {
          $paymentTokenID = $this->savePaymentToken($params);
          civicrm_api3('ContributionRecur', 'create', ['id' => $params['contributionRecurID'], 'payment_token_id' => $paymentTokenID]);
        }
        $params['trxn_id'] = $response->getTransactionReference();
        $params = $this->setStatusPaymentCompleted($params);
        // @todo fetch masked card, card type, card expiry from params. Eway def provides these.
        //gross_amount ? fee_amount?
        return $params;
      }
      if ($response->isRedirect()) {
        if ($response->getTransactionReference()) {
          // Most processors don't return a reference at this stage, but it's OK
          // to store the reference if they do (ie. SagePay). Note that this might
          // be a temporary fix as I'm considering creating a payment token record might be
          // more appropriate.
          Contribution::update(FALSE)
            ->addWhere('id', '=', $params['contributionID'])
            ->setValues(['trxn_id' => $response->getTransactionReference()])->execute();
          // Save the transaction details for recurring if is-recur as a token
          // @todo - consider always saving these & not updating the contribution at all.
          if (!empty($params['is_recur'])) {
            // Ideally this would be getToken - see https://github.com/thephpleague/omnipay-sagepay/issues/157
            $this->storePaymentToken($params, (int) $params['contributionRecurID'], $response->getTransactionReference());
          }
        }
        $isTransparentRedirect = ($response->isTransparentRedirect() || !empty($this->gateway->transparentRedirect));
        $this->cleanupClassForSerialization(TRUE);
        $this->pruneProcessorObjectsOutOfSession();

        CRM_Core_Session::storeSessionObjects(FALSE);
        if ($response->isTransparentRedirect()) {
          $this->storeTransparentRedirectFormData($params['qfKey'], $response->getRedirectData() + [
              'payment_processor_id' => $this->_paymentProcessor['id'],
              'post_submit_url' => $response->getRedirectURL(),
              'contact_id' => $params['contactID'],
            ]);
          $url = CRM_Utils_System::url('civicrm/payment/details', ['key' => $params['qfKey']]);
          $this->log('success_redirect', ['url' => $url]);
          CRM_Utils_System::redirect($url);
        }
        $response->redirect();
      }
      else {
        return $this->handleError('alert', 'failed processor transaction ' . $this->_paymentProcessor['payment_processor_type'], [$response->getCode() => $response->getMessage()]);
      }
    }
    catch (\Exception $e) {
      // internal error, log exception and display a generic message to the customer
      //@todo - looks like invalid credit card numbers are winding up here too - we could handle separately by capturing that exception type - what is good fraud practice?
      return $this->handleError('error', 'unknown processor error ' . $this->_paymentProcessor['payment_processor_type'], [$e->getCode() => $e->getMessage()], $e->getCode(), 'Sorry, there was an error processing your payment. Please try again later.');
    }
    // Only a redirect gets here. Omnipay 3 sends it but no longer exits
    // (Omnipay 2 did), so end the request as CRM_Utils_System::redirect()
    // does. This is outside the try block so that the exception civiExit()
    // throws in tests is not handled as a processor error.
    CRM_Utils_System::civiExit();
  }

  /**
   * Check a completed payment charged the amount and currency we asked for.
   *
   * When completing a payment the amount was agreed earlier, outside our
   * control - PayPal Checkout has the amount approved in the browser, and
   * completing the payment charges whatever was approved. So check what the
   * gateway reports it charged before treating the payment as complete.
   * (Recurring & other server initiated charges send the amount from here so
   * are not checked.)
   *
   * Currently this only checks the PayPal REST response format
   * (transactions[0].amount). Other gateways' responses are not checked here
   * as they do not all report the amount, or report it in the same units.
   *
   * @param \CiviOmniPay\Omnipay\Common\Message\ResponseInterface $response
   * @param array $params
   *
   * @throws \Civi\Payment\Exception\PaymentProcessorException
   */
  protected function validateCompletedPaymentAmount($response, array $params): void {
    $data = $response->getData();
    if (!is_array($data) || !isset($data['transactions'][0]['amount']['total'])) {
      return;
    }
    $reportedAmount = $data['transactions'][0]['amount']['total'];
    $reportedCurrency = $data['transactions'][0]['amount']['currency'] ?? NULL;
    $expectedCurrency = $this->getCurrency($params);
    $isCurrencyMismatch = $reportedCurrency && strtoupper($reportedCurrency) !== strtoupper((string) $expectedCurrency);
    if ($isCurrencyMismatch || abs((float) $reportedAmount - (float) $params['amount']) >= 0.005) {
      $this->handleError('alert', 'payment amount does not match the amount requested', [
        'expected_amount' => $params['amount'],
        'expected_currency' => $expectedCurrency,
        'reported_amount' => $reportedAmount,
        'reported_currency' => $reportedCurrency,
        'transaction_reference' => $response->getTransactionReference(),
      ]);
    }
  }

  /**
   * Does this processor support refunds?
   *
   * Generic for any Omnipay gateway that exposes a refund() method
   * (the tested target is Mollie). The gateway class is resolved without
   * instantiating it, so this is safe to call in listing contexts.
   *
   * @return bool
   */
  public function supportsRefund() {
    try {
      $this->ensurePaymentProcessorTypeIsSet();
      $shortName = str_replace('omnipay_', '', $this->_paymentProcessor['payment_processor_type']);
      $gatewayClass = \CiviOmniPay\Omnipay\Common\Helper::getGatewayClassName($shortName);
      return class_exists($gatewayClass) && method_exists($gatewayClass, 'refund');
    }
    catch (\Exception $e) {
      return FALSE;
    }
  }

  /**
   * Submit a refund to the payment processor.
   *
   * Generic for any Omnipay gateway that exposes a refund() method; the
   * tested target is Mollie. On failure an exception is thrown (rather than
   * returning a failure array) so that CiviCRM never records a refund that
   * the gateway rejected.
   *
   * @param array $params
   *   Expected keys: trxn_id (the gateway's original transaction reference),
   *   amount, and optionally currency (resolved from the original financial
   *   transaction when omitted).
   *
   * @return array
   *   refund_trxn_id, refund_status ('Completed'), fee_amount, trxn_date.
   *
   * @throws \Civi\Payment\Exception\PaymentProcessorException
   */
  public function doRefund(&$params) {
    if (empty($params['trxn_id']) || empty($params['amount'])) {
      throw new \Civi\Payment\Exception\PaymentProcessorException('doRefund requires trxn_id and amount');
    }
    $currency = $params['currency'] ?? NULL;
    if (empty($currency)) {
      // Look up the currency of the original transaction so the refund is
      // issued in the same currency; fall back to the default currency.
      $originalTrxn = \Civi\Api4\FinancialTrxn::get(FALSE)
        ->addSelect('currency')
        ->addWhere('trxn_id', '=', $params['trxn_id'])
        ->execute()
        ->first();
      $currency = $originalTrxn['currency'] ?? $this->getCurrency($params);
    }
    $this->ensurePaymentProcessorTypeIsSet();
    $this->createGatewayObject();
    $this->setProcessorFields();

    $refundOptions = [
      'action' => 'Refund',
      'transactionReference' => $params['trxn_id'],
      'amount' => \Civi::format()->machineMoney($params['amount'], $currency),
      'currency' => $currency,
      // Mollie requires a description; it may be shown to the customer
      // (e.g. on their bank statement) depending on the payment method.
      'description' => $params['description'] ?? ts('Refund of payment %1', [1 => $params['trxn_id']]),
    ];
    CRM_Utils_Hook::alterPaymentProcessorParams($this, $params, $refundOptions);
    unset($refundOptions['action']);

    try {
      $response = $this->gateway->refund($refundOptions)->send();
    }
    catch (\Exception $e) {
      throw new \Civi\Payment\Exception\PaymentProcessorException('Refund failed: ' . $e->getMessage());
    }
    if (!$response->isSuccessful()) {
      throw new \Civi\Payment\Exception\PaymentProcessorException('Refund failed: ' . $response->getMessage());
    }
    return [
      // Prefer the refund's own reference. Per the Omnipay contract only
      // getTransactionReference() is guaranteed; getTransactionId() defaults
      // to null and echoes a merchant-supplied id, which we never send on a
      // refund - so for standard gateways this falls through to the contract
      // method. Mollie is the exception: it overrides getTransactionId() to
      // expose the new refund id (re_...) and keeps the original payment id
      // (tr_...) in getTransactionReference().
      'refund_trxn_id' => $response->getTransactionId() ?: $response->getTransactionReference(),
      'refund_status' => 'Completed',
      'fee_amount' => 0,
      'trxn_date' => date('YmdHis'),
    ];
  }

  /**
   * Initialize class variables.
   *
   * @param array $params
   *
   * @throws \CRM_Core_Exception
   * @throws \CRM_Core_Exception
   */
  protected function initialize(&$params) {
    $this->_component = $params['component'];
    $this->setQfKey($params['qfKey'] ?? '');
    $this->ensurePaymentProcessorTypeIsSet();
    $this->createGatewayObject();
    $this->setProcessorFields();
    $this->setContributionReference($params['contributionID'] ?? NULL);
    $this->storeReturnUrls($params['participantID'] ?? $params['eventID'] ?? NULL);
  }

  /**
   * Get data that needs to be passed through to the processor.
   *
   * @return array
   */
  protected function getProcessorPassThroughFields() {
    $passThroughFields = $this->getProcessorTypeMetadata('pass_through_fields');
    return $passThroughFields ? $passThroughFields : [];
  }

  /**
   * Unset any Payment processor objects from the session keys.
   *
   * The form array will include payment processor objects. These
   * don't always unserialize well per
   * https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/issues/145
   * and are not really best practice either IHMO.
   *
   * I'm fairly sure they evolved through a process of setting on the form
   * without any particular concern to whether they should or shouldn't be
   * in the session.
   */
  protected function pruneProcessorObjectsOutOfSession(): void {
    foreach ((CRM_Core_Session::$_managedNames ?? []) as $formObject) {
      if (isset($_SESSION[$formObject[0]][$formObject[1]])) {
        $sessionValue = &$_SESSION[$formObject[0]][$formObject[1]];
        if (isset($sessionValue['paymentProcessor']['object'])) {
          unset($sessionValue['paymentProcessor']['object']);
        }
        if (isset($sessionValue['paymentProcessors'])) {
          foreach ($sessionValue['paymentProcessors'] as $id => $processor) {
            if (isset($processor['object'])) {
              unset($sessionValue['paymentProcessors'][$id]['object']);
            }
          }
        }
      }
    }
  }

  /**
   * Paypal express replaces the submit button with it's own.
   *
   * @return bool
   *   Should the form button by suppressed?
   */
  public function isSuppressSubmitButtons(): bool {
    return (bool) $this->getProcessorTypeMetadata('suppress_submit_button');
  }

  /**
   * Opportunity for the payment processor to override the entire form build.
   *
   * @param CRM_Core_Form $form
   *
   * @return bool
   *   Should form building stop at this point?
   * @throws \Civi\Payment\Exception\PaymentProcessorException
   */
  public function buildForm(&$form) {
    $formTitle = ($form->_title) ?? self::getReferrerFormTitle();
    if (empty($formTitle)) {
      $formTitle = $form->getTitle();
    }
    $regions = $this->getProcessorTypeMetadata('regions');
    $jsVariables = [
      'paymentProcessorId' => $this->_paymentProcessor['id'],
      'currency' => $form->getCurrency(),
      'is_test' => $this->_is_test,
      'title' => $formTitle,
    ];
    $clientSideCredentials = $this->getProcessorTypeMetadata('client_side_credentials');
    if ($clientSideCredentials) {
      foreach ($clientSideCredentials as $key => $clientSideKey) {
        $jsVariables[$clientSideKey] = $this->_paymentProcessor[$key];
      }
    }
    CRM_Core_Resources::singleton()->addVars('omnipay', $jsVariables);
    if (is_array($regions)) {
      foreach ($regions as $region => $additions) {
        foreach ($additions as $addition) {
          CRM_Core_Region::instance($region)->add(
            $addition
          );
        }
      }
    }
    return FALSE;
  }

  /**
   * Set fields on payment processor based on the labels.
   *
   * This is based on the payment_processor_type table & the values in the payment_processor table.
   *
   * @throws CRM_Core_Exception
   */
  public function setProcessorFields(): void {
    $fields = $this->getProcessorFields();
    try {
      foreach ($fields as $name => $value) {
        $this->setGatewayParamIfExists($name, $value);
      }
      if (\Civi::settings()->get('omnipay_test_mode')) {
        $this->_is_test = TRUE;
      }
      if (in_array('testMode', array_keys($this->gateway->getDefaultParameters()))) {
        if (method_exists($this->gateway, 'setDeveloperMode')) {
          $this->gateway->setDeveloperMode($this->_is_test);
        }
        else {
          $this->gateway->setTestMode($this->_is_test);
        }
      }
    }
    catch (Exception $e) {
      throw new CRM_Core_Exception('Processor is incorrectly configured');
    }
  }

  /**
   * Get array of payment processor configuration fields keyed by the relevant payment processor properties.
   *
   * For example the field might be displayed as 'Secret Key' - the payment processor property is secretKey
   * We will give 'ID special treatment as it would be pretty ugly to present the end user with a label saying 'Id'
   *
   * @return array
   *   Payment processor configuration fields
   *
   * @throws CRM_Core_Exception
   */
  public function getProcessorFields(): array {
    $labelFields = $result = [];
    foreach ($this->_configurationFields as $configField) {
      if (!empty($this->_paymentProcessor[$configField])) {
        $labelFields[$configField] = "{$configField}_label";
      }
    }
    $processorFields = civicrm_api3('payment_processor_type', 'getsingle', [
        'id' => $this->_paymentProcessor['payment_processor_type_id'],
        'return' => $labelFields,
      ]
    );

    foreach ($labelFields as $field => $label) {
      $result[$this->camelFieldName($processorFields[$label])] = $this->_paymentProcessor[$field];
    }
    return $result;
  }

  /**
   * Get preapproval details that have been set.
   *
   * @param array $detail
   *
   * @return array mixed
   */
  function getPreApprovalDetails($detail) {
    return $detail;
  }

  /**
   * Core specifically won't save billing address if you use notify mode so we make up for that here.
   *
   * For example a transparent Redirect (POST credit card form off-site) processor has some features of each.
   *
   * Rather than try to categorise the processor we say 'if a contribution exists and it does not have a billing address but we have billing
   * fields in our form we will create a billing address for the payment
   *
   * @param array $params
   */
  private function saveBillingAddressIfRequired($params) {
    if (!empty($params['contributionID']) && $this->hasBillingAddressFields($params)) {
      $contribution = civicrm_api3('contribution', 'getsingle', ['id' => $params['contributionID'], 'return' => 'address_id, contribution_status_id']);
      if (empty($contribution['address_id'])) {
        civicrm_api3('contribution', 'create', [
          'id' => $params['contributionID'],
          // required due to CRM-15105
          'contribution_status_id' => $contribution['contribution_status_id'],
          'address_id' => CRM_Contribute_BAO_Contribution::createAddress($params, CRM_Core_BAO_LocationType::getBilling()),
        ]);
      }
    }
  }

  /**
   * Check for billing address fields.
   *
   * Are there any billing address fields in the params array (not including billing-first-name - only true address fields)
   *
   * @param array $params
   *
   * @return bool
   */
  private function hasBillingAddressFields($params) {
    $billingFields = array_intersect_key($params, array_flip($this->getBillingAddressFields()));
    return !empty($billingFields);
  }

  /**
   * Get fieldname in format used in gateway functions $this->gateway->setSecretKey.
   *
   * We remove spaces & camel it
   *
   * @param string $fieldName
   *
   * @return string
   */
  private function camelFieldName($fieldName) {
    return str_replace(' ', '', ucwords(strtolower($fieldName)));
  }

  /**
   * Generate card object from CiviCRM params.
   *
   * At this stage we are not yet mapping
   * - startMonth
   * - startYear
   * - issueNumber
   * - frequency_interval,
   * - frequency_day,
   * - frequency_installments
   * - shipping fields
   *
   * @param array $params
   *
   * @return array|null
   */
  private function getCreditCardObjectParams($params) {
    $billingID = $locationTypes = CRM_Core_BAO_LocationType::getBilling();
    $cardFields = [];
    $basicMappings = [
      'firstName' => 'billing_first_name',
      'lastName' => 'billing_last_name',
      'email' => 'email',
      'billingAddress1' => 'billing_street_address-' . $billingID,
      'billingAddress2' => 'supplemental_address-' . $billingID,
      'billingCity' => 'billing_city-' . $billingID,
      'billingPostcode' => 'billing_postal_code-' . $billingID,
      'billingState' => 'billing_state_province-' . $billingID,
      'billingCountry' => 'billing_country-' . $billingID,
      // we don't specifically anticipate phone to come through - adding this & company as 'best guess'
      'billingPhone' => 'phone',
      'company' => 'organization_name',
      'type' => 'credit_card_type',
    ];

    foreach ($basicMappings as $cardField => $civicrmField) {
      $cardFields[$cardField] = isset($params[$civicrmField]) ? $params[$civicrmField] : '';
    }

    // billingCountry and billingState are numeric and in "_id" fields when submitted via a contribution confirm page
    if (empty($cardFields['billingCountry']) && isset($params['billing_country_id-' . $billingID])) {
      $cardFields['billingCountry'] = $params['billing_country_id-' . $billingID];
    }
    if (is_numeric($cardFields['billingCountry'])) {
      $cardFields['billingCountry'] = CRM_Core_PseudoConstant::countryIsoCode($cardFields['billingCountry']);
    }
    if (empty($cardFields['billingState']) && isset($params['billing_state_province_id-' . $billingID])) {
      $cardFields['billingState'] = $params['billing_state_province_id-' . $billingID];
    }
    if (is_numeric($cardFields['billingState'])) {
      $cardFields['billingState'] = CRM_Core_PseudoConstant::stateProvinceAbbreviation($cardFields['billingState']);
    }

    if (empty($cardFields['email'])) {
      if (!empty($params['email-' . $billingID])) {
        $cardFields['email'] = $params['email-' . $billingID];
      }
      elseif (!empty($params['email-Primary'])) {
        $cardFields['email'] = $params['email-Primary'];
      }
      else {
        foreach ($params as $fieldName => $value) {
          if (strpos($fieldName, 'email') === 0) {
            $cardFields['email'] = $value;
          }
        }
      }
    }
    if (empty(array_filter($cardFields)) && $this->getProcessorTypeMetadata('is_pass_null_for_empty_card')) {
      // sagepay hack - see https://github.com/thephpleague/omnipay-sagepay/issues/157#issuecomment-757448484
      return NULL;
    }
    return $cardFields;
  }

  /**
   * Get sensitive credit card fields.
   *
   * @param $params
   *
   * @return mixed
   */
  private function getSensitiveCreditCardObjectOptions($params) {
    $basicMappings = [
      'cvv' => 'cvv2',
      'number' => 'credit_card_number',
    ];
    foreach ($basicMappings as $cardField => $civicrmField) {
      $cardFields[$cardField] = isset($params[$civicrmField]) ? $params[$civicrmField] : '';
    }
    if (!empty($params['credit_card_exp_date'])) {
      // month & year are set by CRM_Core_Payment_Form::mapParams() on the Confirm form
      // but not when pre-approval runs from the Main form.
      $cardFields['expiryMonth'] = $params['month'] ?? CRM_Core_Payment_Form::getCreditCardExpirationMonth($params);
      $cardFields['expiryYear'] = $params['year'] ?? CRM_Core_Payment_Form::getCreditCardExpirationYear($params);
    }
    return $cardFields;
  }

  /**
   * Get options for credit card.
   *
   * @param array $params
   *
   * @return array
   * @throws \CRM_Core_Exception
   */
  protected function getCreditCardOptions(array $params): array {
    // There is no specific contract around
    // participantID or eventID - see https://docs.civicrm.org/dev/en/latest/extensions/payment-processors/paymentclass/#core-parameters
    // This is best-effort.
    $participantID = $params['participantID'] ?? NULL;
    $eventID = $params['eventID'] ?? NULL;
    $creditCardOptions = [
      'amount' => \Civi::format()->machineMoney($params['amount'], $this->getCurrency($params)),
      'currency' => $this->getCurrency($params),
      'description' => mb_substr(($params['description'] ?? ''), 0, 64, 'UTF-8'),
      'transactionId' => $this->formatted_transaction_id,
      'clientIp' => CRM_Utils_System::ipAddress(),
      'returnUrl' => $this->getReturnUrl(),
      'cancelUrl' => $this->getCancelUrl($this->getQfKey(), $participantID),
      'errorUrl' => $this->getReturnFailUrl($this->getQfKey(), $participantID, $eventID),
      'notifyUrl' => $this->getNotifyUrl(),
      'refusedUrl' => $this->getReturnFailUrl($this->getQfKey(), $participantID, $eventID),
      'successUrl' => $this->getReturnSuccessUrl($this->getQfKey()),
      'card' => $this->getCreditCardObjectParams($params),
      'cardReference' => $params['token'] ?? NULL,
      'transactionReference' => $params['token'] ?? NULL,
      'cardTransactionType' => $params['cardTransactionType'] ?? NULL,
    ];
    if (!empty($params['action'])) {
      $creditCardOptions['action'] = 'Purchase';
    }

    // Add any passthrough fields in. This allows us to define fields in metadata
    // and have them reach Omnipay with only a small amount of twisting ourselves in knots.
    foreach ($this->getPaymentFormFieldsMetadata() as $field) {
      if (!empty($field['is_pass_through']) && isset($params[$field['name']])) {
        $creditCardOptions[$field['name']] = $params[$field['name']];
      }
    }
    $creditCardOptions = array_merge($creditCardOptions, $this->getProcessorPassThroughFields());

    CRM_Utils_Hook::alterPaymentProcessorParams($this, $params, $creditCardOptions);
    // This really is a hack just for sagepay. I meant to filter all
    // empty but other processors expect it to be an object. Test cover exists.
    // https://github.com/thephpleague/omnipay-sagepay/pull/158
    if (!empty($creditCardOptions['card'])) {
      $creditCardOptions['card'] = array_merge($creditCardOptions['card'], $this->getSensitiveCreditCardObjectOptions($params));
    }
    return $creditCardOptions;
  }

  /**
   * This function checks to see if we have the right config values.
   *
   * @return string
   *   The error message if any
   */
  public function checkConfig() {
    //@todo check gateway against $this->gateway->getDefaultParameters();
  }

  /**
   * Get array of fields that should be displayed on the payment form.
   *
   * @return array
   *
   * @throws CRM_Core_Exception
   */
  public function getPaymentFormFields() {
    $fields = $this->getProcessorTypeMetadata('payment_fields');
    if ($fields !== FALSE) {
      return $fields;
    }
    if ($this->_paymentProcessor['billing_mode'] == 4 || $this->isTransparentRedirect()) {
      return [];
    }
    return $this->_paymentProcessor['payment_type'] == 1 ? $this->getCreditCardFormFields() : $this->getDirectDebitFormFields();
  }


  /**
   * Return an array of all the details about the fields potentially required for payment fields.
   *
   * Only those determined by getPaymentFormFields will actually be assigned to the form
   *
   * @return array
   *   field metadata
   */
  public function getPaymentFormFieldsMetadata() {
    $fields = parent::getPaymentFormFieldsMetadata();
    $fields['card_name'] = [
      'htmlType' => 'text',
      'name' => 'card_name',
      'title' => E::ts('Card Name'),
      'cc_field' => FALSE,
      'is_required' => TRUE,
      'contact_api' => 'display_name',
    ];
    $additionalMetadata = $this->getProcessorTypeMetadata('payment_fields_metadata');
    if ($additionalMetadata) {
      $fields = array_merge($fields, $additionalMetadata);
    }
    if ($this->isClientSideEncrypted()) {
      unset($fields['cvv2']['rules']);
    }
    return $fields;
  }

  /**
   * Get billing fields required for this block.
   *
   * @return array
   * @todo move this metadata requirement onto the class - or the mgd files
   */
  public function getBillingBlockFields(): array {
    $billingID = $locationTypes = CRM_Core_BAO_LocationType::getBilling();
    //for now we will cheat & just use the really blunt characteristics option - ie.
    // ie billing mode 1 or payment type 3 get billing fields.
    // we really want this to be metadata of the payment processors
    if ($this->_paymentProcessor['billing_mode'] != 1 && $this->_paymentProcessor['payment_type'] != 3) {
      return [];
    }
    return [
      'first_name' => 'billing_first_name',
      //'middle_name' => 'billing_middle_name',
      'last_name' => 'billing_last_name',
      'street_address' => "billing_street_address-{$billingID}",
      'city' => "billing_city-{$billingID}",
      'country' => "billing_country_id-{$billingID}",
      'state_province' => "billing_state_province_id-{$billingID}",
      'postal_code' => "billing_postal_code-{$billingID}",
    ];
  }

  /**
   * Get the fields to display for transparent direct method.
   *
   * This is the method where we post first to CiviCRM & then do a form POST to the off site processor
   * with extra fields not included in the CiviCRM form.
   *
   * It is conceivable that we could POST to the processor first but that possibility is not yet applicable to
   * the processors we have
   *
   * The metadata for the processor declares what fields to display.
   */
  public function getTransparentDirectDisplayFields() {
    $fields = $this->getProcessorTypeMetadata('transparent_redirect');
    if (isset($fields['fields'])) {
      $fields = $fields['fields'];
      $coreFields = $this->getPaymentFormFieldsMetadata();
      foreach ($fields as $fieldName => $field) {
        if (isset($coreFields[$field['core_field_name']])) {
          $fields[$fieldName] = array_merge($coreFields[$field['core_field_name']], $field);
        }
      }
      return $fields;
    }
    return [];
  }

  /**
   * Get core CiviCRM address fields.
   *
   * @param int $billingLocationID
   *
   * @return array
   * @throws \CRM_Core_Exception
   */
  public function getBillingAddressFields($billingLocationID = NULL) {
    $fields = $this->getProcessorTypeMetadata('fields');
    if (isset ($fields['billing_fields'])) {
      return $fields['billing_fields'];
    }
    if (!$this->isTransparentRedirect()) {
      return parent::getBillingAddressFields($billingLocationID);
    }
    $fields = $this->getProcessorTypeMetadata('transparent_redirect');
    if (isset ($fields['billing_fields'])) {
      return $fields['billing_fields'];
    }
    $billingFields = [
      'first_name' => 'billing_first_name',
      'middle_name' => 'billing_middle_name',
      'last_name' => 'billing_last_name',
    ];
    foreach ([
               'street_address',
               'city',
               'state_province_id',
               'postal_code',
               'country_id',
             ] as $addressField) {
      $billingFields[$addressField] = 'billing_' . $addressField . '-' . CRM_Core_BAO_LocationType::getBilling();
    }
    return $billingFields;
  }

  /**
   * Handle response from processor.
   *
   * We simply get the params from the REQUEST and pass them to a static function that
   * can also be called / tested outside the normal process
   */
  public function handlePaymentNotification() {
    $params = array_merge($_GET, $_REQUEST);
    if (empty($params['payment_processor_id'])) {
      // CRM-16422 we need to be prepared for the payment processor id to be in the url instead.
      $q = explode('/', $params['q'] ?? '');
      $lastParam = array_pop($q);
      if (is_numeric($lastParam)) {
        $params['processor_id'] = $lastParam;
      }
      $lastParam = array_pop($q);
      if (is_numeric($lastParam)) {
        // In this case the contribution id is in the url.
        $this->setContributionReference($lastParam);
      }
    }

    $paymentProcessorID = $params['processor_id'];
    $this->_paymentProcessor = civicrm_api3('payment_processor', 'getsingle', ['id' => $paymentProcessorID]);
    $this->_paymentProcessor['name'] = civicrm_api3('payment_processor_type', 'getvalue', ['id' => $this->_paymentProcessor['payment_processor_type_id'], 'return' => 'name']);
    $this->processPaymentNotification($params);
  }

  /**
   * Update Transaction based on outcome of the API.
   *
   * @param array $params
   *
   * @throws CRM_Core_Exception
   * @throws CRM_Core_Exception
   */
  public function processPaymentNotification($params) {
    $this->createGateway($params['processor_id']);
    $originalRequest = $_REQUEST;
    $_REQUEST = $params;
    $response = NULL;
    try {
      if ($this->gateway->supportsAcceptNotification()) {
        $response = $this->gateway->acceptNotification($params)->send();
      }
      else {
        $response = $this->gateway->completePurchase($params)->send();
      }
      if ($response->getTransactionId()) {
        $this->setContributionReference($response->getTransactionId(), 'strip');
      }
    }
    catch (\CiviOmniPay\Omnipay\Common\Exception\InvalidRequestException $e) {
      // This contribution id retrieval might be a duplicate.
      $q = explode('/', CRM_Utils_Array::value(CRM_Core_Config::singleton()->userFrameworkURLVar, $_GET, ''));
      array_pop($q);
      $this->setContributionReference(array_pop($q));
      if (!civicrm_api3('Contribution', 'getcount', [
        'id' => $this->transaction_id,
        'contribution_status_id' => ['IN' => ['Completed', 'Pending', 'Partially paid']],
      ])) {
        $this->redirectOrExit('fail', $response);
      }
      $this->redirectOrExit('success', $response);
    }
    // Unset gateway once we are done with it per https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/issues/55
    $this->gateway = NULL;

    if ($response->isSuccessful()) {
      try {
        //cope with CRM14950 not being implemented
        $this->loadContribution();

        if ($this->getLock() && $this->contribution['contribution_status_id:name'] !== 'Completed') {
          $this->gatewayConfirmContribution($response);
          $trxnReference = $response->getTransactionReference();
          $this->recordPayment($response, $trxnReference, (int) $params['processor_id']);
          if (!empty($this->contribution['contribution_recur_id']) && $trxnReference) {
            $this->updatePaymentTokenWithAnyExtraData($trxnReference);
          }
        }
        if (!empty($this->contribution['contribution_recur_id']) && method_exists($response, 'getCardReference') && ($tokenReference = $response->getCardReference()) != FALSE) {
          $this->storePaymentToken(array_merge($params, ['contact_id' => $this->contribution['contact_id']]), $this->contribution['contribution_recur_id'], $tokenReference);
        }
      }
      catch (CRM_Core_Exception $e) {
        if (stripos($e->getMessage(), 'Contribution already completed') === FALSE) {
          $this->handleError('error', 'ipn_completion failed', $this->transaction_id . $e->getMessage(), 9000, 'An error may have occurred. Please check your receipt is correct');
        }
      }
      $_REQUEST = $originalRequest;
      $this->redirectOrExit('success', $response);
    }
    elseif ($this->transaction_id) {
      // Mark the contribution as failed (only allowed if status=Pending).
      // We get multiple requests from some processors (eg. Sagepay) where the contribution has already been marked as "Cancelled".
      try {
        $this->loadContribution();
        if ($this->contribution['contribution_status_id:name'] === 'Pending') {
          civicrm_api3('contribution', 'create', ['id' => $this->transaction_id, 'contribution_status_id' => 'Failed']);
        }
        elseif ($this->contribution['contribution_status_id:name'] === 'Completed') {
          $this->redirectOrExit('success', $response);
        }
      }
      catch (Exception $e) {
        Civi::log()->error('CRM_Core_Payment_OmnipayMultiProcessor::processPaymentNotification: ' . $e->getMessage());
      }
    }

    $_REQUEST = $originalRequest;
    $this->redirectOrExit('fail', $response);
  }

  /**
   * Record the payment the gateway has confirmed against the contribution.
   *
   * The payment is recorded for the amount the gateway reports, so the
   * contribution is only completed once the amount actually paid covers the
   * balance. Payment.create calls completeOrder() at that point, so receipts
   * and membership / participant updates happen as before.
   *
   * Not every Omnipay response reports the amount (getAmount() is on the
   * request in Omnipay; only some drivers, such as Mollie, add it to the
   * response). Where it is not reported, the payment is taken to cover the
   * outstanding balance - which is what completetransaction did.
   *
   * @param \CiviOmniPay\Omnipay\Common\Message\ResponseInterface $response
   * @param string|null $trxnReference
   * @param int $paymentProcessorID
   *
   * @throws \CRM_Core_Exception
   */
  protected function recordPayment($response, ?string $trxnReference, int $paymentProcessorID): void {
    $contribution = Contribution::get(FALSE)
      ->addSelect('balance_amount', 'currency', 'trxn_id', 'contribution_status_id:name', 'contribution_recur_id', 'contribution_page_id.is_email_receipt', 'contribution_recur_id.is_email_receipt')
      ->addWhere('id', '=', $this->transaction_id)
      ->execute()->single();

    $reportedAmount = method_exists($response, 'getAmount') ? $response->getAmount() : NULL;
    $reportedCurrency = method_exists($response, 'getCurrency') ? $response->getCurrency() : NULL;

    if ($reportedCurrency && strtoupper($reportedCurrency) !== strtoupper((string) $contribution['currency'])) {
      // Payments are recorded in the contribution's currency without conversion.
      throw new CRM_Core_Exception(E::ts('Payment for contribution %1 was reported in %2 but the contribution is in %3. The payment has not been recorded.', [
        1 => $this->transaction_id,
        2 => $reportedCurrency,
        3 => $contribution['currency'],
      ]));
    }

    $amount = ($reportedAmount === NULL || $reportedAmount === '') ? (float) $contribution['balance_amount'] : (float) $reportedAmount;
    if ($amount <= 0) {
      throw new CRM_Core_Exception(E::ts('No payment amount to record for contribution %1.', [1 => $this->transaction_id]));
    }
    if (abs($amount - (float) $contribution['balance_amount']) >= 0.005) {
      Civi::log()->warning('Omnipay: payment of {amount} {currency} reported for contribution {id} which has an outstanding balance of {balance}.', [
        'amount' => $amount,
        'currency' => $contribution['currency'],
        'id' => $this->transaction_id,
        'balance' => $contribution['balance_amount'],
      ]);
    }

    // A gateway that does not get a 200 back will notify again. Once the
    // contribution is Completed that is caught before we get here, but not
    // if it is still Partially paid.
    if ($trxnReference && \Civi\Api4\Payment::get(FALSE)
      ->addWhere('contribution_id', '=', $this->transaction_id)
      ->addWhere('trxn_id', '=', $trxnReference)
      ->selectRowCount()
      ->execute()->count()) {
      return;
    }

    \Civi\Api4\Payment::create(FALSE)
      ->setNotificationForCompleteOrder($this->isEmailReceipt($contribution))
      ->setValues([
        'contribution_id' => (int) $this->transaction_id,
        'total_amount' => $amount,
        'trxn_id' => $trxnReference,
        'trxn_date' => date('YmdHis'),
        'payment_processor_id' => $paymentProcessorID,
      ])
      ->execute();

    if ($trxnReference && $contribution['contribution_status_id:name'] !== 'Partially paid') {
      // completetransaction replaced the contribution trxn_id with the gateway
      // reference, whereas Payment.create appends it. Keep the previous behaviour
      // so that pre-redirect data stored there (e.g. Sage Pay) is not left behind.
      Contribution::update(FALSE)
        ->addWhere('id', '=', $this->transaction_id)
        ->addValue('trxn_id', $trxnReference)
        ->execute();
    }
  }

  /**
   * Should a receipt be sent when the payment completes the contribution.
   *
   * completetransaction left this to completeOrder(), which uses the recurring
   * contribution's setting, then the contribution page's, defaulting to TRUE.
   * Payment.create always sends unless told otherwise, so work it out the same way.
   *
   * @param array $contribution
   *
   * @return bool
   */
  private function isEmailReceipt(array $contribution): bool {
    if (!empty($contribution['contribution_recur_id'])) {
      return (bool) $contribution['contribution_recur_id.is_email_receipt'];
    }
    if (isset($contribution['contribution_page_id.is_email_receipt'])) {
      return (bool) $contribution['contribution_page_id.is_email_receipt'];
    }
    return TRUE;
  }

  /**
   * Get a lock so we don't process browser return & ipn return at the same time.
   *
   * Parallel processing notably results in 2 receipts.
   *
   * Note a previous version of this function made a rooky error
   * and used a local variable for $lock. The lock is released
   * when the `LockInterface` is uninstantiated so it needs
   * to be retained on the class.
   *
   * @return bool
   */
  protected function getLock(): bool {
    $this->lock = Civi::lockManager()->acquire('data.contribute.contribution.' . $this->transaction_id);
    return $this->lock->isAcquired();
  }

  public function queryPaymentPlans($params) {
    $this->createGateway($this->_paymentProcessor['id']);
    $response = $this->gateway->paymentPlansQuery($params)->send();
    return $response->getPlanData();
  }

  /**
   * @param $params
   *
   * @return mixed
   *
   * @throws \CRM_Core_Exception
   * @throws \CRM_Core_Exception
   */
  public function query($params) {
    $this->createGateway($this->_paymentProcessor['id']);
    $response = $this->gateway->query($params)->send();
    if ($response->isSuccessful()) {
      return $response->getData();
    }
    throw new CRM_Core_Exception('Failed to retrieve data');
  }

  /**
   * Static wrapper for IPN / Payment response handling - this allows us to re-call from the api.
   *
   * @param array $params
   *
   * @return bool
   * @throws CRM_Core_Exception
   * @throws \CRM_Core_Exception
   */
  public static function processPaymentResponse($params) {
    $processor = civicrm_api3('payment_processor', 'getsingle', ['id' => $params['processor_id']]);
    $responder = new CRM_Core_Payment_OmnipayMultiProcessor('live', $processor);
    $responder->processPaymentNotification($params);
    return TRUE;
  }

  /**
   * Redirect browser or exit gracefully.
   *
   * We don't know if we are dealing with a user browser or an IPN. If a browser
   * they should have the end point stored in their session so we redirect to it.
   *
   * Otherwise we present a blank screen.
   *
   * Note - which is worse - risk a blank screen to users or redirect IPNs to
   * homepage?
   *
   * @param string $outcome
   *  - success
   *  - fail
   * @param null|object $response
   */
  protected function redirectOrExit($outcome, $response = NULL) {
    switch ($outcome) {
      case 'fail':
        $userMsg = E::ts('Your payment was not successful. Please try again');
        CRM_Core_Session::setStatus($userMsg);
        $redirectUrl = $this->getStoredUrl('fail');
        if (!$redirectUrl && $response && method_exists($response, 'invalid')) {
          $response->invalid($redirectUrl, $userMsg);
        }
        break;

      case 'error':
        $userMsg = E::ts('The transaction was not processed. The message from the bank was : %1. Please try again', [1 => $response->getMessage()]);
        if ($response && method_exists($response, 'getInvalidFields') && ($invalidFields = $response->getInvalidFields()) != []) {
          $userMsg = E::ts('Invalid data entered in fields ' . implode(', ', $invalidFields));
        }
        CRM_Core_Session::setStatus($userMsg);
        $redirectUrl = $this->getStoredUrl('fail');
        if ($response && method_exists($response, 'error')) {
          $response->error($redirectUrl, $userMsg);
        }
        try {
          $this->handleError('error', $this->transaction_id . ' ' . $response->getMessage(), ['processor_error', $response->getMessage()], 9002, $userMsg);
        }
        catch (\Civi\Payment\Exception\PaymentProcessorException $e) {

        }
        break;
      case 'success':
        $redirectUrl = $this->getStoredUrl('success');
        break;
    }

    if ($redirectUrl != FALSE) {
      CRM_Utils_System::redirect($redirectUrl);
    }
    CRM_Utils_System::civiExit();
  }

  /**
   * Store a payment token.
   *
   * We don't want fails here to trigger a rollback to we set is_transactional to false.
   *
   * Note that we are 'always' setting the next sched contribution date here - but that
   * might be more conditional if we support Authorize.net style delay in future.
   *
   * @param array $params
   * @param array $contribution
   * @param string $tokenReference
   *
   * @throws \CRM_Core_Exception
   */
  protected function storePaymentToken($params, $contributionRecurID, $tokenReference) {
    $tokenID = $this->savePaymentToken(array_merge($params, [
        'payment_processor_id' => $params['processor_id'] ?? $params['payment_processor_id'],
        'token' => $tokenReference,
        'is_transactional' => FALSE,
      ]
    ));
    $contributionRecur = civicrm_api3('ContributionRecur', 'getsingle', ['id' => $contributionRecurID]);
    civicrm_api3('contribution_recur', 'create', [
      'id' => $contributionRecurID,
      'payment_token_id' => $tokenID,
      'is_transactional' => FALSE,
      'next_sched_contribution_date' => CRM_Utils_Date::isoToMysql(
        date('Y-m-d 00:00:00', strtotime('+' . $contributionRecur['frequency_interval'] . ' ' . $contributionRecur['frequency_unit']))
      ),
    ]);
  }

  /**
   * Ensure payment processor type is set.
   *
   * It's kind of 'hacked on' to the payment_processor params normally but not when called form
   * the pay api.
   *
   * @throws \CRM_Core_Exception
   */
  protected function ensurePaymentProcessorTypeIsSet() {
    if (!isset($this->_paymentProcessor['payment_processor_type'])) {
      $this->_paymentProcessor['payment_processor_type'] = civicrm_api3('PaymentProcessorType', 'getvalue', [
        'id' => $this->_paymentProcessor['payment_processor_type_id'],
        'return' => 'name',
      ]);
    }
  }

  /**
   * Is this a transparent redirect processor.
   *
   * Transparent redirect refers to a processor which presents a form to be POSTed off-site.
   *
   * Generally (and in the case of Cybersource specifically) they collect billing details first.
   *
   * @return bool
   * @throws \CRM_Core_Exception
   */
  private function isTransparentRedirect() {
    // Payment type 3 = credit card details posted off-site (e.g. Cybersource).
    return (int) $this->_paymentProcessor['payment_type'] === 3;
  }

  /**
   * Should the first payment date be configurable when setting up back office recurring payments.
   * In the case of Authorize.net this is an option
   *
   * @return bool
   */
  protected function supportsFutureRecurStartDate() {
    return $this->_paymentProcessor['is_recur'];
  }

  /**
   * Is an authorize-capture flow supported.
   *
   * @return bool
   */
  protected function supportsPreApproval() {
    return $this->getProcessorTypeMetadata('supports_preapproval');
  }

  /**
   * Does this processor support cancelling recurring contributions through code.
   *
   * If the processor returns true it must be possible to take action from within CiviCRM
   * that will result in no further payments being processed.
   *
   * @return bool
   */
  protected function supportsCancelRecurring() {
    return TRUE;
  }

  /**
   * Is there an option to notify the processor when cancelling a recurring contribution?
   *
   * No - recurring payments are triggered from CiviCRM so there is nothing to
   * cancel at the processor; updating the contribution_recur record is enough.
   * (There is deliberately no cancelSubscription() method - core's
   * doCancelRecurring() treats that returning nothing as a failure.)
   *
   * @return bool
   */
  protected function supportsCancelRecurringNotifyOptional() {
    return FALSE;
  }

  /**
   * Does this processor support changing the amount for recurring contributions through code.
   *
   * If the processor returns true then it must be possible to update the amount from within CiviCRM
   * that will be updated at the payment processor.
   *
   * @return bool
   */
  public function supportsEditRecurringContribution() {
    return TRUE;
  }

  /**
   * Function to action pre-approval if supported
   *
   * @param array $params
   *   Parameters from the form
   *
   * This function returns an array which should contain
   *   - pre_approval_parameters (this will be stored on the calling form & available later)
   *   - redirect_url (if set the browser will be redirected to this.
   *
   * @return array
   */
  public function doPreApproval(&$params) {
    if (!empty($params['payment_token'])) {
      return ['pre_approval_parameters' => ['token' => $params['payment_token']]];
    }
    $this->initialize($params);
    $this->saveBillingAddressIfRequired($params);

    try {
      if (!empty($params['is_recur'])) {
        $response = $this->doPreApproveForRecurring($params);
      }
      else {
        // I looked at authorize rather than purchase but for both paypal it seems worse & for eway
        // some complaint about double email.
        $response = $this->gateway->purchase($this->getCreditCardOptions($params))
          ->send();
      }

      if ($response->isSuccessful()) {
        $params['trxn_id'] = $params['token'] = $response->getTransactionReference();
        $cardReference = $response->getTransactionReference();
        if (!empty($params['is_recur']) && $cardReference) {
          $params['token'] = $cardReference;
        }

        $creditCardPan = $this->getMaskedCreditCardNumber($params);
        foreach ($_SESSION as $key => $value) {
          if (isset($value['values'])) {
            foreach ($value['values'] as $pageName => $pageValues) {
              if (isset($pageValues['credit_card_number'])) {
                unset($_SESSION[$key]['values'][$pageName]['cvv2']);
                $_SESSION[$key]['values'][$pageName]['credit_card_number'] = $creditCardPan;
              }
            }
          }
        }
        $this->gateway = NULL;
        unset($params['credit_card_number']);
        unset($params['cvv2']);
        $this->log('success', $params);
        return [
          'pre_approval_parameters' => ['token' => $params['token']],
        ];
      }
      if ($response->isRedirect()) {

        if ($response->getTransactionReference()) {
          // For Paypal express with jsv4 we should just return the token.
          // This is kinda tricky - in that it's not denoted on that class anywhere
          // & as we integrate more we might need to refine this early return
          // to be metadata based or to have some jsv4 specific paypal class.
          return [
            'pre_approval_parameters' => ['token' => $response->getTransactionReference()],
            'redirect_url' => $response->getRedirectURL(),
          ];
        }
        return [
          'redirect_url' => $response->getRedirectURL(),
        ];
        /*
         * This is what we expect to do but no current processors.
        $isTransparentRedirect = ($response->isTransparentRedirect() || !empty($this->gateway->transparentRedirect));
        // Unset $this->gateway before storing session to cache due to risk of
        // Serialization of 'Closure' is not allowed error - issue #17
        $this->gateway = NULL;
        CRM_Core_Session::storeSessionObjects(FALSE);
        if ($response->isTransparentRedirect()) {
          $this->storeTransparentRedirectFormData($params['qfKey'], $response->getRedirectData() + array(
              'payment_processor_id' => $this->_paymentProcessor['id'],
              'post_submit_url' => $response->getRedirectURL(),
              'contact_id' => $params['contactID'],
            ));
          CRM_Utils_System::redirect(CRM_Utils_System::url('civicrm/payment/details', array('key' => $params['qfKey'])));
        }
        $response->redirect();
        */
      }
      else {
        $this->purgeSensitiveDataFromSession();
        unset($params['credit_card_number']);
        unset($params['cvv2']);
        $contextKeys = ['id', 'name', 'payment_processor_type_id', 'payment_processor_type', 'is_test'];
        return $this->handleError('alert', 'failed processor transaction', array_intersect_key($this->_paymentProcessor, array_flip($contextKeys)), 9001, $response->getMessage());
      }
    }
    catch (\Exception $e) {
      $this->purgeSensitiveDataFromSession();
      // internal error, log exception and display a generic message to the customer
      $this->handleError('error', 'unknown processor error ' . $this->_paymentProcessor['payment_processor_type'], [$e->getCode() => $e->getMessage()], $e->getCode(), 'Sorry, there was an error processing your payment. Please try again later.');
    }
  }

  /**
   * Function to action after pre-approval if supported
   *
   * @param array $params
   *   Parameters from the form
   *
   * Action to do after pre-approval. e.g. PaypalRest returns from offsite &
   * hits the billing plan url to confirm.
   *
   * This is a fairly immature concept - PaypalRest requires that the token
   * be authorized by us after it is authorized by the user.
   *
   * The flow is
   *   - user clicks paypal button
   *   - our doPreapprove is called - we get a token from paypal
   *   - we return the token to the paypal js script
   *   - the paypal js script launches a pop up where the user enters their approval
   *   - on close we get call paypal to complete the payment
   *   - for recurring payments this requires 2 calls - one to complete the recurring authorisation
   *   and one to process a payment against it.
   *
   * This happens before the payment
   * is processed but after they have submitted the form to us.
   *
   * @throws \CRM_Core_Exception
   */
  public function doRecurPostApproval(&$params) {
    if (!$this->getProcessorTypeMetadata('post_recur_action') === 'completeCreateCard') {
      return;
    }

    $planResponse = $this->gateway->completeCreateCard(array_merge($this->getProcessorPassThroughFields(), [
      'transactionReference' => $params['token'],
    ]))->send();
    if (!$planResponse->isSuccessful()) {
      throw new CRM_Core_Exception($planResponse->getMessage());
    }
    $params['token'] = $planResponse->getCardReference();
  }

  /**
   * Get an array of the fields that can be edited on the recurring contribution.
   *
   * Some payment processors support editing the amount and other scheduling details of recurring payments, especially
   * those which use tokens. Others are fixed. This function allows the processor to return an array of the fields that
   * can be updated from the contribution recur edit screen.
   *
   * The fields are likely to be a subset of these
   *  - 'amount',
   *  - 'installments',
   *  - 'frequency_interval',
   *  - 'frequency_unit',
   *  - 'cycle_day',
   *  - 'next_sched_contribution_date',
   *  - 'end_date',
   * - 'failure_retry_date',
   *
   * The form does not restrict which fields from the contribution_recur table can be added (although if the html_type
   * metadata is not defined in the xml for the field it will cause an error.
   *
   * Open question - would it make sense to return membership_id in this - which is sometimes editable and is on that
   * form (UpdateSubscription).
   *
   * @return array
   * @throws \CRM_Core_Exception
   */
  public function getEditableRecurringScheduleFields() {
    $possibles = ['amount'];
    $fields = civicrm_api3('ContributionRecur', 'getfields', ['action' => 'create']);
    // The html is only set in 4.7.11 +
    // The date fields look a bit funky at the moment so not adding all possible fields.
    if (!empty($fields['values']['next_sched_contribution_date']['html'])) {
      $possibles[] = 'next_sched_contribution_date';
      $possibles[] = 'installments';
      $possibles[] = 'frequency_interval';
      $possibles[] = 'frequency_unit';
    }
    return $possibles;
  }

  /**
   * @param int $id
   *
   * @throws \CRM_Core_Exception
   * @throws \CRM_Core_Exception
   */
  private function createGateway($id) {
    $paymentProcessorTypeId = civicrm_api3('payment_processor', 'getvalue', [
      'id' => $id,
      'return' => 'payment_processor_type_id',
    ]);
    $paymentProcessorTypeName = civicrm_api3('payment_processor_type', 'getvalue', [
      'id' => $paymentProcessorTypeId,
      'return' => 'name',
    ]);
    $this->_paymentProcessor['payment_processor_type'] = $paymentProcessorTypeName;
    $this->createGatewayObject();
    $this->setProcessorFields();
  }

  /**
   * Remove sensitive data from the session before it is stored.
   */
  protected function purgeSensitiveDataFromSession() {
    foreach ($_SESSION as &$key) {
      if (isset($key['values']) && is_array($key['values'])) {
        foreach ($key['values'] as &$values) {
          foreach ([
                     'credit_card_number',
                     'cvv2',
                     'credit_cate_type',
                   ] as $fieldName) {
            if (!empty($values[$fieldName])) {
              $values[$fieldName] = '';
            }
          }
          if (isset($values['credit_card_exp_date'])) {
            $values['credit_card_exp_date'] = ['M' => '', 'Y' => ''];
          }
        }
      }
    }
  }

  /**
   * @return array
   */
  protected function getEntitiesMetadata() {
    // Cache 'omnipay_entities_metadata' (refs #56).
    $entities = Civi::cache()->get('omnipay_entities_metadata');
    if (!$entities) {
      $entities = [];
      $this->populateEntities($entities);
      Civi::cache()->set('omnipay_entities_metadata', $entities);
    }
    return $entities;
  }

  /**
   *
   * Find any *.mgd.php files, merge their content, and return.
   *
   * Copied from civix as was being internally used.
   */
  private function populateEntities(&$entities) {
    $mgdFiles = CRM_Utils_File::findFiles(E::path(), '*.mgd.php');
    sort($mgdFiles);
    foreach ($mgdFiles as $file) {
      $es = include $file;
      foreach ($es as $e) {
        if (empty($e['module'])) {
          $e['module'] = E::LONG_NAME;
        }
        if (empty($e['params']['version'])) {
          $e['params']['version'] = '3';
        }
        $entities[] = $e;
      }
    }
  }

  /**
   * Can this processor be pre-approved through the PaymentProcessor.preapprove api?
   *
   * That api is open to anonymous users so processor types must opt in via the
   * 'preapprove_via_api' metadata - only those whose javascript needs it (PayPal Checkout).
   *
   * @return bool
   */
  public function isPreApproveViaApi(): bool {
    return (bool) $this->getProcessorTypeMetadata('preapprove_via_api');
  }

  /**
   * Get metadata for a processor entity.
   *
   * @param string $parameter
   *
   * @return mixed
   */
  protected function getProcessorTypeMetadata($parameter) {
    $entities = $this->getEntitiesMetadata();
    foreach ($entities as $entity) {
      if ($entity['entity'] === 'payment_processor_type') {
        if (!isset($this->_paymentProcessor['payment_processor_type'])) {
          $this->_paymentProcessor['payment_processor_type'] = civicrm_api3('PaymentProcessorType', 'getvalue', ['id' => $this->_paymentProcessor['payment_processor_type_id'], 'return' => 'name']);
        }
        if (
          $entity['params']['name'] === $this->_paymentProcessor['payment_processor_type']
          && isset($entity['metadata'][$parameter])) {
          return $entity['metadata'][$parameter];
        }
      }
    }
    return FALSE;
  }

  /**
   * Get the card number with privacy changes.
   *
   * @param array $params
   *
   * @return string
   */
  protected function getMaskedCreditCardNumber(array $params) {
    if (empty($params['credit_card_number'])) {
      return '';
    }
    $creditCardPan = '************' . substr($params['credit_card_number'], -4);
    return $creditCardPan;
  }

  /**
   * Instantiate $this->gateWay.
   */
  protected function createGatewayObject() {
    $parameters = NULL;
    if (\Civi::settings()->get('omnipay_developer_mode')) {

      // Create a history plugin and attach it to the client
      $this->history = [];
      $history = Middleware::history($this->history);
      $stack = HandlerStack::create();
      $stack->push($history);
      $this->guzzleClient = HttpPlugClient::createWithConfig(['handler' => $stack]);
      $this->client = new Client($this->guzzleClient);
      Civi::$statics['Omnipay_Test_Config'] = ['client' => $this->client];
    }
    if (isset(Civi::$statics['Omnipay_Test_Config']['client'])) {
      $parameters = Civi::$statics['Omnipay_Test_Config']['client'];
    };
    $request = NULL;
    if (isset(Civi::$statics['Omnipay_Test_Config']['request'])) {
      $request = Civi::$statics['Omnipay_Test_Config']['request'];
    };
    $this->gateway = Omnipay::create(str_replace('omnipay_', '', $this->_paymentProcessor['payment_processor_type']), $parameters, $request);
  }

  /**
   * Default payment instrument validation.
   *
   * Implement the usual Luhn algorithm via a static function in the CRM_Core_Payment_Form if it's a credit card
   * Not a static function, because I need to check for payment_type.
   *
   * @param array $values
   * @param array $errors
   */
  public function validatePaymentInstrument($values, &$errors) {
    if ($this->isClientSideEncrypted()) {
      // Perhaps later we can do some form of encryption.
    }
    else {
      parent::validatePaymentInstrument($values, $errors);
    }
  }

  /**
   * @return bool
   */
  protected function isClientSideEncrypted() {
    $isClientSideEncrypted = FALSE;
    $clientSideCredentials = $this->getProcessorTypeMetadata('client_side_credentials');
    if ($clientSideCredentials) {
      foreach (array_keys($clientSideCredentials) as $clientSideCredential) {
        if (!empty($this->_paymentProcessor[$clientSideCredential])) {
          $isClientSideEncrypted = TRUE;
        }
      }
    }
    return $isClientSideEncrypted;
  }

  /**
   * @param array $params
   *
   * @return \Omnipay\Common\Message\ResponseInterface
   *
   * @throws \CRM_Core_Exception
   */
  protected function doPreApproveForRecurring($params) {
    $currency = $this->getCurrency($params);
    if (!$currency) {
      throw new CRM_Core_Exception(ts('No currency specified'));
    }

    // https://developer.paypal.com/docs/api/payments.billing-plans/v1/#definition-merchant_preferences
    $response = $this->gateway->createCard($this->getCreditCardOptions(array_merge($params, ['action' => 'Authorize'])))->send();
    if (!$response->isSuccessful()) {
      throw new CRM_Core_Exception($response->getMessage());
    }
    return $response;
  }

  /**
   * @param $params
   *
   * @return false|string
   */
  protected function getCreditCardExpiry($params) {
    if (empty($params['year']) || empty($params['month'])) {
      return FALSE;
    }
    return date("Y-m-t", strtotime($params['year'] . '-' . $params['month']));
  }

  /**
   * Do a token payment.
   *
   * We might have a token due to form tokenisation or because we are processing
   * a repeat payment against a payment token (ie this would be the case with some recurring payments).
   *
   * Currently used by:
   *
   * Authorize.net - supports javascript tokenised payments
   * Eway Rapid Shared WithClientSideEncryption - supports javascript tokenised payments
   * Eway - all forms - support tokenised recurring payments
   * Payment Express - all forms - support tokenised recurring payments
   * PaypalRest - supports javascript tokenised payments.
   *
   * @param array $params
   *
   * @return array
   */
  protected function doTokenPayment(&$params) {
    if (!empty($params['is_recur'])) {
      $this->doRecurPostApproval($params);
    }

    // and, at least with Way rapid, the createCreditCard call ignores any attempt to authorise.
    // that is likely to be a pattern.
    $action = $params['payment_action'] ?? 'purchase';
    // This is a bit tricky. With Paypal there are 2 flows
    // 1) you get a token from paypal checkout but there is no recurring - this token needs to be 'completed'
    // 2) you have a recurring payment token that we can bill against. However, is_recur is not
    // currently we are using a bit of black magic & setting payment_action in the
    // ProcessRecurring function  - that has test coverage.
    // Perhaps we need to set a one-time-token field or incomplete_token field in the first flow?
    // @todo - revisit.
    if (method_exists($this->gateway, 'completePurchase') && !isset($params['payment_action']) && empty($params['is_recur'])) {
      $action = 'completePurchase';
    }
    elseif ($this->getProcessorTypeMetadata('token_pay_action')) {
      $action = $this->getProcessorTypeMetadata('token_pay_action');
    }

    $params['transactionReference'] = ($params['token']);
    $response = $this->gateway->$action($this->getCreditCardOptions(array_merge($params, ['cardTransactionType' => 'continuous'])))
      ->send();
    $this->logHttpTraffic();
    if ($action === 'completePurchase' && $response->isSuccessful()) {
      // Completing a payment that was approved in the browser (e.g PayPal Checkout)
      // charges whatever amount was approved there - check it is what we asked for.
      $this->validateCompletedPaymentAmount($response, $params);
    }
    return $response;
  }

  /**
   * Get the bodies of the requests sent via Guzzle.
   *
   * @return array
   */
  public function getRequestBodies() {
    $transactions = $this->history->getAll();
    $requests = [];
    foreach ($transactions as $transaction) {
      $requests[] = (string) $transaction['request'];
    }
    return $requests;
  }

  /**
   * Get the bodies of the responses returned via Guzzle.
   *
   * @return array
   */
  public function getResponseBodies() {
    $responses = [];
    $transactions = $this->history->getAll();
    foreach ($transactions as $transaction) {
      $responses[] = (string) $transaction['response'];
    }
    return $responses;
  }

  /**
   * Log debugging data.
   *
   * @param $type
   * @param $details
   */
  public function log($type, $details): void {
    if (\Civi::settings()->get('omnipay_developer_mode')) {
      $this->getLog()->debug('omnipay_' . $type, $details);
      $this->logHttpTraffic();
    }
  }

  /**
   * Get help text information (help, description, etc.) about this payment,
   * to display to the user.
   *
   * @param string $context
   *   Context of the text.
   *   Only explicitly supported contexts are handled without error.
   *   Currently supported:
   *   - contributionPageRecurringHelp (params: is_recur_installments, is_email_receipt)
   *
   * @param array $params
   *   Parameters for the field, context specific.
   *
   * @return string
   */
  public function getText($context, $params) {
    switch ($context) {
      case 'contributionPageContinueText' :
        return ts('Click <strong>Continue</strong> to finalise your payment');
    }
    return parent::getText($context, $params);
  }

  /**
   * @return array
   * @throws \CRM_Core_Exception
   */
  protected function loadContribution(): array {
    if (!$this->contribution) {
      $this->contribution = civicrm_api3('contribution', 'getsingle', [
        'id' => $this->transaction_id,
        'is_test' => '',
        //'return' => 'contribution_status_id, contribution_recur_id, contact_id, contribution_contact_id',
      ]);
      $this->contribution['contribution_status_id:name'] = CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_Contribution', 'contribution_status_id', $this->contribution['contribution_status_id']);
    }
    return $this->contribution;
  }

  /**
   * Set the parameter on the gateway if the method exists.
   *
   * @param string $name
   * @param mixed $value
   */
  protected function setGatewayParamIfExists(string $name, $value): void {
    $fn = "set{$name}";
    if (method_exists($this->gateway, $fn)) {
      $this->gateway->$fn($value);
    }
  }

  /**
   * Confirm contribution with gateway, if necessary.
   *
   * The confirm function can do a combination of
   * - notify the gateway that the contribution should be finalised
   * output any required html. (Sagepay does both, Mercanet doe the latter).
   * At this stage output is permitted here, although we could capture & output later.
   *
   * @param \Omnipay\Common\Message\ResponseInterface $response
   */
  protected function gatewayConfirmContribution($response): void {
    if (method_exists($response, 'confirm')) {
      // At this stage we are storing returned transaction date that is useful here in the contribution
      // pre re-direct (specifically for Sage Server). If this is the case then retrieve & use.
      // Note that this might be more appropriate saved as a payment_token & I am considering that.
      // This has test cover in the case of Sage Server so it can be altered later with reference to tests.
      $storedTransactionData = json_decode($this->contribution['trxn_id'] ?? NULL, TRUE);
      if (is_array($storedTransactionData)) {
        foreach ($storedTransactionData as $name => $value) {
          $fn = "set{$name}";
          if (method_exists($response, $fn)) {
            $response->$fn($value);
          }
        }
      }
      $response->confirm($this->getNotifyUrl());
    }
  }

  /**
   * Save the payment token.
   *
   * @param array $params
   *
   * @return int
   * @throws \CRM_Core_Exception
   */
  protected function savePaymentToken(array $params): int {
    $params['contact_id'] = $this->getContactID($params);
    $paymentToken = civicrm_api3('PaymentToken', 'create', [
      'contact_id' => $params['contact_id'],
      'token' => $params['token'],
      'payment_processor_id' => $params['payment_processor_id'] ?? $this->_paymentProcessor['id'],
      'created_id' => CRM_Core_Session::getLoggedInContactID() ?? $params['contact_id'],
      'email' => $params['email'],
      'billing_first_name' => $params['billing_first_name'] ?? NULL,
      'billing_middle_name' => $params['billing_middle_name'] ?? NULL,
      'billing_last_name' => $params['billing_last_name'] ?? NULL,
      'expiry_date' => $this->getCreditCardExpiry($params),
      'masked_account_number' => $this->getMaskedCreditCardNumber($params),
      'ip_address' => CRM_Utils_System::ipAddress(),
    ]);
    return (int) $paymentToken['id'];
  }

  /**
   * Get contact ID.
   *
   * Per https://docs.civicrm.org/dev/en/latest/extensions/payment-processors/create/#core-parameters
   * it is a bug if contactID is not set but we still have extra
   * efforts to check in case - these may be historical & obsolete.
   *
   * @param array $params
   *
   * @return mixed
   * @throws \CRM_Core_Exception
   * @throws \Civi\API\Exception\UnauthorizedException
   */
  protected function getContactID(array $params) {
    if (!empty($params['contactID'])) {
      return $params['contactID'];
    }
    if (!empty($params['contact_id'])) {
      return $params['contact_id'];
    }
    return (int) Contribution::get(FALSE)
        ->addSelect('contact_id')
        ->addWhere('id', '=', $params['contributionID'])
        ->execute()
        ->first()['contact_id'];
  }

  /**
   * If the notification contains additional token information store it.
   *
   * This updates the payment token but only if that token is a json-encoded
   * array, in which case it is potentially added to.
   *
   * In practice this means sagepay can add the  'txAuthNo' to the token.
   *
   * @param string $trxnReference
   */
  protected function updatePaymentTokenWithAnyExtraData(string $trxnReference) {
    try {
      $paymentToken = civicrm_api3('PaymentToken', 'get', [
        'contribution_recur_id' => $this->contribution['contribution_recur_id'],
        'options' => ['limit' => 1, 'sort' => 'id DESC'],
        'sequential' => TRUE,
      ]);
      if (!empty($paymentToken['values'])) {
        // Hmm this check is a bit unclear - sagepay is a json array
        // but it'a also probably the only other with a reference at this point...
        // comments & tests are your friends.
        if (is_array(json_decode($trxnReference, TRUE))) {
          civicrm_api3('PaymentToken', 'create', [
            'id' => $paymentToken['id'],
            'token' => $trxnReference
          ]);
        }
      }
    }
    catch (CRM_Core_Exception $e) {
      $this->log('possible error saving token', ['error' => $e->getMessage()]);
    }
  }

  /**
   * Resolve the title of the referring contribution page or event from HTTP Referer.
   *
   * @param bool $checkPermissions
   *   Whether to enforce API/ACL permissions when fetching the title.
   *
   * @return string|null
   *   The referring form title, or NULL if it cannot be determined.
   */
  public static function getReferrerFormTitle(bool $checkPermissions = FALSE): ?string {
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if ($referer === '') {
      return NULL;
    }

    $parts = parse_url($referer);
    $query = [];
    if (!empty($parts['query'])) {
      parse_str($parts['query'], $query);
    }

    $path = $parts['path'] ?? '';
    $id = isset($query['id']) ? (int) $query['id'] : NULL;

    // Fallback for clean/path-style URLs like .../civicrm/contribute/transact/12.
    if ($id === NULL && preg_match('#/civicrm/(contribute/transact|event/register)/(\d+)#', $path, $m)) {
      $id = (int) $m[2];
    }

    if ($id === NULL || $id <= 0) {
      return NULL;
    }

    try {
      if (str_contains($path, 'civicrm/contribute/transact') || ($query['q'] ?? '') === 'civicrm/contribute/transact') {
        $page = \Civi\Api4\ContributionPage::get($checkPermissions)
          ->addSelect('title')
          ->addWhere('id', '=', $id)
          ->execute()
          ->first();
        return $page['title'] ?? NULL;
      }

      if (str_contains($path, 'civicrm/event/register') || ($query['q'] ?? '') === 'civicrm/event/register') {
        $event = \Civi\Api4\Event::get($checkPermissions)
          ->addSelect('title')
          ->addWhere('id', '=', $id)
          ->execute()
          ->first();
        return $event['title'] ?? NULL;
      }
    }
    catch (\Throwable $e) {
      \Civi::log()->warning('Could not resolve referring form title', [
        'id' => $id,
        'error' => $e->getMessage(),
      ]);
    }

    return NULL;
  }
}
