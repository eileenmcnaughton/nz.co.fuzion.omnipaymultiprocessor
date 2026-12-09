<?php

/**
 * Class OmnipayTestTrait
 *
 * Helpers shared by the Omnipay tests.
 *
 * Classes using this trait must also use \Civi\Test\EntityTrait.
 */
trait OmnipayTestTrait {

  /**
   * Create a test payment processor of the given Omnipay type.
   *
   * @param string $type
   *   Omnipay type, without the 'omnipay_' prefix, e.g. 'Eway_RapidDirect'.
   * @param array $values
   *   Values to override the defaults.
   *
   * @return array
   */
  protected function createTestProcessor(string $type, array $values = []): array {
    return $this->createTestEntity('PaymentProcessor', array_merge([
      'payment_processor_type_id:name' => 'omnipay_' . $type,
      'name' => 'omnipay_' . $type,
      'user_name' => 'abd',
      'password' => 'def',
      'is_test' => TRUE,
      'domain_id' => CRM_Core_Config::domainID(),
      // APIv3 defaulted this - without it no financial account is linked to the processor.
      'financial_account_id' => CRM_Financial_BAO_PaymentProcessor::getDefaultFinancialAccountID(),
    ], $values), $type);
  }

}
