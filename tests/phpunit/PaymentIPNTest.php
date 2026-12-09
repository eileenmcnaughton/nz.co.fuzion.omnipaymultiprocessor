<?php

use Civi\Api4\Contribution;
use Civi\Api4\Payment;
use Civi\Test\EntityTrait;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use CiviOmniPay\GuzzleHttp\Psr7\Response;
use CiviOmniPay\Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\TestCase;

/**
 * What a payment notification records against the contribution.
 *
 * The payment is recorded for the amount the gateway reports (where it reports
 * one) so a contribution is only completed once it is paid. See dev/financial#174.
 *
 * Adapted from the tests in
 * https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/pull/302
 *
 * @group headless
 */
class PaymentIPNTest extends TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {
  use EntityTrait;
  use HttpClientTestTrait;
  use OmnipayTestTrait;

  public function tearDown(): void {
    unset(Civi::$statics['Omnipay_Test_Config']);
    parent::tearDown();
  }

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
   * @param float $total
   *
   * @return int
   */
  protected function createPendingContribution(float $total): int {
    $contactID = $this->createTestEntity('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Partial',
      'last_name' => 'Payment',
    ])['id'];
    return (int) $this->createTestEntity('Contribution', [
      'contact_id' => $contactID,
      'financial_type_id:name' => 'Donation',
      'total_amount' => $total,
      'currency' => 'EUR',
      'contribution_status_id:name' => 'Pending',
    ])['id'];
  }

  /**
   * Hand the notification handler a paid Mollie payment for this contribution.
   *
   * @param int $processorID
   * @param int $contributionID
   * @param string $amount
   *   Amount as the gateway reports it.
   * @param string $currency
   *   Currency as the gateway reports it.
   */
  protected function sendMollieNotification(int $processorID, int $contributionID, string $amount, string $currency = 'EUR'): void {
    Civi::$statics['Omnipay_Test_Config'] = ['client' => $this->getHttpClient()];
    $this->getMockClient()->addResponse(new Response(200, ['Content-Type' => 'application/json'], json_encode([
      'resource' => 'payment',
      'id' => 'tr_test' . $contributionID,
      'status' => 'paid',
      'amount' => ['currency' => $currency, 'value' => $amount],
      'metadata' => ['transactionId' => (string) $contributionID],
    ])));
    $this->runNotification([
      'processor_id' => $processorID,
      'transactionReference' => 'tr_test' . $contributionID,
    ]);
  }

  /**
   * Run the notification handler, absorbing the redirect it ends with.
   *
   * @param array $params
   */
  protected function runNotification(array $params): void {
    try {
      CRM_Core_Payment_OmnipayMultiProcessor::processPaymentResponse($params);
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      // The handler sends the browser on once it is done; in a test that is an exit.
    }
  }

  /**
   * Record a payment against the contribution (e.g. an earlier partial payment).
   *
   * @param int $contributionID
   * @param float $amount
   */
  protected function recordPayment(int $contributionID, float $amount): void {
    Payment::create(FALSE)
      ->setValues(['contribution_id' => $contributionID, 'total_amount' => $amount])
      ->execute();
  }

  /**
   * @param int $contributionID
   *
   * @return array
   */
  protected function getPayments(int $contributionID): array {
    return Payment::get(FALSE)
      ->addWhere('contribution_id', '=', $contributionID)
      ->execute()->getArrayCopy();
  }

  /**
   * @param int $contributionID
   *
   * @return string
   */
  protected function getContributionStatus(int $contributionID): string {
    return Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('id', '=', $contributionID)
      ->execute()->single()['contribution_status_id:name'];
  }

  /**
   * The scenario from dev/financial#174: 155 in total, 55 already paid, the
   * gateway settles the remaining 100.
   */
  public function testRemainingBalanceIsRecordedNotTheFullTotal(): void {
    $processor = $this->createTestProcessor('Mollie');
    $contributionID = $this->createPendingContribution(155);
    $this->recordPayment($contributionID, 55);

    $this->sendMollieNotification((int) $processor['id'], $contributionID, '100.00');

    $payments = $this->getPayments($contributionID);
    $this->assertCount(2, $payments, 'Expected the earlier payment plus this one.');
    $this->assertEquals(155, array_sum(array_column($payments, 'total_amount')), 'Payments should add up to the contribution total, not beyond it.');
    $this->assertEquals('Completed', $this->getContributionStatus($contributionID));
  }

  /**
   * A contribution paid in full on the first attempt: one payment for the whole
   * amount, and the contribution completes as it always did.
   */
  public function testSinglePaymentInFullStillCompletes(): void {
    $processor = $this->createTestProcessor('Mollie');
    $contributionID = $this->createPendingContribution(155);

    $this->sendMollieNotification((int) $processor['id'], $contributionID, '155.00');

    $payments = $this->getPayments($contributionID);
    $this->assertCount(1, $payments);
    $this->assertEquals(155, array_sum(array_column($payments, 'total_amount')));
    $this->assertNotEmpty($payments[0]['trxn_date'], 'The payment should have a date.');
    $this->assertEquals('Completed', $this->getContributionStatus($contributionID));
  }

  /**
   * Mollie's Omnipay driver has refund(), so the processor should say it supports refunds.
   */
  public function testMollieSupportsRefund(): void {
    $processor = $this->createTestProcessor('Mollie');
    $this->assertTrue(\Civi\Payment\System::singleton()->getById($processor['id'])->supports('Refund'));
  }

  /**
   * A gateway that does not get its 200 sends the notification again. The second
   * one must not add a second payment for the same transaction.
   */
  public function testRepeatedNotificationIsRecordedOnce(): void {
    $processor = $this->createTestProcessor('Mollie');
    $contributionID = $this->createPendingContribution(155);
    $this->recordPayment($contributionID, 55);

    $this->sendMollieNotification((int) $processor['id'], $contributionID, '50.00');
    $this->sendMollieNotification((int) $processor['id'], $contributionID, '50.00');

    $payments = $this->getPayments($contributionID);
    $this->assertCount(2, $payments, 'The repeated notification should not add a payment.');
    $this->assertEquals(105, array_sum(array_column($payments, 'total_amount')));
    $this->assertEquals('Partially paid', $this->getContributionStatus($contributionID));
  }

  /**
   * A payment for less than the balance is recorded as paid, and does not
   * complete the contribution.
   */
  public function testPaymentLessThanBalanceDoesNotComplete(): void {
    $processor = $this->createTestProcessor('Mollie');
    $contributionID = $this->createPendingContribution(155);

    $this->sendMollieNotification((int) $processor['id'], $contributionID, '0.01');

    $payments = $this->getPayments($contributionID);
    $this->assertCount(1, $payments);
    $this->assertEquals(0.01, (float) $payments[0]['total_amount']);
    $this->assertEquals('Partially paid', $this->getContributionStatus($contributionID));
  }

  /**
   * Payment::create ignores a currency passed to it and records it in the currency
   * of the contribution, so an amount the gateway reports in another currency
   * is not recorded - the notification is reported as an error instead.
   */
  public function testOtherCurrencyIsNotRecorded(): void {
    $processor = $this->createTestProcessor('Mollie');
    $contributionID = $this->createPendingContribution(155);
    $this->recordPayment($contributionID, 55);

    try {
      $this->sendMollieNotification((int) $processor['id'], $contributionID, '100.00', 'USD');
      $this->fail('A notification in another currency should be reported as an error');
    }
    catch (\Civi\Payment\Exception\PaymentProcessorException $e) {
      // The gateway gets an error back (so the problem is logged and it will retry)
      // rather than the notification being accepted.
      $this->assertStringContainsString('was reported in USD but the contribution is in EUR', $e->getMessage());
    }

    $payments = $this->getPayments($contributionID);
    $this->assertCount(1, $payments, 'Only the earlier payment should be recorded.');
    $this->assertEquals('Partially paid', $this->getContributionStatus($contributionID));
  }

  /**
   * getAmount() is defined on the request in Omnipay; only some drivers add it
   * to their response. For a gateway without it the payment is taken to cover
   * the outstanding balance, as completetransaction did.
   */
  public function testGatewayWithoutAmountKeepsPreviousBehaviour(): void {
    $processor = $this->createTestProcessor('Mercanet_Offsite');
    $contributionID = $this->createPendingContribution(155);

    Civi::$statics['Omnipay_Test_Config']['request'] = new Request();
    Civi::$statics['Omnipay_Test_Config']['request']->initialize([], [
      'data' => 'captureDay=0|captureMode=AUTHOR_CAPTURE|currencyCode=978|merchantId=211000028030001'
      . '|orderChannel=INTERNET|responseCode=00|transactionDateTime=2026-09-20T05:46:06+01:00'
      . '|transactionReference=' . $contributionID . '|keyVersion=2|acquirerResponseCode=00'
      . '|amount=15500|authorisationId=039830|paymentMeanBrand=VISA|paymentMeanType=CARD'
      . '|transactionOrigin=INTERNET|paymentPattern=ONE_SHOT',
    ]);
    $this->runNotification(['processor_id' => $processor['id']]);

    $this->assertEquals('Completed', $this->getContributionStatus($contributionID));
  }

}
