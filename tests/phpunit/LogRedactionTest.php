<?php

use Civi\Test\HeadlessInterface;
use PHPUnit\Framework\TestCase;

/**
 * Card details and credentials are removed from http traffic before it is logged.
 *
 * @group headless
 */
class LogRedactionTest extends TestCase implements HeadlessInterface {

  /**
   * @return \Civi\Test\CiviEnvBuilder
   * @throws \CRM_Extension_Exception_ParseException
   */
  public function setUpHeadless(): \Civi\Test\CiviEnvBuilder {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * @dataProvider getBodies
   *
   * @param string $body
   * @param string $expected
   */
  public function testRedactForLog(string $body, string $expected): void {
    $this->assertSame($expected, CRM_Core_Payment_PaymentExtended::redactForLog($body));
  }

  /**
   * Request & response bodies in the formats gateways use.
   *
   * @return array
   */
  public static function getBodies(): array {
    return [
      'eway json' => [
        '{"Customer":{"CardDetails":{"Name":"","ExpiryMonth":"09","CVN":234,"Number":"4111111111111111"}},"Payment":{"TotalAmount":10000,"InvoiceNumber":"123"}}',
        '{"Customer":{"CardDetails":{"Name":"","ExpiryMonth":"09","CVN":"[redacted]","Number":"************1111"}},"Payment":{"TotalAmount":10000,"InvoiceNumber":"123"}}',
      ],
      'sagepay form post' => [
        'VPSProtocol=3.00&CardNumber=4929000000006&CV2=123&Amount=10.00&VendorTxCode=abc',
        'VPSProtocol=3.00&CardNumber=*********0006&CV2=[redacted]&Amount=10.00&VendorTxCode=abc',
      ],
      'paypal nvp' => [
        'USER=me&PWD=secret&SIGNATURE=sig&ACCT=4111111111111111&CVV2=123&AMT=10.00',
        'USER=me&PWD=[redacted]&SIGNATURE=[redacted]&ACCT=************1111&CVV2=[redacted]&AMT=10.00',
      ],
      'authorize.net xml' => [
        '<merchantAuthentication><name>login</name><transactionKey>abc</transactionKey></merchantAuthentication><creditCard><cardNumber>4111111111111111</cardNumber><cardCode>123</cardCode></creditCard>',
        '<merchantAuthentication><name>login</name><transactionKey>[redacted]</transactionKey></merchantAuthentication><creditCard><cardNumber>************1111</cardNumber><cardCode>[redacted]</cardCode></creditCard>',
      ],
      'paypal token response' => [
        '{"access_token":"A21AAF9dQ","token_type":"Bearer","expires_in":32400}',
        '{"access_token":"[redacted]","token_type":"Bearer","expires_in":32400}',
      ],
      'card number anywhere else, but not other long numbers' => [
        'card 4111111111111111 order 1234567890123456',
        'card ************1111 order 1234567890123456',
      ],
    ];
  }

  /**
   * Authorization headers are removed, others are kept.
   */
  public function testRedactHeadersForLog(): void {
    $this->assertSame([
      'Authorization' => ['[redacted]'],
      'Content-Type' => ['application/json'],
    ], CRM_Core_Payment_PaymentExtended::redactHeadersForLog([
      'Authorization' => ['Basic YWJjOmRlZg=='],
      'Content-Type' => ['application/json'],
    ]));
  }

}
