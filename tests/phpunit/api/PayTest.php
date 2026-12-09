<?php

use CRM_Omnipaymultiprocessor_ExtensionUtil as E;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use CiviOmniPay\GuzzleHttp\Psr7\Response;

/**
 * FIXME - Add test description.
 *
 * Tips:
 *  - With HookInterface, you may implement CiviCRM hooks directly in the test class.
 *    Simply create corresponding functions (e.g. "hook_civicrm_post(...)" or similar).
 *  - With TransactionalInterface, any data changes made by setUp() or test****() functions will
 *    rollback automatically -- as long as you don't manipulate schema or truncate tables.
 *    If this test needs to manipulate schema or truncate tables, then either:
 *       a. Do all that using setupHeadless() and Civi\Test.
 *       b. Disable TransactionalInterface, and handle all setup/teardown yourself.
 *
 * @group headless
 */
class api_PayTest extends \PHPUnit\Framework\TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {
  use \Civi\Test\EntityTrait;
  use HttpClientTestTrait;
  use OmnipayTestTrait;

  public function setUpHeadless() {
    // Civi\Test has many helpers, like install(), uninstall(), sql(), and sqlFile().
    // See: https://github.com/civicrm/org.civicrm.testapalooza/blob/master/civi-test.md
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * Test the pre-approval function.
   *
   * @throws \CRM_Core_Exception
   */
  public function testPayRest() {

    $contact = $this->createTestEntity('Contact', ['first_name' => 'Xena', 'last_name' => 'Warrior Princess', 'contact_type' => 'Individual']);
    $this->addMockTokenResponse();
    $responseArr1 = [
      'id' => 'B-2L159413TW638025H',
      'state' => 'ACTIVE',
      'description' => 'regular payment',
      'payer' => ['payer_info' => ['email' => 'xena@example.com', 'first_name' => 'xena', 'last_name' => 'xena', 'payer_id' => 'xyz']],
      'plan' => ['type' => 'MERCHANT_INITIATED_BILLING'],
      'merchant_preferences' => ['accepted_pymt_type' => 'INSTANT'],
      'merchant' => ['payee_info' => ['email' => 'zeus@example.com']],
    ];

    $this->getMockClient()->addResponse(new Response(200, [], json_encode($responseArr1)));
    $this->getMockClient()->addResponse(new Response(201, [], $this->getRequest2()));


    Civi::$statics['Omnipay_Test_Config'] = ['client' => $this->getHttpClient()];

    $processor = $this->createTestProcessor('PayPal_Rest', [
      'name' => 'PayPal_Rest',
      'user_name' => 'abc',
    ]);
    $result = civicrm_api3('PaymentProcessor', 'pay', [
      'payment_processor_id' => $processor['id'],
      'check_permissions' => TRUE,
      'amount' => 10,
      'qfKey' => 'blah',
      'currency' => 'USD',
      'component' => 'contribute',
      'version' => 3,
      'email' => 'blah@example.org',
      'is_recur' => 1,
      'payment_token' => 'BA-193582913B4363822',
      'token' => 'BA-193582913B4363822',
      'contactID' => $contact['id'],
      'contributionRecurID' => 4,
      'contribution_id' => 1,
      'description' => 'Recurring payment',
    ])['values'][0];
    $this->assertEquals('B-2L159413TW638025H', $result['token']);

    $outbound = $this->getRequestBodies();

    $this->assertEquals('grant_type=client_credentials', $outbound[0]);
    $response2 = json_decode($outbound[1], TRUE);
    $this->assertEquals('BA-193582913B4363822', $response2['token_id']);

    $response3 = json_decode($outbound[2], TRUE);
    $this->assertEquals('sale', $response3['intent']);
    $this->assertEquals('paypal', $response3['payer']['payment_method']);
    $this->assertEquals('B-2L159413TW638025H', $response3['payer']['funding_instruments'][0]['billing']['billing_agreement_id']);
    $this->assertEquals([[
      'description' => 'Recurring payment',
      'amount' => ['total' => '10.00', 'currency' => 'USD'],
      'invoice_number' => '',
    ]], $response3['transactions']);

    $headers = $this->getRequestHeaders();
    foreach ($headers as $index => $header) {
      if ($index === 0) {
        continue;
      }
      $this->assertEquals(['CiviCRM_SP'], $header['PayPal-Partner-Attribution-Id']);
    }

  }

  /**
   * A PayPal Checkout payment charging the requested amount is completed.
   */
  public function testPayRestCheckoutAmountMatches(): void {
    $result = $this->payRestCheckout('10.00');
    $this->assertEquals('Completed', $result['payment_status']);
  }

  /**
   * A PayPal Checkout payment charging less than the requested amount is not completed.
   *
   * The amount is approved in the browser, so completing the payment charges
   * whatever was approved there.
   */
  public function testPayRestCheckoutAmountMismatchIsRejected(): void {
    try {
      $this->payRestCheckout('0.01');
      $this->fail('A payment for less than the requested amount should not succeed');
    }
    catch (CRM_Core_Exception $e) {
      $this->assertEquals(1, CRM_Core_DAO::singleValueQuery(
        'SELECT COUNT(*) FROM civicrm_system_log WHERE message = %1',
        [1 => ['payment amount does not match the amount requested', 'String']]
      ));
    }
  }

  /**
   * Server initiated token payments (e.g. recurring charges) are not checked.
   *
   * We send the amount for these, so it can't have been changed in the browser.
   */
  public function testPayRestTokenPurchaseAmountNotChecked(): void {
    // As charged by Job.process_recurring - a purchase against a billing agreement.
    $result = $this->payRestCheckout('0.01', [
      'payment_action' => 'purchase',
      'token' => 'B-2L159413TW638025H',
      'PayerID' => NULL,
    ]);
    $this->assertEquals('Completed', $result['payment_status']);
  }

  /**
   * Complete a one-off PayPal Checkout payment of 10 USD.
   *
   * @param string $chargedAmount
   *   The amount PayPal reports as charged.
   * @param array $params
   *   Additional parameters for the payment.
   *
   * @return array
   */
  protected function payRestCheckout(string $chargedAmount, array $params = []): array {
    $contact = $this->createTestEntity('Contact', ['first_name' => 'Xena', 'last_name' => 'Warrior Princess', 'contact_type' => 'Individual']);
    $this->addMockTokenResponse();
    // PayPal returns 201 Created when a purchase creates a payment, 200 when executing an approved one.
    $statusCode = empty($params['payment_action']) ? 200 : 201;
    $this->getMockClient()->addResponse(new Response($statusCode, [], str_replace('"total":"10.00"', '"total":"' . $chargedAmount . '"', $this->getRequest2())));
    Civi::$statics['Omnipay_Test_Config'] = ['client' => $this->getHttpClient()];

    $processor = $this->createTestProcessor('PayPal_Rest', [
      'name' => 'PayPal_Rest',
      'user_name' => 'abc',
    ]);
    try {
      $result = civicrm_api3('PaymentProcessor', 'pay', array_merge([
        'payment_processor_id' => $processor['id'],
        'amount' => 10,
        'currency' => 'USD',
        'component' => 'contribute',
        'qfKey' => 'blah',
        'email' => 'blah@example.org',
        'token' => 'PAY-79M30569TN7125128LQGYFLI',
        'PayerID' => 'ARDXQC3Z9AR7E',
        'contactID' => $contact['id'],
        'contribution_id' => 1,
        'description' => 'One off payment',
      ], $params))['values'][0];
    }
    catch (CRM_Core_Exception $e) {
      // The api only returns a generic message - add the logged error to make failures debuggable.
      $logged = CRM_Core_DAO::singleValueQuery("SELECT CONCAT(message, ' ', context) FROM civicrm_system_log WHERE message LIKE 'unknown processor error%' ORDER BY id DESC LIMIT 1");
      throw new CRM_Core_Exception($e->getMessage() . ($logged ? ' [logged: ' . $logged . ']' : ''), 0, [], $e);
    }

    if (empty($params['payment_action'])) {
      // Completing the checkout payment just sends the payer id.
      $this->assertEquals(['payer_id' => 'ARDXQC3Z9AR7E'], json_decode($this->getRequestBodies()[1], TRUE));
    }
    return $result;
  }

  protected function addMockTokenResponse() {
    $this->getMockClient()->addResponse(new Response(200, [],
      '{"scope":"https://api.paypal.com/v1/payments/.* https://uri.paypal.com/services/payments/refund https://uri.paypal.com/services/applications/webhooks https://uri.paypal.com/services/payments/payment/authcapture https://uri.paypal.com/payments/payouts https://api.paypal.com/v1/vault/credit-card/.* https://uri.paypal.com/services/disputes/read-seller https://uri.paypal.com/services/subscriptions https://uri.paypal.com/services/disputes/read-buyer https://api.paypal.com/v1/vault/credit-card openid https://uri.paypal.com/services/disputes/update-seller https://uri.paypal.com/services/payments/realtimepayment",
"nonce":"2018-12-09T20:47:44ZQaSre3JCNsC4A1P6LyqcFe6PpK_MYEbOb6XuksJQibg",
"access_token":"A21AAF9dQkpsPNdkg99j1d_DIls9Zz_afB60FJrSUJm0zELjghCcnOdzpLeP_Ywk0f0LgPIfBfOa-vqCiaxLu_fh0TJBV_-3g",
"token_type":"Bearer",
"app_id":"APP-80W284485P519543T",
"expires_in":32400}'
    ));
  }

