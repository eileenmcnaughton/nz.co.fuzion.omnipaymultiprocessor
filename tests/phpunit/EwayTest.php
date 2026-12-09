<?php

use CRM_Omnipaymultiprocessor_ExtensionUtil as E;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use Civi\Api4\Contribution;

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
class EwayTest extends \PHPUnit\Framework\TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {
  use \Civi\Test\ContributionPageTestTrait;
  use \Civi\Test\FormTrait;
  use HttpClientTestTrait;
  use EwayRapidDirectTestTrait;
  use OmnipayTestTrait;

  /**
   * @return \Civi\Test\CiviEnvBuilder
   * @throws \CRM_Extension_Exception_ParseException
   */
  public function setUpHeadless() {
    // Civi\Test has many helpers, like install(), uninstall(), sql(), and sqlFile().
    // See: https://github.com/civicrm/org.civicrm.testapalooza/blob/master/civi-test.md
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->apply();
  }

  /**
   * @throws \CRM_Core_Exception
   */
  public function testTransparentDirectDisplayFields() {
    $processor = $this->createTestProcessor('Eway_Rapid');
    $processorObject = \Civi\Payment\System::singleton()->getById($processor['id']);
    /*var CRM_Core_Payment_OmnipayMultiProcessor $processorObject*/
    $fields = $processorObject->getTransparentDirectDisplayFields();
    $this->assertEquals('text', $fields['EWAY_CARDNAME']['htmlType']);
    $this->assertEquals('text', $fields['EWAY_CARDNUMBER']['htmlType']);
    $this->assertEquals('date', $fields['EWAY_CARDEXPIRY']['htmlType']);
    $this->assertEquals('text', $fields['EWAY_CARDCVN']['htmlType']);
  }

  /**
   * Test submitting a contribution page for a single payment.
   */
  public function testSubmitContributionPage(): void {
    $this->addMockTokenResponse();
    Civi::$statics['Omnipay_Test_Config'] = ['client' => $this->getHttpClient()];

    $processor = $this->createTestProcessor('Eway_RapidDirect');
    $this->createContributionPage($processor);
    $this->submitContributionPage($processor, FALSE);

    $this->assertEquals($this->getRequest($this->getCompletedContribution(), FALSE), $this->getRequestBodies()[0]);
  }

  /**
   * Test that a zero amount payment returns payment_status as well as payment_status_id.
   *
   * Core relies on payment_status (not just payment_status_id) to decide whether
   * the payment completed.
   *
   * @see https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/issues/317
   */
  public function testDoPaymentZeroAmountReturnsPaymentStatus(): void {
    $processor = $this->createTestProcessor('Eway_RapidDirect');
    $params = ['amount' => 0];
    $result = \Civi\Payment\System::singleton()->getById($processor['id'])->doPayment($params);
    $this->assertEquals('Completed', $result['payment_status']);
    $this->assertEquals(CRM_Core_PseudoConstant::getKey('CRM_Contribute_BAO_Contribution', 'contribution_status_id', 'Completed'), $result['payment_status_id']);
  }

  /**
   * Test submitting a contribution page using Eway client side encryption.
   */
  public function testSubmitContributionPageEncrypted(): void {
    $this->addMockTokenResponse();
    Civi::$statics['Omnipay_Test_Config'] = ['client' => $this->getHttpClient()];

    // Setting the public key (signature) turns on client side encryption, so the
    // encrypted card details are not validated as a card number on the form.
    $processor = $this->createTestProcessor('Eway_RapidDirect', ['signature' => 'eway_public_key']);
    $this->createContributionPage($processor);
    $this->submitContributionPage($processor, TRUE);

    $this->assertEquals($this->getRequest($this->getCompletedContribution(), TRUE), $this->getRequestBodies()[0]);
  }

  /**
   * Create a contribution page using the processor, with an 'other amount' field.
   *
   * @param array $processor
   */
  protected function createContributionPage(array $processor): void {
    $this->contributionPageQuickConfigCreate([
      'title' => 'Help Support CiviCRM!',
      'frontend_title' => 'Help Support CiviCRM!',
      'currency' => 'USD',
      'payment_processor' => [$processor['id']],
    ], [], FALSE, FALSE, FALSE);
  }

