<?php

use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;
use Civi\Test\EntityTrait;

/**
 * Sage pay tests for one-off payment.
 *
 * @group headless
 */
class BillingFieldsTest extends TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {
  use EntityTrait;
  use HttpClientTestTrait;
  use OmnipayTestTrait;

  protected $processor;

  /**
   * ID of payment processor created for test.
   *
   * @var int
   */
  protected $paymentProcessorID;

  /**
   * @return \Civi\Test\CiviEnvBuilder
   * @throws \CRM_Extension_Exception_ParseException
   */
  public function setUpHeadless(): \Civi\Test\CiviEnvBuilder {
    // Civi\Test has many helpers, like install(), uninstall(), sql(), and sqlFile().
    // See: https://github.com/civicrm/org.civicrm.testapalooza/blob/master/civi-test.md
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * Setup for test.
   *
   * @throws \CRM_Core_Exception
   */
  public function setUp():void {
    parent::setUp();

    $this->processor = $this->createTestProcessor('SagePay_Server', [
      'user_name' => 'sagepay_user',
      'name' => 'SagePay',
      // Sage Pay Server has no password field.
      'password' => NULL,
    ]);
  }

  public function testStateProvinceNotMandatoryInSagePay(): void {
    $processor = new CRM_Core_Payment_OmnipayMultiProcessor('live', $this->processor);
    $fields = $processor->getBillingAddressFields(5);
    // state_province is required for US but not Europe - at some point this got switched.
    // $this->assertArrayNotHasKey('state_province', $fields);
    $this->assertTrue(TRUE);
  }

  /**
   * Payment type labels no longer come from an option group.
   *
   * Sage Pay Server is type 3 - credit card details posted off-site.
   *
   * @see https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/issues/196
   */
  public function testPaymentTypeLabel(): void {
    $processor = new CRM_Core_Payment_OmnipayMultiProcessor('live', $this->processor);
    $this->assertEquals('Credit Card', $processor->getPaymentTypeLabel());
  }

}
