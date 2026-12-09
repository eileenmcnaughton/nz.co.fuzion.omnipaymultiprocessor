# CiviCRM OmniPay Multiprocessor

This extension provides support for multiple payment processors in CiviCRM.

Note the latest release does NOT support php 7.4

## Supported processors

The following payment processors are supported:

* Authorize AIM
* [Cybersource](https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/blob/master/docs/Cybersource.md)
* Eway RapidDirect, Rapid & Shared
* GoPay
* Mercanet
* Mollie
* NAB Transact
* Paybox System
* Payment Express - PXPay, PxFusion
* [PayPal Checkout](https://github.com/eileenmcnaughton/nz.co.fuzion.omnipaymultiprocessor/blob/master/docs/Paypal.md)
* SagePay

## Configuration

* Visit **Administer > System Settings > Payment Processors**
* Select the appropriate **Payment Processor Type**

### IPN / Notification URL configuration

If your payment processor requires configuration of an IPN or payment notification URL,
obtain the payment processor ID from the URL when editing the payment processor at
CiviCRM's Administer > System Settings > Payment Processors, then use a URL similar to
`https://example.org/civicrm/payment/ipn/XX` (where `https://example.org` is your actual
site URL and `XX` is the processor ID).

This extension creates `ProcessRecurring` schedule job on installation. It passes all
due recur contributions and is configured to execute `Hourly`.


## Optional configuration (5.x CiviCRM) - add transaction prefix

We send the contribution id to the payment processor as the transaction identifier.

There may be some risk in some instances of there being a duplication (especially on test accounts).
It is possible to define a prefix that will be prepended to the contribution id one the latest
CiviCRM code. This is only supported by non-UI configuration for now as the code is in the 5.x version. Once it is released I will see about improving configurability.

However, once you have a suitable CiviCRM version you need to
a) add a payment processor option to cg_extends (civicrm/admin/options?gid=57&reset=1) ie.
value - 'PaymentProcessor'
name - 'civicrm_payment_processor'
title - 'Payment Processors'

b) create a custom data group for payment processors

c) create a field in that custom data group for the value to be prepended.
IMPORTANT - the name of this field must be Transaction_Prefix

note - Mercanet does not support '-' characters in this prefix. Untested on other processors.

## Bundled libraries (the phar)

The Omnipay library, the gateway packages and their dependencies (Guzzle,
Symfony HttpFoundation etc) are bundled into a single file:
`dist/civicrm-omnipay@<php version>.<build date>.phar`. There is no `vendor`
directory and nothing to `composer install` when installing the extension.

How it works:

* **Built from `lib/civicrm-omnipay`** - `lib/civicrm-omnipay/composer.json` and
  `composer.lock` list the packages that go into the phar. Nothing else in the
  extension uses composer.
* **Namespaced** - when the phar is built every class is moved under a
  `CiviOmniPay\` prefix, e.g. `\Omnipay\Omnipay` becomes
  `\CiviOmniPay\Omnipay\Omnipay` and `\GuzzleHttp\Client` becomes
  `\CiviOmniPay\GuzzleHttp\Client`. This means the bundled copies cannot clash
  with the versions of Guzzle, Symfony or Omnipay loaded by CiviCRM, the CMS
  (e.g. Drupal 10/11) or other extensions. Code in this extension must use the
  prefixed names. `Psr\Log` is the exception - it is not bundled or prefixed, so
  CiviCRM's own logger can be used.
* **Loaded on demand** - `omnipaymultiprocessor.php` registers the `dist`
  directory with CiviCRM's `pathload()` for the `CiviOmniPay\` namespace. The
  phar is only opened when a `CiviOmniPay\` class is first used. If there is more
  than one phar in `dist` the highest version is used, so only keep the current one.
* **PHP version** - the phar is built for the lowest supported PHP version
  (`platform.php` in `lib/civicrm-omnipay/composer.json`) and that version is the
  start of the phar's version number.

### Updating the bundled libraries

1. Update `lib/civicrm-omnipay/composer.lock`, e.g.
   `cd lib/civicrm-omnipay && composer update vendor/package --no-install`.
   Dependabot security updates also land here.
2. Rebuild the phar. When a change to `lib/civicrm-omnipay` is merged to master
   the **Build phar** GitHub Action rebuilds it and opens a "Rebuild phar" pull
   request. To build it locally run `./lib/civicrm-omnipay/lib.sh build clean`
   from the extension directory (needs `composer` and `box`, on the PHP version
   above) and remove the previous phar from `dist`.
3. Check the phar matches the lock file with
   `php lib/civicrm-omnipay/check-phar.php` - this is what the GitHub Action uses
   to decide whether a rebuild is needed.

See `lib/civicrm-omnipay/README.md` for more on the build.

## Adding support for new payment gateways

* Add the Omnipay package for the gateway to the bundled library
  (`cd lib/civicrm-omnipay && composer require vendor/package --no-install`) and
  rebuild the phar as above. Adding it to a site's own `composer.json` has no
  effect - the extension only loads libraries from its phar.
* Add a new `mgd` file in the `Metadata` directory to define the payment
  processor type. Without this the gateway will not appear in the list of
  payment processor types.

## Developer help
It is possible to log http requests and responses to the civicrm_system_log table using the omnipay_developer_mode setting. This is only appropriate for developers. Output is available on the omnilog report if extended reports are installed.

## Site test mode
It is possible to set the omnipay_test_mode to put all transactions for Omnipay into
test mode. In this case you can use your test credentials on the live processor
and all transactions will be sent to your processor's sandbox site.

### Eway

The gateways supported are:
* Rapid Direct - this is the onsite processor
* Rapid Shared - re-directs to an eway hosted page
* Rapid - transparent redirect, redirects to a form on your site that submits to eway

Note that we always collect Country & Billing name details for
the Shared & transparent redirect variants as it is necessary
for recurring and simpler to always collect them.

##Paypal

Omnipay supports the newer REST library. The Paypal Rest express flow is
1) Paypal Express button presented on form
2) On clicking the button the CiviCRM PaymentProcessor.preapprove
api function is called
3) This function authenticates the CiviCRM site with paypal (using the Omnipay authorize method)and negotiates a
token for the transaction.
4) This is returned to a paypal script (promise).
5) The paypal script opens a popup for the user to approve the transaction
6) pop up closes & user is returned to the page
7) js is used to submit the form
8) after the confirm page the doPayment function calls the payment method. The token
is used to confirm the payment at that point.

Known issues
1) load form is slow when changing processor - oddly same thing not slow on webform - why? We are loading Contribution_Main... slowly?
2) We need to validate the form data before submitting to paypal.


## Code overrides
Currently upstream repos are overridden for the following reasons

#####Paypal Rest

[Overriden to support authorize with card param present but not card](https://github.com/thephpleague/omnipay-paypal/pull/218) & [general jsv4 support](https://github.com/thephpleague/omnipay-paypal/pull/221)

#####Eway
[Overridden to support client side encryption, upstream PR submitted](https://github.com/thephpleague/omnipay-eway/pull/29)

#####Razorpay
[Overridden to support Omnipay 3, upstream PR submitted](https://github.com/razorpay/omnipay-razorpay/pull/7)