  /**
   * Submit the contribution page through the Main and Confirm forms.
   *
   * @param array $processor
   * @param bool $isEncrypted
   */
  protected function submitContributionPage(array $processor, bool $isEncrypted): void {
    $this->submitOnlineContributionForm([
      'price_' . $this->ids['PriceField']['other_amount'] => 100,
      'email-' . CRM_Core_BAO_LocationType::getBilling() => 'anthony_anderson@civicrm.org',
      'payment_processor_id' => $processor['id'],
      'credit_card_number' => $this->getCardNumber($isEncrypted),
      'credit_card_type' => 'Visa',
      'credit_card_exp_date' => ['M' => 9, 'Y' => 2030],
      'cvv2' => $this->getCvv($isEncrypted),
    ], $this->getContributionPageID('QuickConfig'));
  }

  /**
   * Get the contribution completed by submitting the page.
   *
   * @return array
   */
  protected function getCompletedContribution(): array {
    return Contribution::get(FALSE)
      ->addWhere('contribution_page_id', '=', $this->getContributionPageID('QuickConfig'))
      ->addWhere('contribution_status_id:name', '=', 'Completed')
      ->execute()->single();
  }

  /**
   * @param bool $isEncrypted
   *
   * @return string
   */
  protected function getCardNumber(bool $isEncrypted): string {
    if (!$isEncrypted) {
      return '4111111111111111';
    }
    return 'eCrypted:ifA9U09ajEn++sMKdlWstGzIhA9Y7eqTFLzbNa5albBgL16iYQU7cKa0VHBrBUtBE1tmSFG9K7rlxhUFWIpO+OY36M1eI+cY2wSNbPBKUcdrkjFvdcLQTkSvqrfucKXXrM8T4Fcp5zpJoko8EICOcuWQIklT5Z0Ft2oUy6xYDvmSa2m+dywleZBSuLrxeYf+BKTVDCU+UMJsk70MqS3AgByOW5sFBLvhwbfDdxp8eWcAq4cPw7tTos3NobcndSSy2S1DhKrx6dlDVxPSLla0VGe2jDoopulDjTlub1E5dpvdCVFd2tv36A1YGvKI1To1RUyEk91+HzFoA==';
  }

  /**
   * @param bool $isEncrypted
   *
   * @return int|string
   */
  protected function getCvv(bool $isEncrypted) {
    if (!$isEncrypted) {
      return 234;
    }
    return 'eCrypted:JqwlzOpX3mbaPNjoVWRtXmG4emlEPl8gossAHXBPgwcOBmqfJyWWYInaIATQYDG8dOSlReJNhA2h4lairQL1KIrJG1IaaTwbQVIx+P2PozfLAvmM1wmXkoHHpV8bSEJ4zqkNlX2bSkkh+V9iF6GKb4WEzCqFJbaJ5MXfp+mSRzvojfgvixV7rIUghRSCNe8+PYkvO4iJkhL5D3YFiEvJDvsRbHaD2NFJgK3be12Tp2hIyLAHKvN8hIiMnVqA+dBC03Y9ji20u9gU5KB2REWb6QsXoRuIESbqWESgxasJhbCfa4ov2F2RpLtb01dhAfipM2HZeGVHhmvhxTRpa0+w==';
  }

  /**
   * Get the request we expect to be sent to Eway.
   *
   * The invoice description is the page title - which is what the Confirm
   * form passes to the processor as the description.
   *
   * @param array $contribution
   * @param bool $isEncrypted
   *
   * @return string
   */
  protected function getRequest(array $contribution, bool $isEncrypted): string {
    $cvv = $this->getCvv($isEncrypted);
    $cvvString = is_numeric($cvv) ? $cvv : '"' . addslashes($cvv) . '"';
    return '{"DeviceID":"https:\/\/github.com\/adrianmacneil\/omnipay","CustomerIP":"127.0.0.1","PartnerID":null,"ShippingMethod":null,"Customer":{"Title":null,"FirstName":"","LastName":"","CompanyName":"","Street1":"","Street2":"","City":"","State":"","PostalCode":"","Country":"","Email":"anthony_anderson@civicrm.org","Phone":"","CardDetails":{"Name":"","ExpiryMonth":"09","ExpiryYear":"30","CVN":'
      . $cvvString . ',"Number":"'
      . $this->getCardNumber($isEncrypted)
      . '"}},"ShippingAddress":{"FirstName":"","LastName":"","Street1":null,"Street2":null,"City":null,"State":null,"Country":"","PostalCode":null,"Phone":null},"TransactionType":"Purchase","Payment":{"TotalAmount":10000,"InvoiceNumber":"' . $contribution['id'] . '","InvoiceDescription":"Help Support CiviCRM!","CurrencyCode":"USD","InvoiceReference":null},"Method":"ProcessPayment"}';
  }

}