  protected function getRequest2() {
    return '{
 "id":"PAYID-LQIOOUI4YU493720B627830F",
"intent":"sale",
"state":"approved",
"payer":{
 "payment_method":"paypal",
"status":"VERIFIED",
"payer_info":{
 "email":"xena@example.com",
"first_name":"Xena",
"last_name":"Warrior",
"payer_id":"ARDXQC3Z9AR7E",
"country_code":"US",
"business_name":"Test Store"
},
"funding_instruments":[{
 "billing":{
 "billing_agreement_id":"B-2L159413TW638025H"
}
}]
},
"transactions":[{
 "amount":{
 "total":"10.00",
"currency":"USD",
"details":{
 "subtotal":"10.00",
"shipping":"0.00",
"insurance":"0.00",
"handling_fee":"0.00",
"shipping_discount":"0.00"
}
},
"payee":{
 "merchant_id":"36EFBE3DEDGDC",
"email":"paypalmerchant@example.com"
},
"description":"121 : 203-121-Help Support Civ",
"invoice_number":"121",
"item_list":{

},
"related_resources":[{
 "sale":{
 "id":"2EY25460EC203040T",
"state":"completed",
"amount":{
 "total":"10.00",
"currency":"USD",
"details":{
 "subtotal":"10.00",
"shipping":"0.00",
"insurance":"0.00",
"handling_fee":"0.00",
"shipping_discount":"0.00"
}
},
"payment_mode":"INSTANT_TRANSFER",
"protection_eligibility":"ELIGIBLE",
"protection_eligibility_type":"ITEM_NOT_RECEIVED_ELIGIBLE,UNAUTHORIZED_PAYMENT_ELIGIBLE",
"transaction_fee":{
 "value":"0.59",
"currency":"USD"
},
"billing_agreement_id":"B-2L159413TW638025H",
"parent_payment":"PAYID-LQIOOUI4YU493720B627830F",
"create_time":"2018-12-12T10:47:47Z",
"update_time":"2018-12-12T10:47:47Z",
"links":[{
 "href":"https://api.sandbox.paypal.com/v1/payments/sale/2EY25460EC203040T",
"rel":"self",
"method":"GET"
},
{
 "href":"https://api.sandbox.paypal.com/v1/payments/sale/2EY25460EC203040T/refund",
"rel":"refund",
"method":"POST"
},
{
 "href":"https://api.sandbox.paypal.com/v1/payments/payment/PAYID-LQIOOUI4YU493720B627830F",
"rel":"parent_payment",
"method":"GET"
}]
}
}]
}],"create_time":"2018-12-12T10:47:45Z",
"links":[{
 "href":"https://api.sandbox.paypal.com/v1/payments/payment/PAYID-LQIOOUI4YU493720B627830F",
"rel":"self",
"method":"GET"
}]
}';
  }

}
